<?php
declare(strict_types=1);
require_once __DIR__.'/canvas-workspace.php';

class SfCanvasDraftUnavailable extends InvalidArgumentException {}
class SfCanvasDraftRetired extends SfCanvasProjectConflict {}

function sf_canvas_edit_draft(int $uid,int $id):array {
    sf_agent_scene_history_ensure_schema();
    $q=sf_db()->prepare('SELECT id,title,edit_draft_revision,edit_draft_retired_revision,edit_draft_json FROM agent_scene_history WHERE user_id=? AND id=?');
    $q->execute([$uid,$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)throw new SfCanvasDraftUnavailable('This private Canvas version is unavailable.');
    return ['id'=>(int)$row['id'],'title'=>$row['title'],'revision'=>(int)$row['edit_draft_revision'],
        'retired_revision'=>(int)$row['edit_draft_retired_revision'],'choices'=>json_decode($row['edit_draft_json']??'[]',true,8,JSON_THROW_ON_ERROR)];
}

function sf_canvas_edit_draft_latest(int $uid,int $id):int {
    $q=sf_db()->prepare(sf_canvas_family_query().' SELECT MAX(other.id) FROM family f JOIN family other ON other.root=f.root WHERE f.id=?');
    $q->execute([$uid,$id]);return (int)$q->fetchColumn();
}

function sf_canvas_edit_draft_store(int $uid,array $draft,array $choices,bool $retire=false):array {
    if($draft['choices']===$choices)return $draft;
    if($retire)$draft['retired_revision']=$draft['revision']+1;
    $q=sf_db()->prepare('UPDATE agent_scene_history SET edit_draft_json=?,edit_draft_retired_revision=?,edit_draft_revision=edit_draft_revision+1 WHERE user_id=? AND id=? AND edit_draft_revision=?');
    $q->execute([$choices?json_encode($choices,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE):null,$draft['retired_revision'],$uid,$draft['id'],$draft['revision']]);
    if($q->rowCount()!==1)throw new SfCanvasProjectConflict('The draft changed. Reopen it and try again.');
    $draft['choices']=$choices;$draft['revision']++;return $draft;
}

function sf_canvas_edit_draft_validate_text(mixed $text):void {
    if(!is_string($text)||strlen($text)>1048576||!preg_match('/^\s*\/edit\s+\S/iu',$text)||preg_match('/[\x00-\x08\x0a-\x1f\x7f]/u',$text))
        throw new InvalidArgumentException('Enter a single-line /edit instruction for this version.');
}

function sf_canvas_edit_draft_change(int $uid,int $id,string $action,array $request):array {
    sf_agent_scene_history_ensure_schema();$db=sf_db();
    $db->beginTransaction();
    try{
        // Acquire the write lock before reading, including on SQLite's deferred transactions.
        if($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
            $db->prepare('UPDATE agent_scene_history SET edit_draft_revision=edit_draft_revision WHERE user_id=? AND id=?')->execute([$uid,$id]);
        }else sf_agent_scene_history_lock_account($db,$uid);
        $draft=sf_canvas_edit_draft($uid,$id);$choices=$draft['choices'];
        $expected=$request['revision']??null;
        $selected=null;
        foreach($choices as $choice)if($choice['key']===($request['key']??null))$selected=$choice;
        switch($action){
            case 'draft_save':
                $text=$request['text']??null;
                sf_canvas_edit_draft_validate_text($text);
                if(!is_int($expected)||$expected<0||$expected>$draft['revision'])throw new InvalidArgumentException('Invalid draft revision.');
                if($expected<$draft['retired_revision'])
                    throw new SfCanvasDraftRetired('This draft was sent, discarded or resolved on another device.');
                if(in_array($text,array_column($choices,'text'),true))break;
                if(!$choices&&$expected<$draft['revision'])
                    throw new SfCanvasDraftRetired('This edit was already sent or discarded. Reopen the project to continue.');
                $feedback=$expected===$draft['revision']&&count($choices)===1&&!empty($choices[0]['from_feedback']);
                if($expected===$draft['revision']&&count($choices)<=1)$choices=[];
                if(count($choices)>=8)throw new SfCanvasProjectConflict('Choose a saved text before adding another edit.');
                $choices[]=['key'=>bin2hex(random_bytes(16)),'text'=>$text]+($feedback?['from_feedback'=>true]:[]);
                break;
            case 'draft_resolve':
            case 'draft_discard':
                if($expected!==$draft['revision']||!$selected)throw new SfCanvasProjectConflict('The saved texts changed. Reopen the draft to review them.');
                $choices=$action==='draft_resolve'?[$selected]:array_values(array_filter($choices,fn($c)=>$c['key']!==$selected['key']));
                break;
            case 'draft_copy':
                if(!$selected||$expected!==$draft['revision'])throw new SfCanvasProjectConflict('The original draft changed. Review it before copying.');
                $latest=sf_canvas_edit_draft_latest($uid,$id);
                if($latest===$id||$latest!==($request['target']??null))throw new SfCanvasProjectConflict('The latest version changed. Reopen the draft before copying.');
                $draft=sf_canvas_edit_draft($uid,$latest);$choices=$draft['choices'];
                if(in_array($selected['text'],array_column($choices,'text'),true))break;
                if(count($choices)>=8)throw new SfCanvasProjectConflict('Choose a saved text on the latest version first.');
                $choices[]=['key'=>bin2hex(random_bytes(16))]+$selected;break;
            case 'submitted':
            case 'retry':
                if($selected){
                    foreach($choices as $i=>$c)if($c['key']===$selected['key']){
                        if($action==='retry')$choices[$i]['key']=bin2hex(random_bytes(16));else unset($choices[$i]);
                    }
                    $choices=array_values($choices);
                }
                break;
            default:throw new InvalidArgumentException('Unknown edit draft action.');
        }
        $result=sf_canvas_edit_draft_store($uid,$draft,$choices,in_array($action,['submitted','draft_discard','draft_resolve'],true));
        // Planning can finish after another device has already replaced the submitted choice.
        if($action==='submitted'&&!$selected&&isset($request['started_revision'])){
            $floor=min($draft['revision'],$request['started_revision']+1);
            if($floor>$draft['retired_revision']){
                $db->prepare('UPDATE agent_scene_history SET edit_draft_retired_revision=? WHERE user_id=? AND id=?')->execute([$floor,$uid,$id]);
                $result['retired_revision']=$floor;
            }
        }
        $db->commit();return $result;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

function sf_canvas_edit_draft_plan(array $user,array $request):array {
    $uid=(int)$user['id'];$id=$request['draft_version'];$key=sf_agent_scene_request_id($request['request_id']??null);
    if(!is_int($id)||$id<1||($request['project']['previous_id']??null)!==$id)throw new InvalidArgumentException('Open the saved parent version before sending.');
    $draft=sf_canvas_edit_draft($uid,$id);
    sf_canvas_project_ideas_schema();
    // Exact retries go through the normal planner's owner, request and fingerprint checks.
    $firstAttempt=!sf_canvas_project_ideas_row($uid,$key);
    if($firstAttempt&&(count($draft['choices'])!==1||$draft['choices'][0]['key']!==$key))
        throw new SfCanvasProjectConflict('The saved draft changed. Review its texts before sending.');
    try{$result=sf_canvas_project_ideas_plan($user,$request);}
    catch(Throwable $e){
        if((sf_canvas_project_ideas_row($uid,$key)['state']??'')==='failed')sf_canvas_edit_draft_change($uid,$id,'retry',['key'=>$key]);
        throw $e;
    }
    if(isset($result['proposal'])||isset($result['project']))sf_canvas_edit_draft_change($uid,$id,'submitted',['key'=>$key,'started_revision'=>$firstAttempt?$draft['revision']:null]);
    elseif(($result['state']??'')==='failed')sf_canvas_edit_draft_change($uid,$id,'retry',['key'=>$key]);
    return $result;
}
