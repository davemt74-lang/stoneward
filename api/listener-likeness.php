<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** Opt-in account photos are separate from public artwork, canvas attachments,
 * profile avatars and the shared video catalog. No original names or URLs. */
const SF_LIKENESS_MAX_BYTES=1400000;
const SF_LIKENESS_EMPTY='00000000000000000000000000000000';
final class SfLikenessConflict extends RuntimeException {}

function sf_likeness_exists(): bool {
    $db=sf_db();
    $sql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
        ?"SELECT 1 FROM sqlite_master WHERE type='table' AND name='listener_likenesses'"
        :"SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='listener_likenesses'";
    return $db->query($sql)->fetchColumn()!==false;
}

/** Single bounded record per account. No DDL on playback, export or closure. */
function sf_likeness_ensure_schema(): void {
    if(sf_likeness_exists())return;
    $db=sf_db();
    if($db->inTransaction())throw new LogicException('Initialize photo storage before starting the update.');
    $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $id=$mysql?'BIGINT UNSIGNED':'INTEGER';
    $payload=$mysql?'MEDIUMTEXT':'TEXT';
    $engine=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $db->exec("CREATE TABLE IF NOT EXISTS listener_likenesses (
        user_id $id NOT NULL PRIMARY KEY,revision CHAR(32) NOT NULL,consent_at VARCHAR(40) NULL,
        photo1 $payload NULL,photo2 $payload NULL,photo3 $payload NULL,
        CONSTRAINT fk_listener_likeness_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )".$engine);
}

/** Return the retired, account-specific revision for cleanup after commit.
 * Old grants are invalid immediately, even when playback history was erased. */
function sf_likeness_revoke(int $uid,bool $erase=false): string {
    if($uid<1||!sf_likeness_exists())return '';
    $db=sf_db();
    $own=!$db->inTransaction();
    if($own)$db->beginTransaction();
    try{
        if($own)sf_listening_playback_lock_user($uid);
        $q=$db->prepare('SELECT revision FROM listener_likenesses WHERE user_id=?');
        $q->execute([$uid]);$revision=(string)$q->fetchColumn();$q->closeCursor();
        if($erase){
            $q=$db->prepare('DELETE FROM listener_likenesses WHERE user_id=? AND revision=?');
            $q->execute([$uid,$revision]);
        }else{
            $q=$db->prepare('UPDATE listener_likenesses SET consent_at=NULL,revision=? WHERE user_id=? AND revision=? AND consent_at IS NOT NULL');
            $q->execute([bin2hex(random_bytes(16)),$uid,$revision]);
        }
        $retired=$q->rowCount()?$revision:'';
        if($own)$db->commit();
        return $retired;
    }catch(Throwable $e){
        if($own&&$db->inTransaction())$db->rollBack();
        throw $e;
    }
}

/** Consent changes retire every derivative made from the previous photo set.
 * Match the random revision directly: account closure can erase the associated
 * play first. Never wait on a renderer with a DB transaction or index lock open. */
function sf_likeness_retire_media(string $revision,bool $deferred=false): void {
    if($revision===''||$revision===SF_LIKENESS_EMPTY||!is_file(SF_ROOT.'/storage/runway/index.json'))return;
    try{
        if(sf_db()->inTransaction())return;
        require_once __DIR__.'/runway-hero.php';
        $active=[];
        $remove=[];
        foreach(sf_runway_read()['jobs'] as $id=>$job){
            if(($job['experience']['revision']??'')!==$revision||!isset($job['play'])||
                $id!==$job['id']||!preg_match('/^[0-9a-f]{32}$/D',$id))continue;
            if(in_array($job['state'],['ready','failed'],true))$remove[]=$id;
            else $active[]=$id;
        }
        $pending=false;
        $locks=[];
        foreach($active as $id){
            $lock=fopen(SF_RUNWAY_DIR.'/'.$id.'.lock','c');
            if(!$lock)throw new RuntimeException('Private media cleanup unavailable.');
            if(!flock($lock,$deferred?LOCK_EX:LOCK_EX|LOCK_NB)){
                fclose($lock);
                $pending=true;
                continue;
            }
            $locks[]=$lock;
            $job=sf_runway_read()['jobs'][$id]??null;
            if(($job['experience']['revision']??'')!==$revision)continue;
            if(!in_array($job['state'],['ready','failed'],true)){
                // Release unsubmitted work through the same pipeline and
                // campaign ledgers used by ordinary generation failures.
                sf_runway_fail($job,'The listener withdrew permission for this scene.');
            }
            $remove[]=$id;
        }
        if($pending&&!$deferred)register_shutdown_function('sf_likeness_retire_media',$revision,true);
        if(!$remove)return;
        sf_runway_update(static function(&$state)use($remove,$revision){
            foreach($remove as $id){
                $job=$state['jobs'][$id]??null;
                if(($job['experience']['revision']??'')!==$revision)continue;
                if(isset($job['artKey'])){
                    unset($state['artwork'][$job['artKey']]);
                    @unlink(sf_runway_art_file($job['artKey'],'scene'));
                }
                sf_film_forget_clip($state,$job);
                sf_runway_delete_files($job);
                unset($state['jobs'][$id],$state['visuals'][$id],$state['listenerArchive'][$id],$state['savedVideos'][$id]);
            }
        });
    }catch(Throwable){
        // A storage fault must not undo revocation or leak photo metadata.
        error_log('Private video cleanup incomplete. Check Runway storage and permissions.');
    }finally{
        foreach($locks??[] as $lock)fclose($lock);
    }
}

function sf_likeness_profile(int $uid): array {
    $empty=['enabled'=>false,'allowed'=>false,'revision'=>SF_LIKENESS_EMPTY,'count'=>0,'slots'=>[]];
    if($uid<1)return $empty;
    $q=sf_db()->prepare("SELECT 1 FROM users WHERE id=? AND status='active'");
    $q->execute([$uid]);
    $active=(bool)$q->fetchColumn();$q->closeCursor();
    if(!$active)return $empty;
    $privacy=sf_privacy_profile($uid);
    $allowed=$privacy['personalization_enabled']&&$privacy['listening_history_enabled'];
    $empty['allowed']=$allowed;
    if(!sf_likeness_exists())return $empty;
    $q=sf_db()->prepare('SELECT revision,consent_at,photo1 IS NOT NULL AS p1,photo2 IS NOT NULL AS p2,photo3 IS NOT NULL AS p3
        FROM listener_likenesses WHERE user_id=?');
    $q->execute([$uid]);$row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    if(!$row)return $empty;
    $revision=$row['revision'];$slots=[];
    for($slot=1;$slot<=3;$slot++){
        if(empty($row['p'.$slot]))continue;
        $url='api/streaming-likeness.php?owner='.$uid.'&slot='.$slot.'&revision='.$revision;
        $slots[]=compact('slot','url');
    }
    $count=count($slots);
    $enabled=$allowed&&$count>0&&!empty($row['consent_at']);
    return compact('enabled','allowed','revision','count','slots');
}

/** The player normalizes orientation and size on the device. Independently
 * verify actual upload bytes and strip photo details, even without PHP GD. */
function sf_likeness_upload(array $file): array {
    if(($file['error']??null)!==UPLOAD_ERR_OK||!is_string($file['tmp_name']??null)
        ||!is_uploaded_file($file['tmp_name'])||($file['size']??0)>SF_LIKENESS_MAX_BYTES)
        throw new InvalidArgumentException('Choose a JPEG or PNG photo up to 1.4 MB.');
    $bytes=file_get_contents($file['tmp_name'],false,null,0,SF_LIKENESS_MAX_BYTES+1);
    if(!is_string($bytes)||strlen($bytes)<100||strlen($bytes)>SF_LIKENESS_MAX_BYTES)
        throw new InvalidArgumentException('Choose a photo up to 1.4 MB.');
    $info=@getimagesizefromstring($bytes);
    $mime=$info['mime']??'';
    if(!in_array($mime,['image/jpeg','image/png'],true)||min($info[0],$info[1])<128||max($info[0],$info[1])>2048)
        throw new InvalidArgumentException('Choose a JPEG or PNG between 128 and 2048 pixels on each side.');
    require_once __DIR__.'/agent-canvas-photo-core.php';
    $clean=sf_agent_canvas_photo_strip_metadata($bytes,$mime);
    if($mime==='image/jpeg'&&(!str_contains($clean,"\xff\xda")||!str_ends_with($clean,"\xff\xd9")))
        throw new InvalidArgumentException('The JPEG photo is incomplete.');
    if(function_exists('imagecreatefromstring')){
        $decoded=@imagecreatefromstring($clean);
        if(!$decoded)throw new InvalidArgumentException('This photo could not be decoded.');
        unset($decoded);
    }
    return ['mime'=>$mime,'bytes'=>$clean];
}

/** Images are authenticated to the owner and slot inside the site's existing
 * encrypted storage envelope. Query one at a time to bound MySQL packet size. */
function sf_likeness_image(int $uid,string $revision,int $slot): ?array {
    if($uid<1||$slot<1||$slot>3||!preg_match('/^[a-f0-9]{32}$/D',$revision)||!sf_likeness_exists())return null;
    $q=sf_db()->prepare("SELECT p.photo$slot FROM listener_likenesses p JOIN users u ON u.id=p.user_id
        WHERE p.user_id=? AND p.revision=? AND u.status='active'");
    $q->execute([$uid,$revision]);$value=$q->fetchColumn();$q->closeCursor();
    if(!$value)return null;
    $raw=sf_ai_decrypt($value);
    if(!str_starts_with($raw,"likeness|$uid|$slot|"))return null;
    $parts=explode('|',$raw,5);
    if(count($parts)!==5||!in_array($parts[3],['image/jpeg','image/png'],true))return null;
    return ['mime'=>$parts[3],'bytes'=>$parts[4]];
}

/** Runway only. Call immediately before submitting an eligible private job.
 * No input photos, filenames or data URIs belong in the render index or logs. */
function sf_likeness_references(int $uid,string $revision,int $limit=2): array {
    if($limit<1||$revision===''||$revision===SF_LIKENESS_EMPTY)return [];
    $p=sf_likeness_profile($uid);
    if(!$p['enabled']||!hash_equals($p['revision'],$revision))return [];
    $refs=[];
    foreach(array_slice($p['slots'],0,min(3,$limit)) as $row){
        $photo=sf_likeness_image($uid,$revision,$row['slot']);
        if(!$photo)return [];
        $refs[]='data:'.$photo['mime'].';base64,'.base64_encode($photo['bytes']);
    }
    $current=sf_likeness_profile($uid);
    return $current['enabled']&&hash_equals($current['revision'],$revision)?$refs:[];
}

function sf_likeness_save(int $uid,array $body,array $files): array {
    $action=$body['action']??'';
    $revision=$body['revision']??null;
    if(!is_string($revision)||!in_array($action,['upload','delete','settings'],true))
        throw new InvalidArgumentException('Choose a photo action.');
    $slot=0;$payload=null;
    if($action!=='settings'){
        if(!in_array($body['slot']??null,[1,2,3,'1','2','3'],true))
            throw new InvalidArgumentException('Choose photo 1, 2 or 3.');
        $slot=(int)$body['slot'];
        if($action==='upload'){
            if(array_keys($files)!==['file'])throw new InvalidArgumentException('Choose one photo at a time.');
            $photo=sf_likeness_upload($files['file']);
            $payload=sf_ai_encrypt("likeness|$uid|$slot|".$photo['mime'].'|'.$photo['bytes']);
        }
    }else{
        if(!in_array($body['enabled']??null,['1',1,true,'0',0,false],true))
            throw new InvalidArgumentException('Choose whether to use your photos.');
        $enable=(bool)$body['enabled'];
        if($enable&&!in_array($body['consent']??null,['1',1,true],true))
            throw new InvalidArgumentException('Confirm these are your photos and allow their use in Runway videos.');
    }
    sf_privacy_ensure_schema();
    sf_likeness_ensure_schema();
    $db=sf_db();$db->beginTransaction();
    try{
        sf_listening_playback_lock_user($uid);
        $p=sf_likeness_profile($uid);
        if(!hash_equals($p['revision'],$revision))
            throw new SfLikenessConflict('Your photos changed in another tab. Reopen your account.');
        if(($action==='upload'||!empty($enable))&&!$p['allowed'])
            throw new SfLikenessConflict('Enable listening history and personalization before using photos.');
        if($action==='delete'&&!in_array($slot,array_column($p['slots'],'slot'),true))
            throw new SfLikenessConflict('This photo is already gone. Reopen your account.');
        if($revision===SF_LIKENESS_EMPTY&&$action==='upload'){
            $db->prepare('INSERT INTO listener_likenesses (user_id,revision) VALUES (?,?)')->execute([$uid,$revision]);
        }
        $next=bin2hex(random_bytes(16));
        if($action==='settings'){
            if($enable&&!$p['count'])throw new InvalidArgumentException('Add at least one photo first.');
            if($enable!==$p['enabled']){
                $db->prepare('UPDATE listener_likenesses SET revision=?,consent_at=? WHERE user_id=?')
                    ->execute([$next,$enable?gmdate('c'):null,$uid]);
            }
        }else{
            $disable=$action==='delete'&&$p['count']===1?',consent_at=NULL':'';
            $db->prepare("UPDATE listener_likenesses SET photo$slot=?,revision=?$disable WHERE user_id=?")
                ->execute([$payload,$next,$uid]);
        }
        $result=sf_likeness_profile($uid);
        $db->commit();
        if($revision!==$result['revision'])sf_likeness_retire_media($revision);
        return $result;
    }catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        throw $e;
    }
}
