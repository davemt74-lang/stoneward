<?php
declare(strict_types=1);
/** Local fake records only. No payments, playable audio or provider calls. */
define('SF_ROOT',sys_get_temp_dir().'/sf-vinyl-'.bin2hex(random_bytes(7)));
mkdir(SF_ROOT.'/storage/media',0700,true);
function clear_vinyl_fixture(string $dir):void {
    foreach(scandir($dir) as $f)if(!in_array($f,['.','..'],true)){
        $path=$dir.'/'.$f;
        if(is_dir($path))clear_vinyl_fixture($path);else unlink($path);
    }
    rmdir($dir);
}
register_shutdown_function('clear_vinyl_fixture',SF_ROOT);
require_once dirname(__DIR__).'/api/vinyl-checkout.php';
require_once dirname(__DIR__).'/api/vinyl-request-core.php';
require_once dirname(__DIR__).'/api/vinyl-customer-status.php';
require_once dirname(__DIR__).'/api/agent-canvas-private-commerce.php';
function sf_store_config():array {return ['mode'=>'production','pod_provider'=>$GLOBALS['provider']];}
function sf_release_map():array{return ['a'=>['type'=>'album','state'=>'published','title'=>'Album A'],'b'=>['state'=>'draft']];}
function sf_write_json(string $path,array $rows):void {file_put_contents($path,json_encode($rows,JSON_THROW_ON_ERROR));}
function sf_read_order(string $id):?array{return $GLOBALS['orders'][$id]??null;}
function sf_account_library(int $uid):array{return $GLOBALS['library'][$uid]??[];}
function sf_track_map():array{return $GLOBALS['tracks'];}
function sf_media_asset(string $id):?array{return $GLOBALS['assets'][$id]??null;}
$passed=0;
function verify_vinyl(bool $ok,string $label):void {
    if(!$ok)throw new RuntimeException('Failed '.$label);
    $GLOBALS['passed']++;
}
function denied_vinyl(callable $fn,string $label):void {
    try{$fn();}catch(DomainException|InvalidArgumentException $e){verify_vinyl(true,$label);return;}
    throw new RuntimeException('Unexpectedly allowed '.$label);
}
function fixture_order(string $id,array $quote):array {
    return ['id'=>$id,'user_id'=>5,'status'=>'paid','created_at'=>gmdate('c'),
        'payment'=>['provider'=>'stripe','status'=>'paid','livemode'=>true,'checkout_session_id'=>'cs_live_fixture',
            'currency'=>'USD','amount_cents'=>5500,'paid_at'=>gmdate('c'),'payment_intent'=>'pi_fixture',
            'postpayment_done'=>['pod'=>true,'library'=>true]],
        'timeline'=>[['type'=>'payment_confirmed']],'quote'=>$quote+['total_cents'=>5500,'currency'=>'USD']];
}
$provider='file_handoff';$assets=[];$refs=[];
foreach(['audio','image'] as $type){
    $uuid='M'.strtoupper(bin2hex(random_bytes(10)));
    $assets[$uuid]=['uuid'=>$uuid,'category'=>$type,'extension'=>$type==='audio'?'wav':'jpg',
        'width'=>2400,'height'=>2400,'stored_path'=>'storage/media/'.$uuid];
    file_put_contents(SF_ROOT.'/storage/media/'.$uuid,'non-playable fixture');
    $refs[$type]='api/media.php?id='.$uuid;
}
$tracks=['t'=>['id'=>'t','audio'=>$refs['audio'],'podEligible'=>true,'vp3_hosted'=>['hosted'=>true]]];
$builder=['title'=>'A','coverFront'=>$refs['image'],'coverBack'=>$refs['image'],'customNote'=>'private',
    'sides'=>['A'=>['tracks'=>[['id'=>'t','audio_master'=>$refs['audio']]]],'B'=>['tracks'=>[]]]];
$album=['type'=>'album_vinyl','format'=>'vinyl','release_id'=>'a','builder'=>$builder];
$custom=['type'=>'custom_media','format'=>'vinyl','builder'=>$builder];
$pack=['type'=>'album_vinyl_license_pack','licenses'=>1,'release_id'=>'a','track_ids'=>['t']];
$digital=['type'=>'release','release_id'=>'a','track_ids'=>['t']];
$cass=['type'=>'custom_media','format'=>'cassette'];
$privateOnly=['t'=>['id'=>'t','audio_publishing_mode'=>'preview_master_split','vp3_hosted'=>['hosted'=>true],
    'private_master_audio'=>$refs['audio'],'podEligible'=>true]];
verify_vinyl(sf_vinyl_production_references_match($album,$privateOnly),'private manufacturing master independent of streaming URL');
unset($privateOnly['t']['private_master_audio']);
verify_vinyl(!sf_vinyl_production_references_match($album,$privateOnly),'missing split master blocks production without opening media');
$quote=['items'=>[$digital,$album,$cass,$pack,$custom],'physical'=>true,'ok'=>true,'total_cents'=>5500,'currency'=>'USD'];
$public=sf_vinyl_public_quote($quote);
verify_vinyl(count($public['items'])===5&&$public['total_cents']===5500,'preserves public cart');
verify_vinyl(!preg_match('/master|private|media.php|builder/',json_encode($public)),'no private references');
verify_vinyl(array_keys(sf_vinyl_lines($quote['items']))===[1,4],'non-vinyl lines excluded');
sf_vinyl_reserve_checkout(0,$quote,'SF-MANUAL');
verify_vinyl(!file_exists(SF_ROOT.'/storage/kunaki'),'manual route stays separate');
$provider='kunaki';
denied_vinyl(fn()=>sf_vinyl_reserve_checkout(0,$quote,'SF-GUEST'),'anonymous automatic checkout');
denied_vinyl(fn()=>sf_vinyl_reserve_checkout(5,['items'=>[$pack,$album]],'SF-PACK'),'credits without digital ownership');
denied_vinyl(fn()=>sf_vinyl_reserve_checkout(5,['items'=>[$digital,$album,$custom]],'SF-TWO'),'two pressings with one credit');
$invalid=$quote;$invalid['items'][1]['builder']['coverFront']='private';
denied_vinyl(fn()=>sf_vinyl_reserve_checkout(5,$invalid,'SF-FAIL'),'missing approved art');
$missing=$tracks;$tracks['t']['audio']='';
denied_vinyl(fn()=>sf_vinyl_reserve_checkout(5,$quote,'SF-FAIL'),'missing original');
$tracks=$missing;
sf_vinyl_reserve_checkout(5,$quote,'SF-FIRST');
sf_vinyl_reserve_checkout(5,$quote,'SF-FIRST');
verify_vinyl(sf_vinyl_active_holds(5,[])['SF-FIRST']['lines']===[1=>['t'],4=>['t']],'retry reuses two original line reservations');
$orders['SF-FIRST']=$o=fixture_order('SF-FIRST',$quote);
$library[5]=[['item_type'=>'release','item_key'=>'a','source_order_id'=>'SF-FIRST'],
    ['item_type'=>'album_vinyl_license_pack','item_key'=>'a','source_order_id'=>'SF-FIRST']];
denied_vinyl(fn()=>sf_vinyl_reserve_checkout(5,['items'=>[$album]],'SF-SECOND'),'no duplicate spending');
verify_vinyl(sf_vinyl_paid_blocker($o,1)===''&&sf_vinyl_paid_blocker($o,1,true)!=='','stage needs paid licensed job');
$job=['owner_id'=>5,'order_id'=>'SF-FIRST','item_index'=>1,'job_id'=>'KJP-'.str_repeat('A',24),
    'license_track_ids'=>['t'],'state'=>'queued','proof_sha256'=>str_repeat('a',64)];
$stored=sf_kunaki_job_enqueue_licensed($job);
verify_vinyl(sf_kunaki_job_enqueue_licensed($job)===$stored,'queue retry reuses exact reservation');
verify_vinyl(sf_vinyl_active_holds(5,[$stored])['SF-FIRST']['lines']===[4=>['t']],'only queued line consumes hold');
verify_vinyl(sf_vinyl_paid_blocker($o,1,true)==='','staged paid item passes');
$orders['SF-FIRST']['status']='refunded';
verify_vinyl(sf_vinyl_paid_blocker($o,1,true)!=='','refunded rights block production');
verify_vinyl(!sf_vinyl_active_holds(5,[]),'refunded unsubmitted hold released');
$orders['SF-FIRST']=$o;
$rid='VR-'.bin2hex(random_bytes(12));
denied_vinyl(fn()=>sf_vinyl_request_action(5,'b','request',$rid,0),'draft cannot be requested');
verify_vinyl(sf_vinyl_request_action(5,'a','review',null,0)===null,'cart and paid line never manufacture requests');
$first=sf_vinyl_request_action(5,'a','request',$rid,0);
verify_vinyl(!isset($first['user_id'])&&$first['status']==='requested','minimal request view');
denied_vinyl(fn()=>sf_vinyl_request_action(6,'a','withdraw',$rid,1),'cross-account withdrawal');
denied_vinyl(fn()=>sf_vinyl_request_action(5,'a','request',$rid,0),'duplicate request');
sf_vinyl_request_accept($rid,1);
denied_vinyl(fn()=>sf_vinyl_request_action(5,'a','withdraw',$rid,1),'stale revision');
sf_vinyl_request_action(5,'a','withdraw',$rid,2);
verify_vinyl(sf_vinyl_requests_store()[$rid]['status']==='withdrawn','owner withdrawal');
$another='VR-'.bin2hex(random_bytes(12));
sf_vinyl_request_action(5,'a','request',$another,0);
$unpaid=$o;$unpaid['payment']['status']='pending';
sf_vinyl_requests_convert($unpaid);
sf_vinyl_requests_convert(fixture_order('SF-NO-ALBUM',['items'=>[$pack,$cass,$custom]]));
verify_vinyl(sf_vinyl_requests_store()[$another]['status']==='requested','unpaid, packs, cassettes and custom do not convert album requests');
$o['payment']['paid_at']=gmdate('c');sf_vinyl_requests_convert($o);sf_vinyl_requests_convert($o);
$rec=sf_vinyl_requests_store()[$another];
verify_vinyl($rec['status']==='converted'&&$rec['revision']===2&&$rec['item_index']===1,'one paid conversion');
$items=sf_vinyl_lines($quote['items']);$rows=sf_vinyl_production_rows([],$items,'SF-FIRST');
$row=$rows[4];$row['revision']=1;$row['status']='artwork_approved';$row['updated_at']=gmdate('c');
$row['events'][]=['to'=>'artwork_approved','at'=>gmdate('c'),'item_index'=>4,'admin_id'=>88,'note'=>'private'];
$summary=sf_vinyl_production_update($rows,$row,['awaiting_artwork_review','artwork_approved'],$items);
sf_write_json(SF_ROOT.'/storage/fulfillment/vinyl-production.json',['SF-FIRST'=>$summary]);
mkdir(SF_ROOT.'/storage/orders');sf_write_json(SF_ROOT.'/storage/orders/SF-FIRST.json',$o);
$status=sf_vinyl_customer_status(5)[0];
verify_vinyl(array_column($status['lines'],'status','item_index')===[1=>'awaiting_artwork_review',4=>'artwork_approved'],'mixed production remains line-specific');
verify_vinyl(!str_contains(json_encode($status),'private')&&!sf_vinyl_customer_status(6),'no notes or other accounts');
verify_vinyl(sf_vinyl_customer_status(5,'',5,'',[$unpaid])[0]['status']==='payment_pending','pending is not artwork review');
$canvas=array_column(sf_agent_canvas_purchase_rows(['id'=>5]),'vinyl_status','purchase_id');
verify_vinyl($canvas['SF-FIRST-line-2']==='awaiting_artwork_review'&&$canvas['SF-FIRST-line-5']==='artwork_approved'&&$canvas['SF-FIRST-line-3']==='','agent item status');
echo "Connected vinyl operations $passed assertions passed\n";
