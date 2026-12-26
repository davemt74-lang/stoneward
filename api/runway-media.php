<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once __DIR__.'/runway-hero.php';
require_once __DIR__.'/media-stream-range.php';
header('Cache-Control: private, no-store, no-transform');
header('X-Content-Type-Options: nosniff');
header('Cross-Origin-Resource-Policy: same-origin');
$method=$_SERVER['REQUEST_METHOD']??'';
if(!in_array($method,['GET','HEAD'],true)){http_response_code(405);exit;}
try{
    $state=sf_runway_read();
    $id=$_GET['id']??null;
    $job=is_string($id)?($state['jobs'][$id]??$state['tests'][$id]??$state['productions'][$id]??null):null;
    if(!$job||!sf_runway_enabled()||!sf_runway_complete($job)
        ||!sf_runway_valid($job,sf_runway_source($job['source'])))throw new RuntimeException();
    $public=$state['settings']['mode']!=='off'&&$job['voice']===$state['settings']['voice'];
    if(isset($job['catalogOwner'])){
        $user=sf_current_user();
        if(($user['role']??null)!=='admin'||(int)$user['id']!==$job['catalogOwner']||time()-$job['created']>86400)
            throw new RuntimeException();
    }elseif(isset($job['testOwner'])){
        require_once __DIR__.'/runway-admin-test.php';
        if(!sf_runway_test_valid($job,sf_runway_test_context(sf_current_user())))throw new RuntimeException();
    }elseif(isset($job['play'])){
        $uid=(int)(sf_current_user()['id']??0);
        $listener=$uid?sf_runway_owner($job,$uid,$_SESSION['sf_listening_token']??''):null;
        if(!$public||$state['settings']['mode']!=='auto'||!$listener||
            !sf_runway_finished($listener,$job['duration']))throw new RuntimeException();
    }elseif(!$public&&(sf_current_user()['role']??'')!=='admin')throw new RuntimeException();
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $ext=isset($_GET['voice'])?$job['audio']:'mp4';
    $mime=match($ext){'mp4'=>'video/mp4','mp3'=>'audio/mpeg','wav'=>'audio/wav'};
    $file=@fopen($ext==='mp4'?sf_runway_visual($job):sf_runway_base($job).'.'.$ext,'rb');
    if(!$file)throw new RuntimeException();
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
