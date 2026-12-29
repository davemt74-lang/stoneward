<?php
declare(strict_types=1);
function sf_vinyl_lines(array $items):array {
    return array_filter($items,static fn($line)=>is_array($line)
        &&in_array($line['type']??'',['custom_media','album_vinyl'],true)
        &&($line['format']??'vinyl')==='vinyl');
}
function sf_vinyl_line_label(array $item):string {
    $title=trim((string)($item['builder']['title']??$item['label']??''));
    return ($item['type']==='album_vinyl'?'Album':'Custom vinyl').($title!==''?' · '.$title:'');
}
function sf_vinyl_production_rows(array $record,array $items,string $orderId):array {
    $rows=[];
    // Existing approvals predate individual lines and apply to the whole
    // purchased design. Preserve that evidence while migrating on next write.
    $legacy=$record;
    unset($legacy['lines']);
    $empty=['order_id'=>$orderId,'status'=>'awaiting_artwork_review','revision'=>0,'events'=>[],'updated_at'=>null];
    foreach($items as $n=>$item){
        $row=$record['lines'][$n]??(isset($record['lines'])?[]:$legacy);
        $rows[$n]=['item_index'=>$n]+$row+$empty;
        $rows[$n]['kunaki_products']=array_intersect_key($row['kunaki_products']??[],[$n=>true]);
    }
    return $rows;
}
function sf_vinyl_production_update(array $rows,array $changed,array $stages,array $items):array {
    $rows[$changed['item_index']]=$changed;
    if(count($rows)===1)return $changed;
    $summary=['order_id'=>$changed['order_id'],'lines'=>$rows,'status'=>end($stages),
        'events'=>[],'updated_at'=>$changed['updated_at'],'revision'=>0,'kunaki_products'=>[]];
    foreach($rows as $n=>$row){
        $summary['kunaki_products']+=$row['kunaki_products'];
        $summary['revision']+=$row['revision'];
        if(array_search($row['status'],$stages,true)<array_search($summary['status'],$stages,true))
            $summary['status']=$row['status'];
        if($items[$n]['type']==='custom_media')
            foreach($row['events'] as $event)$summary['events'][json_encode($event,JSON_THROW_ON_ERROR)]=$event;
    }
    usort($summary['events'],static fn($a,$b)=>strcmp($a['at'],$b['at']));
    return $summary;
}
function sf_vinyl_payment_override(array $order):string {
    $status=$order['status']??'';$payment=$order['payment']['status']??'';
    foreach(['refunded','partially_refunded','canceled','cancelled','expired','failed'] as $stop)
        if($status===$stop||$payment===$stop)return $stop;
    if($payment===''&&$status===''){
        foreach($order['quote']['items']??[] as $line)if(($line['type']??'')==='album_vinyl')return 'payment_pending';
    }
    if($payment!==''&&!in_array($payment,['paid','test_paid','simulated_paid','succeeded'],true))return 'payment_pending';
    if($payment===''&&$status!==''&&!str_starts_with($status,'paid_')&&!in_array($status,['paid','completed','fulfilled'],true))
        return 'payment_pending';
    if(($order['payment']['provider']??'')==='stripe'){
        if($payment!=='paid')return 'payment_pending';
        if(empty($order['payment']['postpayment_done']['pod']))return 'awaiting_handoff';
    }
    return '';
}
