<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/api/runway-hero.php';
require_once SF_ROOT.'/api/media-stream-range.php';
header('Cache-Control: private, no-store, no-transform');
header('X-Content-Type-Options: nosniff');
header('Cross-Origin-Resource-Policy: same-origin');
$method=$_SERVER['REQUEST_METHOD']??'';
if(!in_array($method,['GET','HEAD'],true)){header('Allow: GET, HEAD');http_response_code(405);exit;}
$user=sf_admin_require_auth();
session_write_close();
try{
    $record=sf_runway_catalog_owned(sf_runway_read(),(int)$user['id'],$_GET['id']??'');
    $part=$_GET['part']??'video';
    $mime=match($part){
        'video'=>'video/mp4',
        'audio'=>match($record['audio']){'mp3'=>'audio/mpeg','wav'=>'audio/wav'},
        'poster'=>match($record['posterMime']){'image/png','image/jpeg','image/webp'=>$record['posterMime']},
    };
    $path=sf_runway_catalog_dir($record).'/'.$part;
    if(is_link($path)||!is_file($path)||!($file=@fopen($path,'rb')))throw new RuntimeException();
    $size=fstat($file)['size'];
}catch(Throwable){http_response_code(404);exit;}
try{$range=sf_media_stream_range($_SERVER['HTTP_RANGE']??'',$size);}
catch(InvalidArgumentException){http_response_code(416);header('Content-Range: bytes */'.$size);exit;}
@ini_set('zlib.output_compression','0');
http_response_code($range['partial']?206:200);
header('Content-Type: '.$mime);
header('Accept-Ranges: bytes');
header('Content-Length: '.$range['length']);
if($range['partial'])header('Content-Range: bytes '.$range['start'].'-'.$range['end'].'/'.$size);
if($method==='GET'){
    fseek($file,$range['start']);
    $remaining=$range['length'];
    while($remaining>0&&!feof($file)&&!connection_aborted()){
        $chunk=fread($file,min(65536,$remaining));
        if($chunk===false||$chunk==='')break;
        echo $chunk;
        $remaining-=strlen($chunk);
    }
}
fclose($file);
