<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/api/vinyl-production-gates.php';
require_once SF_ROOT.'/api/kunaki-bridge.php';
require_once SF_ROOT.'/api/kunaki-publishing-jobs.php';
require_once SF_ROOT.'/api/vinyl-checkout.php';
require_once SF_ROOT.'/api/vinyl-request-core.php';
$method=$_SERVER['REQUEST_METHOD']??'GET';
$admin=sf_admin_require_auth($method!=='GET');
$body=$method==='POST'?sf_request_json():[];
$id=sf_clean_text($method==='GET'?($_GET['order_id']??''):($body['order_id']??''),100);
if($id==='' || !preg_match('/^[a-zA-Z0-9_-]{1,100}$/',$id)) sf_json_response(['ok'=>false,'message'=>'Valid order ID required.'],422);
try {
  sf_fulfillment_ensure_schema();
  $snapshot=sf_fulfillment_order_snapshot($id);
  $order=(array)($snapshot['order']??[]);
  $quote=(array)($order['quote']??[]);
  // Keep the original line number for both custom_media and album_vinyl.
  $items=sf_vinyl_lines((array)($quote['items']??[]));
  if(!$items)sf_json_response(['ok'=>false,'message'=>'No vinyl product on this order.'],404);
  $param=$method==='GET'?($_GET['item_index']??array_key_first($items)):($body['item_index']??(count($items)===1?array_key_first($items):null));
  if(!is_int($param)&&!(is_string($param)&&ctype_digit($param)))sf_json_response(['ok'=>false,'message'=>'Select a vinyl item.'],422);
  $line=(int)$param;
  if(!isset($items[$line]))sf_json_response(['ok'=>false,'message'=>'Unknown vinyl item.'],422);
  $proof=sf_vinyl_production_proof($order,SF_ROOT.'/storage');
  $proof['items']=array_values(array_filter($proof['items'],static fn($item)=>$item['item_index']===$line));
  $automatic=sf_vinyl_automatic(sf_store_config());
  $live=sf_kunaki_live_purchase_confirmed($order,true)&&sf_87d_order_payment_class($order)==='live_paid';
  $release=isset($items[$line]['release_id'])?(string)$items[$line]['release_id']:null;
  $dir=SF_ROOT.'/storage/fulfillment';
  if(!is_dir($dir)&&!mkdir($dir,0770,true)&&!is_dir($dir)) throw new RuntimeException('Production storage unavailable.');
  $path=$dir.'/vinyl-production.json';
  $lock=fopen($dir.'/vinyl-production.lock','c+');
  if(!$lock||!flock($lock,LOCK_EX)) throw new RuntimeException('Production lock unavailable.');
  try {
    $raw=is_file($path)?file_get_contents($path):'{}';
    $records=json_decode((string)$raw,true);
    if(!is_array($records)) throw new RuntimeException('Production record storage is corrupt.');
    $rows=sf_vinyl_production_rows($records[$id]??[],$items,$id);
    $record=$rows[$line];
    $paymentState=sf_vinyl_payment_override($order);
    $lines=[];
    foreach($rows as $idx=>$row)$lines[]=['item_index'=>$idx,'label'=>sf_vinyl_line_label($items[$idx]),'status'=>$paymentState?:(!empty($row['blocker'])?'paid_production_blocked':$row['status'])];
    $blocker=$automatic?sf_vinyl_paid_blocker($order,$line):'';
    if($automatic&&$live&&empty($proof['ready']))$blocker='Review the protected artwork and production handoff.';
    if($paymentState!=='')$blocker='Order status is '.str_replace('_',' ',$paymentState).'.';
    $stages=['awaiting_artwork_review','artwork_approved','in_production','quality_check','production_complete'];
    if($method==='POST'){
      $action=(string)($body['action']??'');
      if(!in_array($action,['advance','verify_existing_proof','link_kunaki_product','queue_kunaki_publishing'],true))
          sf_json_response(['ok'=>false,'message'=>'Unsupported production action.'],422);
      $expected=(int)($body['revision']??-1);
      if($expected!==(int)$record['revision']) sf_json_response(['ok'=>false,'message'=>'Production state has changed. Refresh before editing.'],409);
      if($automatic&&$blocker===''&&$action==='advance'&&($body['status']??'')!=='artwork_approved')
          $blocker=sf_vinyl_paid_blocker($order,$line,true);
      if($blocker!==''){
        if($live&&!empty($body['confirmed'])&&($record['blocker']??'')!==$blocker){
          $now=gmdate('c');$record['updated_at']=$now;$record['revision']++;
          $record['blocker']=$blocker;
          $record['events'][]=['at'=>$now,'from'=>$record['status'],'to'=>'vinyl_blocked',
              'item_index'=>$line,'revision'=>$record['revision'],'admin_id'=>(int)$admin['id']];
          $records[$id]=sf_vinyl_production_update($rows,$record,$stages,$items);
          sf_write_json($path,$records);
          sf_vinyl_report_change('production',$id,'vinyl_blocked',$record['revision'],$now,$line,$release);
        }
        sf_json_response(['ok'=>false,'message'=>$blocker],422);
      }
      unset($record['blocker']);
      if($action==='queue_kunaki_publishing'){
        if(empty($body['confirmed']))
          throw new RuntimeException('Owner approval required to stage a Kunaki publishing job.');
        $itemIndex=(int)($body['item_index']??-1);
        if(!hash_equals((string)($proof['fingerprint']??''),(string)($body['proof_sha256']??'')))
          throw new RuntimeException('Artwork changed. Review purchased design again.');
        $tracks=sf_kunaki_publishing_verified_tracks($order,$itemIndex);
        $job=sf_kunaki_publishing_contract($order,$itemIndex,$record,$proof,$tracks);
        $stored=sf_kunaki_job_enqueue_licensed($job);
        if(isset($rows[$line]['blocker'])){
          $record['updated_at']=gmdate('c');$record['revision']++;
          $records[$id]=sf_vinyl_production_update($rows,$record,$stages,$items);
          sf_write_json($path,$records);
        }
        sf_log_admin_action((int)$admin['id'],'kunaki_publish_job_queued','order',$id,
          ['job_id'=>$stored['job_id'],'item_index'=>$itemIndex,'state'=>$stored['state']]);
        sf_json_response(['ok'=>true,'job'=>sf_kunaki_job_public($stored),
          'jobs'=>sf_kunaki_job_for_order_public($id),
          'kunaki_browser_publish_enabled'=>false,'kunaki_order_submission_enabled'=>false,
          'csrf'=>sf_admin_csrf()]);
      }
      if($action==='link_kunaki_product'){
        $itemIndex=(int)($body['item_index']??-1);
        $productId=(string)($body['product_id']??'');
        if(!hash_equals((string)($proof['fingerprint']??''),(string)($body['proof_sha256']??'')))
          throw new RuntimeException('Artwork proof has changed; refresh the order.');
        $mapping=sf_kunaki_mapping($order,$proof,$record,$itemIndex,$productId,!empty($body['confirmed']));
        // A single published product must never represent different customer-specific
        // vinyl designs. Prevent accidental reuse across orders or proof revisions.
        foreach($records as $key=>$past){
          if(!is_array($past))continue;
          foreach((array)($past['kunaki_products']??[]) as $pastItem){
            if(!is_array($pastItem)||($pastItem['product_id']??'')!==$mapping['product_id'])continue;
            if(($pastItem['proof_sha256']??'')!==$mapping['proof_sha256']
              &&(
                 empty($mapping['edition_fingerprint'])
                 ||empty($pastItem['edition_fingerprint'])
                 ||!hash_equals((string)$pastItem['edition_fingerprint'],(string)$mapping['edition_fingerprint'])
              ))
              throw new RuntimeException('That Kunaki product ID is already bound to a different vinyl design.');
          }
        }
        $existing=(array)($record['kunaki_products']??[]);
        $same=$existing[(string)$itemIndex]??null;
        if(is_array($same)&&($same['product_id']??'')!==$mapping['product_id'])
          throw new RuntimeException('Existing Kunaki mapping cannot be replaced without a separate explicit remapping review.');
        $mapping['linked_at']=gmdate('c');
        $mapping['linked_by']=(int)$admin['id'];
        $record['kunaki_products'][(string)$itemIndex]=$mapping;
        $record['revision']++;
        $record['updated_at']=gmdate('c');
        $records[$id]=sf_vinyl_production_update($rows,$record,$stages,$items);
        $encoded=json_encode($records,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        $tmp=tempnam($dir,'vinyl_');
        if(!$tmp||file_put_contents($tmp,$encoded,LOCK_EX)===false||!rename($tmp,$path))
          throw new RuntimeException('Unable to save Kunaki product mapping.');
        @chmod($path,0660);
        sf_log_admin_action((int)$admin['id'],'kunaki_product_linked','order',$id,
          ['revision'=>$record['revision'],'item_index'=>$itemIndex,'product_id'=>$mapping['product_id'],'proof_sha256'=>$mapping['proof_sha256']]);
        sf_json_response(['ok'=>true,'record'=>$record,'proof'=>$proof,'stages'=>$stages,'item_index'=>$line,'lines'=>$lines,'blocker'=>$blocker,'payment_state'=>$paymentState,'automatic'=>$automatic,
           'kunaki_mode'=>'product_mapping_only','provider_submissions_enabled'=>false,'csrf'=>sf_admin_csrf()]);
      }
      if($action==='verify_existing_proof'){
        if((string)($record['status']??'')==='awaiting_artwork_review'
          ||!empty($record['proof_sha256']))
            throw new RuntimeException('Only a previously advanced legacy order with no recorded proof can be verified here.');
        $evidence=sf_vinyl_production_approval(
          ['status'=>'awaiting_artwork_review'],$proof,$body,'artwork_approved');
        $record['proof_sha256']=$evidence['proof_sha256'];
        $record['proof_reviewed_at']=$evidence['proof_reviewed_at'];
        $record['proof_reviewed_by']=(int)$admin['id'];
        $record['updated_at']=gmdate('c');
        $record['revision']++;
        $records[$id]=sf_vinyl_production_update($rows,$record,$stages,$items);
        $encoded=json_encode($records,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        $tmp=tempnam($dir,'vinyl_');
        if(!$tmp||file_put_contents($tmp,$encoded,LOCK_EX)===false||!rename($tmp,$path))
          throw new RuntimeException('Unable to persist artwork proof verification.');
        @chmod($path,0660);
        sf_log_admin_action((int)$admin['id'],'vinyl_legacy_proof_verified','order',$id,
          ['revision'=>$record['revision'],'proof_sha256'=>$record['proof_sha256']]);
        sf_json_response(['ok'=>true,'record'=>$record,'proof'=>$proof,'stages'=>$stages,'item_index'=>$line,'lines'=>$lines,'blocker'=>$blocker,'payment_state'=>$paymentState,'automatic'=>$automatic,
      'publishing_jobs'=>sf_kunaki_job_for_order_public($id),'csrf'=>sf_admin_csrf()]);
      }
      $orderStatus=(string)($order['status']??'');$paymentStatus=(string)($order['payment']['status']??'');
      $isPaid=str_starts_with($orderStatus,'paid_')||in_array($orderStatus,['paid','completed','fulfilled'],true)||in_array($paymentStatus,['paid','test_paid','simulated_paid','succeeded'],true);
      if(!$isPaid || in_array($orderStatus,['refunded','partially_refunded','canceled','cancelled'],true)) sf_json_response(['ok'=>false,'message'=>'Only confirmed paid orders may advance production.'],422);
      $next=sf_clean_text($body['status']??'',60);
      $currentIndex=array_search($record['status'],$stages,true);
      if($currentIndex===false||!isset($stages[$currentIndex+1])||$stages[$currentIndex+1]!==$next) sf_json_response(['ok'=>false,'message'=>'Choose the next production stage in sequence.'],422);
      if(empty($body['confirmed'])) sf_json_response(['ok'=>false,'message'=>'Explicit approval is required.'],422);
      $note=sf_clean_text($body['note']??'',500);
      $evidence=sf_vinyl_production_approval($record,$proof,$body,$next);
      if($next==='artwork_approved'){
        $record['proof_sha256']=$evidence['proof_sha256'];
        $record['proof_reviewed_at']=$evidence['proof_reviewed_at'];
        $record['proof_reviewed_by']=(int)$admin['id'];
      }
      if($next==='production_complete')$record['qc_completed_at']=gmdate('c');
      $now=gmdate('c');
      $record['events'][]=['at'=>$now,'from'=>$record['status'],'to'=>$next,'revision'=>$record['revision']+1,'item_index'=>$line,'admin_id'=>(int)$admin['id'],'note'=>$note];
      $record['status']=$next;
      $record['updated_at']=$now;
      $record['revision']++;
      $records[$id]=sf_vinyl_production_update($rows,$record,$stages,$items);
      $encoded=json_encode($records,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
      $tmp=tempnam($dir,'vinyl_');
      if(!$tmp||file_put_contents($tmp,$encoded,LOCK_EX)===false||!rename($tmp,$path)) throw new RuntimeException('Unable to persist production status.');
      @chmod($path,0660);
      if($live)sf_vinyl_report_change('production',$id,$next,$record['revision'],$now,$line,$release);
      sf_log_admin_action((int)$admin['id'],'vinyl_production_stage','order',$id,['status'=>$next,'revision'=>$record['revision']]);
    } elseif($method!=='GET') sf_json_response(['ok'=>false,'message'=>'Method not allowed.'],405);
    sf_json_response(['ok'=>true,'record'=>$record,'proof'=>$proof,'stages'=>$stages,'item_index'=>$line,'lines'=>$lines,'blocker'=>$blocker,'payment_state'=>$paymentState,'automatic'=>$automatic,
      'publishing_jobs'=>sf_kunaki_job_for_order_public($id),'csrf'=>sf_admin_csrf()]);
  }finally{flock($lock,LOCK_UN);fclose($lock);}
}catch(Throwable $e){sf_json_response(['ok'=>false,'message'=>$e->getMessage()],422);}
