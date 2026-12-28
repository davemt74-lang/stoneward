<?php
declare(strict_types=1);
require_once __DIR__.'/vinyl-lines.php';
require_once __DIR__.'/store-order-visibility.php';
// Read-only, owner-scoped production status shared by account API and customer Agent.
function sf_vinyl_customer_status(int $userId, string $userEmail='', int $limit=5, string $onlyOrderId='', ?iterable $orders=null): array {
    if($userId<1)return [];
    $directory=SF_ROOT.'/storage/orders';
    $stateFile=SF_ROOT.'/storage/fulfillment/vinyl-production.json';
    $records=[];
    if(is_file($stateFile)){
        $decoded=json_decode((string)file_get_contents($stateFile),true);
        if(is_array($decoded))$records=$decoded;
    }
    $email=strtolower(trim($userEmail));
    $result=[];
    if($onlyOrderId!==''&&!preg_match('/^SF-[A-Z0-9-]+$/',$onlyOrderId))return [];
    if($orders===null){
        $orders=(static function() use ($directory,$onlyOrderId): Generator {
            $files=$onlyOrderId!==''?[$directory.'/'.$onlyOrderId.'.json']:(glob($directory.'/*.json')?:[]);
            foreach($files as $file){
                if(!is_file($file))continue;
                $order=json_decode((string)file_get_contents($file),true);
                if(is_array($order))yield $order;
            }
        })();
    }
    foreach($orders as $order){
        if($onlyOrderId!==''&&($order['id']??'')!==$onlyOrderId)continue;
        $owner=(int)($order['user_id']??0);
        if($owner!==$userId && !($owner===0 && $email!=='' && $email===strtolower((string)($order['customer']['email']??''))))continue;
        $id=(string)($order['id']??'');
        if($id===''||!preg_match('/^SF-[A-Z0-9-]+$/',$id))continue;
        $quote=(array)($order['quote']??[]);
        $items=sf_vinyl_lines((array)($quote['items']??[]));
        if(!$items||!sf_store_customer_order_visible($order))continue;
        $record=is_array($records[$id]??null)?$records[$id]:[];
        $override=sf_vinyl_payment_override($order);
        $lines=[];$hasCustom=false;$blocked=false;
        foreach(sf_vinyl_production_rows($record,$items,$id) as $n=>$row){
            $hasCustom=$hasCustom||$items[$n]['type']==='custom_media';
            $blocked=$blocked||!empty($row['blocker']);
            $lines[]=['item_index'=>$n,'type'=>$items[$n]['type'],'label'=>sf_vinyl_line_label($items[$n]),
                'status'=>$override?:(!empty($row['blocker'])?'paid_production_blocked':$row['status']),'updated_at'=>$row['updated_at']??$order['created_at']??''];
        }
        // Keep the pre-existing custom vinyl milestone feed separate from
        // account-only album line details. Never return notes or staff IDs.
        $events=[];
        foreach(array_slice($hasCustom?(array)($record['events']??[]):[],-10) as $event){
            if(!is_array($event)||($event['to']??'')==='vinyl_blocked')continue;
            $events[]=['at'=>(string)($event['at']??''),'status'=>(string)($event['to']??'')];
        }
        $result[]=['order_id'=>$id,'status'=>$override?:($blocked?'paid_production_blocked':($record['status']??'awaiting_artwork_review')),
            'lines'=>$lines,'updated_at'=>(string)($record['updated_at']??$order['created_at']??''),
            'events'=>$events,'shipping_status'=>(string)($order['fulfillment']['status']??'pending')];
    }
    usort($result,fn($a,$b)=>strcmp($b['updated_at'],$a['updated_at']));
    return array_slice($result,0,max(1,min(25,$limit)));
}
