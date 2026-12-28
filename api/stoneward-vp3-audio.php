<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once __DIR__.'/stoneward-vp3-core.php';

header('Cache-Control: private, no-store, no-transform');
header('X-Content-Type-Options: nosniff');
$method=$_SERVER['REQUEST_METHOD']??'GET';
if(!in_array($method,['GET','HEAD'],true)){header('Allow: GET, HEAD');http_response_code(405);exit;}
try{
    if(!sf_installed()||array_keys($_GET)!==['track_id']){http_response_code(404);exit;}
    sf_vp3_listener_identity();
    $file=sf_vp3_listener_source($_GET['track_id']);
    if(!$file){http_response_code(404);exit;}
    // VP3 uses anonymous cross-origin audio. Never expose listener JSON or credentials to CORS.
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Expose-Headers: Accept-Ranges, Content-Range');
    // Revalidate at stream time, including the site's current guest preview policy.
    http_response_code(sf_media_stream_mp3($file,$method));
}catch(Throwable){if(!headers_sent())http_response_code(404);}
