<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once SF_ROOT.'/api/living-album-core.php';

/**
 * Return only public editorial material already linked to this release. Each
 * opaque choice pins the exact public text and file digest seen in the list.
 * The private editor copies the selected bytes once, with no live dependency.
 * Client paths, media IDs and remote URLs are never accepted as input.
 */
function sf_builder_snapshots(int $owner,string $release,?string $wanted):array {
    $album=sf_living_album_public($release);
    if(!$album)return [];
    $items=[];
    $put=static function(array $item)use(&$items,$wanted) {
        $id=sf_builder_hash($item);
        if($wanted!==null&&$id!==$wanted)return;
        $items[$id]=['id'=>$id]+$item;
    };
    $page=static function(string $title,array $sections)use($put) {
        $body=trim(implode("\n\n",array_filter($sections,static fn($s)=>trim($s)!=='')));
        if($body!=='')$put(['type'=>'page','title'=>$title,'body'=>$body]);
    };
    $page($album['title'],[$album['description'],$album['liner_notes'],implode("\n",$album['credits'])]);
    foreach($album['songs'] as $song)
        $page($song['title'],[$song['story'],$song['recording_notes'],implode("\n",$song['credits'])]);
    foreach($album['stories'] as $card){
        $entry=sf_story_get((int)$card['id'],true);
        if(!$entry||empty($entry['readiness']['ready'])||$entry['slug']!==$card['slug'])continue;
        $body=trim(strip_tags((string)($entry['body_text']??'')));
        $page($card['title'],[$body!==''?$body:$card['summary']]);
    }
    $seen=[];
    $media=static function(?array $row,string $type,string $title)use($put,$owner,&$seen) {
        if(!$row||empty($row['public_visible']))return;
        $id=(int)$row['asset_id'];
        $name=trim($row['title']??'')?:$title;
        if(empty($row['download_allowed'])){
            $put(['type'=>'live','title'=>$name]);
            return;
        }
        if(isset($seen[$id]))return;
        $seen[$id]=true;
        $asset=sf_media_asset($id);
        $photo=$type==='photo';
        if(!$asset||!in_array((int)$asset['created_by'],[0,$owner],true)||
            $asset['category']!==($photo?'image':'video')||$asset['uuid']!==$row['uuid']||
            !in_array(strtolower($asset['extension']),$photo?['jpg','jpeg','png']:['mp4'],true)||
            (int)$asset['size_bytes']>($photo?8:24)*1048576||
            !preg_match('/^[0-9a-f]{64}$/D',$asset['sha256'])) {
            $put(['type'=>'live','title'=>$name]);
            return;
        }
        $root=realpath(SF_ROOT.'/storage/media');
        $raw=SF_ROOT.'/'.ltrim((string)$asset['stored_path'],'/');
        $path=realpath($raw);
        if(!$root||!$path||!str_starts_with($path,$root.DIRECTORY_SEPARATOR)||is_link($raw)||
            !is_file($path)||!is_readable($path)||filesize($path)!==(int)$asset['size_bytes']||
            sf_vp3_protected_file($path))return;
        $put(['type'=>$type,'title'=>$name,'alt'=>trim($row['alt_text']??'')?:$name,
            'caption'=>trim(implode("\n",array_filter([$row['caption']??'',$row['credit']??'',$row['copyright']??'']))),
            'path'=>$path,'digest'=>$asset['sha256']]);
    };
    foreach($album['photos'] as $card) {
        $gallery=sf_gallery_public((int)$card['id']);
        if(!$gallery||$gallery['slug']!==$card['slug'])continue;
        $page($card['title'],[$card['summary']]);
        $media($gallery['cover'],'photo',$card['title']);
        foreach(array_slice($gallery['photos'],0,128) as $item)$media($item,'photo',$card['title']);
    }
    foreach($album['videos'] as $card) {
        $clip=sf_video_public((int)$card['id']);
        if(!$clip||$clip['slug']!==$card['slug'])continue;
        $media($clip['video'],'video',$card['title']);
    }
    if($wanted!==null)return $items[$wanted]??[];
    return array_values(array_map(static fn($v)=>array_intersect_key($v,array_flip(['id','title','type'])),$items));
}
