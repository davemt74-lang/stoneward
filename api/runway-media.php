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
    $user=sf_current_user();
    if(!$user||!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id))throw new RuntimeException();
    if(isset($_GET['bonus'])){
        $item=sf_collection_items($state,$user,$id)[0]??null;
        if(empty($item['bonus']))throw new RuntimeException();
        $reward=$state['bonusReward'];
        $path=sf_surprise_path($reward['id']);
        if(is_link($path)||!is_file($path))throw new RuntimeException();
        $mime=$reward['mime'];
        header("Content-Security-Policy: default-src 'none'; sandbox");
    }elseif(isset($_GET['preview'])){
        require_once __DIR__.'/runway-admin-test.php';
        $test=$state['tests'][$id]??null;
        if(!sf_runway_test_valid($test,sf_runway_test_context($user))||$test['state']!=='draft'||
            (string)($test['revision']??0)!==$_GET['preview']||empty($test['audio']))throw new RuntimeException();
        [$path,$mime]=sf_runway_library_file($test,false,'audio');
    }elseif(isset($_GET['library'])){
        $row=sf_runway_library_records($state,$user,$id)[$id]??throw new RuntimeException();
        if(isset($_GET['analysis']))[$path,$mime]=sf_runway_analysis_file($row['record'],$row['bucket']==='catalog');
        else [$path,$mime]=isset($_GET['lead'])?sf_runway_opening_file($row['record']):(isset($_GET['shot'])?sf_runway_shot_file($row['record'],$_GET['shot'],$state):sf_runway_library_file($row['record'],$row['bucket']==='catalog',$_GET['part']??'video'));
    }else{
        // The original URL is for live delivery or an authorized studio preview only.
        $job=$state['jobs'][$id]??$state['tests'][$id]??$state['productions'][$id]??null;
        if(!$job||!sf_runway_enabled()||!sf_runway_complete($job)
            ||!sf_runway_valid($job,sf_runway_source($job['source'])))throw new RuntimeException();
        if(isset($job['play'])){
            $listener=sf_runway_owner($job,(int)$user['id'],$_SESSION['sf_listening_token']??'');
            if($job['voice']!==$state['settings']['voice']||$state['settings']['mode']!=='auto'||!$listener||
                !sf_runway_finished($listener,$job['duration']))throw new RuntimeException();
        }else{
            if($user['role']!=='admin')throw new RuntimeException();
            if(isset($job['catalogOwner'])&&((int)$user['id']!==$job['catalogOwner']||time()-$job['created']>86400))
                throw new RuntimeException();
            if(isset($job['testOwner'])){
                require_once __DIR__.'/runway-admin-test.php';
                if(!sf_runway_test_valid($job,sf_runway_test_context($user)))throw new RuntimeException();
            }
        }
        if(isset($_GET['analysis']))[$path,$mime]=sf_runway_analysis_file($job,false);
        else [$path,$mime]=isset($_GET['lead'])?sf_runway_opening_file($job):(isset($_GET['shot'])?sf_runway_shot_file($job,$_GET['shot'],$state):sf_runway_library_file($job,false,isset($_GET['voice'])?'audio':'video'));
    }
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $file=@fopen($path,'rb');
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
