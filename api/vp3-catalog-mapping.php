<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** The export uses the public player's release membership and saved order. Older
 * catalogs may only store the release name on individual recordings. */
function sf_vp3_mapping_album_key(array $song):string {
    $rid=(string)($song['releaseId']??'');
    $title=sf_vp3_music_text($song['release']??'');
    if($title===''||($rid===''&&strcasecmp($title,'Unreleased')===0))return '';
    return hash('sha256','stoneward-release:'.($rid!==''?'id:'.$rid:'title:'.$title));
}

function sf_vp3_mapping_context(array $albums,array $stream,array $state):array {
    $releases=[];$order=[];$positions=[];$number=[];
    foreach($albums as $album){
        if(!empty($album['id']))$releases[(string)$album['id']]=$album;
    }
    foreach($stream['releases'] as $album){
        foreach($album['ids'] as $i=>$id)$positions[$album['id']][$id]=$i+1;
    }
    $tracks=sf_track_map();$defaults=[];
    foreach($stream['tracks'] as $song){
        $key=sf_vp3_mapping_album_key($song);
        if($key==='')continue;
        $order[$song['id']]=$positions[$song['releaseId']][$song['id']]??($number[$key]=($number[$key]??0)+1);
        // Older bulk imports keep release defaults in the metadata template.
        // Never choose between conflicting covers or use a restricted recording.
        $track=$tracks[$song['id']]??null;
        if(!$track||isset($track['audio_source'])||sf_vp3_release_blocker($track,$albums)!=='')continue;
        foreach(['album_cover','release_date','genre'] as $name){
            $value=sf_vp3_music_text($track['metadata'][$name]??'',300);
            if($value==='')continue;
            if(!isset($defaults[$key][$name]))$defaults[$key][$name]=[$value,(string)$song['id']];
            elseif($defaults[$key][$name][0]!==$value)$defaults[$key][$name]=['',''];
        }
    }
    return ['defaults'=>$defaults,'releases'=>$releases,'order'=>$order,'files'=>[],'covers'=>$state['connection']['catalog_covers']??[],
        'origin'=>$state['connection']['origin']??''];
}

function sf_vp3_mapping_image(string $path):?array {
    if(is_link($path)||!is_file($path)||!is_readable($path))return null;
    $stat=@stat($path);
    if(!$stat||$stat['nlink']!==1||$stat['size']<12||$stat['size']>8388608)return null;
    $info=@getimagesize($path);
    if(!$info||$info[0]<1||$info[1]<1||max($info[0],$info[1])>16384||$info[0]*$info[1]>40000000)return null;
    $mime=$info['mime']??'';
    $extension=['image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp'][$mime]??null;
    if(!$extension||(new finfo(FILEINFO_MIME_TYPE))->file($path)!==$mime)return null;
    $sha=@hash_file('sha256',$path);
    return $sha?['path'=>$path,'mime'=>$mime,'extension'=>$extension,'sha256'=>$sha,'size'=>$stat['size']]:null;
}

/** Only published catalog files or previously checked, private Connect overrides.
 * References from a browser, remote URLs, symlinks and private master files are never read. */
function sf_vp3_mapping_cover(string $ref,string $entity,string $id,?string $override):?array {
    if($override!==null){
        if(!sf_vp3_v2_hex($override))return null;
        $file=sf_vp3_mapping_image(dirname(sf_vp3_music_state_path()).'/cover-'.$override.'.bin');
        return ($file['sha256']??'')===$override?$file:null;
    }
    if($ref===''||str_starts_with($ref,'//'))return null;
    $ref=ltrim($ref,'/');
    if(preg_match('~^api/media\.php\?id=(M[A-F0-9]{20})(?:&variant=(original|large|medium|small|thumb))?$~D',$ref,$m)){
        $asset=sf_media_asset($m[1]);
        if(!$asset||$asset['uuid']!==$m[1]||$asset['category']!=='image'||sf_media_protected_master_asset((int)$asset['id']))return null;
        $q=sf_db()->prepare('SELECT 1 FROM media_links WHERE asset_id=? AND entity_type=? AND entity_id=? AND public_visible=1 LIMIT 1');
        $q->execute([(int)$asset['id'],$entity,$id]);
        if(!$q->fetchColumn())return null;
        $name=$asset['variants'][$m[2]??'original']['path']??$asset['stored_path'];
        if(!is_string($name)||!str_starts_with($name,'storage/media/'))return null;
    }else{
        $name=rawurldecode($ref);
        if(!preg_match('~^(?:assets|uploads)/[^?#\x00-\x1f\\\\]+\.(?:jpe?g|png|webp)$~iD',$name))return null;
    }
    // Require the normalized path to match exactly, including every ancestor.
    $root=realpath(SF_ROOT);
    if(!$root||str_contains($name,"\0")||str_contains($name,'\\')||preg_match('~(?:^|/)\.{1,2}(?:/|$)~',$name))return null;
    $path=$root.'/'.$name;
    if(realpath($path)!==$path)return null;
    return sf_vp3_mapping_image($path);
}

function sf_vp3_mapping_preview(string $target,string $key,?array $file):string {
    if(!$file)return '';
    return 'api/vp3-music.php?action=artwork&target='.$target.'&key='.$key.'&v='.hash('sha256',$file['sha256']);
}

/** Keep provider-only image hashes and local paths out of the dashboard. */
function sf_vp3_mapping_fields(array $track,array $song,array &$context,array &$file):array {
    $id=(string)$track['id'];$key=hash('sha256','stoneward-track:'.$id);
    $albumKey=sf_vp3_mapping_album_key($song);
    $album=null;$albumCover=null;$coverRef='';
    $local=static function($value)use(&$context):string{
        $ref=sf_stream_art($value);
        $prefix=$context['origin'].'/';
        return $context['origin']!==''&&str_starts_with($ref,$prefix)?substr($ref,strlen($prefix)):$ref;
    };
    if($albumKey!==''){
        $rid=(string)$song['releaseId'];
        $release=$context['releases'][$rid]??[];
        $defaults=$context['defaults'][$albumKey]??[];
        $coverRef=$local($release['artwork']??'');
        $inherited=$coverRef===''&&!empty($defaults['album_cover'][0]);
        if($inherited)$coverRef=$local($defaults['album_cover'][0]);
        if(!array_key_exists($albumKey,$context['files'])){
            $choice=$context['covers']['album'][$albumKey]??null;
            $image=$inherited?sf_vp3_mapping_cover($coverRef,'track',$defaults['album_cover'][1],$choice)
                :sf_vp3_mapping_cover($coverRef,'release',$rid,$choice);
            // The Stoneward release editor can inherit the first song's image
            // without creating a second Media Library link for the album.
            if(!$image&&$choice===null&&$coverRef!==''&&isset($release['track_ids'][0])){
                $member=(string)$release['track_ids'][0];
                $entry=sf_track_map()[$member]??null;
                if($entry&&$local($entry['artwork']??'')===$coverRef&&sf_vp3_release_blocker($entry,$context['releases'])==='')
                    $image=sf_vp3_mapping_cover($coverRef,'track',$member,null);
            }
            $context['files'][$albumKey]=$image;
        }
        $albumCover=$context['files'][$albumKey];
        $date=sf_vp3_music_text($release['release_date']??$defaults['release_date'][0]??'',20);
        $album=['source_key'=>$albumKey,'title'=>sf_vp3_music_text($song['release'],190),
            'release_date'=>preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)?$date:'',
            'description'=>sf_vp3_music_text($release['description']??'',2000),
            'genre'=>sf_vp3_music_text($release['genre']??$defaults['genre'][0]??'',120),'type'=>sf_vp3_music_text($release['type']??'album',40),
            'sort_order'=>max(0,min(9999,(int)($release['sort_order']??0))),
            'artwork'=>sf_vp3_mapping_preview('album',$albumKey,$albumCover)];
        if($albumCover)$file['album_cover_file']=$albumCover;
    }
    $override=$context['covers']['song'][$key]??null;
    $songRef=$local($track['artwork']??'');
    $direct=$override===null&&$albumCover&&$songRef===$coverRef?null:sf_vp3_mapping_cover($songRef,'track',$id,$override);
    // Catalog importers sometimes copy the cover URL onto each track. Keep these
    // songs inheriting the release, unless the admin explicitly chose a song image.
    if($direct&&$override===null&&$albumCover&&$direct['sha256']===$albumCover['sha256'])$direct=null;
    if($direct)$file['cover_file']=$direct;
    $url=sf_vp3_mapping_preview('song',$key,$direct);
    $position=(int)($track['track_number']??$track['metadata']['track_number']??0);
    if($position<1||!empty($release['track_ids']))$position=$context['order'][$id]??0;
    return ['album'=>$album,'track_number'=>max(0,min(9999,$position)),
        'description'=>sf_vp3_music_text($track['description']??$track['story']??'',2000),
        'song_artwork'=>$url,'artwork'=>$url?:($album['artwork']??''),
        'artwork_source'=>$direct?'song':($albumCover?'album':'none')];
}

/** Both manual publication and the reviewed automatic worker use this serializer.
 * Never pass a catalog row, private file path or stream credential to VP3 as metadata. */
function sf_vp3_mapping_payload(array $source,bool $supported,bool $sync=false):array {
    $fields=['title','artist','release','metadata','isrc','duration_ms','sha256','revision'];
    if(!$sync)array_push($fields,'extension','size');
    $song=array_intersect_key($source,array_flip($fields));
    $song+=['source_key'=>sf_vp3_publication_key($source['track_id']),'genre'=>sf_vp3_music_text(implode(', ',$source['genres']),120)];
    if($supported){
        if($source['album'])$song['release']=$source['album']['title'];
        $song+=['album'=>null,'track_number'=>$source['track_number'],'description'=>$source['description'],
            'cover_sha256'=>$source['cover_file']['sha256']??''];
        if($source['album']){
            $song['album']=array_diff_key($source['album'],['artwork'=>true]);
            $song['album']['cover_sha256']=$source['album_cover_file']['sha256']??'';
        }
    }
    return $song;
}

// Reuse a cover only after VP3 confirms the exact mapped album and stored bytes.
function sf_vp3_mapping_preflight(array $c,string $key,array $ctx,array $source):array {
    $request=['action'=>'publish.status','site_id'=>$c['site_id'],'keys'=>[$key]];
    if(isset($source['album']['source_key'],$source['album_cover_file']['sha256'])){
        try{
            return sf_vp3_connect_provider($c,$request+['album_key'=>$source['album']['source_key'],
                'album_cover_sha256'=>$source['album_cover_file']['sha256']],$ctx);
        }catch(SfVp3MusicException $e){
            // Legacy providers reject extra status fields. Never retry a failed write here.
            if($e->publicCode!=='invalid_request')throw $e;
        }
    }
    return sf_vp3_connect_provider($c,$request,$ctx);
}

function sf_vp3_mapping_files(array $source,bool $supported,bool $sync=false):array {
    $files=$sync?[]:array_intersect_key($source,array_flip(['path','mime','extension','size','sha256','revision']));
    if($supported)$files+=array_intersect_key($source,array_flip(['cover_file','album_cover_file']));
    if(($source['album_cover_ready']??false)===true)unset($files['album_cover_file']);
    return $files;
}

function sf_vp3_mapping_entry(string $id,string $revision):array {
    $excluded=null;
    foreach(sf_vp3_music_export_entries($id,$excluded,true,true) as $entry){
        if(!hash_equals($entry[0]['revision'],$revision))sf_vp3_music_fail('song_changed','This song or its artwork changed. Refresh and review it again.',409);
        return $entry;
    }
    sf_vp3_music_fail('song_unavailable','This recording is no longer available for catalog sync.',409);
}

function sf_vp3_mapping_set(array $input,array $files,array $c):array {
    sf_vp3_music_fields($input,['action','expected_revision','track_id','revision','target','use_album']);
    $target=$input['target']??'';
    $reset=($input['use_album']??null)==='1';
    if(!in_array($target,['album','song'],true)||!is_string($input['track_id']??null)||!is_string($input['revision']??null)
        ||($reset?($target!=='song'||$files):array_keys($files)!==['artwork']))
        sf_vp3_music_fail('invalid_request','Choose a song image or an album cover.');
    $upload=$files['artwork']??[];
    $image=null;
    if(!$reset){
        if(($upload['error']??null)!==UPLOAD_ERR_OK||!is_string($upload['tmp_name']??null)||!is_uploaded_file($upload['tmp_name'])
            ||!($image=sf_vp3_mapping_image($upload['tmp_name'])))
            sf_vp3_music_fail('invalid_artwork','Choose a JPEG, PNG or WebP up to 8 MiB and 40 megapixels.');
    }
    return sf_vp3_music_mutate(static function(&$latest)use($c,$input,$target,$image,$reset){
        sf_vp3_music_expect_revision($latest,$input['expected_revision']);
        if($latest['pending']||($latest['connection']['site_id']??null)!==$c['site_id'])
            sf_vp3_music_fail('connection_conflict','The site changed. Review your connection.',409);
        [$row]=sf_vp3_mapping_entry($input['track_id'],$input['revision']);
        if(($target==='album'||$reset)&&empty($row['album']))
            sf_vp3_music_fail('album_required','Choose a song that belongs to an album.');
        $key=$target==='album'?$row['album']['source_key']:sf_vp3_publication_key($input['track_id']);
        $choice='inherit';
        if($image){
            $choice=$image['sha256'];
            $path=dirname(sf_vp3_music_state_path()).'/cover-'.$choice.'.bin';
            if(is_link($path)||(!file_exists($path)&&!move_uploaded_file($image['path'],$path))
                ||(sf_vp3_mapping_image($path)['sha256']??null)!==$choice)
                sf_vp3_music_fail('storage_unavailable','The image could not be saved. Check private Connect storage.',503,true);
            @chmod($path,0600);
        }
        $latest['connection']['catalog_covers'][$target][$key]=$choice;
        return ['ok'=>true];
    });
}

function sf_vp3_mapping_serve(array $query):never {
    sf_vp3_music_fields($query,['action','target','key','v']);
    $target=$query['target']??'';
    if(!in_array($target,['album','song'],true)||!sf_vp3_v2_hex($query['key']??null)||!sf_vp3_v2_hex($query['v']??null))
        sf_vp3_music_fail('invalid_artwork','Choose a catalog image.');
    $state=sf_vp3_music_read_state();$c=sf_vp3_music_active_connection($state);
    sf_vp3_v2_require_binding($c,['site_base_url'=>sf_public_base_url()]);
    if($c['state']!=='ready'||$c['origin']!==sf_vp3_music_origin(sf_public_base_url()))sf_vp3_music_fail('origin_changed','Review this connection.',409);
    $ignored=null;
    foreach(sf_vp3_music_export_entries(null,$ignored,true,true,$query) as [, $file]){
        $image=$file[$target==='album'?'album_cover_file':'cover_file']??null;
        if(!$image||!hash_equals(hash('sha256',$image['sha256']),$query['v']))break;
        $bytes=@file_get_contents($image['path'],false,null,0,8388609);
        if(!$bytes||!hash_equals($image['sha256'],hash('sha256',$bytes)))break;
        require_once __DIR__.'/vp3-catalog-progress.php';
        [$type,$bytes]=sf_vp3_admin_thumbnail($image['mime'],$bytes);
        header('Content-Type: '.$type);
        header('Content-Length: '.strlen($bytes));
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('Cross-Origin-Resource-Policy: same-origin');
        echo $bytes;exit;
    }
    sf_vp3_music_fail('artwork_missing','Refresh the song artwork.',404);
}
