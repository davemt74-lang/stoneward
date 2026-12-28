<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/**
 * The operations grant is local to one artist connection and has no listener
 * credentials. Source writes only append private, typed observations. Delivery
 * happens on a separate worker and never while holding a checkout transaction.
 */
const SF_VP3_OPS_DATASETS=['health','music','audience','store','vinyl'];
const SF_VP3_OPS_TYPES=[
    'audience'=>['signup','verified','trial','canceled','paid_activation','resumed'],
    'store'=>['purchase','refund','invoice','shipment','item_track','item_album','item_merch','item_license','item_cassette','item_other'],
    'vinyl'=>['vinyl_request','vinyl_withdrawn','vinyl_accepted','vinyl_converted','vinyl_album','vinyl_custom',
        'artwork_approved','in_production','quality_check','production_complete','vinyl_blocked']
];
function sf_vp3_ops_path():string {return SF_ROOT.'/storage/vp3-music/operations.json';}

function sf_vp3_ops_read():?array {
    $path=sf_vp3_ops_path();
    if(is_link(dirname($path))||is_link($path))throw new RuntimeException('Unsafe operations storage.');
    if(!is_file($path))return null;
    $s=json_decode((string)file_get_contents($path),true,16,JSON_THROW_ON_ERROR);
    if(!is_array($s)||!is_array($s['scopes']??null)||array_diff($s['scopes'],SF_VP3_OPS_DATASETS)
        ||!is_int($s['seq']??null)||!is_int($s['since']??null)||!preg_match('/^[a-f0-9]{32}$/D',$s['grant']??'')
        ||!preg_match('/^[a-f0-9]{32}$/D',$s['instance']??'')||!preg_match('/^[a-f0-9]{64}$/D',$s['key']??''))
        throw new RuntimeException('Review operations storage.');
    return $s;
}

// Run once on explicit consent. Never invoke DDL from a registration or payment.
function sf_vp3_ops_install():void {
    $pdo=sf_db();
    if($pdo->inTransaction())throw new RuntimeException('Setup must run separately.');
    $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $extra=$mysql?', INDEX sw_vp3_ops_pending(grant_id,delivered,occurred,event_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':')';
    $pdo->exec("CREATE TABLE IF NOT EXISTS sw_vp3_ops_v1(
        event_id CHAR(64) PRIMARY KEY, grant_id CHAR(32) NOT NULL,
        dataset VARCHAR(16) NOT NULL, occurred BIGINT NOT NULL, delivered BIGINT NOT NULL,
        observation TEXT NOT NULL".$extra);
    if(!$mysql)$pdo->exec('CREATE INDEX IF NOT EXISTS sw_vp3_ops_pending ON sw_vp3_ops_v1(grant_id,delivered,occurred,event_id)');
}

function sf_vp3_ops_public_label(array $release):?string {
    if(($release['state']??'published')!=='published'||empty($release['public_visible']))return null;
    $label=trim(preg_replace('/[\p{Cc}\p{Cf}<>]+/u',' ',(string)($release['title']??''))??'');
    return $label!==''&&preg_match('/^.{1,120}$/uD',$label)?$label:null;
}

/** Source keys never cross the site boundary. Replaying a saved order or
 * checkpoint generates exactly the original event identity for this grant. */
function sf_vp3_ops_record(array $s,string $type,string $source,int $at,?int $amount=null,?string $currency=null,?string $album=null):void {
    $scope=null;
    foreach(SF_VP3_OPS_TYPES as $key=>$types)if(in_array($type,$types,true))$scope=$key;
    if(!$scope||!in_array($scope,$s['scopes'],true)||!$s['enabled']||$at<($s['scope_since'][$scope]??$s['since']))return;
    if($source===''||$at>time()+300)throw new RuntimeException('Invalid source.');
    $ref=hash_hmac('sha256',$source,$s['key']);
    $id=hash('sha256',$s['grant'].'|'.$type.'|'.$ref);
    $row=['id'=>$id,'at'=>$at,'type'=>$type,'ref'=>$ref];
    if(in_array($type,['purchase','refund','invoice'],true)){
        if(!preg_match('/^[A-Z]{3}$/D',$currency??'')||$amount===null||$amount<=0)throw new RuntimeException('Invalid amount.');
        $row+=['amount'=>$amount,'currency'=>$currency];
    }
    if($scope==='vinyl'&&$album!==null&&$album!==''&&function_exists('sf_release_rows')){
        // Never use order text, artwork URLs, custom titles or customer notes.
        foreach(sf_release_rows() as $r){
            if(($r['id']??null)!==$album)continue;
            $label=sf_vp3_ops_public_label($r);
            if($label!==null)$row['label']=$label;
            break;
        }
    }
    $db=sf_db();
    $sql='INSERT INTO sw_vp3_ops_v1 (event_id,grant_id,dataset,occurred,delivered,observation) VALUES (?,?,?,?,0,?)';
    $sql.=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ON DUPLICATE KEY UPDATE event_id=event_id':' ON CONFLICT(event_id) DO NOTHING';
    $db->prepare($sql)->execute([$id,$s['grant'],$scope,$at,json_encode($row,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
}

/** An unavailable outbox cannot fail a customer request. Mark lost coverage
 * separately so a failure is never reported as a quiet sales period. */
function sf_vp3_ops_capture(callable $append):void {
    try{
        $s=sf_vp3_ops_read();
        if($s&&$s['enabled']&&in_array($s['access'],['active','pending'],true))$append($s);
    }catch(Throwable){
        $path=sf_vp3_ops_path().'.gap';
        if(!is_link(dirname($path))&&!is_link($path))@touch($path);
        error_log('Stoneward operations capture incomplete. Reconcile the saved source.');
    }
}
function sf_vp3_ops_vinyl_record(array $s,string $kind,string $source,string $status,string $revision,string $when,?int $line,?string $album):void {
    if($kind==='request'){
        $type=['requested'=>'vinyl_request','accepted'=>'vinyl_accepted','converted'=>'vinyl_converted','withdrawn'=>'vinyl_withdrawn'][$status]??null;
    }else{
        $type=in_array($status,['artwork_approved','in_production','quality_check','production_complete','vinyl_blocked'],true)?$status:null;
    }
    if($type)sf_vp3_ops_record($s,$type,"$source|$line|$revision",(int)strtotime($when),null,null,$album);
}
function sf_vp3_ops_vinyl(string $kind,string $source,string $status,string $revision,string $when,?int $line=null,?string $album=null):void {
    sf_vp3_ops_capture(static fn($s)=>sf_vp3_ops_vinyl_record($s,$kind,$source,$status,$revision,$when,$line,$album));
}

/** Project only verified transitions. Never serialize any source payment data. */
function sf_vp3_ops_order(array $s,array $order):bool {
    require_once __DIR__.'/fan-conversion-verified.php';
    if(!in_array(sf_87d_order_payment_class($order),['live_paid','live_partially_refunded','live_refunded'],true))return false;
    $id=$order['id'];$p=$order['payment'];$currency=strtoupper((string)$p['currency']);$at=(int)strtotime($p['paid_at']);
    sf_vp3_ops_record($s,'purchase',$id,$at,(int)$p['amount_cents'],$currency);
    foreach($order['quote']['items']??[] as $i=>$item){
        $kind=match($item['type']??''){
            'track'=>'item_track','release'=>'item_album','merch'=>'item_merch',
            'vinyl_license_pack','album_vinyl_license_pack'=>'item_license','album_vinyl'=>'vinyl_album',
            'custom_media'=>match($item['format']??'vinyl'){'vinyl'=>'vinyl_custom','cassette'=>'item_cassette',default=>'item_other'},
            default=>'item_other'
        };
        sf_vp3_ops_record($s,$kind,$id.'|'.$i,$at,null,null,$item['release_id']??null);
    }
    foreach($p['refund_requests']??[] as $key=>$r){
        if(($r['status']??null)!=='succeeded')continue;
        sf_vp3_ops_record($s,'refund',$id.'|'.$key,(int)strtotime($r['updated_at']),(int)$r['amount_cents'],$currency);
    }
    foreach($order['timeline']??[] as $event){
        if(($event['type']??'')==='fulfillment'&&($event['status']??'')==='shipped'){
            sf_vp3_ops_record($s,'shipment',$id,(int)strtotime($event['created_at']));
            break;
        }
    }
    return true;
}
