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
