<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once __DIR__.'/vp3-listening-recovery.php';
require_once __DIR__.'/vp3-music-export-source.php';
require_once __DIR__.'/media-stream-range.php';
header('Cache-Control: private, no-store, no-transform');
header('X-Content-Type-Options: nosniff');
$method=$_SERVER['REQUEST_METHOD']??'GET';
if(!in_array($method,['GET','HEAD'],true)){http_response_code(405);exit;}
try{
    if(sf_guest_preview_required()||array_diff(array_keys($_GET),['track_id','digest','recording']))throw new RuntimeException();
    $id=$_GET['track_id']??'';
    if(!is_string($id)||!preg_match('/^[a-zA-Z0-9_-]{1,100}$/D',$id))throw new RuntimeException();
    $state=sf_vp3_music_read_state();
    $track=sf_seo_public_track($id);
    if(!$track||sf_track_is_vp3_hosted($track))throw new RuntimeException();
    $source=sf_vp3_music_source_for_track($track,$state);
    if(!$source||$source['recording_id']!==($_GET['recording']??null))throw new RuntimeException();
    $digest=sf_vp3_recovery_digest($state,$source,$id);
    if(!$digest||$digest!==($_GET['digest']??null))throw new RuntimeException();
    // Same listening-copy and private-master checks as a new publication.
    $local=sf_vp3_recovery_source($id,$state['imports'][$source['installation_id'].':'.$source['recording_id']]??[]);
    if(!hash_equals($digest,$local['sha256']))throw new RuntimeException();
    $s=stat($local['path']);
    if(!$s||$s['nlink']!==1)throw new RuntimeException();
    $status=sf_media_stream_mp3(['device'=>$s['dev'],'inode'=>$s['ino'],'path'=>$local['path'],
        'mime'=>$local['extension']==='wav'?'audio/wav':'audio/mpeg','expected_sha256'=>$digest],$method);
    http_response_code($status);
}catch(Throwable){http_response_code(404);}
