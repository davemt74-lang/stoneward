<?php
declare(strict_types=1);
require_once __DIR__.'/canvas-gallery-core.php';
require_once __DIR__.'/canvas-project-ideas.php';
require_once __DIR__.'/canvas-access-core.php';
require_once __DIR__.'/agent-scene-core.php';

function sf_canvas_workspace_page(int $uid,array $options):array {
    $tab=$options['tab']??'saved';
    if(in_array($tab,['projects','project_versions'],true))return sf_canvas_project_cards($uid,$options);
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
    $mark=sf_db()->prepare(sf_canvas_family_query().'
        SELECT s.checkpoint_name,s.checkpoint_notes,(s.review_key IS NOT NULL) AS shared,(SELECT MAX(other.id) FROM family other WHERE other.root=f.root) AS latest_id
        FROM agent_scene_history s JOIN family f ON f.id=s.id WHERE s.id=?');
    $mark->execute([$uid,$id]);$metadata=$mark->fetch(PDO::FETCH_ASSOC);
    $scene['checkpoint_name']=$metadata['checkpoint_name']??null;$scene['latest_id']=(int)($metadata['latest_id']??$id);
    $fields[]='checkpoint_name';$fields[]='latest_id';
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
    require_once __DIR__.'/canvas-project-tools.php';
    return array_intersect_key($scene,array_flip($fields))+['tracks'=>sf_checkpoint_tracks($scene),
        'playlists'=>array_map(static fn($list)=>['title'=>$list['title'],'ids'=>array_values(array_column(array_filter($list['items'],static fn($i)=>$i['available']),'track_id'))],$scene['playlist_manifest']['playlists']??[]),
        'notes'=>json_decode($metadata['checkpoint_notes']??'[]',true,8,JSON_THROW_ON_ERROR),'shared'=>!empty($metadata['shared']),'details'=>$details,'children'=>$children->fetchAll(PDO::FETCH_ASSOC),'publications'=>$publications,'report'=>$summary,'workflow_request'=>$workflow['request_id']??null];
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

// Current saves carry a host-assigned lineage key. Walk only older rows lacking it;
// an orphaned legacy version remains accessible as its own project.
function sf_canvas_family_query():string {
    $length=sf_db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'json_array_length':'JSON_LENGTH';
    return "WITH RECURSIVE owned AS (
        SELECT id,title,previous_id,access_root_id,checkpoint_name,(track_id<>'' OR music_inputs IS NOT NULL OR playlist_inputs IS NOT NULL) AS has_music,(checkpoint_notes IS NOT NULL) AS has_feedback,COALESCE($length(checkpoint_notes),0)-feedback_resolved_count AS open_feedback,(edit_draft_json IS NOT NULL) AS has_draft,resume_at,created_at,workflow_required
        FROM agent_scene_history WHERE user_id=?
    ), legacy(id,root) AS (
        SELECT s.id,COALESCE(parent.access_root_id,s.id) FROM owned s
        LEFT JOIN owned parent ON parent.id=s.previous_id
        WHERE s.access_root_id IS NULL AND (parent.id IS NULL OR parent.access_root_id IS NOT NULL)
        UNION ALL
        SELECT s.id,f.root FROM legacy f JOIN owned s ON s.previous_id=f.id
        WHERE s.access_root_id IS NULL AND s.id>f.id
    ), family(id,root) AS (
        SELECT id,access_root_id FROM owned WHERE access_root_id IS NOT NULL
        UNION ALL SELECT id,root FROM legacy
    )";
}

function sf_canvas_project_cards(int $uid,array $options):array {
    sf_agent_scene_history_ensure_schema();
    $term='%'.strtr(sf_canvas_gallery_text($options['q']??'',960),['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
    $sql=sf_canvas_family_query();$args=[$uid];
    $before=$options['before']??'';
    $versions=$options['tab']==='project_versions';
    if($versions){
        $root=filter_var($options['root']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if(!$root)throw new InvalidArgumentException('Choose a project.');
        $sql.=" SELECT s.id,s.title,s.checkpoint_name,s.has_draft,s.has_feedback,s.created_at FROM family f JOIN owned s ON s.id=f.id
                WHERE f.root=CAST(? AS SIGNED) AND (LOWER(s.title) LIKE LOWER(?) ESCAPE '!' OR LOWER(s.checkpoint_name) LIKE LOWER(?) ESCAPE '!')";
        array_push($args,$root,$term,$term);
        if(($options['drafts']??'')==='1')$sql.=' AND s.has_draft=1';
        if(($options['feedback']??'')==='1')$sql.=' AND s.has_feedback=1';
        if(($options['checkpoints']??'')==='1')$sql.=' AND s.checkpoint_name IS NOT NULL';
        if($before!==''){
            if(!filter_var($before,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]))throw new InvalidArgumentException('Invalid version page.');
            $sql.=' AND s.id<?';$args[]=$before;
        }
        $sql.=' ORDER BY s.id DESC LIMIT 25';
    }else{
        sf_canvas_project_ensure_schema();sf_canvas_build_workflow_ensure_schema();sf_agent_scene_request_ensure_schema();
        // Source references can inspire independent projects. Only the actual edit parent or
        // the build's saved result can attach an outstanding proposal to a version family.
        $sql.=", pending AS (
            SELECT p.id,p.title,p.status,p.request_id,p.scene_id,
                COALESCE(result.root,parent.root,-CAST(p.id AS SIGNED)) AS root,
                COALESCE(j.updated_at,p.updated_at) AS activity,j.state,r.state AS request_state,
                j.original_scene_id,scene.workflow_required
            FROM canvas_projects p
            LEFT JOIN family result ON result.id=p.scene_id
            LEFT JOIN family parent ON parent.id=CAST(JSON_EXTRACT(p.project_json,'$.previous_id') AS SIGNED)
            LEFT JOIN owned scene ON scene.id=p.scene_id
            LEFT JOIN canvas_build_jobs j ON j.user_id=p.user_id AND j.request_id=p.request_id
            LEFT JOIN agent_scene_requests r ON r.user_id=p.user_id AND r.request_id=p.request_id
            WHERE p.user_id=? AND (p.status IN ('awaiting_approval','approved','building') OR
                (p.status='built' AND scene.id IS NOT NULL AND
                (j.state IN ('testing','reviewing','needs_repair','repairing','ready','needs_attention','failed') OR
                 (j.request_id IS NULL AND scene.workflow_required=1))))
        ), events AS (
            SELECT f.root,s.id AS target,s.title,s.checkpoint_name,COALESCE(s.resume_at,s.created_at) AS activity,
                s.has_draft,1 AS is_version,0 AS is_approval,'edit' AS next_action,NULL AS request_id,1 AS priority
            FROM family f JOIN owned s ON s.id=f.id
            UNION ALL
            SELECT root,CASE WHEN status IN ('approved','awaiting_approval') THEN id
                ELSE COALESCE(original_scene_id,scene_id,id) END,
                title,NULL,activity,0,0,CASE WHEN status IN ('approved','awaiting_approval') THEN 1 ELSE 0 END,
                CASE WHEN status IN ('approved','awaiting_approval') THEN 'approval'
                    WHEN request_state='review' THEN 'image_review'
                    WHEN state IN ('testing','reviewing','needs_repair','repairing','ready') OR
                         (state IS NULL AND workflow_required=1) THEN 'review'
                    WHEN scene_id IS NOT NULL THEN 'inspect' ELSE 'waiting' END,
                request_id,CASE WHEN status IN ('approved','awaiting_approval') THEN 3
                    WHEN state IN ('failed','needs_attention') THEN 1 ELSE 4 END
            FROM pending
        ), ranked AS (
            SELECT e.*,ROW_NUMBER() OVER(PARTITION BY root ORDER BY priority DESC,activity DESC,target DESC) AS choice,
                MAX(activity) OVER(PARTITION BY root) AS updated_at,
                SUM(has_draft) OVER(PARTITION BY root) AS draft_count,MAX(CASE WHEN has_draft=1 THEN target END) OVER(PARTITION BY root) AS draft_id,
                SUM(is_version) OVER(PARTITION BY root) AS version_count,
                SUM(is_approval) OVER(PARTITION BY root) AS approval_count,
                COUNT(checkpoint_name) OVER(PARTITION BY root) AS checkpoint_count,
                MAX(CASE WHEN LOWER(title) LIKE LOWER(?) ESCAPE '!' OR LOWER(checkpoint_name) LIKE LOWER(?) ESCAPE '!'
                     THEN 1 ELSE 0 END) OVER(PARTITION BY root) AS matches
            FROM events e
        ), project_keys AS (
            SELECT f.root,-CAST(MIN(p.id) AS SIGNED) AS label_key FROM canvas_projects p JOIN family f ON f.id=p.scene_id
            WHERE p.user_id=? AND f.id=f.root AND COALESCE(CAST(JSON_EXTRACT(p.project_json,'$.previous_id') AS SIGNED),0)=0 GROUP BY f.root
        ), tools AS (
            SELECT f.root,MAX(CASE WHEN s.has_music=1 THEN s.id END) AS music_version,
                SUM(s.has_feedback) AS reviewed_versions,SUM(s.open_feedback) AS open_feedback
            FROM family f JOIN owned s ON s.id=f.id GROUP BY f.root
        ) SELECT r.root AS id,COALESCE(k.label_key,r.root) AS label_key,l.project_name,COALESCE(l.pinned,0) AS pinned,
            COALESCE(l.archived,0) AS archived,t.music_version,t.reviewed_versions,t.open_feedback,COALESCE(l.project_name,s.title,r.title) AS title,r.updated_at,r.target,r.title AS target_title,
            r.next_action,r.request_id,r.draft_count,r.draft_id,r.version_count,r.approval_count,r.checkpoint_count
            FROM ranked r LEFT JOIN owned s ON s.id=r.root LEFT JOIN project_keys k ON k.root=r.root LEFT JOIN tools t ON t.root=r.root
            LEFT JOIN canvas_project_labels l ON l.user_id=? AND l.project_key=COALESCE(k.label_key,r.root)
            WHERE r.choice=1 AND (r.matches=1 OR LOWER(l.project_name) LIKE LOWER(?) ESCAPE '!')";
        array_push($args,$uid,$term,$term,$uid,$uid,$term);
        if(!isset($options['card'])){$sql.=' AND COALESCE(l.archived,0)=CAST(? AS SIGNED)';$args[]=(int)(($options['archived']??'')==='1');}
        if(isset($options['card'])){
            $card=filter_var($options['card'],FILTER_VALIDATE_INT);
            if(!$card)throw new InvalidArgumentException('Choose a project.');
            $sql.=' AND r.root=CAST(? AS SIGNED)';$args[]=$card;
        }
        if($before!==''){
            if(!is_string($before)||!preg_match('/^(?:([01])~)?([0-9T:.+Z-]{10,40})~(-?[1-9][0-9]{0,17})$/D',$before,$parts))throw new InvalidArgumentException('Invalid project page.');
            $sql.=' AND (COALESCE(l.pinned,0)<CAST(? AS SIGNED) OR (COALESCE(l.pinned,0)=CAST(? AS SIGNED) AND (r.updated_at<? OR (r.updated_at=? AND r.root<CAST(? AS SIGNED)))))';array_push($args,(int)$parts[1],(int)$parts[1],$parts[2],$parts[2],$parts[3]);
        }
        $sql.=' ORDER BY pinned DESC,r.updated_at DESC,r.root DESC LIMIT 25';
    }
    $q=sf_db()->prepare($sql);$q->execute($args);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    $more=count($rows)>24;if($more)array_pop($rows);
    foreach($rows as &$row){
        foreach(['id','label_key','music_version','pinned','archived','reviewed_versions','open_feedback','target','draft_count','draft_id','has_draft','version_count','approval_count','checkpoint_count'] as $field)if(isset($row[$field]))$row[$field]=(int)$row[$field];
    }unset($row);
    $last=end($rows);
    return ['items'=>$rows,'next'=>$more?($versions?(string)$last['id']:$last['pinned'].'~'.$last['updated_at'].'~'.$last['id']):null];
}

function sf_canvas_workspace_mark(int $uid,array $input):void {
    $id=$input['id']??null;
    if(!is_int($id)||$id<1)throw new InvalidArgumentException('Choose a saved version.');
    sf_agent_scene_history_ensure_schema();
    $db=sf_db();$db->beginTransaction();
    try{
        sf_agent_scene_history_lock_account($db,$uid);
        $q=$db->prepare('SELECT checkpoint_name FROM agent_scene_history WHERE user_id=? AND id=?');
        $q->execute([$uid,$id]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if(!$row)throw new InvalidArgumentException('This version is unavailable.');
        if($input['action']==='checkpoint'){
            if(!array_key_exists('expected',$input)||!is_string($input['name']??null))throw new InvalidArgumentException('Choose a checkpoint name.');
            $name=trim($input['name']);
            if(preg_match('/[\p{C}]/u',$name)||preg_match('/^.{0,80}$/usD',$name)!==1)throw new InvalidArgumentException('Use up to 80 characters on one line.');
            $name=$name===''?null:$name;
            if($row['checkpoint_name']!==$name){
                if($row['checkpoint_name']!==$input['expected'])throw new SfCanvasProjectConflict('This checkpoint changed. Reopen the version before renaming it.');
                $db->prepare('UPDATE agent_scene_history SET checkpoint_name=?,review_key=CASE WHEN ? IS NULL THEN NULL ELSE review_key END WHERE user_id=? AND id=?')->execute([$name,$name,$uid,$id]);
            }
        }else{
            $at=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.uP');
            $db->prepare('UPDATE agent_scene_history SET resume_at=? WHERE user_id=? AND id=?')->execute([$at,$uid,$id]);
        }
        $db->commit();
    }catch(Throwable $error){if($db->inTransaction())$db->rollBack();throw $error;}
}
