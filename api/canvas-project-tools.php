<?php
declare(strict_types=1);
require_once __DIR__.'/canvas-workspace.php';
require_once __DIR__.'/canvas-gallery-assets.php';

function sf_canvas_project_label(int $uid,array $request):void {
    $field=$request['field']??'';$value=$request['value']??null;
    if(!in_array($field,['project_name','pinned','archived'],true))throw new InvalidArgumentException('Choose a project setting.');
    if($field==='project_name'){
        if(!is_string($value)||preg_match('/^[^\p{C}]{0,80}$/uD',$value)!==1)throw new InvalidArgumentException('Use up to 80 characters on one line.');
        $value=trim($value);if($value==='')$value=null;
    }elseif(!in_array($value,[0,1],true))throw new InvalidArgumentException('Invalid project setting.');
    $options=['tab'=>'projects','card'=>$request['id']??0];
    sf_canvas_project_cards($uid,$options); // Initialize dependent schemas before locking.
    $db=sf_db();$db->beginTransaction();
    try{
        sf_agent_scene_history_lock_account($db,$uid);
        $card=sf_canvas_project_cards($uid,$options)['items'][0]??null;
        if(!$card)throw new InvalidArgumentException('Project unavailable.');
        if($card[$field]!==$value){
            if($card[$field]!==($request['expected']??null))throw new SfCanvasProjectConflict('Project changed. Reopen the card and try again.');
            $key=$card['label_key'];
            $query=$db->prepare('SELECT project_key FROM canvas_project_labels WHERE user_id=? AND project_key=?');
            $query->execute([$uid,$key]);$exists=$query->fetchColumn()!==false;$query->closeCursor();
            if(!$exists)$db->prepare('INSERT INTO canvas_project_labels(user_id,project_key) VALUES(?,?)')->execute([$uid,$key]);
            $db->prepare("UPDATE canvas_project_labels SET $field=? WHERE user_id=? AND project_key=?")->execute([$value,$uid,$key]);
        }
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

function sf_checkpoint_review_row(int $id):array {
    sf_agent_scene_history_ensure_schema();
    $q=sf_db()->prepare("SELECT s.id,s.user_id,s.checkpoint_name,s.review_key,s.checkpoint_notes FROM agent_scene_history s JOIN users u ON u.id=s.user_id AND u.status='active' WHERE s.id=?");
    $q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)throw new InvalidArgumentException('Checkpoint unavailable.');
    return $row;
}
function sf_checkpoint_share(int $uid,int $id,bool $enable):array {
    sf_agent_scene_history_ensure_schema();$db=sf_db();$db->beginTransaction();
    try{
        sf_agent_scene_history_lock_account($db,$uid);
        $row=sf_checkpoint_review_row($id);
        if((int)$row['user_id']!==$uid||!$row['checkpoint_name'])throw new InvalidArgumentException('Choose your own named checkpoint.');
        $key=$enable?($row['review_key']??bin2hex(random_bytes(32))):null;
        $db->prepare('UPDATE agent_scene_history SET review_key=? WHERE user_id=? AND id=?')->execute([$key,$uid,$id]);
        $db->commit();return ['key'=>$key];
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function sf_checkpoint_authorize(array $request):array {
    $row=sf_checkpoint_review_row((int)($request['id']??0));$key=$request['key']??null;
    if(!$row['checkpoint_name']||!is_string($row['review_key'])||!is_string($key)||!hash_equals($row['review_key'],$key))
        throw new InvalidArgumentException('This review link is unavailable.');
    return $row;
}
function sf_checkpoint_tracks(array $scene):array {
    $tracks=$scene['music_inputs']['track_ids']??[];
    if($scene['track_id']!=='')array_unshift($tracks,$scene['track_id']);
    foreach($scene['playlist_manifest']['playlists']??[] as $list)foreach($list['items'] as $item)
        if(!empty($item['available']))$tracks[]=$item['track_id'];
    return ['all'=>($scene['music_inputs']['mode']??'')==='all','ids'=>array_values(array_unique($tracks))];
}
function sf_checkpoint_add_note(array $request):void {
    $row=sf_checkpoint_authorize($request);$db=sf_db();
    $text=$request['text']??null;$at=$request['seconds']??null;$track=$request['track']??null;
    if(!is_string($text)||trim($text)===''||preg_match('/^.{1,1000}$/suD',$text)!==1||!is_int($at)||$at<0||$at>86400||
        !is_string($track)||strlen($track)>160||!is_string($request['nonce']??null)||!preg_match('/^[a-f0-9]{32}$/D',$request['nonce']))
        throw new InvalidArgumentException('Enter a comment and a valid playback time.');
    if($track===''&&$at!==0)throw new InvalidArgumentException('Choose a song for a timestamped comment.');
    $scene=sf_agent_scene_history_get((int)$row['user_id'],(int)$row['id']);$music=sf_checkpoint_tracks($scene);
    if($track!==''&&!in_array($track,$music['ids'],true)&&!($music['all']&&in_array($track,array_column(sf_agent_canvas_music_catalog()['tracks'],'track_id'),true)))
        throw new InvalidArgumentException('Choose a song from this checkpoint.');
    $db->beginTransaction();
    try{
        if($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')$db->prepare('UPDATE agent_scene_history SET id=id WHERE id=?')->execute([$row['id']]);
        else sf_agent_scene_history_lock_account($db,(int)$row['user_id']);
        $row=sf_checkpoint_authorize($request);
        $notes=json_decode($row['checkpoint_notes']??'[]',true,8,JSON_THROW_ON_ERROR);
        foreach($notes as $note)if($note['nonce']===$request['nonce']){$db->commit();return;}
        if(count($notes)>=100)throw new InvalidArgumentException('This checkpoint has reached its feedback limit.');
        $notes[]=['nonce'=>$request['nonce'],'text'=>trim($text),'seconds'=>$at,'track'=>$track,'checkpoint'=>$row['checkpoint_name'],'created'=>gmdate('c')];
        $db->prepare('UPDATE agent_scene_history SET checkpoint_notes=? WHERE id=?')->execute([json_encode($notes,JSON_THROW_ON_ERROR),$row['id']]);
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
