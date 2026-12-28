<?php
declare(strict_types=1);

/** An ephemeral preview for the owner's VP3 Chat. Never include a path, media URL or capability. */
function sf_vp3_catalog_progress(array $song,array $source):array
{
    if(!array_key_exists('cover_sha256',$song))return [];
    $cover=$source['cover_file']??$source['album_cover_file']??null;
    $preview=[
        'artist'=>sf_vp3_music_text($song['artist']??'',190),
        'album'=>sf_vp3_music_text($song['album']['title']??'',190),
        'track_number'=>(int)($song['track_number']??0),
        'duration_seconds'=>(int)round(($song['duration_ms']??0)/1000),
        'artwork'=>!empty($source['cover_file'])?'song':($cover?'album':'none')
    ];
    if(!empty($source['album_cover_ready'])&&!empty($song['album']['source_key'])){
        // VP3 has already verified this cover. Reuse it in Chat as well as in the upload.
        $preview['album_key']=$song['album']['source_key'];
        if($preview['artwork']==='album')$cover=null;
    }
    if($cover){
        try{
            $thumb=sf_vp3_progress_thumbnail($cover);
            if($thumb!=='')$preview['thumbnail']=$thumb;
        }catch(Throwable){} // A preview must never block sending an approved recording.
    }
    return ['catalog'=>$preview];
}

/** Only selected local artwork. On hosts without GD, use the native VP3 image after upload. */
function sf_vp3_progress_thumbnail(array $cover):string
{
    $path=$cover['path']??'';
    if(!is_string($path)||$path===''||!is_file($path)||!is_readable($path)||filesize($path)>8388608)return '';
    $info=@getimagesize($path);
    if(!$info||min($info[0],$info[1])<1||$info[0]*$info[1]>6000000||
        !in_array($info['mime'],['image/jpeg','image/png','image/webp'],true))return '';
    $data=file_get_contents($path);
    if(!$data||!hash_equals((string)($cover['sha256']??''),hash('sha256',$data)))return '';
    if(max($info[0],$info[1])<=128&&strlen($data)<=10000)return base64_encode($data);
    return base64_encode(sf_vp3_thumbnail_bytes($data,$info,96));
}

/** Crop a small JPEG after the caller has verified the image bytes. */
function sf_vp3_thumbnail_bytes(string $data,array $info,int $size):string
{
    if(!function_exists('imagecreatefromstring')||!function_exists('imagejpeg'))return '';
    $limit=ini_get('memory_limit');
    if($limit&&function_exists('ini_parse_quantity')){
        $max=ini_parse_quantity($limit);
        if($max>0&&memory_get_usage(true)+$info[0]*$info[1]*8+8388608>$max)return '';
    }
    $full=@imagecreatefromstring($data);
    if(!$full)return '';
    $small=imagecreatetruecolor($size,$size);
    $side=min($info[0],$info[1]);
    imagecopyresampled($small,$full,0,0,intdiv($info[0]-$side,2),intdiv($info[1]-$side,2),$size,$size,$side,$side);
    ob_start();
    try{imagejpeg($small,null,75);$data=ob_get_contents();}
    finally{ob_end_clean();}
    return $data&&strlen($data)<=($size===96?10000:65536)?$data:'';
}


/** A private preview can fall back to the already validated source on hosts without GD. */
function sf_vp3_admin_thumbnail(string $mime,string $data):array
{
    $info=@getimagesizefromstring($data);
    if($info&&max($info[0],$info[1])>192&&$info[0]*$info[1]<=6000000){
        try{$small=sf_vp3_thumbnail_bytes($data,$info,192);}
        catch(Throwable){$small='';}
        if($small!=='')return ['image/jpeg',$small];
    }
    return [$mime,$data];
}
