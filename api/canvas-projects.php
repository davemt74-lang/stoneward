<?php
declare(strict_types=1);
@ini_set('display_errors','0');
try{
    require __DIR__.'/bootstrap.php';
    header('Cache-Control: private, no-store');
    $method=$_SERVER['REQUEST_METHOD']??'GET';
    if(!in_array($method,['GET','POST'],true)){header('Allow: GET, POST');sf_json_response(['ok'=>false,'error'=>'method_not_allowed'],405);}
    $user=sf_require_user(false,$method==='POST');$uid=(int)$user['id'];
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    require_once __DIR__.'/canvas-projects-core.php';
    require_once __DIR__.'/canvas-feedback-core.php';
    if($method==='GET'){
        if(isset($_GET['feedback_counts'])||isset($_GET['feedback_results'])){
            require_once __DIR__.'/canvas-feedback-edits.php';
            if(isset($_GET['feedback_counts']))sf_json_response(['ok'=>true,'counts'=>(object)sf_feedback_counts($uid,$_GET['feedback_counts'])]);
            [$notes,$index]=sf_feedback_note($uid,(int)$_GET['feedback_results'],$_GET['note']??null);
            sf_json_response(['ok'=>true,'items'=>sf_feedback_results($uid,$notes[$index],(int)($_GET['before']??0))]);
        }
        if(isset($_GET['edit_draft'])){
            require_once __DIR__.'/canvas-edit-drafts.php';
            $id=filter_var($_GET['edit_draft'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if(!$id)throw new InvalidArgumentException('Choose a saved version.');
            sf_json_response(['ok'=>true,'draft'=>sf_canvas_edit_draft($uid,$id),'latest_id'=>sf_canvas_edit_draft_latest($uid,$id)]);
        }
        if(isset($_GET['tab'])||isset($_GET['version'])||isset($_GET['report'])){
            require_once __DIR__.'/canvas-workspace.php';
            if(isset($_GET['report'])){
                if(!is_string($_GET['report'])||!is_string($_GET['target']??null))throw new InvalidArgumentException('Choose a project report.');
                sf_json_response(['ok'=>true,'report'=>sf_canvas_workspace_report($uid,$_GET['report'],$_GET['target'])]);
            }
            if(isset($_GET['version'])){
                $id=filter_var($_GET['version'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                if(!$id)throw new InvalidArgumentException('Choose a saved version.');
                sf_json_response(['ok'=>true,'version'=>sf_canvas_workspace_version($uid,$id)]);
            }
            sf_json_response(['ok'=>true]+sf_canvas_workspace_page($uid,$_GET));
        }
        if(($_GET['view']??'')==='chat'){
            $proposals=sf_canvas_project_list($uid,true);
            $ids=array_column($proposals,'id');$scene=filter_var($_GET['scene']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $feedback=sf_canvas_feedback_visible($uid,$ids,$scene?:null);
            $watch=$_GET['watch']??'';$states=[];
            if($watch!==''){
                if(!is_string($watch)||!preg_match('/^[1-9][0-9]{0,17}(,[1-9][0-9]{0,17}){0,59}$/D',$watch))throw new InvalidArgumentException('Invalid reviewed project list.');
                $keys=array_unique(explode(',',$watch));$states=array_fill_keys($keys,'removed');
                $marks=implode(',',array_fill(0,count($keys),'?'));
                $q=sf_db()->prepare("SELECT id,status FROM canvas_projects WHERE user_id=? AND id IN ($marks)");
                $q->execute([$uid,...$keys]);foreach($q as $row)$states[$row['id']]=$row['status'];
            }
            sf_json_response(['ok'=>true,'preferences'=>sf_canvas_project_preferences($uid),'proposals'=>$proposals,'feedback'=>$feedback,'card_states'=>(object)$states]);
        }
        if(isset($_GET['id'])){
            $id=filter_var($_GET['id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);$proposal=$id===false?null:sf_canvas_project_get($uid,$id);
            if(!$proposal)sf_json_response(['ok'=>false,'error'=>'canvas_project_not_found','message'=>'Canvas project not found.'],404);
            sf_json_response(['ok'=>true,'preferences'=>sf_canvas_project_preferences($uid),'proposal'=>$proposal,'feedback'=>sf_canvas_feedback_export($uid)]);
        }
        sf_json_response(['ok'=>true,'preferences'=>sf_canvas_project_preferences($uid),'proposals'=>sf_canvas_project_list($uid),'feedback'=>sf_canvas_feedback_export($uid)]);
    }
    $limit=2*1024*1024;$body=file_get_contents('php://input',false,null,0,$limit+1);
    if($body===false||strlen($body)>$limit)sf_json_response(['ok'=>false,'error'=>'canvas_project_too_large'],413);
    $request=json_decode($body,true,12);
    if(!is_array($request)||array_is_list($request))throw new InvalidArgumentException('Use a valid canvas project request.');
    $action=$request['action']??'';
    if(in_array($action,['draft_save','draft_resolve','draft_copy','draft_discard'],true)){
        require_once __DIR__.'/canvas-edit-drafts.php';
        if(!is_int($request['id']??null)||$request['id']<1)throw new InvalidArgumentException('Choose a saved version.');
        sf_json_response(['ok'=>true,'draft'=>sf_canvas_edit_draft_change($uid,$request['id'],$action,$request)]);
    }
    if(in_array($action,['apply_feedback','resolve_feedback'],true)){
        require_once __DIR__.'/canvas-feedback-edits.php';
        sf_json_response(['ok'=>true]+sf_feedback_edit($uid,$request));
    }
    if(in_array($action,['project_label','share_checkpoint','close_checkpoint'],true)){
        require_once __DIR__.'/canvas-project-tools.php';
        if($action==='project_label'){sf_canvas_project_label($uid,$request);sf_json_response(['ok'=>true]);}
        sf_json_response(['ok'=>true]+sf_checkpoint_share($uid,(int)($request['id']??0),$action==='share_checkpoint'));
    }
    if(in_array($action,['checkpoint','remember_edit'],true)){
        require_once __DIR__.'/canvas-workspace.php';
        sf_canvas_workspace_mark($uid,$request);sf_json_response(['ok'=>true]);
    }
    if($action==='restore_version'){
        require_once __DIR__.'/canvas-workspace.php';
        if(!is_int($request['id']??null)||$request['id']<1)throw new InvalidArgumentException('Choose a saved version.');
        sf_json_response(['ok'=>true,'id'=>sf_canvas_workspace_restore($uid,$request['id'],sf_agent_scene_request_id($request['request_id']??null))]);
    }
    if($action==='recover_plan'){
        require_once __DIR__.'/canvas-project-ideas.php';
        sf_json_response(['ok'=>true]+sf_canvas_plan_recover($user,sf_agent_scene_request_id($request['request_id']??null)));
    }
    if($action==='preferences'){
        $changes=array_intersect_key($request,array_flip(['ideas_enabled','auto_approve']));
        sf_json_response(['ok'=>true,'preferences'=>sf_canvas_project_preferences_save($uid,$changes)]);
    }
    if($action==='feedback')sf_json_response(['ok'=>true,'feedback'=>sf_canvas_feedback_set($uid,$request)]);
    if(in_array($action,['approve','cancel'],true)){
        $id=$request['id']??null;if(!is_int($id)||$id<1||sf_canvas_project_get($uid,$id)===null)sf_json_response(['ok'=>false,'error'=>'canvas_project_not_found','message'=>'Canvas project not found.'],404);
        $proposal=$action==='approve'?sf_canvas_project_approve($uid,$id):sf_canvas_project_cancel($uid,$id);
        sf_json_response(['ok'=>true,'preferences'=>sf_canvas_project_preferences($uid),'proposal'=>$proposal]);
    }
    if($action==='propose'){
        if(!is_array($request['project']??null))throw new InvalidArgumentException('Describe a canvas project.');
        $project=sf_canvas_project_bind_playlists($uid,sf_canvas_project_normalize($request['project']));
        if(array_key_exists('draft_version',$request)&&(!isset($request['request_id'])||isset($request['reuse_id'])))throw new InvalidArgumentException('Send the saved edit through its original request.');
        if(isset($request['reuse_id'])){
            if(!is_int($request['reuse_id'])||$request['reuse_id']<1)throw new InvalidArgumentException('Choose a canvas project.');
            $reuse=sf_canvas_project_reuse($uid,$request['reuse_id'],$project);
            if($reuse!==null)sf_json_response(['ok'=>true,'preferences'=>sf_canvas_project_preferences($uid),'proposal'=>$reuse]);
        }
        if(isset($request['request_id'])){
            require_once __DIR__.'/canvas-project-ideas.php';
            if(isset($request['draft_version'])){require_once __DIR__.'/canvas-edit-drafts.php';$result=sf_canvas_edit_draft_plan($user,$request);}
            else $result=sf_canvas_project_ideas_plan($user,$request);
            if(isset($result['project']))$result['proposal']=$result['project'];
            sf_json_response(['ok'=>true,'preferences'=>sf_canvas_project_preferences($uid)]+$result,($result['state']??'')==='processing'?202:200);
        }
        sf_json_response(['ok'=>true,'preferences'=>sf_canvas_project_preferences($uid),'proposal'=>sf_canvas_project_propose($user,$request)],201);
    }
    if($action==='suggest'){
        require_once __DIR__.'/canvas-project-ideas.php';
        $result=sf_canvas_project_ideas_suggest($user,$request);
        if(isset($result['project']))$result['proposal']=$result['project'];
        sf_json_response(['ok'=>true,'preferences'=>sf_canvas_project_preferences($uid)]+$result,($result['state']??'')==='processing'?202:200);
    }
    if($action==='discuss'){
        require_once __DIR__.'/canvas-project-ideas.php';
        $result=sf_canvas_project_ideas_discuss($user,$request);
        sf_json_response(['ok'=>true,'preferences'=>sf_canvas_project_preferences($uid)]+$result,($result['state']??'')==='processing'?202:200);
    }
    throw new InvalidArgumentException('Choose a supported canvas project action.');
}catch(SfCanvasProjectApprovalRequired $error){sf_json_response(['ok'=>false,'error'=>'canvas_project_approval_required','message'=>$error->getMessage()],409);
}catch(SfCanvasDraftUnavailable $error){sf_json_response(['ok'=>false,'error'=>'canvas_draft_unavailable','message'=>$error->getMessage()],422);
}catch(SfCanvasDraftRetired $error){sf_json_response(['ok'=>false,'error'=>'canvas_draft_retired','message'=>$error->getMessage()],409);
}catch(SfCanvasProjectConflict $error){sf_json_response(['ok'=>false,'error'=>'canvas_project_conflict','message'=>$error->getMessage()],409);
}catch(InvalidArgumentException|DomainException $error){sf_json_response(['ok'=>false,'error'=>'invalid_canvas_project','message'=>$error->getMessage()],422);
}catch(Throwable $error){
    if(function_exists('sf_json_response')&&$error->getMessage()==='ACTIVE_TOKENS_REQUIRED')sf_json_response(['ok'=>false,'error'=>'active_tokens_required','message'=>'More Active Tokens are required to plan this canvas.'],402);
    error_log('[Stonefellow canvas project] '.get_class($error));
    if(function_exists('sf_json_response'))sf_json_response(['ok'=>false,'error'=>'canvas_project_unavailable','message'=>'Canvas projects are temporarily unavailable.'],503);
    http_response_code(503);header('Content-Type: application/json; charset=utf-8');echo '{"ok":false,"error":"canvas_project_unavailable"}';
}
