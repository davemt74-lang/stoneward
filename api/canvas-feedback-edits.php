<?php
declare(strict_types=1);
require_once __DIR__.'/canvas-project-tools.php';
require_once __DIR__.'/canvas-edit-drafts.php';

function sf_feedback_note(int $uid,int $id,mixed $nonce):array {
    $row=sf_checkpoint_review_row($id);
    if((int)$row['user_id']!==$uid)throw new InvalidArgumentException('Feedback unavailable.');
    $notes=json_decode($row['checkpoint_notes']??'[]',true,8,JSON_THROW_ON_ERROR);
    foreach($notes as $index=>$note)if($note['nonce']===$nonce)return [$notes,$index];
    throw new InvalidArgumentException('Feedback unavailable.');
}

// Results must descend from the chosen draft version and postdate its application.
function sf_feedback_results(int $uid,array $note,int $before=0,int $exact=0):array {
    if(empty($note['application']))return [];
    $application=$note['application'];
    $sql='WITH RECURSIVE revisions(id,title) AS (
        SELECT id,title FROM agent_scene_history WHERE user_id=? AND previous_id=? AND id>?
        UNION ALL SELECT s.id,s.title FROM agent_scene_history s JOIN revisions r ON s.previous_id=r.id WHERE s.user_id=? AND s.id>r.id
    ) SELECT id,title FROM revisions WHERE id>?';
    $args=[$uid,$application['target'],$application['target'],$uid,$application['latest_at_save']];
    if($before){$sql.=' AND id<?';$args[]=$before;}
    if($exact){$sql.=' AND id=?';$args[]=$exact;}
    $q=sf_db()->prepare($sql.' ORDER BY id DESC LIMIT 25');$q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC);
}

function sf_feedback_edit(int $uid,array $request):array {
    $id=$request['id']??0;$target=$request['target']??0;
    if(!is_int($id)||!is_int($target)||$id<1||$target<1)throw new InvalidArgumentException('Choose a saved version.');
    sf_agent_scene_history_ensure_schema();$db=sf_db();$db->beginTransaction();
    try{
        if($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
            $db->prepare('UPDATE agent_scene_history SET id=id WHERE id=? AND user_id=?')->execute([$id,$uid]);
        }else sf_agent_scene_history_lock_account($db,$uid);
        [$notes,$index]=sf_feedback_note($uid,$id,$request['note']??null);$note=$notes[$index];
        $application=$note['application']??null;
        $resolve=$request['action']==='resolve_feedback';
        if($resolve){
            if(($note['resolved_in']??null)===$target){$db->commit();return ['resolved_in'=>$target];}
            if(isset($note['resolved_in'])||($request['application']??null)!==($application['key']??null)||!sf_feedback_results($uid,$note,0,$target))
                throw new SfCanvasProjectConflict('Choose a saved result of this edit. Reopen the feedback to see current versions.');
            $notes[$index]['resolved_in']=$target;
            $notes[$index]['resolved_at']=gmdate('c');
        }else{
            $operation=sf_agent_scene_request_id($request['operation']??'');
            if(isset($note['resolved_in']))throw new SfCanvasProjectConflict('This feedback is already resolved.');
            if($application&&$application['key']===$operation&&$application['target']===$target){$db->commit();return ['target'=>$target];}
            if(($request['application']??null)!==($application['key']??null))throw new SfCanvasProjectConflict('Another device applied this feedback. Reopen the comment.');
            $latest=sf_canvas_edit_draft_latest($uid,$id);
            if($target!==$id&&$target!==$latest)throw new SfCanvasProjectConflict('The latest version changed. Choose the version again.');
            $draft=sf_canvas_edit_draft($uid,$target);
            if($draft['revision']!==($request['revision']??null)||count($draft['choices'])>1)
                throw new SfCanvasProjectConflict('The saved draft changed. Review its current text before combining edits.');
            $text=$request['text']??null;
            sf_canvas_edit_draft_validate_text($text);
            sf_canvas_edit_draft_store($uid,$draft,[['key'=>bin2hex(random_bytes(16)),'text'=>$text,'from_feedback'=>true]]);
            $notes[$index]['application']=['key'=>$operation,'target'=>$target,'latest_at_save'=>$latest];
        }
        $db->prepare('UPDATE agent_scene_history SET checkpoint_notes=?,feedback_resolved_count=? WHERE id=? AND user_id=?')
            ->execute([json_encode($notes,JSON_THROW_ON_ERROR),count(array_column($notes,'resolved_in')),$id,$uid]);
        $db->commit();return $resolve?['resolved_in'=>$target]:['target'=>$target];
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

function sf_feedback_counts(int $uid,mixed $cards):array {
    if(!is_string($cards)||!preg_match('/^[1-9][0-9]{0,17}(,[1-9][0-9]{0,17}){0,63}$/D',$cards))throw new InvalidArgumentException('Choose project cards.');
    $ids=array_map('intval',explode(',',$cards));
    sf_agent_scene_history_ensure_schema();$marks=implode(',',array_fill(0,count($ids),'CAST(? AS SIGNED)'));
    $q=sf_db()->prepare(sf_canvas_family_query()." SELECT f.root AS id,SUM(s.open_feedback) AS total FROM family f JOIN owned s ON s.id=f.id WHERE f.root IN ($marks) GROUP BY f.root");
    $q->execute([$uid,...$ids]);return $q->fetchAll(PDO::FETCH_KEY_PAIR);
}
