<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once __DIR__.'/canvas-audio-core.php';
header('Cache-Control: private, no-store, no-transform');
header('X-Content-Type-Options: nosniff');
$method=$_SERVER['REQUEST_METHOD']??'GET';
if(!in_array($method,['GET','HEAD'],true)){http_response_code(405);exit;}
$name=$_GET['file']??null;
if(!is_string($name)||strlen($name)>1024||!preg_match('~\A(assets|uploads)/.+\.(mp3|wav|wave)\z~i',$name,$parts)){
    http_response_code(404);exit;
}
// Legacy files must be published catalog sources, never private production originals.
if(sf_vp3_hosted_local_path($name)){http_response_code(404);exit;}
$allowed=false;
foreach(sf_catalog() as $row){
    $master=rawurldecode(ltrim((string)($row['private_master_audio']??''),'/'));
    if($master===$name){http_response_code(404);exit;}
    if(!sf_track_has_vp3_playback($row)&&rawurldecode(ltrim((string)($row['audio']??''),'/'))===$name&&
        sf_canvas_audio_public_track((string)$row['id'])!==null)$allowed=true;
}
$source=$allowed?sf_canvas_audio_local_file($name,$parts[1],false,true):null;
if(!$source){http_response_code(404);exit;}
http_response_code(sf_media_stream_mp3($source,$method));
