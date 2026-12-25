<?php
declare(strict_types=1);

require_once __DIR__.'/media-core.php';
require_once __DIR__.'/site-settings.php';

const SF_STREAM_BANNER_PREFS='streaming.banners';
const SF_STREAM_BANNER_LIMIT=24;

function sf_banner_options(): array {
    $saved=sf_media_decode(sf_meta_get(SF_STREAM_BANNER_PREFS));
    return ['revision'=>(string)($saved['revision']??''),'seconds'=>max(5,min(60,(int)($saved['seconds']??12))),
        'match'=>($saved['match']??true)===true];
}

function sf_banner_rows(): array {
    $rows=[];
    sf_media_ensure_schema();
    $q=sf_db()->query("SELECT l.id,l.asset_id,l.public_visible,l.link_json,a.uuid,a.sha256,a.title,
            a.original_name,a.width,a.height,a.size_bytes,a.variants_json
        FROM media_links l JOIN media_assets a ON a.id=l.asset_id
        WHERE l.entity_type='site' AND l.entity_id='streaming' AND l.role='banner' AND a.category='image'
        ORDER BY l.sort_order,l.id");
    foreach($q as $row){
        $row['link']=sf_media_decode($row['link_json']);
        $row['variants']=sf_media_decode($row['variants_json']);
        $rows[(int)$row['asset_id']]=$row;
    }
    return $rows;
}

function sf_banner_image(array $row): array {
    return ['id'=>(int)($row['asset_id']??$row['id']),'uuid'=>$row['uuid'],
        'title'=>$row['title']?:$row['original_name'],'width'=>(int)$row['width'],'height'=>(int)$row['height'],
        'bytes'=>(int)$row['size_bytes']];
}

function sf_banner_settings(): array {
    $images=[];
    foreach(sf_banner_rows() as $row){
        $images[]=sf_banner_image($row)+['enabled'=>(bool)$row['public_visible'],
            'keywords'=>$row['link']['keywords']??[],'focus'=>(int)($row['link']['focus']??50)];
    }
    return sf_banner_options()+['images'=>$images,'limit'=>SF_STREAM_BANNER_LIMIT];
}

function sf_banner_keywords(mixed $values): array {
    if(!is_array($values)||!array_is_list($values)||count($values)>40)
        throw new InvalidArgumentException('Use up to 40 keywords per image.');
    $tags=[];
    foreach($values as $word){
        if(!is_string($word)||strlen($word)>100||preg_match('/[\x00-\x1F\x7F]/u',$word)!==0)
            throw new InvalidArgumentException('Use short keywords separated by commas.');
        $key=sf_banner_normalize($word);
        if($key!=='')$tags[$key]=trim($word);
    }
    return array_values($tags);
}

/** Keep placement, visibility and matching terms together. Never modify unrelated image links. */
function sf_banner_save(array $body): array {
    $items=$body['images']??null;
    if(!is_array($items)||!array_is_list($items)||count($items)>SF_STREAM_BANNER_LIMIT||
        !is_bool($body['match']??null)||!is_int($body['seconds']??null)||$body['seconds']<5||$body['seconds']>60||
        !is_string($body['revision']??null)||($body['confirmed']??false)!==true)
        throw new InvalidArgumentException('Review the images and confirm the banner settings before saving.');
    sf_media_ensure_schema();
    sf_site_settings_ensure_schema();
    $next=[];
    foreach($items as $pos=>$item){
        $id=$item['id']??0;
        if(!is_int($id)||$id<1||isset($next[$id])||!is_bool($item['enabled']??null)||
           !is_int($item['focus']??null)||$item['focus']<0||$item['focus']>100)
            throw new InvalidArgumentException('Select each image once and check its crop.');
        $asset=sf_media_asset($id);
        if(!$asset||$asset['category']!=='image'||!in_array($asset['mime_type'],['image/jpeg','image/webp','image/png'],true)
            ||($item['uuid']??null)!==$asset['uuid'])throw new InvalidArgumentException('Choose a JPEG, PNG or WebP image from the Media Library.');
        $path=realpath(SF_ROOT.'/'.ltrim($asset['stored_path'],'/'));
        $root=realpath(SF_ROOT.'/storage/media');
        if(!$path||!$root||!str_starts_with($path,$root.DIRECTORY_SEPARATOR)||!is_readable($path)
            ||(@getimagesize($path)['mime']??'')!==$asset['mime_type']||!hash_equals($asset['sha256'],(string)hash_file('sha256',$path)))
            throw new InvalidArgumentException('An image changed or cannot be read. Remove it or choose it again.');
        sf_media_guard_link_exposure($id,'banner',$item['enabled'],false);
        $next[$id]=['position'=>$pos,'visible'=>(int)$item['enabled'],'link'=>sf_media_json([
            'keywords'=>sf_banner_keywords($item['keywords']??null),'focus'=>$item['focus'],'sha256'=>$asset['sha256']])];
    }
    $db=sf_db();
    $db->beginTransaction();
    try{
        // Lock even the first save on both SQLite and MySQL.
        $suffix=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?' ON CONFLICT(meta_key) DO NOTHING':' ON DUPLICATE KEY UPDATE meta_key=meta_key';
        $db->prepare('INSERT INTO app_meta(meta_key,meta_value,updated_at) VALUES(?,?,?)'.$suffix)
            ->execute([SF_STREAM_BANNER_PREFS,'{}',gmdate('c')]);
        if(!hash_equals(sf_banner_options()['revision'],$body['revision']))
            throw new RuntimeException('Another admin saved these banners. Reload Settings to review the changes.');
        $old=sf_banner_rows();
        foreach(array_diff_key($old,$next) as $row)sf_media_detach((int)$row['id']);
        $update=$db->prepare("UPDATE media_links SET sort_order=?,public_visible=?,download_allowed=0,link_json=?,updated_at=?
            WHERE entity_type='site' AND entity_id='streaming' AND role='banner' AND asset_id=?");
        foreach($next as $id=>$item){
            if(!isset($old[$id]))sf_media_attach($id,'site','streaming','banner');
            $update->execute([$item['position'],$item['visible'],$item['link'],gmdate('c'),$id]);
        }
        sf_meta_set(SF_STREAM_BANNER_PREFS,sf_media_json(['revision'=>bin2hex(random_bytes(16)),
            'seconds'=>$body['seconds'],'match'=>$body['match']]));
        $saved=sf_banner_settings();
        if(array_column($saved['images'],'id')!==array_keys($next))throw new RuntimeException('Could not save the banner order.');
        $db->commit();
        return $saved;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

function sf_banner_normalize(string $text): string {
    $text=function_exists('mb_strtolower')?mb_strtolower($text,'UTF-8'):strtolower($text);
    return trim(preg_replace('/[^\p{L}\p{N}]+/u',' ',$text)??'');
}

/** Match whole terms and phrases, with a smaller bonus for shared atmosphere. */
function sf_banner_terms(array $fields): array {
    static $families=null;
    if($families===null){
        $families=[];
        foreach(['calm peaceful mellow quiet serene tranquil gentle relaxing soft still soothing',
            'sad melancholy melancholic somber lonely sorrowful heartbreak blue moody',
            'joy happy joyful cheerful bright upbeat sunny playful uplifting vibrant',
            'energy energetic powerful intense electric driving bold explosive dynamic',
            'dreamy ethereal hazy surreal atmospheric ambient floating',
            'nostalgic nostalgia vintage retro wistful reflective memories',
            'dark shadow shadows midnight night nighttime nocturnal neon noir',
            'warm golden desert sunset dusk amber sunlit',
            'acoustic folk rustic country roots americana',
            'romance romantic intimate tender love'] as $i=>$group)
            foreach(explode(' ',$group) as $term)$families[$term]='#'.$i;
    }
    $terms=[];
    foreach($fields as $field)foreach((array)$field as $value){
        if(!is_string($value))continue;
        $words=explode(' ',sf_banner_normalize($value));
        foreach($words as $i=>$word){
            if($word===''||in_array($word,['a','an','the','of','or','in','on','to','at','from','with','and','by','for','is','it','this','that','as','song','music','image','style'],true))continue;
            $terms[$word]=true;
            if(isset($families[$word]))$terms[$families[$word]]=true;
            if($i>0)$terms[$words[$i-1].' '.$word]=true;
        }
    }
    return $terms;
}

function sf_banner_score(array $tags,array $song): int {
    $total=0;
    foreach($song as $weight=>$terms){
        $part=0;
        foreach(array_intersect_key($tags,$terms) as $term=>$_){
            $part+=str_starts_with((string)$term,'#')?1:(str_contains((string)$term,' ')?5:3);
        }
        $total+=$weight*min($part,12);
    }
    return $total;
}

function sf_banner_source_key(string $sha): string {
    return substr(hash('sha256','streaming-banner:'.$sha),0,32);
}

function sf_stream_published_banners(?array $options=null): array {
    $options??=sf_banner_options();
    if($options['revision']==='')return [];
    return array_filter(sf_banner_rows(),static fn($row)=>
        $row['public_visible']&&($row['link']['sha256']??'')===$row['sha256']);
}

/** Only scores for playable public songs cross the wire. No analysis text or listening data. */
function sf_stream_banners(array $tracks): array {
    $options=sf_banner_options();
    $items=$terms=[];
    foreach(sf_stream_published_banners($options) as $row){
        $items[]=['source'=>sf_banner_source_key($row['sha256']),'url'=>sf_media_managed_url($row,isset($row['variants']['large'])?'large':'original'),
            'focus'=>(int)$row['link']['focus']];
        $terms[]=sf_banner_terms($row['link']['keywords']??[]);
    }
    if(!$items)return [];
    $scores=[];
    if(count($items)>1&&$options['match']&&array_filter($terms)){
        $public=array_column($tracks,'releaseId','id');
        $releases=[];
        foreach(sf_seo_release_rows() as $r){
            if(($r['state']??'published')==='published'&&($r['public_visible']??true)!==false)$releases[$r['id']??'']=$r;
        }
        foreach(sf_public_catalog() as $t){
            $id=$t['id']??'';
            if(!isset($public[$id]))continue;
            $r=$releases[$public[$id]]??[];
            $m=$t['metadata']??[];
            $song=[5=>sf_banner_terms([$t['mood']??[],$t['themes']??[]]),
                4=>sf_banner_terms([$m['genre']??'',$m['subgenre']??'',$t['genre']??'',$t['subgenre']??'']),
                2=>sf_banner_terms([$t['story']??'',$t['description']??'',$m['description']??'']),
                1=>sf_banner_terms([$r['genre']??'',$r['description']??''])];
            $ranking=array_map(static fn($tags)=>sf_banner_score($tags,$song),$terms);
            if(array_sum($ranking))$scores[$id]=$ranking;
        }
    }
    return ['seconds'=>$options['seconds'],'images'=>$items,'scores'=>(object)$scores];
}
