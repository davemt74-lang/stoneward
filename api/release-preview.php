<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once __DIR__.'/streaming-releases.php';
require_once __DIR__.'/guest-preview.php';
header('Cache-Control: private, no-store, no-transform');
if(!in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','HEAD'],true)){http_response_code(405);exit;}
$id=$_GET['release']??'';
$clip=$_GET['clip']??'';
if(!is_string($id)||!is_string($clip)||!preg_match('/^[a-f0-9]{32}$/D',$clip)){http_response_code(404);exit;}
$settings=sf_site_settings();
if(($settings['homepage_template']??'')!=='live_streaming'||!empty($settings['maintenance_enabled'])){http_response_code(404);exit;}
foreach(sf_stream_schedules() as $row){
    if(($row['id']??'')!==$id||!sf_stream_announcement($row))continue;
    foreach($row['stream_page']['songs'] as $song){
        if(($song['clip']??'')!==$clip)continue;
        $asset=sf_media_asset((int)$song['asset_id']);
        if(!$asset||sf_vp3_hosted_local_media($asset)||!sf_stream_clip_allowed($asset)||!hash_equals($song['sha256'],(string)$asset['sha256']))break;
        $dir=realpath(SF_ROOT.'/storage/media');
        $path=realpath(SF_ROOT.'/'.ltrim((string)$asset['stored_path'],'/'));
        if(!$dir||!$path||!str_starts_with($path,$dir.DIRECTORY_SEPARATOR)||!is_file($path))break;
        $stream=@fopen($path,'rb');
        if(!$stream)break;
        // Even a paid listener or admin receives only the same server-bounded excerpt.
        sf_send_guest_preview($stream,(string)$asset['extension']);
    }
    break;
}
http_response_code(404);
