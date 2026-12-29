<?php
declare(strict_types=1); require __DIR__.'/bootstrap.php';

if(($_SERVER['REQUEST_METHOD']??'GET')==='GET'){
    sf_admin_require_auth(false);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();

    sf_json_response(['ok'=>true,'shows'=>sf_admin_shows()]);
}
if(($_SERVER['REQUEST_METHOD']??'')!=='POST')sf_json_response(['ok'=>false,'error'=>'method_not_allowed'],405);
$me=sf_admin_require_auth(true);
$b=sf_request_json();$action=(string)($b['action']??'save');$rows=sf_admin_shows();

if($action==='lifecycle'||$action==='delete'){
    $id=sf_admin_slug((string)($b['id']??''),'');$status=$action==='delete'?'deleted':(string)($b['status']??'');
    if(!in_array($status,['restore','hidden','archived','deleted'],true))sf_json_response(['ok'=>false,'message'=>'Invalid show lifecycle status.'],422);
    if(empty($b['confirmed']))sf_json_response(['ok'=>false,'message'=>'Confirm this show lifecycle change.'],422);
    foreach($rows as $i=>$show)if((string)($show['id']??'')===$id){
        $before=(string)($show['status']??'scheduled');
        $next=$status==='restore'?(string)($show['lifecycle_previous_status']??'scheduled'):$status;
        if(!in_array($next,['scheduled','completed','cancelled','postponed','hidden','archived','deleted'],true))$next='scheduled';
        if($status!=='restore'&&!in_array($before,['hidden','archived','deleted'],true))$rows[$i]['lifecycle_previous_status']=$before;
        $rows[$i]['status']=$next;
        $rows[$i]['public_visible']=$status==='restore';$rows[$i]['updated_at']=gmdate('c');
        sf_admin_write_shows($rows);
        sf_log_admin_action((int)$me['id'],'live_show_lifecycle_changed','show',$id,['from'=>$before,'to'=>$next]);
        sf_json_response(['ok'=>true,'show'=>$rows[$i]]);
    }
    sf_json_response(['ok'=>false,'message'=>'Show not found.'],404);
}

$raw=is_array($b['show']??null)?$b['show']:[];
$date=sf_clean_text($raw['date']??'',25);$venue=sf_clean_text($raw['venue']??'',180);
if($date===''||$venue==='')sf_json_response(['ok'=>false,'message'=>'Show date and venue are required.'],422);
if(!preg_match('/^\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2})?$/',$date))sf_json_response(['ok'=>false,'message'=>'Show date must use YYYY-MM-DD or YYYY-MM-DDTHH:MM.'],422);
$id=sf_admin_slug((string)($raw['id']??($date.'-'.$venue)),'show');
$idx=null;foreach($rows as $i=>$s)if((string)($s['id']??'')===$id){$idx=$i;break;}$old=$idx===null?[]:$rows[$idx];

$status=(string)($raw['status']??'scheduled');if(!in_array($status,['scheduled','completed','cancelled','postponed','hidden','archived','deleted'],true))$status='scheduled';if($status==='deleted'&&($old['status']??'')!=='deleted')sf_json_response(['ok'=>false,'message'=>'Use the confirmed Delete action to move a show to Trash.'],422);
$catalog=sf_catalog();$trackMap=[];foreach($catalog as $t)if(!empty($t['id']))$trackMap[(string)$t['id']]=$t;
$normalizeTrackIds=function(mixed $value,string $label)use($trackMap):array{$ids=[];foreach((array)$value as $tid){$tid=sf_clean_text($tid,100);if($tid===''||in_array($tid,$ids,true))continue;if(!isset($trackMap[$tid]))sf_json_response(['ok'=>false,'message'=>'Unknown '.$label.' track: '.$tid],422);$ids[]=$tid;}return $ids;};
$media=[];foreach((array)($raw['media']??[]) as $m){if(!is_array($m))continue;$url=sf_clean_text($m['url']??'',500);if($url==='')continue;$media[]=['type'=>sf_clean_text($m['type']??'link',40),'title'=>sf_clean_text($m['title']??'Live archive item',180),'url'=>$url,'caption'=>sf_clean_text($m['caption']??'',500)];if(count($media)>=80)break;}

$show=[
 'schema'=>'stonefellow.show.v1','id'=>$id,'title'=>sf_clean_text($raw['title']??'',180),'date'=>$date,'status'=>$status,
 'venue'=>$venue,'city'=>sf_clean_text($raw['city']??'',120),'region'=>sf_clean_text($raw['region']??'',120),'country'=>sf_clean_text($raw['country']??'',120),
 'tour'=>sf_clean_text($raw['tour']??'',180),'era'=>sf_clean_text($raw['era']??'',180),'description'=>sf_clean_text($raw['description']??'',4000),
 'archive_notes'=>sf_clean_text($raw['archive_notes']??'',10000),'ticket_url'=>sf_clean_text($raw['ticket_url']??'',500),
 'poster'=>sf_clean_text($raw['poster']??'',500),'public_visible'=>sf_admin_bool($raw['public_visible']??true),'featured'=>sf_admin_bool($raw['featured']??false),
 'setlist_track_ids'=>$normalizeTrackIds($raw['setlist_track_ids']??[],'setlist'),
 'live_recording_track_ids'=>$normalizeTrackIds($raw['live_recording_track_ids']??[],'live recording'),
 'media'=>$media,'created_at'=>$old['created_at']??gmdate('c'),'updated_at'=>gmdate('c')
];
if(isset($old['lifecycle_previous_status']))$show['lifecycle_previous_status']=$old['lifecycle_previous_status'];
if($idx===null)$rows[]=$show;else$rows[$idx]=$show;
sf_admin_write_shows($rows);
sf_log_admin_action((int)$me['id'],$idx===null?'live_show_created':'live_show_updated','show',$id,
    ['venue'=>$venue,'date'=>$date,'status'=>$status]);
if(function_exists('sf_agent_brain_log'))sf_agent_brain_log((int)$me['id'],'admin_show','show_save',
    ['route'=>'shows','action'=>'save_show','context_profile'=>'live_events','needs_llm'=>false,
     'requires_confirmation'=>!empty($show['public_visible']),'status'=>'completed',
     'request'=>'Save live show '.$venue,'response'=>'Persisted show '.$id.' as '.$status]);
sf_json_response(['ok'=>true,'show'=>$show]);
