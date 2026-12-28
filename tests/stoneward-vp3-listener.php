<?php
declare(strict_types=1);
/** Run with php tests/stoneward-vp3-listener.php /path/to/VP3 for the matched consumer test.
 * Disposable SQLite and loopback HTTP only. Host/HTTPS in the fixture simulate the hosting boundary. */
if(PHP_SAPI!=='cli')exit;
$repo=dirname(__DIR__);
define('SF_ROOT',sys_get_temp_dir().'/sf-vp3-listener-'.bin2hex(random_bytes(8)));
define('STONEFELLOW_ROOT',SF_ROOT.'/vp3');
foreach(['config','data','assets/audio','assets/js','storage','sessions','vp3/private'] as $dir)mkdir(SF_ROOT.'/'.$dir,0700,true);
$server=null;
register_shutdown_function(static function()use(&$server){
    if(is_resource($server)){proc_terminate($server);proc_close($server);}
    foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(SF_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $entry){
        if($entry->isLink()||!$entry->isDir())unlink($entry->getPathname());else rmdir($entry->getPathname());
    }
    rmdir(SF_ROOT);
});
function listener_check(bool $ok,string $label):void {
    if(!$ok)throw new RuntimeException('FAIL '.$label);
    echo 'PASS '.$label.PHP_EOL;
}
symlink($repo.'/api',SF_ROOT.'/api');
symlink($repo.'/vp3-connections.php',SF_ROOT.'/vp3-connections.php');
mkdir(SF_ROOT.'/assets/css');
foreach(['js','css'] as $assetType){
    $asset='/assets/'.$assetType.'/vp3-connections.'.$assetType;
    symlink($repo.$asset,SF_ROOT.$asset);
}
file_put_contents(SF_ROOT.'/config/database.php',"<?php return ['driver'=>'sqlite','path'=>__DIR__.'/../db.sqlite'];");
copy($repo.'/config/store.default.php',SF_ROOT.'/config/store.default.php');
$bytes="ID3\x03\x00\x00\x00\x00\x00\x00".str_repeat("\xff\xfb\x90\x00".str_repeat("\0",413),8);
foreach(['public','master'] as $name)file_put_contents(SF_ROOT.'/assets/audio/'.$name.'.mp3',$bytes);
$tracks=[];
foreach(['one'=>'One','two'=>'Two','three'=>'Three','four'=>'Four','five'=>'Five','dupe'=>'Five',
    'secret'=>'Hidden','master'=>'Recording','hosted'=>'Provider','remote'=>'Remote','unreleased'=>'Unreleased'] as $id=>$title){
    $extra=match($id){
        'secret'=>['public_visible'=>false],
        'master'=>['audio'=>'assets/audio/master.mp3','private_master_audio'=>'assets/audio/master.mp3'],
        'hosted'=>['audio_publishing_mode'=>'vp3_stream_only'],
        'remote'=>['audio'=>'https://example.org/track.mp3'],
        'unreleased'=>['release_id'=>'hidden-release'],
        default=>[]
    };
    $tracks[]=$extra+['id'=>$id,'title'=>$title,'audio'=>'assets/audio/public.mp3','state'=>'published',
        'duration'=>120,'metadata'=>['performing_artist'=>'Fixture artist']];
}
file_put_contents(SF_ROOT.'/data/catalog.json',json_encode($tracks));
file_put_contents(SF_ROOT.'/data/releases.json',json_encode([['id'=>'hidden-release','state'=>'draft']]));
file_put_contents(SF_ROOT.'/data/shows.json','[]');
require $repo.'/api/bootstrap.php';
require_once $repo.'/api/agent-scene-core.php';
require_once $repo.'/api/stoneward-vp3-core.php';
require_once $repo.'/api/vp3-connect-tools.php';
$db=sf_db();
$db->exec('CREATE TABLE users(id INTEGER PRIMARY KEY,email TEXT UNIQUE,display_name TEXT,password_hash TEXT,role TEXT,status TEXT,created_at TEXT,updated_at TEXT,last_login_at TEXT)');
$q=$db->prepare('INSERT INTO users VALUES(?,?,?,?,?,?,?,?,NULL)');
foreach([1,2] as $uid)$q->execute([$uid,'user'.$uid.'@example.invalid','Listener '.$uid,'','user','active',gmdate('c'),gmdate('c')]);
sf_migration_run_all(1,'');
sf_listening_playback_schema();
sf_auth_issue_persistent_session(1);
$cookie=SF_AUTH_COOKIE.'='.$_COOKIE[SF_AUTH_COOKIE];
$_SERVER['HTTP_HOST']='listener.example.com';
$_SERVER['HTTPS']='on';
sf_meta_set('site.base_url','');
function listener_origin_error():string {
    try{sf_vp3_listener_origin();}
    catch(SfVp3ListenerError $error){if($error->getCode()===421)return $error->getMessage();throw $error;}
    return '';
}
listener_check(sf_vp3_listener_preflight()==='missing_address','Listener setup identifies a missing site address');
listener_check(listener_origin_error()==='missing_address','Host alone cannot establish the listening address');
mkdir(dirname(sf_vp3_music_state_path()),0700,true);
$state=sf_vp3_music_empty_state();
$state['connection']=['state'=>'pending','origin'=>'https://listener.example.com'];
sf_vp3_music_write_state($state);
listener_check(listener_origin_error()==='missing_address','An unapproved artist connection cannot establish the address');
$state['connection']['state']='ready';
sf_vp3_music_write_state($state);
$changes=(int)$db->query('SELECT total_changes()')->fetchColumn();
listener_check(sf_vp3_listener_preflight()==='configured','Listener setup recognizes a confirmed artist site');
unlink(SF_ROOT.'/assets/css/vp3-connections.css');
listener_check(sf_vp3_listener_preflight()==='missing_files','Listener setup detects a partial deploy');
symlink($repo.'/assets/css/vp3-connections.css',SF_ROOT.'/assets/css/vp3-connections.css');
listener_check(sf_vp3_listener_origin()==='https://listener.example.com'&&
    (int)$db->query('SELECT total_changes()')->fetchColumn()===$changes&&sf_vp3_music_read_state()===$state
    &&sf_meta_get('vp3.listener.instance.v1')==='','Ready site preflight is read-only and creates no listener identity');
sf_meta_set('site.base_url','https://other.example.com');
listener_check(sf_vp3_listener_preflight()==='wrong_host','Listener setup identifies an address mismatch');
listener_check(listener_origin_error()==='site_origin_mismatch','Configured address takes precedence over the connected site');
unlink(sf_vp3_music_state_path());
sf_meta_set('site.base_url','https://listener.example.com');
unset($_SERVER['HTTP_HOST'],$_SERVER['HTTPS']);
function listener_play(int $uid,string $id,int $age,int $seconds):void {
    $start=(time()-$age)*1000;
    $session=['session_token'=>bin2hex(random_bytes(16)),'privacy_epoch'=>sf_listening_playback_epoch($uid),'history_enabled'=>true];
    $user=['id'=>$uid,'role'=>'user'];
    $common=['play_id'=>bin2hex(random_bytes(16)),'track_id'=>$id,'duration_seconds'=>120,'playback_method'=>'main','context'=>['app'=>true]];
    sf_listening_playback_record($user,$session,$common+['action'=>'begin','event_id'=>bin2hex(random_bytes(16))],$start);
    sf_listening_playback_record($user,$session,$common+['action'=>'event','event_type'=>'pause','event_id'=>bin2hex(random_bytes(16)),
        'elapsed_played_seconds'=>$seconds,'position_seconds'=>98],$start+$seconds*1000);
}
listener_play(1,'one',300,36);
listener_play(1,'one',8*3600,42);
listener_play(1,'two',100,0);
listener_play(1,'three',32*86400,45);
listener_play(2,'two',80,58);
listener_play(1,'unreleased',90,31);
listener_play(1,'four',200,50);
listener_play(1,'five',180,39);
$context=$db->prepare('UPDATE listening_playbacks SET attribution_json=? WHERE user_id=1 AND track_id=?');
$context->execute([json_encode(['kind'=>'scene','scene_id'=>42]),'four']);
$context->execute([json_encode(['kind'=>'gallery','gallery_id'=>23]),'five']);

$router=<<<'ROUTER'
<?php
define('SF_ROOT',__DIR__);
$_SERVER['HTTPS']='on';
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if(!in_array($path,['/api/stoneward-vp3.php','/vp3-connections.php','/api/stoneward-vp3-audio.php'],true)){
    http_response_code(404);exit;
}
require SF_ROOT.$path;
ROUTER;
file_put_contents(SF_ROOT.'/router.php',$router);
$sock=stream_socket_server('tcp://127.0.0.1:0');
$address=stream_socket_get_name($sock,false);
fclose($sock);
$server=proc_open([PHP_BINARY,'-d','session.save_path='.SF_ROOT.'/sessions','-d','display_errors=0','-S',$address,SF_ROOT.'/router.php'],
    [['file','/dev/null','r'],['file','/dev/null','w'],STDERR],$pipes,SF_ROOT);
for($i=0;$i<100;$i++){
    if($socket=@stream_socket_client('tcp://'.$address,$errno,$error,0.2)){fclose($socket);break;}
    usleep(25000);
}
function listener_http(string $path,?string $post=null,array $headers=[],string $host='listener.example.com',bool $head=false):array {
    global $address;
    $ch=curl_init('http://'.$address.($path==='vp3-connections.php'?'/':'/api/').$path);
    curl_setopt_array($ch,[CURLOPT_PROXY=>'',CURLOPT_RETURNTRANSFER=>true,CURLOPT_HEADER=>true,
        CURLOPT_HTTPHEADER=>array_merge(['Host: '.$host],$headers),CURLOPT_TIMEOUT=>8,CURLOPT_NOBODY=>$head]);
    if($post!==null)curl_setopt($ch,CURLOPT_POSTFIELDS,$post);
    $response=curl_exec($ch);
    if(!is_string($response))throw new RuntimeException(curl_error($ch));
    $offset=curl_getinfo($ch,CURLINFO_HEADER_SIZE);
    return [curl_getinfo($ch,CURLINFO_RESPONSE_CODE),substr($response,$offset),substr($response,0,$offset)];
}
const LISTENER_ENDPOINT='stoneward-vp3.php';
const LISTENER_PAGE='vp3-connections.php';
function listener_json(?array $body=null,?string $token=null,int $expected=200):array {
    $headers=['Content-Type: application/json'];
    if($token!==null)$headers[]='Authorization: Bearer '.$token;
    [$status,$data,$head]=listener_http(LISTENER_ENDPOINT,$body===null?null:json_encode($body),$headers);
    if($status!==$expected||!str_contains($head,'no-store'))throw new RuntimeException(($body['action']??'discovery').' HTTP '.$status.' expected '.$expected);
    return json_decode($data,true,16,JSON_THROW_ON_ERROR);
}
function listener_settings(array $fields=[],int $expected=200):string {
    global $cookie;
    [$status,$html,$head]=listener_http(LISTENER_PAGE,$fields?http_build_query($fields):null,['Cookie: '.$cookie]);
    if($fields&&$expected===200){
        listener_check($status===303&&preg_match('~^Location: /vp3-connections\.php\r?$~mi',$head)
            &&str_contains($head,'no-store')&&!str_contains($head.$html,'swlink_'),
            'Successful settings POST redirects to a clean GET without exposing a code');
        [$status,$html,$head]=listener_http(LISTENER_PAGE,null,['Cookie: '.$cookie]);
    }
    if($status!==$expected||!str_contains($head,'no-store'))throw new RuntimeException('settings HTTP '.$status.' expected '.$expected);
    if(preg_match('/Set-Cookie: (stonefellow_session=[^;]+)/i',$head,$m))$cookie=explode(';',$cookie)[0].'; '.$m[1];
    return $html;
}
function listener_code():string {
    global $csrf;
    $html=listener_settings(['csrf'=>$csrf,'action'=>'issue','consent'=>'yes']);
    if(!preg_match('/<code[^>]*>(swlink_[A-Za-z0-9_-]{43})<\/code>/',$html,$m))throw new RuntimeException('Code missing.');
    return $m[1];
}
function listener_pair(string $code,int $expected=200):array{
    return listener_json(['action'=>'exchange','code'=>$code],null,$expected);
}

$info=listener_json();
listener_check($info===listener_json()&&$info['origin']==='https://listener.example.com'&&$info['schema']==='stoneward-vp3-link-v1'
    &&count($info['capabilities'])===3,'Stable anonymous discovery without account data');
listener_check(listener_http(LISTENER_ENDPOINT,null,[],'wrong.example.com')[0]===421,'Configured origin enforced');
listener_check(listener_http(LISTENER_PAGE)[0]===401,'Settings require an authenticated owner');
$page=listener_settings();
listener_check(str_contains($page,'action="/vp3-connections.php"')&&str_contains(file_get_contents($repo.'/assets/js/streaming.js'),'vp3-connections.php')
    &&str_contains(file_get_contents($repo.'/assets/js/app.js'),'vp3-connections.php'),'Both history interfaces use the VP3 pairing path');
listener_check(!str_contains(listener_http(LISTENER_ENDPOINT)[2],'Access-Control-Allow-Origin'),'Connector JSON excludes browser cross-origin access');
listener_check((bool)preg_match('/name="csrf" value="([a-f0-9]+)"/',$page,$m),'CSRF-protected owner settings page');
$csrf=$m[1];
listener_settings(['action'=>'issue','consent'=>'yes','csrf'=>'bad'],403);
listener_settings(['action'=>'issue','csrf'=>$csrf],403);
listener_check((int)$db->query('SELECT COUNT(*) FROM vp3_listener_grants')->fetchColumn()===0,'No grant without CSRF and explicit consent');
$expired=listener_code();
$db->exec('UPDATE vp3_listener_grants SET issued_at=issued_at-601');
listener_check(listener_pair($expired,403)['error']==='invalid_pairing_code','Expired code cannot be exchanged');
$canceled=listener_code();
listener_settings(['csrf'=>$csrf,'action'=>'cancel']);
listener_check(listener_pair($canceled,403)['ok']===false,'Owner can cancel an unspent code');
$replaced=listener_code();$code=listener_code();
listener_check(listener_pair($replaced,403)['ok']===false&&!str_contains(listener_settings(),$code),'Replacement invalidates prior code and refresh cannot reveal the secret');
$exchange=listener_pair($code);$token=$exchange['accessToken'];
listener_check(listener_pair($code,403)['ok']===false&&$exchange['scopes']===['listening.history.read'],'One-time exchange with exact read scope');
$row=$db->query('SELECT * FROM vp3_listener_grants')->fetch();
listener_check($row['fingerprint']===hash('sha256',$token)&&!str_contains(json_encode($row),$token),'Only credential digest persisted');
$history=['action'=>SF_VP3_HISTORY,'days'=>7,'limit'=>100];
$read=listener_json($history,$token)['data'];
listener_check(array_column($read['plays'],'listenedSeconds')===[36,42]&&!$read['truncated']&&array_column($read['plays'],'trackId')===['one','one'],
    'Measured app plays only, excluding private scenes, galleries, other owners, zero time, hidden releases and old events');
$ids=array_column($read['plays'],'id');
listener_check(count(array_unique($ids))===2&&!array_intersect($ids,$db->query('SELECT play_id FROM listening_playbacks')->fetchAll(PDO::FETCH_COLUMN))
    &&$ids===array_column(listener_json($history,$token)['data']['plays'],'id'),'Play identifiers stay stable within a grant and hide local IDs');
foreach(['four','five'] as $sceneTrack){
    listener_check(!listener_json(['action'=>SF_VP3_PLAY,'trackId'=>$sceneTrack],$token,404)['ok']
        &&listener_json(['action'=>SF_VP3_PLAY,'publicTrackId'=>$sceneTrack],$token)['ok'],
        'Private context cannot validate personal playback of public track '.$sceneTrack);
}
listener_check(listener_json(['limit'=>1]+$history,$token)['data']['truncated'],'History truncation disclosed');
listener_check(!listener_json(['days'=>32]+$history,$token,422)['ok']&&!listener_json($history+['user_id'=>2],$token,422)['ok'],'No oversized windows or owner overrides');
listener_check(listener_http(LISTENER_ENDPOINT,json_encode($history),['Cookie: '.$cookie,'Content-Type: application/json'])[0]===403
    &&!listener_json($history,null,403)['ok']&&!listener_json($history,'sw2_'.str_repeat('q',43),403)['ok'],'Browser cookies and invalid grants cannot authorize history');
listener_check(!listener_json(['action'=>SF_VP3_PLAY,'trackId'=>'two'],$token,404)['ok'],'Personal track lookup requires measured history');
listener_check(!listener_json(['action'=>SF_VP3_PLAY,'title'=>'Five'],$token,409)['ok'],'Ambiguous titles rejected');
$play=listener_json(['action'=>SF_VP3_PLAY,'title'=>'ONE'],$token)['data']['track'];
$path='stoneward-vp3-audio.php?track_id=one';
listener_check($play['audioUrl']===$info['origin'].'/api/'.$path&&$play['mime']==='audio/mpeg','Exact public playback URL and MIME');
[$status,$body,$headers]=listener_http($path,null,['Range: bytes=0-7']);
listener_check($status===206&&$body===substr($bytes,0,8)&&str_contains($headers,'audio/mpeg'),'Public MP3 byte ranges');
listener_check(str_contains($headers,'Access-Control-Allow-Origin: *')&&!str_contains($headers,'Access-Control-Allow-Credentials'),
    'Public stream supports the VP3 anonymous audio player without cross-origin credentials');
sf_meta_set('site.homepage_template','live_streaming');
sf_meta_set('site.guest_song_previews','1');
$longTrack=str_repeat(substr($bytes,10),400);
file_put_contents(SF_ROOT.'/assets/audio/public.mp3',$longTrack);
[$guestStatus,$guestClip]=listener_http($path);
listener_check($guestStatus===200&&strlen($guestClip)===intdiv(60*44100,1152)*417&&strlen($guestClip)<strlen($longTrack)
    &&listener_http($path,null,['Range: bytes='.strlen($guestClip).'-'])[0]===416,'Guest preview and byte ranges respect the 60 second clip');
file_put_contents(SF_ROOT.'/assets/audio/public.mp3',$bytes);
sf_meta_set('site.guest_song_previews','0');
listener_check(listener_http($path,null,[],'listener.example.com',true)[0]===200&&listener_http($path,null,['Range: bytes=99999-'])[0]===416,'HEAD and invalid range handling');
foreach(['secret','master','hosted','remote','unreleased','missing'] as $id){
    listener_check(listener_http('stoneward-vp3-audio.php?track_id='.$id)[0]===404
        &&!listener_json(['action'=>SF_VP3_PLAY,'publicTrackId'=>$id],$token,404)['ok'],'No playback of '.$id.' source');
}
$queue=listener_json(['action'=>SF_VP3_QUEUE,'seedTrackId'=>'one'],$token)['data']['tracks'];
listener_check(array_column($queue,'trackId')===['two','three','four'],'Unique public queue bounded to three without seed');
$pending=listener_code();
listener_check(listener_json($history,$token)['ok'],'Creating a code preserves existing grant until successful exchange');
$replacement=listener_pair($pending)['accessToken'];
listener_check(!listener_json($history,$token,403)['ok'],'Exchanging a new code rotates the old grant');
listener_check(!array_intersect($ids,array_column(listener_json($history,$replacement)['data']['plays'],'id')),
    'A new grant receives fresh opaque identifiers for the same plays');
listener_settings(['action'=>'revoke','csrf'=>$csrf]);
listener_check(!listener_json($history,$replacement,403)['ok'],'Owner can revoke locally');

if(isset($argv[1])){
    $vp3=realpath($argv[1].'/includes/agent-media-stoneward-v1.php');
    if(!$vp3)throw new RuntimeException('VP3 source path invalid.');
    require_once $vp3;
    require_once dirname($vp3).'/permissions.php';
    require_once dirname($vp3).'/ddd-windows-v10.php';
    function db():PDO {global $vp3db;return $vp3db;}
    $vp3db=new PDO('sqlite::memory:');
    $vp3db->exec("CREATE TABLE users(id INTEGER PRIMARY KEY,role TEXT,is_active INTEGER);
        INSERT INTO users VALUES(1,'fan',1);
        CREATE TABLE permissions(permission_key TEXT);
        CREATE TABLE role_permissions (role TEXT,permission_key TEXT);
        INSERT INTO role_permissions VALUES('fan','account.access'),('fan','chat.access');
        CREATE TABLE settings (setting_key TEXT,setting_value TEXT);");
    vp3_stoneward_schema_v1($vp3db);
    vp3_connected_sites_report_schema_v1($vp3db);
    listener_check(str_contains(file_get_contents(dirname($vp3,2).'/chat-connected-sites-v1.js'),"'/vp3-connections.php'"),
        'VP3 Chat links directly to the tested settings page');
    $transport=static fn(?array $request=null,?string $token=null)=>listener_json($request,$token);
    $connection=vp3_stoneward_connect_v1($vp3db,1,$info['origin'],listener_code(),'Listener test',$transport);
    $id=$connection['id'];
    listener_check($connection['instanceId']===$info['instanceId']&&!isset($connection['accessToken']),'VP3 real consumer exchanges and stores an encrypted grant');
    $verified=vp3_stoneward_history_v1($vp3db,1,$id,7,60,$transport);
    $repeat=vp3_stoneward_media_repeat_v1($verified['data']['plays']);
    listener_check($repeat['id']==='one'&&$repeat['sessions']===2,'VP3 Media recognizes two qualifying sessions eight hours apart');
    foreach([['trackId'=>'one'],['publicTrackId'=>'two'],['title'=>'One']] as $selector){
        $verified=vp3_stoneward_playable_v1($vp3db,1,$id,$selector,$transport);
        listener_check($verified['artist']==='Fixture artist','VP3 resolves '.array_key_first($selector));
    }
    listener_check(count(vp3_stoneward_catalog_queue_v1($vp3db,1,$id,'one',$transport))===3,'VP3 validates the public queue');
    $owner=['id'=>1,'role'=>'fan'];
    $now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
    listener_check(!vp3_stoneward_media_due_v1($vp3db,$owner,$now),'Personal pairing alone leaves Media suggestions off');
    vp3_stoneward_media_consent_v1($vp3db,$owner,$id,true);
    $due=vp3_stoneward_media_due_v1($vp3db,$owner,$now);
    $scan=vp3_stoneward_media_scan_v1($vp3db,$owner,$now,$due[0],$transport);
    $report=vp3_stoneward_media_rows_v1($vp3db,1,$id)[$id];
    listener_check($scan['state']==='ready'&&$report['saved']['track']['id']==='one'&&$report['saved']['track']['sessions']===2
        &&$report['verified_at']>0,'VP3 Media opt-in enables an independent verified report with the correct song');
    $ddd=vp3_ddd_media_snapshot_v10($vp3db,1);
    listener_check($ddd['consent']===1&&$ddd['verified']===1&&$ddd['playable']===1&&$ddd['last_verified']===$report['verified_at']
        &&vp3_ddd_media_snapshot_v10($vp3db,2)['consent']===0,'DDD reports the verified playable consent for the correct owner only');
    vp3_stoneward_media_consent_v1($vp3db,$owner,$id,false);
    listener_check(!vp3_stoneward_media_rows_v1($vp3db,1,$id),'Media opt-out clears verified findings');
    vp3_stoneward_media_consent_v1($vp3db,$owner,$id,true);
    listener_check(vp3_ddd_media_snapshot_v10($vp3db,1)['verified']===0,'Re-enabling consent needs a fresh verification');
    listener_check(vp3_stoneward_disconnect_v1($vp3db,1,$id,$transport)
        &&(int)$db->query('SELECT COUNT(*) FROM vp3_listener_grants')->fetchColumn()===0,'VP3 disconnect revokes Stoneward access');
    $ddd=vp3_ddd_media_snapshot_v10($vp3db,1);
    listener_check($ddd['consent']===0&&$ddd['verified']===0&&$ddd['playable']===0,'DDD clears Media counts after disconnect');
}else echo "VP3 consumer not requested. Pass the VP3 repository path to test both applications.\n";

$token=listener_pair(listener_code())['accessToken'];
$pending=listener_code();
sf_privacy_save_profile(1,['listening_history_enabled'=>true,'personalization_enabled'=>false]);
listener_check(!listener_json($history,$token,403)['ok']&&!listener_pair($pending,403)['ok']
    &&!str_contains(listener_settings(),'Create one-time code'),'Personalization off disables pairing and all personal reads');
listener_settings(['action'=>'issue','consent'=>'yes','csrf'=>$csrf],403);
sf_privacy_save_profile(1,['listening_history_enabled'=>true,'personalization_enabled'=>true]);
listener_check(!listener_json($history,$token,403)['ok']&&!listener_pair($pending,403)['ok'],
    'Re-enabling personalization does not restore pending or active grants');
$token=listener_pair(listener_code())['accessToken'];
listener_check(array_column(listener_json($history,$token)['data']['plays'],'listenedSeconds')===[36,42],
    'Personalization changes preserve local history for a newly approved grant');
$pending=listener_code();
sf_listening_playback_forget(1);
listener_check(!listener_json($history,$token,403)['ok']&&!listener_pair($pending,403)['ok'],'History clear invalidates both pending and active access');
$token=listener_pair(listener_code())['accessToken'];
sf_privacy_save_profile(1,['listening_history_enabled'=>false]);
listener_check(!listener_json($history,$token,403)['ok']&&!str_contains(listener_settings(),'Create one-time code'),'Privacy opt-out stops reads and pairing');
sf_privacy_save_profile(1,['listening_history_enabled'=>true,'personalization_enabled'=>true]);
listener_check(!listener_json($history,$token,403)['ok'],'Opting back in cannot reactivate old access');
