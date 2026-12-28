<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
define('SF_ROOT',sys_get_temp_dir().'/stoneward-site-'.bin2hex(random_bytes(8)));
foreach(['config','data','storage/vp3-music','storage/orders','storage/fulfillment'] as $dir)mkdir(SF_ROOT.'/'.$dir,0700,true);
register_shutdown_function(static function():void{
    $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator(SF_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($files as $f)if($f->isLink()||!$f->isDir())unlink($f->getPathname());else rmdir($f->getPathname());
    rmdir(SF_ROOT);
});
file_put_contents(SF_ROOT.'/config/database.php',"<?php return ['driver'=>'sqlite','path'=>':memory:'];");
file_put_contents(SF_ROOT.'/config/store.php',"<?php return ['mode'=>'production'];");
require_once dirname(__DIR__).'/api/bootstrap.php';
require_once dirname(__DIR__).'/api/vp3-operations-worker.php';
function checkSite(bool $ok,string $what):void{
    if(!$ok)throw new RuntimeException('FAIL '.$what);
    $GLOBALS['checks']++;
}
$checks=0;
$db=sf_db();
$db->exec("CREATE TABLE users(id INTEGER PRIMARY KEY, role TEXT, email_verified_at TEXT);
CREATE TABLE user_subscriptions(id INTEGER PRIMARY KEY, user_id INTEGER, provider TEXT, status TEXT, last_payment_at TEXT, canceled_at TEXT);
CREATE TABLE user_trial_history(user_id INTEGER PRIMARY KEY,first_trial_started_at TEXT);
CREATE TABLE user_activity(id INTEGER PRIMARY KEY, user_id INTEGER, event_type TEXT, metadata_json TEXT, created_at TEXT);
CREATE TABLE billing_invoices(user_id INTEGER, provider_invoice_id TEXT, status TEXT, currency TEXT, amount_paid_cents INTEGER, paid_at TEXT);
CREATE TABLE billing_audit_log(id INTEGER PRIMARY KEY, user_id INTEGER, action TEXT, provider TEXT, reference_id TEXT, details_json TEXT, created_at TEXT);
CREATE TABLE site_event_log(severity TEXT,created_at TEXT);
CREATE TABLE store_variants(status TEXT, inventory_mode TEXT,inventory_qty INTEGER,low_stock_threshold INTEGER);
CREATE TABLE support_cases(status TEXT);");
sf_write_json(SF_ROOT.'/data/catalog.json',[['id'=>'PRIVATE-song','state'=>'published','audio'=>'PRIVATE-master'],['state'=>'hidden']]);
sf_write_json(SF_ROOT.'/data/releases.json',[['id'=>'PRIVATE-release','title'=>'Public title','state'=>'published','public_visible'=>true]]);
$site=['site_id'=>'00000000-0000-4000-8000-000000000002','workspace_id'=>24,'revision'=>1,'origin'=>'https://artist.example.com',
    'status'=>'active','verified_ms'=>null,'domain_verified'=>false,'environment'=>'production','selection_revision'=>2];
$state=sf_vp3_music_empty_state();
$state['revision']=1;
$token='vmp1_'.bin2hex(random_bytes(32));
$state['connection']=['state'=>'ready','installation_id'=>'00000000-0000-4000-8000-000000000001',
    'site_revision'=>1,'security'=>'standard','credential_payload'=>sf_ai_encrypt($token),'recording_ids'=>[],
    'provider_url'=>SF_VP3_CONNECT_PROVIDER,'expires_ms'=>(time()+3600)*1000]+$site;
sf_vp3_music_write_state($state);
$posts=[];$access='pending';$fault='';
$ctx=['site_base_url'=>$site['origin'],'transport'=>static function($url,$method,$body,$bearer,$upload)use(&$posts,&$site,&$access,&$fault,$token){
    $posts[]=$body;
    checkSite($url===SF_VP3_CONNECT_PROVIDER&&$bearer===$token&&$method==='POST'&&$upload===null,'canonical authenticated endpoint');
    $data=sf_vp3_music_json($body);
    foreach(['PRIVATE',$token,SF_ROOT,'pi_secret','cs_live','SF-TEST','VR-'] as $secret)
        checkSite(!str_contains($data,$secret),'sensitive field leaks');
    if($fault==='offline')throw new RuntimeException('PRIVATE');
    if($fault==='blocked')return ['status'=>403,'body'=>['protocol'=>SF_VP3_PROVIDER_PROTOCOL,'ok'=>false]];
    $ids=$access==='active'?array_column($body['events'],'id'):[];
    if($fault==='partial')array_pop($ids);
    if($fault==='wrong')$ids=[str_repeat('0',64)];
    return ['status'=>200,'body'=>['ok'=>true,'protocol'=>SF_VP3_PROVIDER_PROTOCOL,'grant'=>$body['grant'],
        'installation_id'=>$body['installation_id'],'site'=>$site,'access'=>$body['enabled']?$access:'disabled','accepted'=>$ids]];
}];
checkSite(sf_vp3_ops_run([],$ctx)['outcome']==='idle'&&!$posts&&!sf_migration_table_exists('sw_vp3_ops_v1'),'off by default without DDL or traffic');
$config=['action'=>'configure','expected_revision'=>1,'expected_version'=>0,'scopes'=>SF_VP3_OPS_DATASETS,'confirmed'=>true];
$sync=['action'=>'sync','expected_version'=>1];
checkSite(sf_vp3_ops_run($config,$ctx)['outcome']==='pending','offer approval');
$offer=$posts[0];
checkSite(!$offer['metrics']&&!$offer['events'],'no data before approval');
$now=gmdate('c');
$db->exec("INSERT INTO users VALUES(1,'user','$now'),(2,'admin','$now');
INSERT INTO user_activity VALUES(1,1,'account_created','{\"entry\":\"self\"}','$now');
INSERT INTO user_subscriptions VALUES(1,1,'stripe','active','$now',NULL);
INSERT INTO user_trial_history VALUES(1,'$now');
INSERT INTO billing_invoices VALUES(1,'PRIVATE-invoice','paid','USD',1299,'$now');
INSERT INTO billing_audit_log VALUES(1,1,'invoice_paid','stripe','PRIVATE-invoice','{\"livemode\":true,\"new_invoice\":true}','$now');");
$order=['id'=>'SF-TEST','status'=>'paid','customer'=>'PRIVATE','quote'=>['currency'=>'USD','total_cents'=>4100,'physical'=>true,
    'items'=>[['type'=>'album_vinyl','format'=>'vinyl','release_id'=>'PRIVATE-release'],['type'=>'track']]],
    'payment'=>['status'=>'paid','provider'=>'stripe','livemode'=>true,'checkout_session_id'=>'cs_live_PRIVATE','payment_intent'=>'pi_secret',
        'paid_at'=>$now,'amount_cents'=>4100,'currency'=>'USD'],
    'timeline'=>[['type'=>'payment_confirmed']]];
sf_write_json(SF_ROOT.'/storage/orders/SF-TEST.json',$order);
sf_write_json(SF_ROOT.'/storage/fulfillment/vinyl-requests.json',['VR-PRIVATE'=>['release_id'=>'PRIVATE-release','status'=>'requested',
    'events'=>[['status'=>'requested','revision'=>1,'at'=>$now]]]]);
sf_vp3_ops_capture(static fn($s)=>sf_vp3_ops_record($s,'signup','account:1',time()));
sf_vp3_ops_capture(static fn($s)=>sf_vp3_ops_record($s,'signup','account:2',time()-86400));
sf_vp3_ops_vinyl('request','VR-PRIVATE','requested','1',$now,null,'PRIVATE-release');
checkSite(sf_vp3_ops_status()['pending']===2&&count($posts)===1,'capture local only with historical baseline exclusion');
$access='active';
$result=sf_vp3_ops_run($sync,$ctx);
checkSite($result['outcome']==='active','activate and send '.json_encode(sf_vp3_ops_status()));
$snapshot=end($posts);
checkSite(!$snapshot['incomplete'],'all sources '.json_encode($snapshot['incomplete']));
checkSite($snapshot['metrics']['accounts']===1&&$snapshot['metrics']['published']===1&&$snapshot['metrics']['requests_open']===1
    &&$snapshot['metrics']['production_open']===1&&$snapshot['metrics']['open_orders']===1,'source snapshots');
$types=array_column($snapshot['events'],'type');
sort($types);
checkSite($types===['invoice','item_track','purchase','signup','trial','verified','vinyl_album','vinyl_request'],'source event reconciliation '.json_encode($types));
checkSite(count(array_column($snapshot['events'],'label'))===2,'public labels only');
if(isset($argv[1])&&is_dir($argv[1])){
    foreach(['offer'=>$offer,'snapshot'=>$snapshot] as $key=>$body)file_put_contents($argv[1].'/'.$key.'.json',sf_vp3_music_json($body));
}
checkSite(sf_vp3_ops_status()['pending']===0,'only accepted events dequeued');
sf_vp3_ops_run($sync,$ctx);
checkSite(!end($posts)['events'],'repeat scans deduplicated');
$test=$order;$test['payment']['livemode']=false;
checkSite(!sf_vp3_ops_order(sf_vp3_ops_read(),$test),'simulated payment rejected');
$s=sf_vp3_ops_read();
for($i=0;$i<52;$i++)sf_vp3_ops_record($s,'signup','account:batch-'.$i,time());
$fault='offline';
checkSite(sf_vp3_ops_run($sync,$ctx)['outcome']==='retry'&&sf_vp3_ops_status()['pending']===52,'lost reply retains queue');
$lost=end($posts);
checkSite(count($lost['events'])===50&&$lost['oldest']>0&&$lost['pending']===2,'bounded batch');
checkSite(sf_vp3_ops_run([],$ctx)['outcome']==='idle','cron backoff');
$fault='wrong';
checkSite(sf_vp3_ops_run($sync,$ctx)['outcome']==='paused'&&sf_vp3_ops_status()['pending']===52,'unknown receipts rejected');
$fault='partial';
checkSite(sf_vp3_ops_run($sync,$ctx)['outcome']==='retry'&&sf_vp3_ops_status()['pending']===3,'only delivered rows retired');
checkSite(end($posts)['events']===$lost['events']&&end($posts)['seq']>$lost['seq'],'idempotent redelivery');
$fault='blocked';
checkSite(sf_vp3_ops_run($sync,$ctx)['outcome']==='paused'&&sf_vp3_ops_status()['pending']===3,'403 pauses retries');
$fault='';
$s=sf_vp3_ops_read();$s['next']=0;$s['paused']=false;sf_vp3_ops_write($s);
checkSite(sf_vp3_ops_run([],$ctx)['outcome']==='active'&&sf_vp3_ops_status()['pending']===0,'browser-independent catchup');
$db->exec('DROP TABLE user_trial_history');
sf_vp3_ops_run($sync,$ctx);
checkSite(end($posts)['incomplete']===['audience'],'one failed dataset isolated');
$n=count($posts);
$changed=$state;$changed['connection']['workspace_id']=99;sf_vp3_music_write_state($changed);
checkSite(sf_vp3_ops_run($sync,$ctx)['outcome']==='paused'&&count($posts)===$n,'changed workspace blocks egress');
sf_vp3_music_write_state($state);
$access='revoked';
checkSite(sf_vp3_ops_run($sync,$ctx)['outcome']==='revoked'&&!sf_vp3_ops_status()['enabled'],'remote revocation halts capture');
$access='pending';
$config['scopes']=['health'];$config['expected_version']=sf_vp3_ops_status()['version'];
sf_vp3_ops_run($config,$ctx);
checkSite(end($posts)['grant']!==$offer['grant']&&!end($posts)['metrics'],'explicit new approval');
$sync['expected_version']=sf_vp3_ops_status()['version'];
$access='active';
sf_vp3_ops_run($sync,$ctx);
checkSite(!end($posts)['events']&&!isset(end($posts)['metrics']['accounts']),'scope reduction');
$fault='offline';
sf_vp3_ops_run(['action'=>'disable']+$sync,$ctx);
checkSite(!sf_vp3_ops_status()['enabled']&&!end($posts)['metrics']&&!end($posts)['events'],'disable local while offline');
$fault='';
$config['expected_version']=sf_vp3_ops_status()['version'];
sf_vp3_ops_run($config,$ctx);
unset($state['connection']['security']);sf_vp3_music_write_state($state);
sf_vp3_music_action(['action'=>'disconnect','expected_revision'=>1,'request_id'=>'00000000-0000-4000-8000-000000000099'],1,$ctx);
checkSite(!sf_vp3_ops_status()['enabled']&&sf_vp3_ops_status()['access']==='disabled','disconnect clears reporting');
echo "PASS $checks Stoneward site operations checks\n";
