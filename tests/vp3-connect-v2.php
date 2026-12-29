<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
// Exercise the real admin dispatch, encrypted storage and local media. Optionally pass a VP3 Cloud checkout for the real provider and approval flow.
define('SF_ROOT',sys_get_temp_dir().'/stoneward-connect-'.bin2hex(random_bytes(8)));
foreach(['data','config','assets/audio','assets/js','storage/media'] as $dir)mkdir(SF_ROOT.'/'.$dir,0700,true);
register_shutdown_function(static function(): void {
    $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator(SF_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($files as $file)if($file->isLink()||!$file->isDir())unlink($file->getPathname());else rmdir($file->getPathname());
    rmdir(SF_ROOT);
});
file_put_contents(SF_ROOT.'/config/database.php',"<?php return ['driver'=>'sqlite','path'=>':memory:'];");
require_once dirname(__DIR__).'/api/bootstrap.php';
require_once dirname(__DIR__).'/api/vp3-music-core.php';

function checkV2(bool $passed,string $message): void {
    if(!$passed)throw new RuntimeException('FAIL '.$message);
}
function rejectV2(callable $call,string $expected): void {
    try{$call();}
    catch(SfVp3MusicException $e){
        checkV2($e->publicCode===$expected,'expected '.$expected.', got '.$e->publicCode);
        return;
    }
    throw new RuntimeException('Expected '.$expected);
}
function uuidV2(int $id): string {return sprintf('00000000-0000-4000-8000-%012x',$id);}

require_once dirname(__DIR__).'/api/vp3-connect-tools.php';
require_once dirname(__DIR__).'/api/vp3-catalog-sync.php';
sf_write_json(SF_ROOT.'/data/catalog.json',[]);
sf_write_json(SF_ROOT.'/data/releases.json',[]);
sf_db()->exec('CREATE TABLE users(id INTEGER PRIMARY KEY)');

function publicProofV2(string $name='vp3-connect-domain',string $host='artist.example.com'):array {
    $_SERVER['HTTP_HOST']=$host;
    ob_start();
    include dirname(__DIR__).'/api/'.$name.'.php';
    return json_decode(ob_get_clean(),true,32,JSON_THROW_ON_ERROR);
}
$origin='https://artist.example.com';
$managed=bin2hex(random_bytes(32));
putenv('STONEWARD_VP3_MANAGED_ORIGIN');
putenv('STONEWARD_VP3_MANAGED_CONTROL');
$pdo=null;$installation=uuidV2(1);
if(isset($argv[1])){
    $cloud=realpath($argv[1]);
    checkV2($cloud!==false,'Cloud checkout');
    foreach(['api','admin'] as $dir)symlink(dirname(__DIR__).'/'.$dir,SF_ROOT.'/'.$dir);
    define('STONEFELLOW_ROOT',SF_ROOT.'/cloud-fixture');
    define('MUSIC_PROVIDER_MANAGEMENT_TEST_LIBRARY_ONLY',true);
    require $cloud.'/tests/music-provider-management-v1.php';
    require_once $cloud.'/includes/music-site-connect-v1.php';
    require_once $cloud.'/includes/music-provider-publish-v1.php';
    require_once $cloud.'/includes/music-connect-tools.php';
    $config=['site'=>['base_url'=>'https://vp3.me','base_path'=>''],
        'music_connect'=>['managed_domains'=>['artist.example.com'=>hash('sha256',$managed)]]];
    $pdo=db();
    music_listening_test_seed();
    music_song_metadata_v1_install($pdo);
    music_listening_v1_install($pdo);
    music_provider_v1_install($pdo);
    music_provider_publish_install($pdo);
    music_connect_install($pdo);
    music_connect_v2_install($pdo);
    $installation=music_provider_v1_installation($pdo)['installation_id'];
}
$dns=null;$proofs=[];
$providerCtx=[
    'domain_https'=>static function($url)use(&$proofs,$origin){
        checkV2($url===$origin,'proof host');
        $proofs[]='https';
        return publicProofV2();
    },
    'domain_txt'=>static function($fqdn)use(&$proofs,&$dns){
        $proofs[]='dns';
        return [['type'=>'TXT','host'=>$fqdn,'txt'=>$dns]];
    },
    'verify_request'=>static function(){throw new RuntimeException('Unexpected legacy callback');}
];

$ready=false;$allow=true;$approved=false;$loseReply=false;$control=null;$calls=[];$pair=[];$revoked=false;
$transport=static function($url,$method,$body,$bearer,$upload)use(
    $pdo,$installation,$origin,$providerCtx,&$ready,&$allow,&$approved,&$loseReply,&$control,&$calls,&$pair,&$revoked,$managed
){
    $reply=static fn($result,$code=200)=>['status'=>$code,'body'=>['protocol'=>SF_VP3_PROVIDER_PROTOCOL]+$result];
    $action=$body['action']??'discovery';
    $publishing=$action==='connect.status';
    checkV2($url===($publishing?'https://vp3.me/api/music-provider-publish-v1.php':SF_VP3_CONNECT_PROVIDER)&&$upload===null,'provider URL and transport');
    if($method==='GET'){
        checkV2($body===null&&$bearer===null,'anonymous discovery');
        return $reply(['ok'=>true,'installation_id'=>$installation,'api_url'=>$url,'connection_ready'=>true,'connect_tools_ready'=>true,
            'connection_v2_ready'=>$ready,'connection_profile'=>'stoneward_connect_v1','connection_site_format'=>'hostname',
            'capabilities'=>$allow?['connect.prepare','connect.progress']:[]]);
    }
    checkV2($method==='POST'&&$body['protocol']===SF_VP3_PROVIDER_PROTOCOL,'provider protocol');
    $calls[]=$action;
    if($action==='connect.prepare'){
        checkV2($bearer===null&&sf_vp3_v2_hex($body['control'])&&$body['origin']===$origin,'prepare server only');
        $control??=$body['control'];
        checkV2($body['control']===($body['security']==='managed'?$managed:$control),'stable site control');
        $pair=$body;$approved=false;
    }
    if($publishing||$action==='connect.progress')checkV2(!isset($body['control']),'never send control in status');
    if($action==='connect.renew')checkV2(hash('sha256',sf_ai_decrypt(sf_vp3_music_read_state()['connection']['renewal_payload']))===$body['credential_hash'],'durable candidate before renewal');
    if($pdo){
        try{
            $data=match($action){
                'connect.status'=>music_provider_publish_action($pdo,$bearer,$body,[]),
                'connect.progress'=>music_connect_progress($pdo,$body),
                'catalog.read','selection.update','import.manifest'=>music_provider_v1_backend_action(
                    $pdo,music_provider_v1_authenticate($pdo,$bearer,music_provider_v1_now()),$body
                ),
                default=>music_connect_v2_action($pdo,$bearer??'',$body,$providerCtx)
            };
        }catch(MusicProviderV1Exception $e){
            return $reply(['ok'=>false,'code'=>$e->publicCode],$e->httpStatus);
        }
    }else{
        $site=['site_id'=>uuidV2(2),'workspace_id'=>1,'origin'=>$origin,'status'=>'active','environment'=>'production',
            'revision'=>1,'selection_revision'=>0,'domain_verified'=>$pair['security']!=='standard',
            'verified_ms'=>$pair['security']==='standard'?null:time()*1000,'credential_expires_ms'=>(time()+86400*$pair['ttl_days'])*1000];
        $data=['ok'=>true,'installation_id'=>$installation,'security'=>$pair['security'],'ttl_days'=>$pair['ttl_days']];
        if($publishing&&!$approved)return $reply(['ok'=>false,'code'=>'invalid_credential'],401);
        $data+=match($action){
            'connect.prepare'=>['request_hash'=>$pair['request_hash'],'challenge'=>bin2hex(random_bytes(32)),'expires_at'=>time()+600],
            'connect.progress'=>['phase'=>'review'],
            'connect.status'=>['site'=>$site,'recording_ids'=>[],'enabled'=>false],
            'connect.renew'=>['site_id'=>$site['site_id'],'credential_expires_ms'=>$site['credential_expires_ms']],
            'connect.revoke'=>['site_id'=>$site['site_id'],'revoked'=>true],
            'connect.cancel'=>['cancelled'=>true]
        };
    }
    if($action==='connect.renew'&&$loseReply){
        $loseReply=false;
        return $reply(['ok'=>false,'code'=>'unavailable'],503);
    }
    if($action==='connect.revoke')$revoked=$data['revoked'];
    return $reply($data);
};
$ctx=['site_base_url'=>$origin,'transport'=>$transport];
$act=static fn($action,$fields=[],$actor=9,$context=[])=>sf_vp3_tools_dispatch(['action'=>$action,
    'expected_revision'=>sf_vp3_music_read_state()['revision']]+$fields,$actor,$context+$ctx);
rejectV2(fn()=>$act('pair_start'),'schema_unavailable');
$ready=true;$allow=false;
rejectV2(fn()=>$act('pair_start',['security'=>'standard']),'upgrade_required');
$allow=true;
rejectV2(fn()=>$act('pair_start',['security'=>'standard','ttl_days'=>30]),'invalid_request');
rejectV2(fn()=>$act('pair_start',['security'=>'managed']),'managed_unavailable');
rejectV2(fn()=>$act('pair_start',['control'=>$managed]),'invalid_request');
putenv('STONEWARD_VP3_MANAGED_ORIGIN='.$origin);
putenv('STONEWARD_VP3_MANAGED_CONTROL='.$managed);
checkV2(!sf_vp3_music_status(9,'https://other.example.com')['managed_available'],'managed provisioning is host bound');
$cancel=$act('pair_start',['security'=>'https']);
$act('pair_cancel',['pair_id'=>$cancel['pair_id']]);
checkV2(!publicProofV2()['ok']&&end($calls)==='connect.cancel','cancel pending challenge and preparation');
if($pdo)checkV2($pdo->query("SELECT state FROM music_provider_requests_v2")->fetchColumn()==='cancelled','provider request cancelled');

foreach(['standard'=>90,'https'=>30,'dns'=>60,'managed'=>90] as $security=>$days){
    $proofs=[];
    $request=$act('pair_start',$security==='standard'?[]:['security'=>$security,'ttl_days'=>$days]);
    $id=['pair_id'=>$request['pair_id']];
    parse_str(parse_url($request['approval_url'],PHP_URL_QUERY),$q);
    checkV2($q['v']==='2'&&hash('sha256',$q['request'])===$id['pair_id']&&$q['site']==='artist.example.com','approval binding');
    $pending=sf_vp3_music_status(9,$origin)['pending_pair'];
    checkV2($pending['pair_id']===$id['pair_id']&&!isset($pending['approval_url'])&&sf_vp3_music_status(10,$origin)['pending_pair']===null,'private pending request');
    rejectV2(fn()=>$act('pair_poll',$id,10),'expired');
    rejectV2(fn()=>$act('pair_poll',$id,9,['site_base_url'=>'https://other.example.com']),'origin_changed');
    checkV2(!publicProofV2('vp3-music-pair')['ok']&&!publicProofV2('vp3-connect-domain','other.example.com')['ok'],'no legacy or foreign proof');
    $secret=sf_ai_decrypt(sf_vp3_music_read_state()['pairing']['credential_payload']);
    checkV2(hash('sha256',$secret)===$pair['credential_hash'],'credential commitment');
    if($security==='dns'){
        checkV2($pending['dns_name']==='_vp3-connect.artist.example.com'&&preg_match('/^vp3-connect=[0-9a-f]{64}$/D',$pending['dns_value'])===1,'DNS TXT instructions');
        $dns=$pending['dns_value'];
    }
    if($pdo){
        $r=music_site_connect_v1_start($q,time());
        $r['progress_key']=hash('sha256','progress:'.$q['request']);
        music_connect_progress_write($pdo,$r,'arrived');
        $form=music_site_connect_v1_review($pdo,['id'=>11,'role'=>'customer'],$r,music_provider_v1_now());
        music_connect_progress_write($pdo,$r,'review');
    }
    $polled=$act('pair_poll',$id);checkV2(($polled['phase']??null)==='review','pre-approval progress '.$security.' '.($polled['phase']??'missing'));
    if($pdo){
        music_site_connect_v1_approve($pdo,11,$form,['form_id'=>$form['form_id'],'workspace_id'=>'1',
            'action'=>$form['workspaces'][1]['snapshot']['site_id']?'reconnect':'connect','confirm'=>'1'],$providerCtx);
    }
    $approved=true;
    $result=$act('pair_poll',$id);
    checkV2(!$result['waiting']&&$result['connection']['security']===$security,'approved '.$security);
    checkV2(publicProofV2()['ok']===($security==='https'),'proof route active only for HTTPS mode');
    $callsBefore=count($calls);
    foreach(['dashboard','catalog','import','publish_catalog','publish','sync_inventory','listening_report','artist_preview'] as $action)
        rejectV2(fn()=>$act($action,[],9,['site_base_url'=>'https://other.example.com']),'origin_changed');
    checkV2(count($calls)===$callsBefore,'host change blocks all account access');
    $dashboard=$act('dashboard');
    checkV2($dashboard['ttl_days']===$days&&!$dashboard['renewal_pending'],'dashboard security');
    $health=sf_vp3_health($ctx);
    checkV2($health['access']==='verified','connection health');
    $policy=$health['edition_policy'];
    checkV2(!$policy['sales_enabled']&&!$policy['manufacturing_enabled']&&!$policy['issuance_enabled'],
        'Connecting a site never enables protected commerce');
    if($pdo&&function_exists('music_edition_context_v1')){
        checkV2($policy['draft_enabled']&&$policy['domain_verified']===($security!=='standard')
            &&$policy['publishing_enabled']===$dashboard['enabled']&&!$policy['rehearsal_enabled'],
            'Paired edition policy distinguishes drafts, verification and seller authority for '.$security);
    }
    if($security==='standard'){
        $before=count($calls);
        rejectV2(fn()=>$act('edition_pilot'),'verification_required');
        checkV2(count($calls)===$before,'Standard site cannot submit a rehearsal directly');
    }
    $outputs=json_encode([$pending,$request,$result,publicProofV2(),$dashboard,sf_vp3_music_status(9,$origin),sf_vp3_music_read_state()]);
    foreach([$control,$managed,$secret] as $private)checkV2(!str_contains($outputs,$private),'no plaintext site secret');
    if($security!=='standard')rejectV2(fn()=>$act('pair_start',['security'=>'standard','ttl_days'=>90]),'verification_required');

    if($pdo&&in_array($security,['standard','https'],true)){
        $page=sf_vp3_tools_dispatch(['action'=>'catalog'],9,$ctx);
        $recording=$pdo->query('SELECT recording_id FROM music_recordings_v1 WHERE catalog_track_id=10')->fetchColumn();
        checkV2(in_array($recording,array_column($page['items'],'recording_id'),true),'public recording in catalog');
        $select=static fn(int $n)=>['request_id'=>uuidV2($n),'catalog_hash'=>sf_vp3_music_status()['catalog_hash'],
            'expected_selection_revision'=>sf_vp3_music_status()['connection']['selection_revision'],'recording_ids'=>[$recording]];
        $import=$act('import',$select($security==='standard'?51:52));
        $row=sf_catalog(true)[0];
        $source=sf_vp3_music_source_for_track($row);
        checkV2($import['status']==='complete'&&count(sf_catalog())===1&&$row['audio']===''
            &&$source['recording_id']===$recording,'stream-only import '.$security);
        $play=music_provider_v1_playback_action($pdo,['protocol'=>SF_VP3_PROVIDER_PROTOCOL,'action'=>'playback.begin',
            'site_id'=>$source['site_id'],'recording_id'=>$source['recording_id'],'play_id'=>music_song_metadata_v1_uuid(),
            'playback_key'=>'mps1_'.bin2hex(random_bytes(32)),'source_url'=>$origin.'/music'],['origin'=>$origin]);
        checkV2($play['source']['verified_origin']===($security==='standard'?null:$origin),'source attribution '.$security);
        parse_str(parse_url($play['media']['url'],PHP_URL_QUERY),$params);
        $media=music_provider_v1_media($pdo,$params['ticket'],['origin'=>$origin,'range'=>'bytes=0-3']);
        try{
            checkV2($media['range']['status']===206&&fread($media['handle'],4)==='RIFF','VP3 audio range '.$security);
        }finally{fclose($media['handle']);}
        music_provider_v1_delivery_record($pdo,$media,'GET',206,4);
        if($security==='standard'){
            // Simulate a previous build's interrupted selection. Only the saved receipt omitted the flag.
            $incomplete=static function($url,$method,$body,$bearer,$upload)use($transport){
                $reply=$transport($url,$method,$body,$bearer,$upload);
                if($body['action']==='import.manifest')unset($reply['body']['site']['domain_verified']);
                return $reply;
            };
            $retry=$select(53);
            rejectV2(fn()=>$act('import',$retry,9,['transport'=>$incomplete]),'provider_identity_mismatch');
            sf_vp3_music_mutate(static function(&$state){
                $site=&$state['pending']['selection']['site'];
                checkV2($state['pending']['phase']==='selected'&&$site['domain_verified']===false
                    &&array_key_exists('verified_ms',$site)&&$site['verified_ms']===null,'journal preserves Standard identity');
                unset($site['domain_verified']);
            });
            $resume=['request_id'=>$retry['request_id']];
            rejectV2(fn()=>$act('resume',$resume,9,['transport'=>$incomplete]),'provider_identity_mismatch');
            $before=count(array_keys($calls,'selection.update',true));
            $resumed=$act('resume',$resume);
            checkV2($resumed['status']==='complete'&&sf_vp3_music_status()['pending']===null
                &&count(array_keys($calls,'selection.update',true))===$before&&count(sf_catalog(true))===1,
                'resume without repeating selection or duplicating a track');
        }
    }

    $callsBefore=count($calls);
    checkV2(sf_vp3_catalog_worker($ctx)===['processed'=>0]&&count($calls)===$callsBefore,'no early rotation or implicit publishing');
    $due=(time()+3600)*1000;
    if($pdo)$pdo->prepare('UPDATE music_provider_sites_v1 SET credential_expires_ms=?')->execute([$due]);
    sf_vp3_music_mutate(static function(&$s)use($due){$s['connection']['expires_ms']=$due;});
    $before=sf_vp3_music_read_state();
    rejectV2(fn()=>sf_vp3_catalog_worker(['site_base_url'=>'https://other.example.com']+$ctx),'origin_changed');
    if($security==='dns'&&$pdo){
        $dns='vp3-connect='.str_repeat('0',64);
        rejectV2(fn()=>sf_vp3_catalog_worker($ctx),'verification_failed');
        checkV2(sf_vp3_music_read_state()['connection']['credential_payload']===$before['connection']['credential_payload'],'failed domain verification does not replace access');
        checkV2(array_pop($proofs)==='dns','failed DNS verification exercised');
        $dns=$pending['dns_value'];
    }
    $loseReply=true;
    rejectV2(fn()=>sf_vp3_catalog_worker($ctx),'provider_unreachable');
    $journal=sf_vp3_music_read_state()['connection'];
    checkV2(isset($journal['renewal_payload'])&&$journal['credential_payload']===$before['connection']['credential_payload'],'old and pending credentials recoverable');
    $updated=$act('dashboard');
    $after=sf_vp3_music_read_state();
    checkV2($after['connection']['credential_payload']===$journal['renewal_payload']&&$updated['expires_ms']>$due
        &&$after['revision']===$before['revision']&&!isset($after['connection']['renewal_payload']),'lost renewal acknowledgement recovered');
    if($pdo)checkV2($proofs===(in_array($security,['dns','https'],true)?[$security,$security]:[]),'proof only for enhanced enrollment and renewal');
}
$disconnect=$act('disconnect',['request_id'=>uuidV2(3)]);
checkV2($revoked&&$disconnect['remote_revoked']&&!sf_vp3_health($ctx)['remote_revocation'],'remote disconnect');
if($pdo)checkV2($pdo->query("SELECT status FROM music_provider_sites_v1")->fetchColumn()==='revoked','VP3 revoked');
checkV2(!sf_vp3_music_read_state()['connection']&&isset(sf_vp3_music_read_state()['connect_control']),'retain installation identity');
echo 'PASS Stoneward Connect v2 '.($pdo?'with VP3 Cloud':'with isolated transport').' including approval, proof, rotation, retry and revocation'.PHP_EOL;
if($pdo)echo "PASS Standard and HTTPS catalog selection, manifest, playback range and saved Standard import recovery\n";
