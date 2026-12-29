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
CREATE TABLE billing_invoices(id INTEGER PRIMARY KEY,provider_subscription_id TEXT,user_id INTEGER, provider_invoice_id TEXT, status TEXT, currency TEXT, amount_paid_cents INTEGER, paid_at TEXT);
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
$posts=[];$access='pending';$fault='';$v2=true;$effective=SF_VP3_OPS_DATASETS;$requested=[];
$ctx=['site_base_url'=>$site['origin'],'transport'=>static function($url,$method,$body,$bearer,$upload)use(&$posts,&$site,&$access,&$fault,$token,&$effective,&$requested,&$v2){
    $posts[]=$body;
    checkSite($url===SF_VP3_CONNECT_PROVIDER&&$bearer===$token&&$method==='POST'&&$upload===null,'canonical authenticated endpoint');
    $data=sf_vp3_music_json($body);
    foreach(['PRIVATE',$token,SF_ROOT,'pi_secret','cs_live','SF-TEST','VR-'] as $secret)
        checkSite(!str_contains($data,$secret),'sensitive field leaks');
    if($fault==='offline')throw new RuntimeException('PRIVATE');
    if(in_array($fault,['stale','once','event_conflict'],true)){
        $code=$fault==='event_conflict'?'event_conflict':'stale_operations';
        if($fault==='once')$fault='';
        return ['status'=>409,'body'=>['protocol'=>SF_VP3_PROVIDER_PROTOCOL,'ok'=>false,'code'=>$code]];
    }
    if($fault==='challenge')return ['status'=>403,'content_type'=>'text/html','headers'=>['cf-ray'=>'abcd0123456789-LAX','cf-mitigated'=>'challenge']];
    if($fault==='blocked')return ['status'=>403,'body'=>['protocol'=>SF_VP3_PROVIDER_PROTOCOL,'ok'=>false]];
    $ids=$access==='active'?array_column($body['events'],'id'):[];
    if($fault==='partial')array_pop($ids);
    if($fault==='wrong')$ids=[str_repeat('0',64)];
    sort($effective);
    sort($requested);
    $capabilities=$v2?['ops_version'=>2,'album_keys'=>true,'quality_progress'=>true,'decision_evidence'=>true,'effective_scopes'=>$effective,'pending_scopes'=>$requested]:[];
    return ['status'=>200,'body'=>$capabilities+['ok'=>true,'protocol'=>SF_VP3_PROVIDER_PROTOCOL,'grant'=>$body['grant'],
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
INSERT INTO billing_invoices VALUES(1,'PRIVATE-sub',1,'PRIVATE-invoice','paid','USD',1299,'$now');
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
checkSite($snapshot['run_source']==='manual'&&$snapshot['metrics']['worker_at']===0,'manual sync cannot prove cron');
checkSite($snapshot['metrics']['item_units']===2&&$snapshot['metrics']['vinyl_units']===1&&$snapshot['metrics']['paid_blocked']===1,'verified gross units and missing handoff');
checkSite($snapshot['metrics']['stream_attempts']===0&&$snapshot['metrics']['stream_starts']===0,'no invented playback');
checkSite($snapshot['releases'][0]['open']===1&&$snapshot['releases'][0]['paid']===1&&$snapshot['releases'][0]['label']==='Public title','release summary');
checkSite($snapshot['releases'][0]['album_source']===hash('sha256','stoneward-release:id:PRIVATE-release'),'stable ID-bound release key');
checkSite(sf_vp3_ops_status()['first_verified']>0&&sf_vp3_ops_status()['last_manual_sent']>0&&!isset(sf_vp3_ops_status()['last_worker_sent']),'manual receipt stays separate from automatic delivery');
checkSite($snapshot['metrics']['stream_progress']===0,'no progress until actual playback');
foreach([['album_keys'=>false],['scopes'=>['vinyl']]] as $restrict){
    $legacy=$restrict+sf_vp3_ops_read();
    $legacy['demand']=[$snapshot['releases'][0]['ref']=>1];$m=[];
    sf_vp3_ops_releases($legacy,$m);
    checkSite(!empty($legacy['releases'])&&!isset($legacy['releases'][0]['album_source']),'legacy or vinyl-only does not share catalog identity');
}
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
// Replaying one webhook, a replacement membership and a reversal are
// independent evidence. A test invoice and a renewal are not new activations.
$db->exec("INSERT INTO billing_invoices VALUES
    (2,'PRIVATE-sub',1,'PRIVATE-cycle','paid','USD',1299,'$now'),
    (3,'PRIVATE-new',1,'PRIVATE-first','paid','USD',1099,'$now'),
    (4,'PRIVATE-test',1,'PRIVATE-sandbox','paid','USD',1099,'$now');
    INSERT INTO billing_audit_log VALUES
    (2,1,'invoice_paid','stripe','PRIVATE-cycle','{\"livemode\":true,\"new_invoice\":true,\"period_eligible\":true}','$now'),
    (3,1,'invoice_paid','stripe','PRIVATE-first','{\"livemode\":true,\"new_invoice\":true,\"period_eligible\":true}','$now'),
    (4,1,'invoice_paid','stripe','PRIVATE-first','{\"livemode\":true,\"new_invoice\":false,\"period_eligible\":true}','$now'),
    (5,1,'invoice_paid','stripe','PRIVATE-sandbox','{\"livemode\":false,\"new_invoice\":true,\"period_eligible\":true}','$now'),
    (6,1,'customer.subscription.deleted','stripe','PRIVATE-sub','{\"status\":\"canceled\",\"livemode\":true,\"canceled_at\":\"$now\"}','$now'),
    (7,1,'resume','stripe','PRIVATE-new','{}','$now');
    INSERT INTO user_activity VALUES(2,2,'account_created','{\"entry\":\"admin\"}','$now');");
sf_vp3_ops_run($sync,$ctx);
$transition=array_column(end($posts)['events'],'type');
sort($transition);
checkSite($transition===['canceled','invoice','invoice','paid_activation','resumed'],'isolated lifecycle events '.json_encode($transition));
sf_vp3_ops_run($sync,$ctx);
checkSite(!end($posts)['events'],'no repeated lifecycle events');

// No browser callbacks. Three interleaved sends drain all 101 items within
// one invocation, without re-reading the entire catalog for every page.
$s=sf_vp3_ops_read();
for($i=0;$i<99;$i++)sf_vp3_ops_record($s,'signup','bulk:'.$i,time());
sf_vp3_ops_record($s,'shipment','PRIVATE-ship',time());
sf_vp3_ops_record($s,'vinyl_request','PRIVATE-vinyl',time());
$start=count($posts);
$s['next']=0;sf_vp3_ops_write($s);
checkSite(sf_vp3_ops_run([],$ctx)['outcome']==='active','automatic batch');
$batches=array_slice($posts,$start);
checkSite(array_column($batches,'pending')===[51,1,0]&&$batches[0]['pending_by_scope']===['audience'=>51],'per-dataset backlog quantities');
checkSite(!array_diff(['signup','shipment','vinyl_request'],array_column($batches[0]['events'],'type')),'no queue starvation');
checkSite(count(array_unique(array_column(array_merge(...array_column($batches,'events')),'id')))===101,'exactly once across batches');
checkSite($batches[2]['run_source']==='worker'&&$batches[2]['metrics']['worker_at']>0&&sf_vp3_ops_status()['last_worker_sent']>0,'worker-only timestamp and receipt');
$previous=$batches[2]['metrics']['worker_at'];
$s=sf_vp3_ops_read();$s['next']=time()-1;sf_vp3_ops_write($s);
sf_vp3_ops_run($sync,$ctx);
checkSite(sf_vp3_ops_read()['next']===$s['next'],'manual sync cannot postpone an overdue worker');
checkSite(sf_vp3_ops_run([],$ctx)['outcome']==='active'&&end($posts)['run_source']==='worker','worker remains due immediately after a manual refresh');
$previous=end($posts)['metrics']['worker_at'];
sf_vp3_ops_run($sync,$ctx);
checkSite(end($posts)['run_source']==='manual'&&end($posts)['metrics']['worker_at']===$previous,'manual checks preserve worker evidence');

// Cross the 300-entry scan boundary. First pass must preserve a previous
// complete total and flag the affected scopes. Replay cannot inflate totals.
for($i=0;$i<301;$i++)sf_write_json(SF_ROOT.'/storage/orders/SF-OLD-'.$i.'.json',['id'=>'SF-OLD-'.$i]);
$updated=$order;
$updated['payment']['postpayment_done']['pod']=true;
$updated['quote']['items'][0]['quantity']=3;
$updated['quote']['items'][1]['quantity']=2;
sf_write_json(SF_ROOT.'/storage/orders/SF-TEST.json',$updated);
sf_write_json(SF_ROOT.'/storage/fulfillment/vinyl-production.json',['SF-TEST'=>['status'=>'production_complete',
    'events'=>[['to'=>'production_complete','revision'=>2,'at'=>$now]]]]);
sf_vp3_ops_run($sync,$ctx);
checkSite(end($posts)['incomplete']===['store','vinyl']&&end($posts)['metrics']['item_units']===2,'bounded archive coverage and last complete count');
checkSite(end($posts)['metrics']['requests_verified']===1&&end($posts)['metrics']['archive_pending']===1,
    'direct requests remain verified independently of an incomplete archive');
sf_vp3_ops_run($sync,$ctx);
$m=end($posts)['metrics'];
checkSite(!end($posts)['incomplete']&&$m['item_units']===5&&$m['vinyl_units']===3&&$m['production_open']===0
    &&$m['paid_blocked']===0,'legacy whole pressing and handoff cleared');
checkSite(end($posts)['releases'][0]['paid']===3&&end($posts)['releases'][0]['blocked']===0,'verified release units');
for($i=0;$i<301;$i++)unlink(SF_ROOT.'/storage/orders/SF-OLD-'.$i.'.json');
sf_write_json(SF_ROOT.'/storage/fulfillment/vinyl-production.json',['SF-TEST'=>['lines'=>[0=>['status'=>'artwork_approved','blocker'=>'PRIVATE reason']]]]);
sf_write_json(SF_ROOT.'/data/releases.json',[['id'=>'PRIVATE-release','title'=>'Renamed','state'=>'published','public_visible'=>true]]);
sf_vp3_ops_run($sync,$ctx);
checkSite(end($posts)['releases'][0]['ref']===$snapshot['releases'][0]['ref']&&end($posts)['releases'][0]['label']==='Renamed'
    &&end($posts)['releases'][0]['blocked']===1,'stable released identity after rename and blocker');
$oldBlock=end($posts)['releases'][0]['block_set'];
sf_vp3_ops_run($sync,$ctx);
checkSite(strlen($oldBlock)===64&&end($posts)['releases'][0]['block_set']===$oldBlock,'unchanged blocker is stable across sends');
sf_write_json(SF_ROOT.'/storage/fulfillment/vinyl-production.json',['SF-TEST'=>['lines'=>[0=>['status'=>'artwork_approved','blocker'=>'PRIVATE different blocker']]]]);
sf_vp3_ops_run($sync,$ctx);
checkSite(end($posts)['releases'][0]['block_set']!==$oldBlock&&end($posts)['releases'][0]['blocked']===1,
    'a different blocker with the same count changes only the opaque evidence');
sf_write_json(SF_ROOT.'/data/releases.json',[['id'=>'PRIVATE-release','title'=>'PRIVATE title','state'=>'hidden','public_visible'=>false]]);
sf_write_json(SF_ROOT.'/storage/fulfillment/vinyl-production.json',['SF-TEST'=>['lines'=>[0=>['status'=>'artwork_approved']]]]);
sf_vp3_ops_run($sync,$ctx);
checkSite(!isset(end($posts)['releases'][0]['album_source']),'hidden album source withheld');
checkSite(!isset(end($posts)['releases'][0]['label'])&&end($posts)['metrics']['paid_blocked']===0,'removed blocker and unpublished title');
$many=[];
for($i=0;$i<40;$i++)$many['VR-'.$i]=['release_id'=>'PRIVATE-'.$i,'status'=>'requested','title'=>'PRIVATE'];
$many['VR-40']=['release_id'=>'PRIVATE-40','status'=>'withdrawn'];
sf_write_json(SF_ROOT.'/storage/fulfillment/vinyl-requests.json',$many);
sf_vp3_ops_run($sync,$ctx);
checkSite(count(end($posts)['releases'])===32&&end($posts)['metrics']['releases_omitted']===9&&
    end($posts)['metrics']['requests_open']===40,'bounded release detail without truncating overall demand');
$first=end($posts);
sf_vp3_ops_run($sync,$ctx);
$second=end($posts);
$all=array_column([...$first['releases'],...$second['releases']],null,'ref');
checkSite(count($all)===41&&array_slice($first['releases'],0,16)===array_slice($second['releases'],0,16),
    'all 41 releases are reached across two receipts without losing priority coverage');
usort($all,static fn($a,$b)=>[$b['blocked'],$b['open'],$b['paid'],$a['ref']]<=>[$a['blocked'],$a['open'],$a['paid'],$b['ref']]);
foreach($all as &$entry)ksort($entry);
unset($entry);
checkSite($first['release_set']===$second['release_set']&&$first['release_set']===hash('sha256',sf_vp3_music_json($all)),
    'complete rotating inventory matches a stable digest');
$legacy=['decision_evidence'=>false,'demand'=>array_fill_keys(array_column($all,'ref'),1)]+sf_vp3_ops_read();
$metrics=[];sf_vp3_ops_releases($legacy,$metrics);
checkSite(!isset($legacy['release_set'])&&!array_column($legacy['releases'],'block_set'),'old peers never receive the new evidence fields');

$fault='once';$before=count($posts);
checkSite(sf_vp3_ops_run($sync,$ctx)['outcome']==='active'&&count($posts)===$before+2,'one sequence collision retried');
$fault='stale';$before=count($posts);
checkSite(sf_vp3_ops_run($sync,$ctx)['outcome']==='paused'&&count($posts)===$before+2,'persistent sequence collision pauses');
$fault='event_conflict';$before=count($posts);
checkSite(sf_vp3_ops_run($sync,$ctx)['outcome']==='paused'&&count($posts)===$before+1,'event conflict cannot replay');
$fault='challenge';$before=count($posts);
checkSite(sf_vp3_ops_run($sync,$ctx)['outcome']==='paused'&&sf_vp3_ops_status()['http']['ray_id']==='abcd0123456789-LAX','hosting challenge diagnostics');
checkSite(sf_vp3_ops_run([],$ctx)['outcome']==='paused'&&count($posts)===$before+1,'worker respects hosting pause');
$fault='';
checkSite(sf_vp3_ops_run($sync,$ctx)['outcome']==='active','explicit manual repair');
$s=sf_vp3_ops_read();$s['next']=0;sf_vp3_ops_write($s);
$before=count($posts);
checkSite(sf_vp3_ops_run([],['site_base_url'=>'']+$ctx)['outcome']==='paused'&&count($posts)===$before,'missing origin blocks outward traffic');
checkSite(sf_vp3_ops_run([],$ctx)['outcome']==='active','restoring matching origin resumes cron');
$db->exec('DROP TABLE user_trial_history');
sf_vp3_ops_run($sync,$ctx);
checkSite(end($posts)['incomplete']===['audience'],'one failed dataset isolated');
$n=count($posts);
$changed=$state;$changed['connection']['workspace_id']=99;sf_vp3_music_write_state($changed);
checkSite(sf_vp3_ops_run($sync,$ctx)['outcome']==='paused'&&count($posts)===$n,'changed workspace blocks egress');
sf_vp3_music_write_state($state);
// Modify an active grant. Only the intersection may leave the site while
// the owner considers new datasets. Disable and revocation remain immediate.
$s=sf_vp3_ops_read();
sf_vp3_ops_record($s,'signup','granted',time());
sf_vp3_ops_record($s,'shipment','remove',time());
$originalGrant=$s['grant'];
$effective=['health','audience'];
$config['expected_version']=$s['version'];$config['scopes']=$effective;
$fault='offline';
checkSite(sf_vp3_ops_run($config,$ctx)['outcome']==='retry'&&sf_vp3_ops_status()['pending']===1,'withdrawn queue removed locally when offline');
$withdrawing=end($posts);
checkSite(array_column($withdrawing['events'],'type')===['signup']&&!isset($withdrawing['metrics']['store_live'],$withdrawing['releases']),'withdrawn data cannot leave');
$fault='';
$sync['expected_version']=sf_vp3_ops_status()['version'];
sf_vp3_ops_run($sync,$ctx);
checkSite(end($posts)['request_seq']===$withdrawing['request_seq']&&end($posts)['events']===$withdrawing['events'],'lost permission receipt is idempotent');
$config['expected_version']=sf_vp3_ops_status()['version'];
$config['scopes']=$requested=['health','audience','vinyl'];
$config['vinyl_threshold']=20;
sf_vp3_ops_run($config,$ctx);
checkSite(sf_vp3_ops_read()['grant']===$originalGrant&&isset(sf_vp3_ops_status()['requested_scopes'])&&!isset(end($posts)['releases']),'no implicit expansion');
$sync['expected_version']=sf_vp3_ops_status()['version'];
sf_vp3_ops_record(sf_vp3_ops_read(),'signup','still-sharing',time());
sf_vp3_ops_run($sync,$ctx);
checkSite(!isset(end($posts)['requested_scopes'])&&array_column(end($posts)['events'],'type')===['signup'],'retained scope active without repeating change request');
$effective=['health','audience','vinyl'];
$requested=$config['scopes']=['health','audience','vinyl','store'];
$config['expected_version']=sf_vp3_ops_status()['version'];
checkSite(sf_vp3_ops_run($config,$ctx)['outcome']==='active'&&!in_array('vinyl',sf_vp3_ops_status()['scopes'],true),
    'approval arriving between edits cannot expose a newly requested scope');
$sync['expected_version']=sf_vp3_ops_status()['version'];
$effective=['health','audience'];
$requested=[];
sf_vp3_ops_run($sync,$ctx);
checkSite(sf_vp3_ops_status()['change_result']==='declined'&&!isset(end($posts)['releases']),'declining new datasets retains previous sharing');
$config['expected_version']=sf_vp3_ops_status()['version'];
$requested=$config['scopes']=['vinyl'];
$effective=[];
sf_vp3_ops_run($config,$ctx);
checkSite(!end($posts)['metrics']&&!end($posts)['events']&&!sf_vp3_ops_status()['scopes'],'zero overlap reveals no observations');
$sync['expected_version']=sf_vp3_ops_status()['version'];
$effective=['vinyl'];
$requested=[];
sf_vp3_ops_run($sync,$ctx);
checkSite(sf_vp3_ops_status()['change_result']==='approved'&&end($posts)['scopes']===['vinyl']&&
    end($posts)['metrics']['vinyl_threshold']===20&&end($posts)['grant']===$originalGrant,'approval updates original grant with user threshold');
$sync['expected_version']=sf_vp3_ops_status()['version'];
$access='revoked';
checkSite(sf_vp3_ops_run($sync,$ctx)['outcome']==='revoked'&&!sf_vp3_ops_status()['enabled'],'remote revocation halts capture');
$access='pending';
$v2=false;
$effective=$config['scopes']=['health'];$config['expected_version']=sf_vp3_ops_status()['version'];
sf_vp3_ops_run($config,$ctx);
checkSite(end($posts)['grant']!==$offer['grant']&&!end($posts)['metrics'],'explicit new approval');
$sync['expected_version']=sf_vp3_ops_status()['version'];
$access='active';
sf_vp3_ops_run($sync,$ctx);
checkSite(!end($posts)['events']&&!isset(end($posts)['metrics']['accounts']),'scope reduction');
checkSite(!isset(end($posts)['ops_version'])&&!isset(end($posts)['run_source']),'legacy receiver sees only supported fields');
$config['expected_version']=sf_vp3_ops_status()['version'];
$config['scopes']=['health','vinyl'];
checkSite(sf_vp3_ops_run($config,$ctx)['outcome']==='paused'&&sf_vp3_ops_status()['issue']==='upgrade_required'
    &&!end($posts)['metrics']&&!isset(end($posts)['requested_scopes']),'v1 preserves old approval during a version probe');
$sync['expected_version']=sf_vp3_ops_status()['version'];
$requested=$config['scopes'];$v2=true;
checkSite(sf_vp3_ops_run($sync,$ctx)['outcome']==='active'&&isset(end($posts)['requested_scopes'])
    &&!isset(end($posts)['metrics']['requests_open']),'receiver upgrade unlocks staged changes only');
$requested=[];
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
