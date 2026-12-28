<?php
declare(strict_types=1);
// Optional two-repository test. Pass the path to VP3 Cloud. No network access beyond loopback.
if(PHP_SAPI!=='cli')exit;
$vp3=realpath(($argv[1]??dirname(__DIR__,2).'/vp3').'/tests/music-provider-publish-v1.php');
if(!$vp3){echo "Skip: pass the VP3 Cloud repository path to exercise both applications.\n";exit;}
$repo=dirname(__DIR__);
define('SF_ROOT',sys_get_temp_dir().'/sw-roundtrip-'.bin2hex(random_bytes(6)));
foreach(['data','config','assets/js','assets/audio'] as $dir)mkdir(SF_ROOT.'/'.$dir,0700,true);
register_shutdown_function(static function(){
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator(SF_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as $file)if($file->isLink()||!$file->isDir())unlink($file->getPathname());else rmdir($file->getPathname());
    rmdir(SF_ROOT);
});
symlink($repo.'/api',SF_ROOT.'/api');symlink($repo.'/admin',SF_ROOT.'/admin');
file_put_contents(SF_ROOT.'/config/database.php',"<?php return ['driver'=>'sqlite','path'=>':memory:'];");
copy($repo.'/config/store.default.php',SF_ROOT.'/config/store.default.php');
require $repo.'/admin/api/bootstrap.php';
require_once $repo.'/api/vp3-music-core.php';
require_once $repo.'/api/ai.php';
require_once $repo.'/api/streaming-catalog.php';
function verify(bool $ok,string $msg):void {if(!$ok)throw new RuntimeException($msg);echo "PASS $msg\n";}
$size=16000*5;
file_put_contents(SF_ROOT.'/assets/audio/silence.wav','RIFF'.pack('V',36+$size).'WAVEfmt '.pack('VvvVVvv',16,1,1,8000,16000,2,16).'data'.pack('V',$size).str_repeat("\0",$size));
$track=['id'=>'roundtrip','state'=>'published','title'=>'Silent Test','release'=>'Local album','public_visible'=>true,
    'duration'=>5,'audio'=>'assets/audio/silence.wav','private_master_audio'=>'uploads/never-send.wav','price'=>179,
    'digital_purchase_enabled'=>true,'metadata'=>['performing_artist'=>'Test artist','genre'=>'Acoustic',
    'isrc'=>'US-XYZ-25-56789','words_by'=>'Test writer','explicit'=>false,'publisher'=>'Test publisher']];
sf_write_json(SF_ROOT.'/data/catalog.json',[$track]);
sf_write_json(SF_ROOT.'/data/releases.json',[]);
$server=proc_open([PHP_BINARY,$vp3,'--serve'],[['pipe','r'],['pipe','w'],STDERR],$pipes);
try{
    $fx=json_decode((string)fgets($pipes[1]),true,32,JSON_THROW_ON_ERROR);
    if(!preg_match('~^http://127\.0\.0\.1:[0-9]+$~D',$fx['base_url']))throw new RuntimeException('Invalid loopback address');
    $ctx=['site_base_url'=>$fx['site']['origin'],'transport'=>static function($url,$method,$body,$bearer,$upload)use($fx){
        if(!str_starts_with($url,$fx['canonical_url'].'/api/'))throw new RuntimeException('Unexpected URL');
        $ch=curl_init($fx['base_url'].parse_url($url,PHP_URL_PATH));
        $headers=['Authorization: Bearer '.$bearer];
        if(!$upload)$headers[]='Content-Type: application/json';
        $json=json_encode($body,JSON_THROW_ON_ERROR);
        curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_PROXY=>'',CURLOPT_TIMEOUT=>8,
            CURLOPT_HTTPHEADER=>$headers,CURLOPT_POSTFIELDS=>$upload?
            ['request'=>$json,'audio_file'=>new CURLFile($upload['path'],$upload['mime'],'listening.wav')]:$json]);
        $reply=curl_exec($ch);
        $status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
        if($status!==200)throw new RuntimeException($body['action'].' HTTP '.$status.' '.$reply);
        return ['body'=>json_decode($reply,true,64,JSON_THROW_ON_ERROR),'status'=>$status];
    }];
    sf_vp3_music_mutate(static function(&$state)use($fx){
        $state['connection']=['provider_url'=>$fx['canonical_url'].'/api/music-provider-v1.php','origin'=>$fx['site']['origin'],
            'credential_payload'=>sf_ai_encrypt($fx['credential']),'state'=>'ready','installation_id'=>$fx['installation_id'],
            'site_id'=>$fx['site']['site_id'],'selection_revision'=>0,'recording_ids'=>[]];
    });
    $post=static fn(string $action,array $fields=[])=>sf_vp3_music_action(['action'=>$action]+$fields+['expected_revision'=>sf_vp3_music_read_state()['revision']],1,$ctx);
    $info=$post('dashboard');
    verify($info['enabled']&&$info['stats']['linked']===0,'Site and grant read through the live HTTP controller');
    $list=$post('publish_catalog')['tracks'];
    verify(count($list)===1&&!str_contains(json_encode($list),'never-send'),'Public local candidate without private references');
    $input=['confirmed'=>true,'track_id'=>'roundtrip','revision'=>$list[0]['revision']];
    $result=$post('publish',$input)['published'];
    verify($result['status']==='published'&&$result===$post('publish',$input)['published'],'Publish through multipart and retry without duplicating');
    verify($post('publish_catalog')['tracks'][0]['published']===$result,'Receipt recovered through the catalog');
    $info=$post('dashboard');
    verify($info['stats']['published']===1&&$info['stats']['linked']===0,'Publish and streaming selection are distinct');
    $id=$result['recording_id'];
    $page=sf_vp3_music_action(['action'=>'catalog','offset'=>0,'search'=>'Silent Test'],1,$ctx);
    $record=$page['items'][0];
    verify($record['recording_id']===$id&&$record['metadata']['isrc']==='USXYZ2556789'&&$record['metadata']['writers'][0]['name']==='Test writer','Provider catalog returns artist credits and ISRC');
    verify(!isset($record['origin_sha256'])&&!isset($record['source_key']),'Ordinary catalog rows omit private publication evidence');
    $audio=SF_ROOT.'/'.$track['audio'];$original=file_get_contents($audio);
    file_put_contents($audio,substr($original,0,-1)."\1");
    $status=sf_vp3_music_status();
    $wrong=$post('import',['request_id'=>'7351bdec-30da-4196-a912-671e0c78e015','catalog_hash'=>$status['catalog_hash'],
        'expected_selection_revision'=>$status['connection']['selection_revision'],'recording_ids'=>[$id]]);
    verify($wrong['unavailable_count']===1&&!$wrong['updated_count']&&!sf_vp3_music_source_for_track($track)
        &&sf_vp3_music_catalog_snapshot()['rows']===[$track],'Same-size replacement before first import preserves local identity, master and sale rights without a stale link');
    file_put_contents($audio,$original);
    $status=sf_vp3_music_status();
    $post('import',['request_id'=>'7351bdec-30da-4196-a912-671e0c78e016','catalog_hash'=>$status['catalog_hash'],
        'expected_selection_revision'=>$status['connection']['selection_revision'],'recording_ids'=>[$id]]);
    verify(sf_vp3_music_catalog_snapshot()['rows']===[$track],'Import preserves one local identity, store, price and master');
    verify(sf_vp3_music_source_for_track($track)['recording_id']===$id,'Provider resolver maps the original track');
    $stream=sf_streaming_catalog(false)['tracks'][0];
    verify($stream['audio']===''&&$stream['audio_source']['recording_id']===$id,'Streaming library uses VP3');
    // A local return cannot be relabeled as a stream-only import if its listening copy goes missing.
    rename($audio,$audio.'.held');
    try{
        $fallback=sf_streaming_catalog(false)['tracks'][0];
        verify(!sf_vp3_music_source_for_track($track)&&!isset($fallback['audio_source'])
            &&!str_contains($fallback['audio'],'never-send')&&$post('dashboard')['stats']['ready']===0,
            'Missing public copy removes the VP3 link and never substitutes a master');
    }finally{rename($audio.'.held',$audio);}
    file_put_contents($audio,substr($original,0,-1)."\1");
    try{
        verify(!sf_vp3_music_source_for_track($track),'Actual source lookup rejects a same-size replacement after import');
    }finally{file_put_contents($audio,$original);}
    verify(sf_vp3_music_source_for_track($track)['recording_id']===$id,'Restoring the exact public copy restores the original link');
    $metrics=$post('dashboard')['stats'];
    verify($metrics['linked']===1&&$metrics['ready']===1,'One connected and streamable song on dashboard');
    $provider=new PDO('sqlite:'.$fx['db_path']);
    $db=sf_db();
    $db->exec("CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY, role TEXT, status TEXT)");
    $db->exec("INSERT OR IGNORE INTO users (id,role,status) VALUES (1,'admin','active')");
    $change=$provider->prepare('UPDATE music_provider_publications_v1 SET audio_sha256=? WHERE site_id=? AND recording_id=?');
    $change->execute([hash('sha256','different recording'),$fx['site']['site_id'],$id]);
    $metrics=$post('dashboard')['stats'];
    $fallback=sf_streaming_catalog(false)['tracks'][0];
    verify($metrics['linked']===1&&$metrics['ready']===0&&!sf_vp3_music_source_for_track($track)
        &&!isset($fallback['audio_source'])&&$fallback['audio']==='api/streaming-file.php?file='.rawurlencode($track['audio']),
        'Dashboard preserves the link but selects the local public copy when VP3 audio has changed');
    $inventory=array_column($post('sync_inventory')['items'],null,'id')['roundtrip'];
    verify($inventory['linked']&&!$inventory['ready'],'Inventory and dashboard agree on the unavailable recording');
    $change->execute([hash('sha256',$original),$fx['site']['site_id'],$id]);
    verify($post('dashboard')['stats']['ready']===1&&sf_vp3_music_source_for_track($track)['recording_id']===$id,
        'A fresh verified dashboard restores the original link without another import');
    verify(!sf_vp3_music_source_for_track(['private_master_audio'=>'/'.$track['audio']]+$track)
        &&!sf_vp3_music_source_for_track(['public_stream_kind'=>'preview']+$track)
        &&!sf_vp3_music_source_for_track(['audio_source'=>$stream['audio_source']]+$track),
        'Preview, master aliases and injected stream references cannot bypass a local pin');
    unset($change,$provider);
    verify(sf_vp3_music_source_for_track(['audio'=>'uploads/changed.wav']+$track)===null,'Replaced local audio does not resolve to stale VP3 audio');
    require __DIR__.'/vp3-listening-checks.php';
    require __DIR__.'/vp3-catalog-checks.php';
    require __DIR__.'/vp3-connect-tools.php';
    $post('disconnect',['request_id'=>'7351bdec-30da-4196-a912-671e0c78e017']);
    verify(!isset(sf_streaming_catalog(false)['tracks'][0]['audio_source'])&&!sf_vp3_music_source_for_track($track),'Disconnect restores local playback');
}finally{
    fwrite($pipes[0],"\n");fclose($pipes[0]);fclose($pipes[1]);proc_close($server);
}
