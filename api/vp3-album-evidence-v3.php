<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** A verified, paid album pressing is a gross unit. A partial refund is
 * monetary only. Without a verified allocation it cannot become a unit count. */
function sf_vp3_album_line_v3(array &$cursor,array $s,array $order,string $ref,int $line,int $units):void {
    $p=$order['payment'];$currency=strtoupper((string)$p['currency']);
    $paid=(int)strtotime($p['paid_at']);
    if(!preg_match('/^[A-Z]{3}$/D',$currency)||$paid<1||$paid>time()){
        $cursor['album_ledger_error']=true;return;
    }
    $status=sf_87d_order_payment_class($order);
    if(!in_array($status,['live_paid','live_partially_refunded','live_refunded'],true)){
        $cursor['album_ledger_error']=true;return;
    }
    $entry=&$cursor['album_ledger'][$ref][$currency];
    $entry??=['gross'=>0,'net'=>0,'basis'=>''];
    $entry['gross']+=$units;
    if($status==='live_partially_refunded'||($status==='live_paid'&&!empty($p['refunded_cents'])))$entry['net']=null;
    elseif($status==='live_paid'&&$entry['net']!==null)$entry['net']+=$units;
    // Include the identities only inside the grant-keyed digest. A replacement
    // line at unchanged totals still requires rechecking its advice.
    $entry['basis']=hash_hmac('sha256',sf_vp3_music_json([$entry['basis'],$ref,$order['id'],$line,
        $currency,$units,$paid,$status,$p['refunded_cents']??0]),$s['key']);
}

function sf_vp3_album_matches_v3(array $conversions,array $sources,array $placements,array $catalog):?array {
    if(!empty($conversions['quality']['partial'])||!empty($conversions['quality']['excludedInvoices']))return null;
    $fields=['registrations'=>0,'subscriptions'=>0,'purchases'=>0];
    $counts=[];$totals=$conversions['totals'];$matched=$fields;
    foreach($conversions['rows'] as $match){
        $track=$catalog[$match['id']]??null;
        if(!$track||!sf_track_is_public($track))continue;
        $options=$placements[$match['id']]??[];
        if(!empty($track['release_id']))$options[$track['release_id']]=true;
        if(count($options)!==1)continue;
        $source=$sources[array_key_first($options)]??null;
        if(!$source)continue;
        $counts[$source]??=['source'=>$source]+$fields;
        foreach($fields as $metric=>$_){
            $counts[$source][$metric]+=$match[$metric];$matched[$metric]+=$match[$metric];
        }
    }
    if(count($counts)>32)return null;
    ksort($counts);
    $albums=array_values($counts);$unmatched=[];
    foreach($fields as $metric=>$_)$unmatched[$metric]=$totals[$metric]-$matched[$metric];
    return compact('albums','totals','matched','unmatched');
}

/** Keep each currency group together so a truncated release can never
 * imply a refund. The opaque ledger proof changes even when gross units
 * stay constant. A cursor advances only on a complete acknowledged send. */
function sf_vp3_sale_page_v1(array $s,int $until):array {
    $ledger=$s['file_totals']['album_ledger']??[];
    ksort($ledger);
    foreach($ledger as &$buckets)ksort($buckets);
    unset($buckets);
    $manifest=hash_hmac('sha256',sf_vp3_music_json([$s['grant'],$until,$s['release_set']??'',$ledger]),$s['key']);
    $pending=[];$omitted=[];
    foreach($s['releases']??[] as $row){
        if(!isset($row['album_source'])||!$row['paid'])continue;
        $buckets=$ledger[$row['ref']]??[];
        $source=$row['album_source'];
        if(array_sum(array_column($buckets,'gross'))!==$row['paid']){$omitted[$source]='unverified';continue;}
        foreach($buckets as $currency=>$bucket)$pending[$source][]=['source'=>$source,'currency'=>$currency]+$bucket;
    }
    ksort($pending);
    $cursor=$s['album_page_cursor']??'';
    $sequence=array_filter($pending,static fn($key)=>strcmp($key,$cursor)>0,ARRAY_FILTER_USE_KEY)+$pending;
    $sales=[];$atLimit=false;
    foreach($sequence as $source=>$lines){
        if(count($lines)>48||strlen(sf_vp3_music_json($lines))>8700){$omitted[$source]='oversize';continue;}
        $joined=array_merge($sales,$lines);
        if($atLimit||count($joined)>48||strlen(sf_vp3_music_json($joined))+strlen(sf_vp3_music_json($omitted))>10700){
            $atLimit=true;$omitted[$source]='limit';continue;
        }
        $sales=$joined;
    }
    // Up to 32 omission markers may need to fit beside the page. Remove
    // only entire trailing groups, leaving a clear restart point.
    while($sales&&strlen(sf_vp3_music_json([$sales,$omitted]))>10900){
        $key=end($sales)['source'];
        $sales=array_slice($sales,0,-count($pending[$key]));
        $omitted[$key]='limit';
    }
    $answer=['sales_page'=>compact('manifest','omitted')];
    if($sales)$answer['sales']=$sales;
    return $answer;
}

/** Optional extension, sent only after the receiver advertises support.
 * Pressing counts cover the same verified archive as the existing gross units.
 * Associations cover the recent settled seven-day UTC period only. */
function sf_vp3_album_snapshot_v3(array $s,int $through,array $incomplete):?array {
    $usable=array_diff($s['scopes'],$incomplete);
    if(empty($s['album_contract'])||empty($s['album_keys'])||!empty($s['request_unacked'])
        ||array_diff(['music','store'],$usable)||!array_intersect(['vinyl','audience'],$usable))return null;
    require_once __DIR__.'/vp3-catalog-mapping.php';
    $until=intdiv($through,86400)*86400-86400;
    $summary=['version'=>1,'until'=>$until];
    $sources=$placements=[];
    foreach(sf_release_rows() as $r){
        if(empty($r['id'])||!is_string($r['id'])||!($label=sf_vp3_ops_public_label($r)))continue;
        $key=sf_vp3_mapping_album_key(['releaseId'=>$r['id'],'release'=>$label]);
        if(!$key)continue;
        $sources[$r['id']]=$key;
        foreach($r['track_ids']??[] as $tid)$placements[$tid][$r['id']]=true;
    }
    if(in_array('vinyl',$usable,true)&&!empty($s['file_totals']['album_scanned'])
        &&empty($s['file_totals']['album_ledger_error'])){
        if(!empty($s['album_pages']))$summary+=sf_vp3_sale_page_v1($s,$until);
        else{
            $sales=[];
            foreach($s['releases']??[] as $row){
                if(!isset($row['album_source'])||!$row['paid'])continue;
                $buckets=$s['file_totals']['album_ledger'][$row['ref']]??[];
                if(array_sum(array_column($buckets,'gross'))!==$row['paid'])continue;
                ksort($buckets);
                foreach($buckets as $currency=>$bucket)$sales[]=['source'=>$row['album_source'],'currency'=>$currency]+$bucket;
            }
            if($sales&&count($sales)<=48)$summary['sales']=$sales;
        }
    }
    // The attribution reader may look back seven more days for a permitted
    // account listen. Withhold the entire measure outside verified coverage.
    $since=max((int)($s['approved_at']??PHP_INT_MAX),(int)$s['since']);
    foreach(['music','audience','store'] as $scope)$since=max($since,(int)($s['scope_since'][$scope]??0));
    if(in_array('audience',$usable,true)&&$since<=$until-1209600
        &&($s['file_totals']['offset']??0)<=300&&sf_migration_table_exists('listening_referrals')){
        try{
            require_once __DIR__.'/music-conversions.php';
            $report=sf_music_conversions($until-604800,$until-1);
            $out=sf_vp3_album_matches_v3($report,$sources,$placements,sf_track_map());
            if($out)$summary['attribution']=$out;
        }catch(Throwable){/* An unavailable attribution reader cannot block operational reporting. */}
    }
    if(count($summary)<=2)return null;
    if(strlen(sf_vp3_music_json($summary))>11500)unset($summary['attribution']);
    return count($summary)>2&&strlen(sf_vp3_music_json($summary))<=11500?$summary:null;
}

/** Persist an identity, never a second outbox. Exact retries use the same
 * sequence and timestamp. Changed evidence always starts a new snapshot. */
function sf_vp3_album_prepare_v3(array &$s,array &$request):void {
    $shadow=$request;
    unset($shadow['seq'],$shadow['through']);
    $worker=$shadow['metrics']['worker_at']??null;
    if($worker!==null)$shadow['metrics']['worker_at']=0;
    $hash=hash('sha256',sf_vp3_music_json($shadow));
    $last=$s['album_retry']??[];
    if(($last['hash']??'')===$hash&&($last['seq']??0)===$request['seq']-1
        &&$last['at']<=$request['through']&&$last['at']>=$request['through']-300){
        $s['seq']=$request['seq']=$last['seq'];$request['through']=$last['at'];
        if($worker!==null)$worker=$request['metrics']['worker_at']=$last['worker'];
    }
    $s['album_retry']=['worker'=>$worker,'hash'=>$hash,'seq'=>$request['seq'],'at'=>$request['through']];
}

function sf_vp3_album_send_v3(array &$s,array $request,callable $send):array {
    try{return $send($request);}
    catch(SfVp3MusicException $error){
        // A rolled-back receiver rejects the field BEFORE processing events.
        // Reuse the same batch, event identities and sequence for its v2 retry.
        if(!isset($request['album_v3'])||$error->publicCode!=='album_contract_unavailable')throw $error;
        unset($request['album_v3'],$s['album_contract'],$s['album_retry'],$s['album_pages'],$s['album_page_cursor']);
        return $send($request);
    }
}
