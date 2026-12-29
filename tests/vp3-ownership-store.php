<?php
declare(strict_types=1);

use VP3\Ownership\Policy;

if(PHP_SAPI!=='cli')exit;
define('SF_ROOT',sys_get_temp_dir().'/stoneward-ownership-'.bin2hex(random_bytes(8)));
mkdir(SF_ROOT,0700);
register_shutdown_function(static function():void{
    $rows=new RecursiveIteratorIterator(new RecursiveDirectoryIterator(SF_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($rows as $row){
        if($row->isLink()||!$row->isDir())unlink($row->getPathname());
        else rmdir($row->getPathname());
    }
    rmdir(SF_ROOT);
});
mkdir(SF_ROOT.'/config',0700);
file_put_contents(SF_ROOT.'/config/database.php',"<?php return ['driver'=>'sqlite','path'=>':memory:'];");
file_put_contents(SF_ROOT.'/config/store.php',"<?php return ['mode'=>'test','currency'=>'USD','shipping_flat_cents'=>100];");
$base=dirname(__DIR__).'/api/';
foreach(['bootstrap','vp3-connect-tools','store-payments','customer-commerce-view','fan-owned-music-core','kunaki-publishing-jobs'] as $name)
    require_once $base.$name.'.php';

$count=0;
function editionCheck(bool $ok,string $name):void{
    global $count;
    if(!$ok)throw new RuntimeException('FAIL '.$name);
    $count++;
}
function editionDenied(callable $f,string $code):void{
    try{$f();}
    catch(SfVp3MusicException $error){editionCheck($error->publicCode===$code,$code);return;}
    catch(InvalidArgumentException $error){editionCheck(str_contains($error->getMessage(),$code),$code);return;}
    throw new RuntimeException('Expected rejection '.$code);
}

$album=['type'=>'release','release_id'=>'first'];
$gift=['type'=>Policy::ITEM,'track_id'=>'legacy','label'=>'SECRET title','recipient'=>'SECRET listener',
    'claim'=>'SECRET handoff','vp3_unit_id'=>'SECRET unit','price_cents'=>500];
foreach([$gift,['type'=>'VP3-Edition'],['format'=>'.vp3']+$album,['kind'=>'protected_vp3']+$album,
    ['type'=>'track','track_id'=>'legacy','vp3_edition_id'=>null],['type'=>'album_vinyl','delivery'=>'VP3 album']] as $reserved){
    $cart=[$album,$reserved];
    // No catalog exists yet. Blocking these must not depend on prices, account or availability.
    $quote=sf_quote($cart,'',11);
    editionCheck(!$quote['ok']&&$quote['items']===[]&&str_contains($quote['errors'][0],'.vp3'),'reserved mixed quote');
    $quote=['items'=>$cart,'total_cents'=>1000,'currency'=>'USD','physical'=>true];
    editionDenied(fn()=>sf_store_stripe_create_order(null,[],$quote,'guest-order-attempt-1',''),'.vp3');
    editionDenied(fn()=>sf_store_stripe_checkout_start(['quote'=>$quote]),'.vp3');
    editionDenied(fn()=>sf_store_stripe_session_fields(['quote'=>$quote]),'.vp3');
    editionDenied(fn()=>sf_store_stripe_replay_order(['quote'=>$quote]),'.vp3');
    editionDenied(fn()=>sf_build_pod_handoffs('SF-GIFT',$quote,[]),'.vp3');
}
editionCheck(!is_dir(SF_ROOT.'/storage'),'reject before persistence or charge');

$track=['id'=>'legacy','title'=>'A','price'=>2,'audio'=>'legacy.mp3','private_master_audio'=>'api/media.php?id=M1234567890ABCDEF1234'];
$other=['id'=>'second','title'=>'B','audio'=>'legacy.wav','vp3_hosted'=>['recording_id'=>'SECRET recording']]+$track;
$stream=['id'=>'import','title'=>'C','audio_source'=>['kind'=>'vp3']]+$track;
sf_write_json(SF_ROOT.'/data/catalog.json',[$track,$other,$stream]);
sf_write_json(SF_ROOT.'/data/releases.json',[['id'=>'first','type'=>'album','title'=>'Album','public_visible'=>true,
    'state'=>'published','purchasable'=>true,'digital_price'=>3.5,'track_ids'=>['legacy','second']]]);
$quote=sf_quote([$album]);
editionCheck($quote['ok']&&$quote['total_cents']===350&&($quote['items'][0]['vinyl_print_licenses_included_per_song']??0)===1,'legacy release terms');
editionCheck(!sf_quote([['type'=>'track','track_id'=>'import']])['ok'],'imported streams stay stream-only');
editionCheck(sf_quote([['type'=>'track','track_id'=>'second']])['ok'],'retained originals keep independent digital purchase path');
sf_db()->exec('CREATE TABLE users(id INTEGER PRIMARY KEY)');
sf_db()->exec('INSERT INTO users VALUES(11),(12)');
$payment=['status'=>'paid','livemode'=>true,'provider'=>'stripe','payment_intent'=>'pi_fixture','postpayment_done'=>['library'=>true]];
$order=['id'=>'SF-MIX','user_id'=>11,'created_at'=>gmdate('c'),'customer'=>['email'=>'shared@example.org','shipping'=>['line1'=>'SECRET destination']],
    'payment'=>$payment,'status'=>'paid','quote'=>$quote,'timeline'=>[['label'=>'SECRET recipient']]];
$old=$order;
$old['id']='SF-OLD';
$old['quote']['items'][]=['type'=>'vinyl_license_pack','track_id'=>'legacy','licenses'=>2];
sf_account_library_add_order(11,$old);
$before=sf_account_library(11);
$balance=sf_vinyl_license_grants(11,$before,['SF-OLD'=>$old]);
editionCheck($balance['legacy']===3&&$balance['second']===1,'existing paid album and independent print pack');
$owned=sf_homeserver_owned_tracks(11,$before,['SF-OLD'=>$old],sf_track_map());
editionCheck(array_column($owned,'id')===['legacy','second'],'existing library and hosted listing');
editionCheck(sf_fan_owned_download_reference(11,'legacy',$owned,sf_track_map())===$track['private_master_audio'],'original download resolves unchanged');

// An old Library key for the same release cannot make a protected line grant downloads or print credit.
$reserved=$order;
$reserved['id']='SF-OLD';
$reserved['quote']['items'][0]['format']='.vp3';
editionCheck(sf_vinyl_license_grants(11,$before,['SF-OLD'=>$reserved])===[],'no matching legacy print credits on protected lines');
editionCheck(sf_homeserver_owned_tracks(11,$before,['SF-OLD'=>$reserved],sf_track_map())===[],'no matching legacy downloads on protected lines');
$reserved['quote']['items']=[['type'=>'album_vinyl','format'=>'vinyl','vp3_unit_id'=>'unit',
    'builder'=>['sides'=>['A'=>['tracks'=>[['id'=>'legacy']]]]]]];
try{
    sf_kunaki_publishing_track_ids($reserved,0);
    throw new LogicException('Protected edition accepted for vinyl printing.');
}catch(RuntimeException $error){editionCheck($error->getMessage()==='Purchased vinyl item not found.','no printing via stored aliases');}

$giftOnly=['id'=>'SF-GIFT','quote'=>['items'=>[$gift]]]+$order;
sf_account_library_add_order(11,$giftOnly);
editionCheck(sf_account_library(11)===$before,'no buyer grant for gift');
$orders=['SF-OLD'=>$old,'SF-GIFT'=>$giftOnly];
editionCheck(sf_vinyl_license_grants(11,$before,$orders)===$balance,'no extra print credits');
editionCheck(sf_homeserver_owned_tracks(11,$before,$orders,sf_track_map())===$owned,'no extra download or stream claim');
$order['quote']['items'][]=$gift;
sf_account_library_add_order(12,['user_id'=>12]+$order);
$mixed=sf_account_library(12);
editionCheck(count($mixed)===3&&!str_contains(json_encode($mixed),'SECRET'),'unrelated paid album keeps its own grants');
$guest=['id'=>'SF-GUEST','user_id'=>null]+$order;
$payer=['id'=>11,'email'=>'shared@example.org'];
$next=['id'=>12]+$payer;
foreach([$order,$guest] as $record)sf_write_json(SF_ROOT.'/storage/orders/'.$record['id'].'.json',$record);
$late=['metadata'=>['stonefellow_order_id'=>$order['id']],'mode'=>'payment','payment_status'=>'paid',
    'livemode'=>true,'currency'=>'usd','amount_total'=>$order['quote']['total_cents'],'payment_intent'=>'pi_fixture'];
$beforeCallback=sf_read_order($order['id']);
foreach(['checkout.session.completed','checkout.session.expired'] as $type){
    editionDenied(fn()=>sf_store_stripe_webhook_event($late,$type),'.vp3');
    editionCheck(sf_read_order($order['id'])===$beforeCallback,'delayed event keeps held order unchanged');
}
editionCheck(!sf_customer_commerce_owns($guest,$next)&&!sf_customer_commerce_owns($order,$next),'same email after relink cannot resolve protected order');
editionCheck(sf_customer_commerce_owns(['user_id'=>null]+$old,$next),'legacy guest invoice matching preserved');
$receipt=sf_customer_commerce_order($order,$payer);
editionCheck($receipt['id']===$order['id']&&!str_contains(json_encode($receipt),'SECRET'),'payer receipt excludes private material');
$exports=sf_privacy_orders_for_user(11,$payer['email']);
editionCheck(count($exports)===1&&!str_contains(json_encode($exports),'SECRET'),'export keeps billing only');
editionCheck(sf_privacy_orders_for_user(12,$next['email'])===[],'no guest export by email');

$inventory=static fn($args=[],$actor=1)=>sf_vp3_tools_dispatch(['action'=>'edition_inventory']+$args,$actor,[]);
editionDenied(fn()=>$inventory([],0),'forbidden');
editionDenied(fn()=>$inventory(['grant'=>'seller']),'invalid_request');
editionDenied(fn()=>$inventory(['order_id'=>'SF-NONE']),'order_unavailable');
$files=glob(SF_ROOT.'/storage/orders/*.json');
$hashes=array_map('hash_file',array_fill(0,count($files),'sha256'),$files);
$report=$inventory(['order_id'=>'SF-MIX']);
editionCheck($report['catalog']===['local'=>1,'local_vp3_hosted'=>1,'imported_stream_only'=>1,
    'private_master_reference'=>2,'digital_sale_disabled'=>0,'requires_review'=>0],'inventory separates hosted, native and connected streams');
editionCheck($report['order']['lines']['digital']===1&&$report['order']['lines']['protected']===1
    &&$report['order']['requires_review']===true&&$inventory(['order_id'=>'SF-GUEST'])['order']['guest']===true,'review protected orders separately');
editionCheck(!str_contains(json_encode($report),'SECRET')&&!str_contains(json_encode($report),'shared@example.org'),'count-only admin response');
editionCheck($hashes===array_map('hash_file',array_fill(0,count($files),'sha256'),$files),'inspection preserves order snapshots');
sf_write_json(SF_ROOT.'/storage/orders/SF-OLD.json',$old);
$liveReport=$inventory(['order_id'=>'SF-OLD']);
editionCheck(!$liveReport['order']['requires_review']&&$liveReport['order']['lines']['print_credits']===1,'legacy purchase evidence');
$simulation=$old;
$simulation['payment']['livemode']=false;
sf_write_json(SF_ROOT.'/storage/orders/SF-OLD.json',$simulation);
editionCheck($inventory(['order_id'=>'SF-OLD'])['order']['requires_review'],'simulated order requires review');

$c=['state'=>'ready','security'=>'https','installation_id'=>'i','site_id'=>'s','origin'=>'https://store.example',
    'workspace_id'=>42,'site_revision'=>3,'environment'=>'production'];
$status=['installation_id'=>'i','site'=>['revision'=>3,'domain_verified'=>true,'verified_ms'=>1234]+$c,'enabled'=>true,
    'edition_policy'=>['draft_enabled'=>true,'domain_verified'=>true,'publishing_enabled'=>true,'rehearsal_enabled'=>true,
        'manufacturing_enabled'=>true,'sales_enabled'=>true,'issuance_enabled'=>true,'private'=>'SECRET']+Policy::availability()];
$view=sf_vp3_edition_policy($c,$status);
editionCheck(!$view['sales_enabled']&&!$view['manufacturing_enabled']&&!$view['issuance_enabled']&&$view['rehearsal_enabled']
    &&!str_contains(json_encode($view),'SECRET'),'explicit projection, no remote commercial overrides');
foreach(['site_revision','installation_id','site_id','workspace_id','origin','environment'] as $field){
    $wrong=sf_vp3_edition_policy([$field=>'changed']+$c,$status);
    editionCheck(!$wrong['draft_enabled']&&!$wrong['domain_verified']&&!$wrong['publishing_enabled']&&!$wrong['rehearsal_enabled'],'stale '.$field);
}
editionCheck(!sf_vp3_edition_policy(['security'=>'standard']+$c,$status)['rehearsal_enabled'],'no Standard rehearsal escalation');
editionCheck(!sf_vp3_edition_policy(['security'=>'unknown']+$c,$status)['rehearsal_enabled'],'unknown connection stays unverified');
echo "PASS Stoneward protected editions: $count checks (isolated SQLite, simulated orders, no provider requests)\n";
