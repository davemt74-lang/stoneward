<?php
declare(strict_types=1);
require __DIR__.'/api/bootstrap.php';
require_once SF_ROOT.'/api/runway-hero.php';
header('Cache-Control: private, no-store, no-transform');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: SAMEORIGIN');
header("Content-Security-Policy: frame-ancestors 'self'; base-uri 'self'; connect-src 'self'; media-src 'self'; img-src 'self' data:; form-action 'none'");
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){http_response_code(405);exit;}
$user=sf_admin_require_auth();
session_write_close();
try{
    $id=$_GET['id']??'';
    $record=sf_runway_catalog_owned(sf_runway_read(),(int)$user['id'],is_string($id)?$id:'');
    if($record['archived'])throw new SfRunwayError('Archived video.');
    $dir=sf_runway_catalog_dir($record);
    foreach($record['audio']!==''?['video','audio','poster']:['video','poster'] as $part){
        $path=$dir.'/'.$part;
        if(is_link($path)||!is_file($path)||!is_readable($path)||!filesize($path))
            throw new SfRunwayError('Missing media.');
    }
    // Catalog URLs are normally relative to Admin. The listener player resolves from the site root.
    $item=sf_runway_catalog_view($record);
    $stageTest=sf_runway_shots($record,'admin/'.$item['video'])+sf_runway_timing($item)+['line'=>$item['line'],'title'=>$item['title'],
        'video'=>'admin/'.$item['video'],'audio'=>$item['audio']!==''?'admin/'.$item['audio']:'',
        'poster'=>'admin/'.$item['poster']];
}catch(Throwable){
    http_response_code(404);exit('This saved video is unavailable. Refresh the catalog.');
}

// Serve the same listener layout with a read-only, local queue. Never request a remote music session.
define('SF_BUILD','1.3.377');
$siteSettings=['guest_song_previews'=>false,'announcement_enabled'=>false];
$showLaunch=false;
$initialView='home';
$initialRoute=['view'=>'home','id'=>''];
$currentUser=null;
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <base href="../">
  <meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
  <meta name="robots" content="noindex,nofollow">
  <title>Test song ending · Stonefellow Admin</title>
<?php require SF_ROOT.'/api/streaming-home.php'; ?>
