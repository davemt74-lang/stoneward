<?php
// This runs only inside the disposable integration fixture. No installed site is used.
if(!defined('SF_ROOT')||PHP_SAPI!=='cli'||!str_starts_with(SF_ROOT,sys_get_temp_dir().'/sf-managed-vp3-'))exit;
require_once $repo.'/api/vp3-hosted-playback.php';
require_once __DIR__.'/vp3-hosting-recovery.inc.php';
$before=sf_track_map();$files=[];
foreach($batch as $id=>$rid){
    $fields=['track_id'=>$id,'recording_id'=>$rid,'confirmed'=>true];
    $fault=['before','dropped','identity','catalog','public_catalog','private_state'][count($files)]??null;
    if($fault)managedInterruptSwitch($fault,$fields,$ctx,$pdo);
    if(!$files){
        $denied=static function($url,$method,$body,$token,$upload)use($ctx){
            if(($body['action']??null)==='hosted.active')return ['status'=>403,'content_type'=>'text/html','body'=>'PRIVATE'];
            return $ctx['transport']($url,$method,$body,$token,$upload);
        };
        $reply=sf_vp3_music_action(['action'=>'activate_hosting',
            'expected_revision'=>sf_vp3_music_read_state()['revision']]+$fields,1,['transport'=>$denied]+$ctx);
        managedCheck(!empty($reply['hosted'])&&$reply['activity_pending']&&$reply['pause']['status']===403
            &&$reply['pause']['provider']['operation']==='hosted.active'&&!str_contains(json_encode($reply),'PRIVATE'),
            'A denied Chat receipt pauses the batch and preserves the verified hosting result');
        $reconciled=$post('publish_catalog');
        managedCheck(!empty(array_column($reconciled['hosting'],null,'track_id')[$id]['hosted'])
            &&empty(sf_vp3_music_read_state()['hosted_activity_pending']),
            'A user-initiated refresh recovers Chat activity without switching hosting again');
    }else $reply=$post('activate_hosting',$fields);
    if(empty($reply['hosted']))throw new RuntimeException('Activation failed');
    $files[]=SF_ROOT.'/'.sf_media_asset($before[$id]['media_primary_asset'])['stored_path'];
}
$after=sf_track_map();
foreach($batch as $id=>$rid){
    $unmarked=$after[$id];unset($unmarked['vp3_hosted']);
    if($unmarked!==$before[$id])throw new RuntimeException('Original, rights or metadata changed');
}
managedCheck(count($files)===43,'All hosted markers saved without changing original songs, ownership, metadata or sale rights');
mkdir(SF_ROOT.'/fixture-offline',0700);
foreach($files as $path)if(!rename($path,SF_ROOT.'/fixture-offline/'.basename($path))||is_file($path))throw new RuntimeException('Fixture is readable');
clearstatcache(true);sf_catalog(true);
require_once __DIR__.'/vp3-audio-read-trace.php';
HostedAudioReadTrace::start($files);
try{
echo "TRACE START HOSTED AUDIO\n";
$stats=$post('dashboard')['stats'];
$inventory=$post('publish_catalog');
if(!empty($mapping))require __DIR__.'/vp3-catalog-mapping.inc.php';
$sync=$post('sync_inventory');
managedCheck($stats['linked']===43&&$stats['ready']===43&&count($inventory['hosting'])===43&&
    count(array_filter($sync['items'],static fn($r)=>$r['ready']&&$r['linked']&&!$r['eligible']))===43,
    'Offline local files do not break dashboard, status, publishing inventory or worker eligibility');
$status=sf_vp3_music_status();
$post('import',['request_id'=>music_song_metadata_v1_uuid(),'catalog_hash'=>$status['catalog_hash'],
    'expected_selection_revision'=>$status['connection']['selection_revision'],'recording_ids'=>array_values($batch)]);
$tracks=sf_track_map();$state=sf_vp3_music_read_state();
$streams=array_column(sf_streaming_catalog(false)['tracks'],null,'id');
foreach($batch as $id=>$rid){
    $row=$tracks[$id];$ref=sf_vp3_music_source_for_track($row,$state);
    if(!$ref||$ref['recording_id']!==$rid||$streams[$id]['audio']!==''||$streams[$id]['audio_source']['recording_id']!==$rid)
        throw new RuntimeException('Missing exclusive routing');
    foreach([false,true] as $preview){
        $src=sf_vp3_hosted_playback_source($row,$state,$ref,$preview,$ctx);
        $begin=provider_playback_test_begin($site,$rid);
        $begin['play_id']=$src['play_id'];$begin['hosted_grant']=$src['hosted_grant'];
        $ticket=$http('/api/music-provider-v1.php',$begin,null,null,true)['body'];
        $streamed=$http(substr($ticket['media']['url'],strlen($fx['canonical_url'])),null,null,null,true);
        $expected=$preview?$src['sha256']:$row['vp3_hosted']['sha256'];
        if($streamed['status']!==200||!hash_equals($expected,hash('sha256',$streamed['body'])))throw new RuntimeException('Wrong hosted bytes');
    }
}
managedCheck(true,'43 full and 43 guest streams matched VP3 proofs after re-import with Stoneward audio inaccessible');
$missing=$state;$missing['connection']=null;
managedCheck(!sf_vp3_music_source_for_track($row,$missing)&&!sf_vp3_music_source_for_track($row,['imports'=>[]]),
    'Disconnect or lost connection state stops playback without re-enabling the archive');
managedCheck($uploads===43,'No automatic re-upload');
require __DIR__.'/vp3-hosted-listener.inc.php';
managedReconnect($batch,$ctx,$post,$http,$pdo,$fx);
managedCheck($uploads===43,'Recovery and re-verification never send the audio again');
echo "TRACE END HOSTED AUDIO\n";

}finally{
    $hits=HostedAudioReadTrace::stop();
    managedCheck(!$hits,'Zero PHP stream opens or stat attempts across all 43 retained recordings'.($hits?' · '.implode(', ',array_slice($hits,0,8)):''));
}
