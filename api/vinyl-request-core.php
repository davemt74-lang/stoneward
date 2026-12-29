<?php
declare(strict_types=1);
require_once __DIR__.'/store-order-visibility.php';
require_once __DIR__.'/kunaki-publishing-jobs.php';
require_once __DIR__.'/fan-conversion-verified.php';

/** Durable interest is distinct from checkout, licensing and fulfillment.
 * Keep local account IDs and all order links out of the operations feed. */
function sf_vinyl_requests_store(?callable $mutate=null):array {
    $dir=SF_ROOT.'/storage/fulfillment';
    $path=$dir.'/vinyl-requests.json';
    if(!$mutate&&!is_file($path))return [];
    if(!is_dir($dir)&&!@mkdir($dir,0770,true)&&!is_dir($dir))throw new RuntimeException('Request storage unavailable.');
    if(is_link($path)||is_link($path.'.lock'))throw new RuntimeException('Request storage unavailable.');
    $lock=fopen($path.'.lock','c+');
    if(!$lock||!flock($lock,$mutate?LOCK_EX:LOCK_SH))throw new RuntimeException('Request storage is busy.');
    try{
        $rows=is_file($path)?json_decode((string)file_get_contents($path),true,24,JSON_THROW_ON_ERROR):[];
        if(!is_array($rows))throw new RuntimeException('Request log is invalid.');
        if(!$mutate)return $rows;
        $changed=$mutate($rows);
        if($changed){
            $bytes=json_encode($rows,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
            $tmp=tempnam($dir,'vinyl-');
            if(!$tmp)throw new RuntimeException('Unable to stage request.');
            try{
                if(file_put_contents($tmp,$bytes,LOCK_EX)!==strlen($bytes)||!rename($tmp,$path))
                    throw new RuntimeException('Unable to persist request.');
            }finally{if(is_file($tmp))@unlink($tmp);}
        }
    }finally{flock($lock,LOCK_UN);fclose($lock);}
    foreach($changed as $row)sf_vinyl_report_change('request',$row['id'],$row['status'],$row['revision'],$row['updated_at'],null,$row['release_id']);
    return $changed;
}
function sf_vinyl_report_change(string $kind,string $id,string $state,int $revision,string $stamp,?int $line,?string $release):void {
    try{
        if(is_file(SF_ROOT.'/api/vp3-operations.php')){
            require_once SF_ROOT.'/api/vp3-operations.php';
            sf_vp3_ops_vinyl($kind,$id,$state,(string)$revision,$stamp,$line,$release);
        }
    }catch(Throwable){error_log('Vinyl update queued for reconciliation.');}
}
function sf_vinyl_request_transition(array &$row,string $state):array {
    $row['status']=$state;
    $row['updated_at']=gmdate('c');
    $row['revision']++;
    $row['events'][]=['status'=>$state,'at'=>$row['updated_at'],'revision'=>$row['revision']];
    return $row;
}
function sf_vinyl_request_view(array $row):array {
    return array_intersect_key($row,array_flip(['id','release_id','title','status','revision','updated_at']));
}
function sf_vinyl_request_current(array $rows,int $uid,string $album):?array {
    foreach($rows as $row)if(($row['user_id']??0)===$uid&&($row['release_id']??'')===$album
        &&in_array($row['status'],['requested','accepted'],true))return $row;
    return null;
}
function sf_vinyl_request_action(int $uid,string $album,string $action,?string $requestId,int $revision): ?array {
    if($uid<1||$album===''||strlen($album)>180||!in_array($action,['review','request','withdraw'],true))
        throw new InvalidArgumentException('Select a published album.');
    $release=sf_release_map()[$album]??[];
    $public=$release&&($release['type']??'album')==='album'&&($release['state']??'published')==='published'&&($release['public_visible']??true)!==false;
    if($action==='review'){
        $current=sf_vinyl_request_current(sf_vinyl_requests_store(),$uid,$album);
        if(!$current&&!$public)throw new InvalidArgumentException('This album is unavailable.');
        return $current?sf_vinyl_request_view($current):null;
    }
    $updated=sf_vinyl_requests_store(static function(&$rows)use($action,$uid,$album,$release,$public,$requestId,$revision){
        $current=sf_vinyl_request_current($rows,$uid,$album);
        if($action==='request'){
            if(!$public)throw new InvalidArgumentException('This album is unavailable.');
            if($current)throw new DomainException('This album already has an active request. Reopen vinyl details.');
            if(!$requestId||!preg_match('/^VR-[a-f0-9]{24}$/D',$requestId)||isset($rows[$requestId]))
                throw new DomainException('This request was already processed. Reopen vinyl details.');
            $rows[$requestId]=['id'=>$requestId,'release_id'=>$album,'user_id'=>$uid,
                'title'=>mb_substr((string)($release['title']??'Album'),0,180),'created_at'=>gmdate('c'),'revision'=>0,'events'=>[]];
            return [sf_vinyl_request_transition($rows[$requestId],'requested')];
        }
        if(!$current||$current['id']!==$requestId||$current['revision']!==$revision)
            throw new DomainException('This request changed. Reopen vinyl details.');
        return [sf_vinyl_request_transition($rows[$requestId],'withdrawn')];
    });
    return sf_vinyl_request_view($updated[0]);
}
function sf_vinyl_request_accept(string $request,int $revision):array {
    $changed=sf_vinyl_requests_store(static function(&$rows)use($request,$revision){
        $r=$rows[$request]??null;
        if(!$r||$r['status']!=='requested'||$r['revision']!==$revision)
            throw new DomainException('This request has changed. Refresh the list.');
        return [sf_vinyl_request_transition($rows[$request],'accepted')];
    });
    return sf_vinyl_request_view($changed[0]);
}
/** Match only interest already on record when this exact album was paid for.
 * A replay never consumes a second request, even after the fan requests again. */
function sf_vinyl_requests_convert(array $order):void {
    try{
        $owner=(int)($order['user_id']??0);
        if($owner<1||!sf_kunaki_live_purchase_confirmed($order,true)||sf_87d_order_payment_class($order)!=='live_paid')return;
        $paid=strtotime($order['payment']['paid_at']??'')?:0;
        if(!$paid||!is_file(SF_ROOT.'/storage/fulfillment/vinyl-requests.json'))return;
        $lines=[];
        foreach($order['quote']['items']??[] as $idx=>$item)
            if(($item['type']??'')==='album_vinyl'&&($item['format']??'')==='vinyl'&&!empty($item['release_id']))$lines[$idx]=(string)$item['release_id'];
        if(!$lines)return;
        sf_vinyl_requests_store(static function(&$rows)use($owner,$lines,$order,$paid){
            $changes=[];
            foreach($rows as $row)if(($row['order_id']??null)===$order['id'])return [];
            foreach($lines as $idx=>$album){
                $current=sf_vinyl_request_current($rows,$owner,$album);
                if(!$current||strtotime($current['created_at'])>$paid)continue;
                $id=$current['id'];
                $rows[$id]['order_id']=$order['id'];$rows[$id]['item_index']=$idx;
                $changes[]=sf_vinyl_request_transition($rows[$id],'converted');
            }
            return $changes;
        });
    }catch(Throwable){error_log('Vinyl interest conversion requires reconciliation.');}
}
