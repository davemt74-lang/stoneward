<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
// Exercise the real admin dispatch, encrypted storage and local media. Only VP3 HTTP is replaced.
define('SF_ROOT',sys_get_temp_dir().'/stoneward-connect-'.bin2hex(random_bytes(8)));
foreach(['data','config','assets/audio','storage/media'] as $dir)mkdir(SF_ROOT.'/'.$dir,0700,true);
register_shutdown_function(static function(): void {
    $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator(SF_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($files as $file)if($file->isLink()||!$file->isDir())unlink($file->getPathname());else rmdir($file->getPathname());
    rmdir(SF_ROOT);
});
file_put_contents(SF_ROOT.'/config/database.php',"<?php return ['driver'=>'sqlite','path'=>':memory:'];");
require_once dirname(__DIR__).'/api/bootstrap.php';
require_once dirname(__DIR__).'/api/vp3-music-core.php';

function requireConnect(bool $passed,string $message): void {
    if(!$passed)throw new RuntimeException('FAIL '.$message);
}
function rejectConnect(callable $call,string $expected): void {
    try{$call();}
    catch(SfVp3MusicException $e){
        requireConnect($e->publicCode===$expected,'expected '.$expected.', got '.$e->publicCode);
        return;
    }
    throw new RuntimeException('Expected '.$expected);
}
function connectId(int $id): string {return sprintf('00000000-0000-4000-8000-%012x',$id);}

// Four seconds of silent PCM. The nearby private and preview rows must never enter the selection.
$size=8000*2*4;
$audio='RIFF'.pack('V',36+$size).'WAVEfmt '.pack('VvvVVvv',16,1,1,8000,16000,2,16).'data'.pack('V',$size).str_repeat("\0",$size);
$path=SF_ROOT.'/assets/audio/full.wav';
file_put_contents($path,$audio);
$track=['id'=>'local-song','title'=>'Verified recording','state'=>'published','public_visible'=>true,
    'duration'=>4,'release_id'=>'fixture','audio'=>'assets/audio/full.wav','lyrics'=>'DO_NOT_SEND',
    'metadata'=>['isrc'=>'US-ABC-25-00012','artist_legal'=>'DO_NOT_SEND','payee_id'=>'DO_NOT_SEND',
        'performing_artist'=>'Public artist','words_by'=>'Public writer','genre'=>'Jazz, Acoustic','explicit'=>false]];
$rows=[$track,['id'=>'private-song','state'=>'hidden']+$track,['id'=>'preview','public_stream_kind'=>'preview']+$track];
sf_write_json(SF_ROOT.'/data/catalog.json',$rows);
sf_write_json(SF_ROOT.'/data/releases.json',[['id'=>'fixture','title'=>'Album','state'=>'published','track_ids'=>['local-song']]]);
sf_db()->exec('CREATE TABLE users(id INTEGER PRIMARY KEY)');

$origin='https://artist.example.com';
$api='https://vp3.me/api/music-provider-v1.php';
$install=connectId(1);$siteId=connectId(2);$recording=connectId(3);$grant=connectId(4);
$key=hash('sha256','stoneward-track:local-song');
$site=['site_id'=>$siteId,'workspace_id'=>7,'origin'=>$origin,'label'=>'Artist website','environment'=>'production',
    'revision'=>1,'selection_revision'=>2,'status'=>'active','credential_expires_ms'=>1807776000000,'verified_ms'=>1800000000000];
$remote=['profile'=>'stoneward_connect_v1','authenticated'=>false,'enabled'=>false,'hash'=>'','receipts'=>[],
    'install'=>$install,'expected_key'=>$key,'uploads'=>0,'fault'=>null,'after_status'=>null];
$transport=static function(string $url,string $method,?array $body,?string $bearer,?array $upload)use(
    &$remote,&$site,$api,$siteId,$recording,$grant,$install,$origin,$path,$key
): array {
    $reply=static fn(array $result,int $status=200)=>['status'=>$status,'body'=>['protocol'=>SF_VP3_PROVIDER_PROTOCOL]+$result];
    if($remote['fault']==='hosting_406')return ['status'=>406,'body'=>'<html>PRIVATE-DETAIL</html>'];
    if($method==='GET'){
        requireConnect($url===$api&&$bearer===null&&$body===null&&$upload===null,'anonymous canonical discovery');
        if($remote['fault'])return $reply(['ok'=>false,'code'=>$remote['fault'],'message'=>'PRIVATE-DETAIL'],503);
        return $reply(['ok'=>true,'installation_id'=>$install,'api_url'=>$remote['url']??$api,
            'connection_profile'=>$remote['profile'],'connection_ready'=>$remote['ready']??true,
            'connection_site_format'=>$remote['site_format']??null,'capabilities'=>$remote['capabilities']??[]]);
    }
    if(($body['action']??'')==='connect.progress'){
        requireConnect($url===$api&&$method==='POST'&&$bearer===null&&$upload===null
            &&$body===['protocol'=>SF_VP3_PROVIDER_PROTOCOL,'action'=>'connect.progress','progress_key'=>$remote['progress_key']],
            'progress request carries only a private progress reference');
        return $reply(['ok'=>true,'message'=>'PRIVATE-DETAIL']+$remote['progress']);
    }
    requireConnect($url==='https://vp3.me/api/music-provider-publish-v1.php'&&$method==='POST','fixed publication URL');
    requireConnect($bearer!==null&&hash_equals($remote['hash'],hash('sha256',$bearer)),'server-only scoped credential');
    requireConnect($body['protocol']===SF_VP3_PROVIDER_PROTOCOL&&$body['origin']===$origin&&$body['installation_id']===$install,'site and installation pinned');
    foreach([$bearer,'DO_NOT_SEND',SF_ROOT,'assets/audio','private-song','local-song'] as $private)
        requireConnect(!str_contains(sf_vp3_music_json($body),$private),'no private fields in provider payload');
    $action=$body['action'];
    requireConnect(($action==='publish.create')===($upload!==null),'audio file attached only on approval');
    if(!$remote['authenticated'])return $reply(['ok'=>false,'code'=>'invalid_credential'],401);
    $base=['ok'=>true,'installation_id'=>$remote['install'],'site'=>$site,'enabled'=>$remote['enabled'],'grant_id'=>$remote['enabled']?$grant:null];
    if($action==='connect.status')return $reply($base+['recording_ids'=>[$recording],
        'streamable_ids'=>[$recording],'stats'=>['published'=>count($remote['receipts']),'selected'=>1,'starts'=>3,'played_ms'=>5400,'last_playback_ms'=>1800000001000]]);
    requireConnect($body['site_id']===$siteId,'publishing bound to verified site');
    if($action==='publish.status'){
        requireConnect($body['keys']===[$remote['expected_key']],'send opaque eligible source keys only');
        if($remote['after_status'])($remote['after_status'])();
        return $reply($base+['publications'=>$remote['receipts']]);
    }
    requireConnect($action==='publish.create'&&$body['confirmed']===true&&$body['grant_id']===$grant&&$remote['enabled'],'fresh publishing grant required');
    $song=$body['song'];
    $allowed=['source_key','revision','sha256','size','extension','title','artist','release','genre','metadata','isrc','duration_ms'];
    requireConnect(!array_diff(array_keys($song),$allowed)&&count($song)===count($allowed),'VP3 publication field whitelist');
    requireConnect($song['source_key']===$key&&$song['revision']===$upload['revision']&&$song['duration_ms']===4000
        &&$song['sha256']===hash_file('sha256',$path)&&$song['size']===filesize($path)&&$song['extension']==='wav'
        &&$upload['path']===$path&&$upload['mime']==='audio/wav','verified whole recording, length and content digest');
    requireConnect($song['title']==='Verified recording'&&$song['release']==='Album'&&$song['artist']==='Public artist'
        &&$song['isrc']==='USABC2500012'&&$song['genre']==='Jazz, Acoustic'&&$song['metadata']['words_by']==='Public writer'
        &&$song['metadata']['explicit']==='no','approved metadata and normalized ISRC');
    $remote['uploads']++;
    if($remote['fault'])return $reply(['ok'=>false,'code'=>$remote['fault']],409);
    $remote['receipts'][$key]??=['recording_id'=>$recording,'catalog_track_id'=>42,'asset_id'=>connectId(6),
        'published_at'=>'2026-12-27T10:00:00Z','status'=>'published','source_revision'=>$song['revision']];
    return $reply($base+['published'=>$remote['receipts'][$key]]);
};
$run=static function(string $action,int $revision,array $input=[],int $actor=9,?string $base=null)use($origin,$transport):array {
    return sf_vp3_music_action(['action'=>$action,'expected_revision'=>$revision]+$input,$actor,
        ['site_base_url'=>$base??$origin,'transport'=>$transport]);
};
rejectConnect(fn()=>$run('pair_start',0,[],0),'forbidden');
rejectConnect(fn()=>$run('pair_start',0,['provider_url'=>'https://other.example.com']),'invalid_request');
foreach(['provider_unconfigured'=>'HTTPS address','schema_unavailable'=>'Database Upgrade','temporarily_unavailable'=>'Try again',
    'hosting_406'=>'GET /api/music-provider-v1.php (HTTP 406)'] as $code=>$message){
    $remote['fault']=$code;
    try{$run('pair_start',0);throw new RuntimeException('Discovery failure was ignored');}
    catch(SfVp3MusicException $e){
        requireConnect(str_contains($e->getMessage(),$message)&&!str_contains($e->getMessage(),'PRIVATE-DETAIL')
            &&!str_contains($e->getMessage(),'saved request'),'discovery failure was actionable and did not echo provider text');
    }
}
$remote['fault']=null;$remote['ready']=false;
rejectConnect(fn()=>$run('pair_start',0),'schema_unavailable');
$remote['ready']=true;$remote['url']='https://unexpected.example.com/api/music-provider-v1.php';
rejectConnect(fn()=>$run('pair_start',0),'provider_origin_mismatch');
unset($remote['url']);
$remote['profile']='old';
rejectConnect(fn()=>$run('pair_start',0),'upgrade_required');
requireConnect(sf_vp3_music_read_state()===sf_vp3_music_empty_state(),'invalid discovery left no connection');
$remote['profile']='stoneward_connect_v1';
rejectConnect(fn()=>$run('pair_start',0),'upgrade_required');
requireConnect(!isset(sf_vp3_music_read_state()['pairing']),'older VP3 update never starts a broken pairing');
$remote['site_format']='hostname';
$start=$run('pair_start',0);
$pair=['pair_id'=>$start['pair_id']];
parse_str(parse_url($start['approval_url'],PHP_URL_QUERY),$query);
$pending=sf_vp3_music_read_state()['pairing'];
$proof=$pending['proof'];
$secret=sf_ai_decrypt($pending['credential_payload']);
requireConnect($start['approval_url']==='https://vp3.me/music-site-connect.php?site=artist.example.com&request='.$query['request']
    &&'https://'.$query['site']===$origin&&preg_match('/^[0-9a-f]{64}$/D',$query['request'])
    &&array_keys($query)===['site','request']&&$proof['request_hash']===hash('sha256',$query['request'])
    &&$start['code']===strtoupper(substr($proof['request_hash'],0,8))&&$start['pair_id']===$proof['request_hash']
    &&$proof['origin']===$origin&&$proof['provider_url']===$api&&$proof['protocol']==='vp3_music_pair_v1'
    &&$proof['credential_hash']===hash('sha256',$secret)&&$proof['expires_at']>time()&&$proof['expires_at']<=time()+600,
    'hostname-only approval URL, proof binding, code and expiry');
requireConnect(preg_match('/^vmp1_[a-f0-9]{64}$/D',$secret)===1
    &&!str_contains(file_get_contents(sf_vp3_music_state_path()),$secret)&&!str_contains(sf_vp3_music_json($pending),$query['request'])
    &&!str_contains(sf_vp3_music_json([$start,sf_vp3_music_status()]),$secret),'encrypted server-only credential');
$remote['hash']=$proof['credential_hash'];
rejectConnect(fn()=>$run('pair_poll',0,$pair,7),'expired');
rejectConnect(fn()=>$run('pair_cancel',0,['pair_id'=>str_repeat('0',64)]),'expired');
rejectConnect(fn()=>$run('pair_poll',0,$pair,9,'https://elsewhere.example.com'),'origin_changed');
$remote['fault']='hosting_406';
rejectConnect(fn()=>$run('pair_poll',0,$pair),'provider_http_406');
$remote['fault']=null;
requireConnect($run('pair_poll',0,$pair)['waiting']===true&&!sf_vp3_music_status()['connection']['configured'],'wait for actual consent');
$run('pair_cancel',0,$pair);
rejectConnect(fn()=>$run('pair_poll',0,$pair),'expired');
requireConnect(!isset(sf_vp3_music_read_state()['pairing']),'cancel clears the pairing');
echo "PASS pinned discovery, actual encryption, private verification proof, wait and cancel\n";

$remote['capabilities']=['connect.progress'];
$diagnostic=$run('pair_start',0);
$diagnosticPair=['pair_id'=>$diagnostic['pair_id']];
parse_str(parse_url($diagnostic['approval_url'],PHP_URL_QUERY),$diagnosticQuery);
$remote['progress_key']=hash('sha256','progress:'.$diagnosticQuery['request']);
$remote['hash']=sf_vp3_music_read_state()['pairing']['proof']['credential_hash'];
$waiting=['ok'=>true,'waiting'=>true];
foreach(['challenge','blocked','redirect','missing','dns','tls','timeout','transport','response','mismatch','busy'] as $reason){
    $remote['progress']=['phase'=>'proof_failed','proof_reason'=>$reason];
    requireConnect($run('pair_poll',0,$diagnosticPair)===$waiting+$remote['progress'],'safe proof reason '.$reason);
}
foreach([null,[],true,'PRIVATE-DETAIL','tls '.str_repeat('a',64)] as $unknown){
    $remote['progress']=['phase'=>'proof_failed','proof_reason'=>$unknown];
    requireConnect($run('pair_poll',0,$diagnosticPair)===$waiting+['phase'=>'proof_failed'],'unknown reason suppressed');
}
foreach(['review','approved','PRIVATE-DETAIL'] as $phase){
    $remote['progress']=['phase'=>$phase,'proof_reason'=>'tls'];
    requireConnect($run('pair_poll',0,$diagnosticPair)===$waiting+['phase'=>$phase==='PRIVATE-DETAIL'?'unconfirmed':$phase],
        'non-failure phase carries no proof reason');
}
requireConnect(!sf_vp3_music_status()['connection']['configured'],'diagnostics never grant site access');
$run('pair_cancel',0,$diagnosticPair);
unset($remote['capabilities'],$remote['progress'],$remote['progress_key']);
echo "PASS proof reason whitelist, privacy, compatibility and isolation from consent\n";

$first=$run('pair_start',0);
$second=$run('pair_start',0);
rejectConnect(fn()=>$run('pair_poll',0,['pair_id'=>$first['pair_id']]),'expired');
$pair=['pair_id'=>$second['pair_id']];
$remote['hash']=sf_vp3_music_read_state()['pairing']['proof']['credential_hash'];
$remote['authenticated']=true;
$remote['install']=connectId(99);
rejectConnect(fn()=>$run('pair_poll',0,$pair),'connection_conflict');
$remote['install']=$install;
$site['environment']='staging';
rejectConnect(fn()=>$run('pair_poll',0,$pair),'invalid_site');
$site['environment']='production';
$ready=$run('pair_poll',0,$pair);
requireConnect(!$ready['waiting']&&$ready['connection']['state']==='ready'&&$ready['connection']['revision']===1
    &&$ready['connection']['site_id']===$siteId&&!isset(sf_vp3_music_read_state()['pairing']),'approved production site');
rejectConnect(fn()=>$run('pair_poll',0,$pair),'connection_conflict');
sf_vp3_music_mutate(static function(&$state)use($install,$recording,$siteId){
    $state['imports'][$install.':'.$recording]=['site_id'=>$siteId,'availability'=>'ready','track_id'=>'local-song','local_stream'=>true,'audio_ref'=>hash('sha256','assets/audio/full.wav')];
});
$legacy=$run('dashboard',1);
requireConnect($legacy['stats']['linked']===0&&$legacy['stats']['ready']===0,'A path alone cannot prove a recording match');
sf_vp3_music_mutate(static function(&$state)use($install,$recording){
    $state['imports'][$install.':'.$recording]['audio_sha256']=hash_file('sha256',SF_ROOT.'/assets/audio/full.wav');
});
$dashboard=$run('dashboard',1);
requireConnect($dashboard['stats']===['published'=>0,'selected'=>1,'starts'=>3,'played_ms'=>5400,'last_playback_ms'=>1800000001000,'linked'=>1,'ready'=>1]
    &&!$dashboard['enabled']&&$dashboard['workspace_id']===7&&$dashboard['site_url']==='https://vp3.me/music-sites.php?workspace=7','current site metrics');
$wrong=$site['origin'];$site['origin']='https://wrong.example.com';
rejectConnect(fn()=>$run('dashboard',1),'provider_identity_mismatch');
$site['origin']=$wrong;
$cancel=$run('pair_start',1);
$run('pair_cancel',1,['pair_id'=>$cancel['pair_id']]);
requireConnect($run('dashboard',1)['connection']['site_id']===$siteId,'cancelled reconnect preserves existing connection');
echo "PASS replaced request, production-only pairing, provider identity and dashboard metrics\n";

$catalog=$run('publish_catalog',1);
requireConnect(!$catalog['enabled']&&array_column($catalog['tracks'],'track_id')===['local-song'],'published full listening copy only');
$post=['track_id'=>'local-song','revision'=>$catalog['tracks'][0]['revision'],'confirmed'=>true];
rejectConnect(fn()=>$run('publish',1,$post),'publishing_disabled');
$remote['enabled']=true;
rejectConnect(fn()=>$run('publish',1,['confirmed'=>false]+$post),'confirmation_required');
rejectConnect(fn()=>$run('publish',1,['path'=>$path]+$post),'invalid_request');
rejectConnect(fn()=>$run('publish',0,$post),'connection_conflict');
$remote['expected_key']=hash('sha256','stoneward-track:private-song');
rejectConnect(fn()=>$run('publish',1,['track_id'=>'private-song']+$post),'song_unavailable');
$remote['expected_key']=$key;
rejectConnect(fn()=>$run('publish',1,['revision'=>str_repeat('0',64)]+$post),'song_changed');
requireConnect($remote['uploads']===0,'no audio delivered before all checks pass');
$before=file_get_contents(SF_ROOT.'/data/catalog.json');
$state=sf_vp3_music_read_state();
$manifest=[];
for($i=1;$i<=41;$i++)$manifest[]=['demo-'.$i,hash('sha256',(string)$i)];
$batch=['id'=>connectId(717),'position'=>1,'count'=>41,'workspace'=>7,'manifest'=>$manifest];
sf_vp3_batch_review($state,9,7,['action'=>'publish','batch'=>$batch,'track_id'=>$manifest[0][0],'revision'=>$manifest[0][1]]);
$sampleRows=[];
foreach($manifest as $i=>[$id,$rev])$sampleRows[]=['track_id'=>$id,'revision'=>$rev]+($i<7?['published'=>['status'=>'published']]:[]);
$revisit=sf_vp3_revisit_catalog($state,$state['connection'],9);
requireConnect(($revisit['catalog_revisit']['selection']['ids']??[])===array_column($manifest,0)&&
    empty($revisit['credential_payload'])&&empty($revisit['grant'])&&empty($revisit['manual_reviews']),'Same site recovers only a draft');
requireConnect(!sf_vp3_revisit_catalog($state,['workspace_id'=>8]+$state['connection'],9)&&
    !sf_vp3_revisit_catalog($state,$state['connection'],10),'No suggested selection for another workspace or admin');
$r=sf_vp3_batch_restore($state,9,7,$sampleRows);
requireConnect($r['remaining'][0]['position']===8&&count($r['remaining'])===34&&$r['confirmed']===7,'receipt seven lost in transit');
$sampleRows[7]['revision']=hash('sha256','new');
requireConnect(sf_vp3_batch_restore($state,9,7,$sampleRows)['changed']===1&&!sf_vp3_batch_restore($state,9,8,$sampleRows)&&
    !sf_vp3_batch_restore($state,10,7,$sampleRows),'changed row and foreign actor or workspace');
rejectConnect(fn()=>sf_vp3_batch_review($state,9,8,['action'=>'publish','batch'=>$batch]),'batch_changed');
$limits=['upload_limits'=>['file'=>200000,'parts'=>3,'post'=>210000]];
$parts=['size'=>180000,'cover_file'=>['size'=>8000],'album_cover_file'=>['size'=>8000]];
rejectConnect(fn()=>sf_vp3_batch_capacity($limits,$parts,[]),'upload_too_large');
unset($parts['album_cover_file']);
sf_vp3_batch_capacity($limits,$parts,[]);
$hold=sf_vp3_sync_hold($state,new SfVp3MusicException('rate_limited','Wait',429,true,['retry_after'=>900]));
requireConnect($hold>=time()+899&&sf_vp3_sync_file($state,static fn($j)=>$j['hold_until'])===$hold,'shared provider deadline');
echo "PASS Interrupted 41-song review, lost response, scope, upload capacity and shared deadline\n";
$post['batch']=['id'=>connectId(718),'workspace'=>7,'position'=>1,'count'=>1,'manifest'=>[[$post['track_id'],$post['revision']]]];
$sent=$run('publish',1,$post);
requireConnect($sent['published']['status']==='published'&&$sent['published']['recording_id']===$recording
    &&$remote['uploads']===1&&file_get_contents(SF_ROOT.'/data/catalog.json')===$before,'publication leaves local catalog intact');
$list=$run('publish_catalog',1);
requireConnect($list['manual_batch']===null&&$list['enabled']&&$list['tracks'][0]['published']===$sent['published'],'receipt reflected in catalog');
foreach([SF_ROOT,'DO_NOT_SEND','credential_payload','credential_hash',$grant,'assets/audio','vmp1_'] as $unsafe)
    requireConnect(!str_contains(sf_vp3_music_json([$list,$dashboard,$ready,$sent]),$unsafe),'no private data or grant IDs returned');
$rows[0]['title']='Edited after publication';
sf_write_json(SF_ROOT.'/data/catalog.json',$rows);
requireConnect($run('publish_catalog',1)['tracks'][0]['published']['status']==='changed','local changes distinguished from a published revision');
rejectConnect(fn()=>$run('publish',1,$post),'song_changed');
$rows[0]=$track;sf_write_json(SF_ROOT.'/data/catalog.json',$rows);
requireConnect($run('publish',1,$post)['published']===$sent['published']&&$remote['uploads']===1,
    'reconcile an acknowledged publication without sending the audio again');
$remote['receipts']=[]; // An unrelated existing recording can still conflict without a matching receipt.
$remote['fault']='duplicate_audio';
rejectConnect(fn()=>$run('publish',1,$post),'duplicate_audio');
echo "PASS consent, source revision, grant checks, payload, redaction, publication and changed receipts\n";

$uploads=$remote['uploads'];
$remote['after_status']=static function(){
    sf_vp3_music_mutate(static function(&$state){$state['revision']++;});
};
rejectConnect(fn()=>$run('publish',1,$post),'connection_conflict');
requireConnect($remote['uploads']===$uploads,'connection changed after grant check, before upload');
echo "PASS concurrent connection change prevented the upload\n";
