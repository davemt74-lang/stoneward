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
    $state=sf_runway_read();
    $id=$_GET['id']??'';
    if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id))throw new RuntimeException();
    $archive=$state['listenerArchive'][$id]??null;
    if(isset($archive['adminOwner'])&&$archive['adminOwner']!==(int)$user['id'])throw new RuntimeException();
    $record=$archive??sf_runway_catalog_owned($state,(int)$user['id'],$id);
    if(isset($_GET['analysis']))[$path,$mime]=sf_runway_analysis_file($record,!$archive);
    else [$path,$mime]=isset($_GET['lead'])?sf_runway_opening_file($record):(isset($_GET['shot'])?sf_runway_shot_file($record,$_GET['shot'],$state):sf_runway_library_file($record,!$archive,$_GET['part']??'video'));
    if(!($file=@fopen($path,'rb')))throw new RuntimeException();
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
