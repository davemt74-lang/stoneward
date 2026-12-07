<?php
declare(strict_types=1);
require_once __DIR__.'/canvas-gallery-core.php';
require_once __DIR__.'/canvas-project-ideas.php';
require_once __DIR__.'/canvas-access-core.php';
require_once __DIR__.'/agent-scene-core.php';

function sf_canvas_workspace_page(int $uid,array $options):array {
    $tab=$options['tab']??'saved';
    $query=sf_canvas_gallery_text($options['q']??'',200);
    $before=$options['before']??'';
    $args=[$uid];$where=['p.user_id=?'];
    $id='p.id';$title='p.title';
    switch($tab){
        case 'saved':
        case 'picker':
            sf_agent_scene_history_ensure_schema();
            $from='agent_scene_history p';
            $fields='p.id,p.title,p.canvas_kind,p.previous_id,p.created_at,SUBSTR(p.design_brief,1,100) AS description';
            break;
        case 'approval':
        case 'work':
            sf_canvas_project_ensure_schema();
            $from='canvas_projects p';
            $fields='p.id,p.title,p.status,p.scene_id,p.updated_at,p.request_id';
            if($tab==='approval')$where[]="p.status IN ('awaiting_approval','approved')";
            else{
                sf_canvas_build_workflow_ensure_schema();
                $from.=' LEFT JOIN canvas_build_jobs j ON j.user_id=p.user_id AND j.request_id=p.request_id';
                $fields.=',j.state AS workflow_state,j.candidate_scene_id';
                $where[]="(p.status='building' OR j.state IN ('testing','reviewing','needs_repair','repairing','needs_attention','failed','ready') OR (p.status='built' AND j.request_id IS NULL AND EXISTS (SELECT 1 FROM agent_scene_history s WHERE s.user_id=p.user_id AND s.id=p.scene_id AND s.workflow_required=1)))";
                sf_agent_scene_history_ensure_schema();
            }
            break;
        case 'plans':
            sf_canvas_project_ideas_schema();
            $from='canvas_project_idea_requests p';
            $id='p.request_id';$title='p.request_brief';
            $fields='p.request_id AS id,p.request_kind,p.state,p.updated_at,SUBSTR(p.request_brief,1,100) AS title';
            $where[]="p.state IN ('processing','failed')";
            break;
        default:throw new InvalidArgumentException('Choose a project list.');
    }
    if($before!==''){
        $cursor=$tab==='plans'?sf_agent_scene_request_id($before):filter_var($before,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if(!$cursor)throw new InvalidArgumentException('Invalid project page.');
        $where[]="$id<?";$args[]=$cursor;
    }
    if($query!==''){
        $term='%'.strtr($query,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
        $where[]=$tab==='picker'?"(LOWER($title) LIKE LOWER(?) ESCAPE '!' OR LOWER(p.design_brief) LIKE LOWER(?) ESCAPE '!')":"LOWER($title) LIKE LOWER(?) ESCAPE '!'";
        $args[]=$term;if($tab==='picker')$args[]=$term;
    }
    $q=sf_db()->prepare("SELECT $fields FROM $from WHERE ".implode(' AND ',$where)." ORDER BY $id DESC LIMIT 25");
    $q->execute($args);$items=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();
    $more=count($items)>24;if($more)array_pop($items);
    foreach($items as &$item){
        $item['id']=($tab==='picker'||$tab==='plans')?(string)$item['id']:(int)$item['id'];
        if($tab==='plans')$item['recoverable']=$item['state']==='processing'&&strtotime($item['updated_at'])<=time()-SF_CANVAS_PLAN_IDLE_SECONDS;
    }unset($item);
    return ['items'=>$items,'next'=>$more?(string)end($items)['id']:null];
}

function sf_canvas_workspace_checks(?array $workflow):array {
    $checks=[];$last=null;
    foreach($workflow['steps']??[] as $step){
        if($step['state']==='completed')$last=$step['role'];
        foreach($step['evidence']['checks']??[] as $check){
            // Client evidence can contain arbitrary titles and explanations; export fixed categories only.
            $id=$check['id']??'';
            $type=in_array($id,['renderer','runtime','document','layout','images','image_decode','audio_sdk','preview_guard'],true)?$id:
                (str_starts_with($id,'dataset_')?'dataset':'other');
            $state=in_array($check['status']??'',['passed','failed','manual'],true)?$check['status']:'other';
            $checks[$type][$state]=($checks[$type][$state]??0)+1;
        }
    }
    return ['last_completed_step'=>$last,'checks'=>$checks];
}

function sf_canvas_workspace_report(int $uid,string $kind,string $id):array {
    if($kind==='plan'){
        sf_canvas_project_ideas_schema();
        $row=sf_canvas_project_ideas_row($uid,sf_agent_scene_request_id($id));
        if(!$row)throw new InvalidArgumentException('This plan is unavailable.');
        $settlement='no linked reservation';
        if($row['reservation_key']!==null){
            sf_ai_reservation_schema();
            $q=sf_db()->prepare('SELECT status FROM ai_token_reservations WHERE request_key=? AND user_id=? AND source=?');
            $q->execute([$row['reservation_key'],$uid,SF_CANVAS_PROJECT_IDEA_SOURCE]);$settlement=$q->fetchColumn()?:'unavailable';
        }
        return ['stage'=>'planning','state'=>$row['state'],'last_update'=>$row['updated_at'],'token_settlement'=>$settlement,
            'active_tokens_recorded'=>isset($row['active_tokens_used'])?(int)$row['active_tokens_used']:null,
            'elapsed_seconds'=>max(0,($row['state']==='processing'?time():strtotime($row['updated_at']))-strtotime($row['created_at'])),'checks'=>[]];
    }
    if($kind!=='proposal'||!ctype_digit($id))throw new InvalidArgumentException('Choose a project report.');
    $row=sf_canvas_project_get($uid,(int)$id);
    if(!$row)throw new InvalidArgumentException('This project is unavailable.');
    $result=['stage'=>'project','state'=>$row['status'],'last_update'=>$row['updated_at'],
        'elapsed_seconds'=>max(0,strtotime($row['updated_at'])-strtotime($row['created_at'])),'source_count'=>count($row['source_scene_ids'])];
    if($row['scene_id']&&sf_agent_scene_history_get($uid,$row['scene_id']))return $result+sf_canvas_workspace_version($uid,$row['scene_id'])['report'];
    return $result+['token_settlement'=>$row['request_id']?'build result pending':'no build charge recorded','checks'=>[]];
}

function sf_canvas_workspace_version(int $uid,int $id):array {
    $scene=sf_agent_scene_history_get($uid,$id);
    if(!$scene)throw new InvalidArgumentException('This saved version is unavailable.');
    $workflow=sf_canvas_build_workflow_for_scene($uid,$id);
    $uses=sf_canvas_access_public_uses($scene['html'],$scene['artist_inputs']['me_tools']??null,$scene['artist_inputs']['data_sources']??[],$scene['js']??'');
    $inputs=$scene['artist_inputs']??[];
    $images=sf_agent_canvas_image_bindings($scene);
    $details=['brief'=>$scene['design_brief']??null,'song'=>$scene['track_id'],'music'=>$scene['music_inputs']??null,
        'playlists'=>$scene['playlist_inputs']??null,'resources'=>$inputs,'images'=>$images,'permissions'=>$uses,
        'review'=>$workflow['state']??(($scene['workflow_required']??false)?(sf_canvas_build_workflow_verified_derivative($uid,$scene)?'verified derivative':'awaiting verification'):'no recorded review')];
    $fields=['id','title','created_at','previous_id','canvas_kind'];
    $children=sf_db()->prepare('SELECT id,title FROM agent_scene_history WHERE user_id=? AND previous_id=? ORDER BY id DESC LIMIT 25');
    $children->execute([$uid,$id]);
    $publications=[];
    if(sf_canvas_gallery_exists()){
        $q=sf_db()->prepare('SELECT id,title,status FROM canvas_gallery_entries WHERE user_id=? AND source_scene_id=? ORDER BY submitted_at DESC,id DESC');
        $q->execute([$uid,$id]);$publications=$q->fetchAll(PDO::FETCH_ASSOC);
    }
    $steps=$workflow['steps']??[];
    $summary=['version_id'=>$id,'canvas_kind'=>$scene['canvas_kind'],'review'=>$details['review'],
        'step_count'=>count($steps),'active_tokens_recorded'=>$workflow['total_active_tokens_used']??null,
        'elapsed_seconds'=>$workflow?max(0,strtotime($workflow['updated_at'])-strtotime($workflow['created_at'])):null,
        'selected_songs'=>count($scene['music_inputs']['track_ids']??[]),'image_count'=>count($images),
        'publication_states'=>array_count_values(array_column($publications,'status'))]+sf_canvas_workspace_checks($workflow);
    sf_agent_scene_request_ensure_schema();
    $charges=sf_db()->prepare('SELECT state,active_tokens_used FROM agent_scene_requests WHERE user_id=? AND scene_id=?');
    $charges->execute([$uid,$id]);$charge=$charges->fetch(PDO::FETCH_ASSOC);
    $summary['token_settlement']=isset($charge['active_tokens_used'])?'build usage recorded':($charge['state']??'no recorded build charge');
    if($summary['active_tokens_recorded']===null&&isset($charge['active_tokens_used']))$summary['active_tokens_recorded']=(int)$charge['active_tokens_used'];
    return array_intersect_key($scene,array_flip($fields))+['details'=>$details,'children'=>$children->fetchAll(PDO::FETCH_ASSOC),'publications'=>$publications,'report'=>$summary,'workflow_request'=>$workflow['request_id']??null];
}

function sf_canvas_workspace_restore(int $uid,int $id,string $request):int {
    sf_agent_scene_request_ensure_schema();sf_privacy_ensure_schema();
    $epoch=sf_agent_scene_history_epoch($uid);$fingerprint=hash('sha256','restore-version:'.$id);
    if(!sf_agent_scene_request_claim($uid,$request,$fingerprint,$epoch)){
        $old=sf_agent_scene_request_get($uid,$request);
        if(($old['state']??'')==='ready')return (int)$old['scene_id'];
        throw new SfCanvasProjectConflict('This restore is pending or no longer available.');
    }
    $db=sf_db();$db->beginTransaction();
    try{
        sf_agent_scene_history_lock_account($db,$uid);
        $scene=sf_agent_scene_history_get($uid,$id);
        if(!$scene)throw new InvalidArgumentException('The original version is unavailable.');
        unset($scene['verification_parent_id']);
        // A copy must inherit the original verification requirement, including older workflow-managed rows.
        if(($scene['workflow_required']??false)||sf_canvas_build_workflow_for_scene($uid,$id)!==null){
            if(!sf_canvas_gallery_eligible($uid,$scene))throw new SfCanvasProjectConflict('Finish reviewing the original version before restoring it.');
            $scene['workflow_required']=true;$scene['verification_parent_id']=$id;
        }
        $saved=sf_agent_scene_history_save($uid,$scene,$id,$epoch);
        sf_agent_scene_request_finish($uid,$request,$saved['id'],0,null,'standard');
        $db->commit();return $saved['id'];
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();sf_agent_scene_request_fail($uid,$request,$epoch);throw $e;}
}
