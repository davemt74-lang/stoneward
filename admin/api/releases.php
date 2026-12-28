<?php
declare(strict_types=1); require __DIR__.'/bootstrap.php';
if(($_SERVER['REQUEST_METHOD']??'GET')==='GET'){sf_admin_require_auth(false);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    sf_json_response(['ok'=>true,'releases'=>sf_admin_releases()]);}
if(($_SERVER['REQUEST_METHOD']??'')!=='POST')sf_json_response(['ok'=>false,'error'=>'method_not_allowed'],405);
$me=sf_admin_require_auth(true);$b=sf_request_json();$action=(string)($b['action']??'save');
$releaseLock=sf_admin_release_lock();
$rows=sf_admin_releases();
if($action==='lifecycle'||$action==='delete'){
  $id=trim((string)($b['id']??''));$state=$action==='delete'?'deleted':(string)($b['state']??'');
  if(!in_array($state,['published','hidden','archived','deleted'],true))sf_json_response(['ok'=>false,'message'=>'Invalid release lifecycle state.'],422);
  if(empty($b['confirmed']))sf_json_response(['ok'=>false,'message'=>'Confirm this release lifecycle change.'],422);
  foreach($rows as $i=>$r)if((string)($r['id']??'')===$id){
    $before=(string)($r['state']??'draft');$rows[$i]['state']=$state;
    $rows[$i]['public_visible']=$state==='published';$rows[$i]['updated_at']=gmdate('c');
    sf_admin_write_releases($rows);
    fclose($releaseLock);
    sf_log_admin_action((int)$me['id'],'release_lifecycle_changed','release',$id,['from'=>$before,'to'=>$state]);
    sf_json_response(['ok'=>true,'release'=>$rows[$i]]);
  }
  sf_json_response(['ok'=>false,'message'=>'Release not found.'],404);
}
$raw=is_array($b['release']??null)?$b['release']:[];
$title=sf_clean_text($raw['title']??'',180);
if($title==='')sf_json_response(['ok'=>false,'message'=>'Release title is required.'],422);
// A new form sends an empty ID. It must never update a previous "release" row.
$id=trim((string)($raw['id']??''));
$idx=null;
if($id===''){
    $id=sf_admin_new_release_id($title,$rows);
}else{
    foreach($rows as $i=>$r)if((string)($r['id']??'')===$id){$idx=$i;break;}
    if($idx===null&&sf_admin_slug($id,'')!==$id)sf_json_response(['ok'=>false,'message'=>'Invalid release ID.'],422);
}
$old=$idx===null?[]:$rows[$idx];
$state=(string)($raw['state']??($old['state']??'draft'));if(!in_array($state,['draft','review','scheduled','published','hidden','archived','deleted'],true))$state='draft';if($state==='deleted'&&($old['state']??'')!=='deleted')sf_json_response(['ok'=>false,'message'=>'Use the confirmed Delete action to move a release to Trash.'],422);
$catalog=sf_catalog();$trackMap=[];foreach($catalog as $t)if(!empty($t['id']))$trackMap[(string)$t['id']]=$t;
$trackIds=[];foreach((array)($raw['track_ids']??[]) as $tid){$tid=sf_clean_text($tid,100);if($tid===''||in_array($tid,$trackIds,true))continue;if(!isset($trackMap[$tid]))sf_json_response(['ok'=>false,'message'=>'Unknown catalog track: '.$tid],422);$trackIds[]=$tid;}
$featured=sf_clean_text($raw['featured_track_id']??'',100);if($featured!==''&&!in_array($featured,$trackIds,true))sf_json_response(['ok'=>false,'message'=>'Featured track must belong to this release.'],422);
$inheritedCover='';if($trackIds){$ct=$trackMap[$trackIds[0]]??[];$inheritedCover=(string)($ct['artwork']??($ct['metadata']['album_cover']??''));}
$credits=[];foreach((array)($raw['credits']??[]) as $credit){$credit=sf_clean_text($credit,300);if($credit!==''&&!in_array($credit,$credits,true))$credits[]=$credit;if(count($credits)>=100)break;}
$ra=is_array($raw['archive']??null)?$raw['archive']:[];$archive=['era'=>sf_clean_text($ra['era']??'',180),'edition'=>sf_clean_text($ra['edition']??'',180),'original_release_date'=>sf_clean_text($ra['original_release_date']??'',20),'reissue_of'=>sf_clean_text($ra['reissue_of']??'',100),'media'=>[]];
if($archive['reissue_of']===$id)sf_json_response(['ok'=>false,'message'=>'A release cannot be a reissue of itself.'],422);
if($archive['reissue_of']!==''){$found=false;foreach($rows as $rr)if((string)($rr['id']??'')===$archive['reissue_of']){$found=true;break;}if(!$found)sf_json_response(['ok'=>false,'message'=>'Reissue of must reference an existing release ID.'],422);}
foreach((array)($ra['media']??[]) as $m){if(!is_array($m))continue;$url=sf_clean_text($m['url']??'',500);if($url==='')continue;$archive['media'][]=['type'=>sf_clean_text($m['type']??'link',40),'title'=>sf_clean_text($m['title']??'Archive item',180),'url'=>$url,'caption'=>sf_clean_text($m['caption']??'',500),'date'=>sf_clean_text($m['date']??'',20)];if(count($archive['media'])>=80)break;}
// Publishing a front cover updates the release independently of the editor form.
$art=is_array($old['artwork']??null)?$old['artwork']:[];
if(is_array($raw['artwork']??null))$art=array_replace($art,$raw['artwork']);
$release=['schema'=>'stonefellow.release.v2','id'=>$id,'title'=>$title,'type'=>sf_clean_text($raw['type']??'album',40),'state'=>$state,'release_date'=>sf_clean_text($raw['release_date']??'',20),'catalog_number'=>sf_clean_text($raw['catalog_number']??'',80),'upc_ean'=>sf_clean_text($raw['upc_ean']??'',40),'label'=>sf_clean_text($raw['label']??'',140),'genre'=>sf_clean_text($raw['genre']??'',80),'description'=>sf_clean_text($raw['description']??'',4000),'liner_notes'=>sf_clean_text($raw['liner_notes']??($raw['notes']??''),10000),'credits'=>$credits,'archive'=>$archive,'track_ids'=>$trackIds,'featured_track_id'=>$featured,'digital_price'=>max(0,(float)($raw['digital_price']??10)),'purchasable'=>sf_admin_bool($raw['purchasable']??true),'agent_discoverable'=>sf_admin_bool($raw['agent_discoverable']??true),'public_visible'=>sf_admin_bool($raw['public_visible']??($state==='published')),'artwork'=>['cover'=>sf_clean_text(($art['cover']??'')!==''?$art['cover']:$inheritedCover,300),'back'=>sf_clean_text($art['back']??'',300),'label_a'=>sf_clean_text($art['label_a']??'',300),'label_b'=>sf_clean_text($art['label_b']??'',300),'social_square'=>sf_clean_text($art['social_square']??'',300),'social_story'=>sf_clean_text($art['social_story']??'',300)],'vinyl_enabled'=>sf_admin_bool($raw['vinyl_enabled']??($old['vinyl_enabled']??false)),
  'vinyl_price_cents'=>max(0,min(500000,(int)($raw['vinyl_price_cents']??($old['vinyl_price_cents']??0)))),
  'vinyl_side_a_count'=>max(0,min(40,(int)($raw['vinyl_side_a_count']??($old['vinyl_side_a_count']??0)))),
  'vinyl_license_packages'=>sf_vinyl_license_packages($raw['vinyl_license_packages']??($old['vinyl_license_packages']??[])),
  'created_at'=>$old['created_at']??gmdate('c'),'updated_at'=>gmdate('c')];
require_once __DIR__.'/streaming-release-form.php';
try{
    $page=sf_stream_release_form($release,$raw,$old,(int)$me['id']);
    if($page)$release['stream_page']=$page;
}catch(InvalidArgumentException|RuntimeException $e){sf_json_response(['ok'=>false,'message'=>$e->getMessage()],422);}
if($idx===null)$rows[]=$release;else$rows[$idx]=$release;sf_admin_write_releases($rows);
fclose($releaseLock);
if($state==='published'){foreach($catalog as &$t){if(in_array((string)($t['id']??''),$trackIds,true)){$t['release']=$title;}}unset($t);sf_admin_write_catalog($catalog);}
sf_log_admin_action((int)$me['id'],$idx===null?'release_created':'release_updated','release',$id,
    ['state'=>$state,'title'=>$title,'track_count'=>count($trackIds)]);
if(function_exists('sf_agent_brain_log'))sf_agent_brain_log((int)$me['id'],'admin_release','release_save',
    ['route'=>'releases','action'=>'save_release','context_profile'=>'catalog','needs_llm'=>false,
     'requires_confirmation'=>$state==='published','status'=>'completed','request'=>'Save release '.$title,
     'response'=>'Persisted release '.$id.' as '.$state]);
sf_json_response(['ok'=>true,'release'=>$release]);
