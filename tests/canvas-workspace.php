<?php
declare(strict_types=1);
require __DIR__.'/canvas-projects.php';
require_once $root.'/api/canvas-workspace.php';
require_once $root.'/api/canvas-feedback-core.php';
$pending=sf_canvas_project_propose($user,['project'=>['brief'=>'Open brief']]);
for($i=0;$i<32;$i++){
    $p=sf_canvas_project_propose($user,['project'=>['brief'=>'Other brief']]);
    sf_canvas_project_cancel(1,$p['id']);
}
check(in_array($pending['id'],array_column(sf_canvas_project_list(1,true),'id'),true),'Old approval survives newer canceled proposals');
check(sf_canvas_workspace_page(2,['tab'=>'approval'])['items']===[],'Workspace approval list is owner scoped');
for($i=0;$i<56;$i++)$scene=sf_agent_scene_history_save(1,['canvas_kind'=>'custom','title'=>'Workspace '.$i,'track_id'=>'','html'=>'<section class="scene"></section>','css'=>'.scene{color:#abc}','design_brief'=>str_repeat('X',1024)]);
$first=sf_canvas_workspace_page(1,['tab'=>'picker','q'=>'Workspace']);
$second=sf_canvas_workspace_page(1,['tab'=>'picker','q'=>'Workspace','before'=>$first['next']]);
check(count($first['items'])===24&&strlen(json_encode($first))<50000&&!array_intersect(array_column($first['items'],'id'),array_column($second['items'],'id')),'Picker has compact non-overlapping pages');
check(count(sf_canvas_workspace_page(1,['tab'=>'saved','q'=>'Workspace 55'])['items'])===1,'Workspace searches all saved versions');
$id=$scene['id'];$key=bin2hex(random_bytes(16));$copy=sf_canvas_workspace_restore(1,$id,$key);
check($id!==$copy&&sf_canvas_workspace_restore(1,$id,$key)===$copy,'Restore saves one new version across retries');
$detail=sf_canvas_workspace_version(1,$copy);check($detail['previous_id']===$id&&$detail['details']['brief']===$scene['design_brief'],'Restore retains original brief and lineage');
check(sf_canvas_workspace_version(1,$id)['children'][0]['id']==$copy,'Original links to restored revision');
check(!str_contains(json_encode($detail['report']),'XXXX')&&!str_contains(json_encode($detail['report']),'<section'),'Copy report excludes the brief and source');
rejected(fn()=>sf_canvas_workspace_restore(2,$id,bin2hex(random_bytes(16))),InvalidArgumentException::class,'Another account cannot restore the version');
rejected(fn()=>sf_canvas_workspace_version(2,$id),InvalidArgumentException::class,'Another account cannot compare the version');
check(is_array(sf_canvas_workspace_page(1,['tab'=>'work'])['items']),'Build activity query works before a completed workflow');
sf_canvas_project_ideas_schema();sf_ai_reservation_schema();
$planKey=bin2hex(random_bytes(16));$beforeBalance=sf_token_balance(1);$now=gmdate('c');
$db->prepare("INSERT INTO canvas_project_idea_requests(user_id,request_id,fingerprint,history_epoch,state,created_at,updated_at) VALUES(1,?,?,?,'processing',?,?)")->execute([$planKey,str_repeat('a',64),sf_agent_scene_history_epoch(1),$now,$now]);
sf_ai_reserve_tokens($user,10,SF_CANVAS_PROJECT_IDEA_SOURCE,function($key)use($db,$planKey){$db->prepare('UPDATE canvas_project_idea_requests SET reservation_key=? WHERE user_id=1 AND request_id=?')->execute([$key,$planKey]);});
rejected(fn()=>sf_canvas_plan_recover($user,$planKey),SfCanvasProjectConflict::class,'Healthy worker cannot be reclaimed');
$db->prepare('UPDATE canvas_project_idea_requests SET updated_at=? WHERE request_id=?')->execute([gmdate('c',time()-86400),$planKey]);
check(sf_canvas_plan_recover($user,$planKey)['state']==='failed'&&sf_canvas_plan_recover($user,$planKey)['state']==='failed'&&sf_token_balance(1)===$beforeBalance,'Stale plan recovery settles the hold once across repeated requests');
check(sf_canvas_workspace_page(1,['tab'=>'plans'])['items'][0]['state']==='failed','Recovered planning result is visible');


require_once $root.'/api/canvas-publication-check.php';
sf_canvas_gallery_ensure_schema();
$publication=sf_canvas_gallery_submit($user,['scene_id'=>$id,'title'=>'Verified canvas','description'=>'Public preview','creator_label'=>'Owner','publication_consent'=>true,'request_id'=>bin2hex(random_bytes(16))]);
$row=sf_canvas_gallery_row($publication['id']);$bundle=sf_canvas_check_bundle($row);
$key=openssl_pkey_new(['private_key_bits'=>2048]);
$pubPath=$fixture.'/config/canvas-verifier-public.pem';file_put_contents($pubPath,openssl_pkey_get_details($key)['key']);
$payload=json_encode(['subject'=>hash('sha256',$bundle),'outcome'=>'passed','checks'=>8,'tested_at'=>gmdate('c')]);
openssl_sign($payload,$signature,$key,OPENSSL_ALGO_SHA256);$receipt=['payload'=>$payload,'signature'=>base64_encode($signature)];
$db->exec("UPDATE users SET role='admin' WHERE id=2");$admin=['id'=>2,'role'=>'admin'];
rejected(fn()=>sf_canvas_gallery_moderate($admin,$row['id'],'approve',$row['snapshot_hash']),SfCanvasGalleryConflict::class,'Configured approval gate requires independent evidence');
check(sf_canvas_check_record($row['id'],$row['snapshot_hash'],$receipt)['outcome']==='passed','Operator signature is bound to the exact input');
check(sf_canvas_check_verified(array_replace($row,['snapshot_hash'=>str_repeat('d',64)]),$receipt)===null,'Evidence does not transfer to another publication hash');
$manualPayload=json_encode(['subject'=>hash('sha256',$bundle),'outcome'=>'manual','checks'=>8,'tested_at'=>gmdate('c'),'follow_up'=>['audio_getAudio']]);
openssl_sign($manualPayload,$sigManual,$key,OPENSSL_ALGO_SHA256);
sf_canvas_check_record($row['id'],$row['snapshot_hash'],['payload'=>$manualPayload,'signature'=>base64_encode($sigManual)]);
rejected(fn()=>sf_canvas_gallery_moderate($admin,$row['id'],'approve',$row['snapshot_hash']),SfCanvasGalleryConflict::class,'Manual outcome requires an explicit review and written findings');
sf_canvas_check_record($row['id'],$row['snapshot_hash'],$receipt);
check(sf_canvas_gallery_moderate($admin,$row['id'],'approve',$row['snapshot_hash'])['status']==='approved','Signed passing startup check and human approval publish exact submission');
check(sf_agent_scene_delete(1,$id)&&sf_canvas_gallery_get($row['id'])!==null,'Private deletion preserves explicitly independent publication');
sf_canvas_gallery_withdraw($user,$row['id']);check(sf_canvas_gallery_get($row['id'])===null,'Explicit withdrawal revokes the public copy');
$planReport=sf_canvas_workspace_report(1,'plan',$planKey);
check($planReport['token_settlement']==='released'&&$planReport['active_tokens_recorded']===0,'Interrupted project report shows released tokens without exposing reservation identifiers');
$summary=sf_canvas_workspace_checks(['steps'=>[['state'=>'completed','role'=>'testing','evidence'=>['checks'=>[['id'=>'private_label','label'=>'secret review detail','status'=>'failed'],['id'=>'runtime','status'=>'passed']]]]]]);
check($summary['checks']['other']['failed']===1&&$summary['last_completed_step']==='testing'&&!str_contains(json_encode($summary),'private_label'),'Report includes safe check outcomes and the last completed step');

$base=['canvas_kind'=>'custom','title'=>'Same family title','track_id'=>'','html'=>'<section>Design</section>','css'=>''];
$rootId=sf_agent_scene_history_save(1,$base)['id'];
$otherId=sf_agent_scene_history_save(1,$base)['id'];
$branchId=sf_agent_scene_history_save(1,array_replace($base,['title'=>'Earlier branch']),$rootId)['id'];
$tip=sf_agent_scene_history_save(1,array_replace($base,['title'=>'Other branch']),$rootId)['id'];
$card=fn($root)=>sf_canvas_project_cards(1,['tab'=>'projects','card'=>$root])['items'][0]??null;
check($card($rootId)['version_count']===3&&$card($rootId)['target']===$tip&&$card($otherId)['version_count']===1,'Branches form one project and identical unrelated titles stay distinct');
$mark=['action'=>'checkpoint','id'=>$branchId,'name'=>'Phone layout','expected'=>null];
sf_canvas_workspace_mark(1,$mark);sf_canvas_workspace_mark(1,$mark);
check((array_column(sf_agent_scene_workspace_export(1),'checkpoint_name','version_id')[$branchId]??null)==='Phone layout'
    &&!array_key_exists($branchId,array_column(sf_agent_scene_workspace_export(2),'checkpoint_name','version_id')),
    'Workspace export includes the owner checkpoint separately from immutable scene history');
check(sf_canvas_project_cards(1,['tab'=>'projects','q'=>'Phone layout'])['items'][0]['id']===$rootId&&$card($rootId)['checkpoint_count']===1,'Checkpoint retries are idempotent and label search finds the family');
rejected(fn()=>sf_canvas_workspace_mark(1,array_replace($mark,['name'=>'Outdated rename'])),SfCanvasProjectConflict::class,'Stale checkpoint rename cannot overwrite a change');
rejected(fn()=>sf_canvas_workspace_mark(2,$mark),InvalidArgumentException::class,'Checkpoint writes require version ownership');
check(!sf_canvas_project_cards(2,['tab'=>'project_versions','root'=>$rootId])['items'],'Other owners cannot read project checkpoints');
sf_canvas_workspace_mark(1,['action'=>'remember_edit','id'=>$branchId]);
check($card($rootId)['target']===$branchId,'Reopening an earlier branch persists the edit target');
$nextId=sf_agent_scene_history_save(1,$base,$branchId)['id'];
check($card($rootId)['target']===$nextId,'A newly saved edit becomes the next target even in the same second');
$proposal=sf_canvas_project_propose($user,['project'=>['brief'=>'Exact pending branch','previous_id'=>$branchId]]);
$separate=sf_canvas_project_propose($user,['project'=>['brief'=>'Inspired by the design','source_scene_ids'=>[$branchId]]]);
check($card($rootId)['target']===$proposal['id']&&$card($rootId)['next_action']==='approval'&&$card(-$separate['id'])['version_count']===0,'An explicit edit approval joins its family and a source-only creation gets a separate card');
sf_canvas_project_cancel(1,$proposal['id']);
check($card($rootId)['target']===$nextId,'Canceling approval immediately restores the edit action');
$db->prepare('UPDATE agent_scene_history SET access_root_id=NULL WHERE id IN (?,?,?)')->execute([$rootId,$branchId,$nextId]);
check($card($rootId)['version_count']===4,'Legacy parents resolve through multiple generations without title matching');
sf_canvas_workspace_mark(1,array_replace($mark,['expected'=>'Phone layout','name'=>'Ready to share']));
check(sf_canvas_project_cards(1,['tab'=>'project_versions','root'=>$rootId,'checkpoints'=>'1'])['items'][0]['checkpoint_name']==='Ready to share','Named checkpoint list reflects a rename');
sf_canvas_workspace_mark(1,array_replace($mark,['expected'=>'Ready to share','name'=>'']));
check($card($rootId)['checkpoint_count']===0&&$card($rootId)['version_count']===4,'Removing a checkpoint keeps its saved version');
$one=sf_canvas_project_cards(1,['tab'=>'projects']);$two=sf_canvas_project_cards(1,['tab'=>'projects','before'=>$one['next']]);
check(count($one['items'])===24&&count($two['items'])>0&&!array_intersect(array_column($one['items'],'id'),array_column($two['items'],'id')),'Project pagination is stable even with tied timestamps');
$reviewKey=bin2hex(random_bytes(16));
$db->prepare("UPDATE canvas_projects SET status='built',scene_id=?,request_id=? WHERE id=?")->execute([$branchId,$reviewKey,$proposal['id']]);
$db->prepare("INSERT INTO canvas_build_jobs(user_id,request_id,proposal_id,original_scene_id,candidate_scene_id,history_epoch,state,created_at,updated_at) VALUES(1,?,?,?,?,0,'reviewing',?,?)")->execute([$reviewKey,$proposal['id'],$branchId,$nextId,$now,$now]);
$active=$card($rootId);
check($active['next_action']==='review'&&$active['target']===$branchId&&$active['request_id']===$reviewKey,'Review resumes the original build request even when its candidate is a later revision');
$db->prepare("UPDATE canvas_build_jobs SET state='applied' WHERE user_id=1 AND request_id=?")->execute([$reviewKey]);
check($card($rootId)['next_action']==='edit'&&$card($rootId)['target']===$nextId,'An applied build returns to editing without starting another review');
require_once $root.'/api/canvas-project-tools.php';
$rename=['id'=>$rootId,'field'=>'project_name','expected'=>null,'value'=>'Winter release'];
sf_canvas_project_label(1,$rename);
check($card($rootId)['title']==='Winter release'&&sf_canvas_workspace_version(1,$rootId)['title']!=='Winter release','Project title does not rename saved versions');
try{sf_canvas_project_label(2,$rename);throw new RuntimeException('Foreign rename accepted');}catch(InvalidArgumentException){}
try{sf_canvas_project_label(1,array_replace($rename,['value'=>'Stale title']));throw new RuntimeException('Stale rename accepted');}catch(SfCanvasProjectConflict){}
sf_canvas_project_label(1,['id'=>$rootId,'field'=>'archived','value'=>1,'expected'=>0]);
check(sf_canvas_project_cards(1,['tab'=>'projects','q'=>'Winter release'])['items']===[]&&sf_canvas_project_cards(1,['tab'=>'projects','archived'=>'1'])['items'][0]['id']===$rootId,'Archive removes only the active card');
sf_canvas_workspace_mark(1,['action'=>'checkpoint','id'=>$nextId,'name'=>'Before chorus edit','expected'=>null]);
$share=sf_checkpoint_share(1,$nextId,true);
$note=['id'=>$nextId,'key'=>$share['key'],'text'=>'Artwork changes early','seconds'=>0,'track'=>'','nonce'=>str_repeat('2',32)];
sf_checkpoint_add_note($note);sf_checkpoint_add_note($note);
check(count(sf_canvas_workspace_version(1,$nextId)['notes'])===1,'Repeated comment saves once to original version');
try{sf_checkpoint_share(2,$nextId,false);throw new RuntimeException('Foreign link revocation accepted');}catch(InvalidArgumentException){}
sf_checkpoint_share(1,$nextId,false);
try{sf_checkpoint_add_note($note);throw new RuntimeException('Closed link accepted');}catch(InvalidArgumentException){}
check(count(sf_canvas_workspace_version(1,$nextId)['notes'])===1,'Closing guest access preserves owner feedback');
