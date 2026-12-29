<?php
declare(strict_types=1);
require_once __DIR__.'/store-order-visibility.php';
require_once __DIR__.'/kunaki-media-transfer.php';

final class SfVinylCheckoutException extends DomainException {}

/** Pricing, display text and public product identity only. Internal builders
 * hold production references even in a partially invalid quote. */
function sf_vinyl_public_quote(array $quote):array {
    $out=array_intersect_key($quote,array_flip(['ok','errors','currency','subtotal_cents','campaign_discount_cents',
        'member_discount_cents','discount_cents','campaign_code','shipping_cents','tax_cents','total_cents','physical']));
    $out['items']=[];
    foreach($quote['items']??[] as $row)$out['items'][]=array_intersect_key($row,array_flip([
        'label','type','price_cents','quantity','track_id','release_id','format','licenses','physical',
        'module_id','product_id','variant_id','digital_access_granted','vinyl_print_licenses_included',
        'vinyl_print_licenses_included_per_song','edition_id','sku','unit_price_cents']));
    return $out;
}
function sf_vinyl_automatic(array $config):bool {
    return ($config['mode']??'')==='production'
        &&in_array($config['pod_provider']??'file_handoff',['kunaki','kunaki_worker','kunaki_auto'],true);
}
require_once __DIR__.'/vinyl-lines.php';
/** Credit reservations and manufacturing jobs share the Kunaki queue mutex.
 * Until the matching job exists, subtract each outstanding physical line
 * from other checkout attempts. A failed/expired payment releases it.
 * No external call takes place under the queue lock. */
function sf_vinyl_hold_path(int $uid):string {
    return dirname(sf_kunaki_queue_path()).'/vinyl-holds-'.$uid.'.json';
}
function sf_vinyl_active_holds(int $uid,array $jobs):array {
    $path=sf_vinyl_hold_path($uid);
    if(!is_file($path))return [];
    $holds=json_decode((string)file_get_contents($path),true,12,JSON_THROW_ON_ERROR);
    if(!is_array($holds))throw new RuntimeException('Unable to confirm vinyl reservations.');
    foreach($holds as $id=>$hold){
        $o=sf_read_order($id);
        if((!$o&&$hold['at']<time()-600&&!file_exists(SF_ROOT.'/storage/orders/'.$id.'.json'))
          ||in_array($o['payment']['status']??'',['failed','refunded','canceled','cancelled','expired'],true)
          ||in_array($o['status']??'',['canceled','cancelled','refunded'],true))unset($holds[$id]);
    }
    foreach($jobs as $job){
        $id=$job['order_id']??'';
        if(!isset($holds[$id])||(int)($job['owner_id']??0)!==$uid)continue;
        unset($holds[$id]['lines'][$job['item_index']]);
        if(empty($holds[$id]['lines']))unset($holds[$id]);
    }
    return $holds;
}
function sf_vinyl_with_holds(array $balances,array $holds,string $ownOrder='',int $ownIndex=-1):array {
    foreach($holds as $order=>$hold)foreach($hold['lines'] as $idx=>$ids){
        if($order===$ownOrder&&($ownIndex===-1||$idx===$ownIndex))continue;
        foreach($ids as $track){
            $balances[$track]??=['granted'=>0,'reserved_or_used'=>0,'available'=>0];
            $balances[$track]['reserved_or_used']++;
            $balances[$track]['available']=max(0,$balances[$track]['available']-1);
        }
    }
    return $balances;
}
/** Calculate checkout rights without manufacturing an account grant or a paid order.
 * Track and release purchases contribute ownership plus one credit per track.
 * Credit packs alone can never authorize an unowned song. */
function sf_vinyl_preflight_rights(int $uid,array $quote,array $library,array $orders,array $jobs,array $holds,string $orderId):array {
    if($uid<1)throw new SfVinylCheckoutException('Sign in before ordering a vinyl pressing.');
    $items=$quote['items'];$owners=[];$credits=[];$required=[];$lines=[];
    $ids=static fn($r)=>isset($r['track_id'])?[$r['track_id']]:($r['track_ids']??[]);
    foreach($library as $grant){
        $type=$grant['item_type']??'';
        if(!in_array($type,['track','release'],true))continue;
        $order=$orders[$grant['source_order_id']]??null;
        if(!$order||(int)$order['user_id']!==$uid||!sf_kunaki_live_purchase_confirmed($order))continue;
        foreach($order['quote']['items'] as $r)
            if($r['type']===$type&&($r['track_id']??$r['release_id']??null)===$grant['item_key'])
                foreach($ids($r) as $tid)$owners[$tid]=true;
    }
    foreach($items as $r){
        $digital=in_array($r['type'],['track','release'],true);
        if(!$digital&&!in_array($r['type'],['vinyl_license_pack','album_vinyl_license_pack'],true))continue;
        foreach($ids($r) as $tid){
            if($digital)$owners[$tid]=true;
            $credits[$tid]=($credits[$tid]??0)+($digital?1:(int)$r['licenses']);
        }
    }
    $balances=sf_vinyl_with_holds(sf_vinyl_license_balances($uid,$library,$orders,$jobs),$holds,$orderId);
    foreach(sf_vinyl_lines($items) as $idx=>$r){
        $lines[$idx]=sf_kunaki_publishing_track_ids(['id'=>$orderId,'quote'=>$quote],$idx);
        foreach($lines[$idx] as $tid){
            if(empty($owners[$tid]))throw new SfVinylCheckoutException('Each vinyl song needs a paid digital copy. Add the album or missing songs to this cart.');
            $required[$tid]=($required[$tid]??0)+1;
            $b=$balances[$tid]??[];
            if(($b['granted']??0)+($credits[$tid]??0)<$required[$tid]+($b['reserved_or_used']??0))
                throw new SfVinylCheckoutException('Each pressing needs a print credit per song. Add licenses or check your pending orders.');
        }
    }
    return $lines;
}
function sf_vinyl_reserve_checkout(int $uid,array $quote,string $orderId):void {
    $lines=sf_vinyl_lines($quote['items']??[]);
    if(!$lines||!sf_vinyl_automatic(sf_store_config()))return;
    if($uid<1)throw new SfVinylCheckoutException('Sign in before ordering a vinyl pressing.');
    if(sf_read_order($orderId))return; // Existing attempt uses the server's owner and quote replay checks.
    sf_vinyl_validate_production_assets($lines);
    $library=sf_account_library($uid);$orders=[];
    foreach($library as $grant){
        $id=$grant['source_order_id']??'';
        if($id!==''&&!array_key_exists($id,$orders))$orders[$id]=sf_read_order($id);
    }
    sf_kunaki_queue_operation(static function(&$jobs)use($uid,$orderId,$quote,$library,$orders){
        $holds=sf_vinyl_active_holds($uid,$jobs);
        $hash=hash('sha256',json_encode($quote,JSON_THROW_ON_ERROR));
        if(isset($holds[$orderId])&&!hash_equals($holds[$orderId]['quote'],$hash))
            throw new SfVinylCheckoutException('Your cart changed. Start a new checkout.');
        $lines=sf_vinyl_preflight_rights($uid,$quote,$library,$orders,$jobs,$holds,$orderId);
        $holds[$orderId]=['quote'=>$hash,'at'=>time(),'lines'=>$lines];
        sf_write_json(sf_vinyl_hold_path($uid),$holds);
        return [true,false];
    });
}
/** Metadata only. A paid pressing must still refer to the selected
 * production master. Reporting never opens or validates the actual files. */
function sf_vinyl_production_references_match(array $line,array $catalog):bool {
    $builder=$line['builder']??[];
    if(empty($builder['coverFront'])||empty($builder['coverBack']))return false;
    $found=false;
    foreach(['A','B'] as $side)foreach($builder['sides'][$side]['tracks']??[] as $track){
        $r=$catalog[$track['id']??'']??null;
        if(!is_array($r)||empty($track['audio_master'])||$track['audio_master']!==sf_kunaki_production_master($r))return false;
        $found=true;
    }
    return $found;
}

function sf_vinyl_validate_production_assets(array $lines):void {
    try{
        // Metadata, type, size and availability checks only. The worker still
        // verifies the exact physical media independently at production time.
        $catalog=sf_track_map();
        foreach($lines as $line){
            if(!sf_vinyl_production_references_match($line,$catalog))throw new RuntimeException('Unavailable');
            $builder=$line['builder'];$size=0;
            foreach(['A','B'] as $side)foreach($builder['sides'][$side]['tracks']??[] as $track){
                $size+=sf_kunaki_media_descriptor($track['audio_master'],'audio')['size_bytes'];
            }
            foreach(['front'=>'coverFront','back'=>'coverBack'] as $role=>$key)
                $size+=sf_kunaki_media_descriptor((string)$builder[$key],$role)['size_bytes'];
            if($size>SF_KUNAKI_MEDIA_MAX_TOTAL)throw new RuntimeException('Over limit');
        }
    }catch(Throwable){throw new SfVinylCheckoutException('A vinyl master or cover is unavailable for automatic production. Please contact the store before checking out.');}
}
/** Re-evaluate paid rights before automatic processing, including catalog
 * changes and refunds after checkout. Never send rights details to VP3. */
function sf_vinyl_paid_blocker(array $order,int $index,bool $requireJob=false):string {
    $uid=(int)($order['user_id']??0);
    if(!sf_kunaki_live_purchase_confirmed($order,true)||$uid<1)return 'Live payment, account and POD confirmation required.';
    try{
        sf_vinyl_validate_production_assets([$order['quote']['items'][$index]]);
        $tracks=sf_kunaki_publishing_verified_tracks($order,$index);
        $library=sf_account_library($uid);$orders=[];
        foreach($library as $grant){
            $src=$grant['source_order_id']??'';
            if($src!==''&&!array_key_exists($src,$orders))$orders[$src]=sf_read_order($src);
        }
        return sf_kunaki_queue_operation(static function(&$jobs)use($uid,$order,$index,$tracks,$library,$orders,$requireJob){
            foreach($jobs as $job){
                if(($job['order_id']??null)!==$order['id']||($job['item_index']??null)!==$index)continue;
                if(($job['state']??'')==='canceled_unsubmitted'||!sf_vinyl_worker_job_allowed($job,$jobs))
                    return ['The licensed publishing job requires review.',false];
                return ['',false];
            }
            $balance=sf_vinyl_license_balances($uid,$library,$orders,$jobs);
            $balance=sf_vinyl_with_holds($balance,sf_vinyl_active_holds($uid,$jobs),$order['id'],$index);
            sf_vinyl_license_assert_available(array_column($tracks,'track_id'),$balance);
            return [$requireJob?'Queue this licensed item before advancing to production.':'',false];
        });
    }catch(SfVinylCheckoutException $e){return $e->getMessage();}
    catch(Throwable){return 'Review paid song ownership and available print credits for this pressing.';}
}
