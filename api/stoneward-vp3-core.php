<?php
declare(strict_types=1);

require_once __DIR__.'/canvas-audio-core.php';
require_once __DIR__.'/vp3-music-core.php';
require_once __DIR__.'/migrations.php';

const SF_VP3_LISTENER_SCHEMA='stoneward-vp3-link-v1';
const SF_VP3_HISTORY='listening.history.read';
const SF_VP3_PLAY='listening.track.play';
const SF_VP3_QUEUE='listening.track.queue';

final class SfVp3ListenerError extends RuntimeException {}

/** No artist credentials or site-publishing permissions participate in listener grants. */
function sf_vp3_listener_identity():array {
    sf_site_settings_ensure_schema();
    try{$origin=sf_vp3_music_origin(sf_public_base_url());}
    catch(SfVp3MusicException){throw new SfVp3ListenerError('site_origin_mismatch',421);}
    $host=strtolower((string)($_SERVER['HTTP_HOST']??''));
    if(!sf_cookie_secure()||!in_array('https://'.$host,[$origin,$origin.':443'],true))
        throw new SfVp3ListenerError('site_origin_mismatch',421);
    $key='vp3.listener.instance.v1';
    $id=sf_meta_get($key);
    if($id===''){
        $bytes=random_bytes(16);
        $bytes[6]=chr((ord($bytes[6])&15)|64);
        $bytes[8]=chr((ord($bytes[8])&63)|128);
        $uuid=vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex($bytes),4));
        // Concurrent first visits must converge on a single installation identity.
        try{
            sf_db()->prepare('INSERT INTO app_meta(meta_key,meta_value,updated_at) VALUES(?,?,?)')->execute([$key,$uuid,gmdate('c')]);
        }catch(PDOException $e){if((string)$e->getCode()!=='23000')throw $e;}
        $id=sf_meta_get($key);
    }
    return ['ok'=>true,'schema'=>SF_VP3_LISTENER_SCHEMA,'origin'=>$origin,'instanceId'=>sf_vp3_music_uuid($id)];
}

function sf_vp3_listener_text(mixed $value,int $limit):string {
    if(!is_string($value))return '';
    $value=trim($value);
    return preg_match('/\A[^\p{Cc}\p{Cf}]{1,'.$limit.'}\z/u',$value)===1?$value:'';
}

function sf_vp3_listener_discovery(array $identity):array {
    $name=sf_vp3_listener_text(sf_meta_get('site.seo_title'),120);
    return $identity+['siteName'=>$name!==''?$name:'Stonefellow',
        'capabilities'=>[SF_VP3_HISTORY,SF_VP3_PLAY,SF_VP3_QUEUE]];
}

/** Created on the first authenticated settings visit. One pending code and one active grant per account. */
function sf_vp3_listener_schema():void {
    $db=sf_db();
    if(!sf_listening_playback_exists())sf_listening_playback_schema();
    $engine=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4':'';
    $db->exec("CREATE TABLE IF NOT EXISTS vp3_listener_grants(
        fingerprint CHAR(64) PRIMARY KEY, user_id BIGINT NOT NULL, kind VARCHAR(8) NOT NULL,
        origin VARCHAR(261) NOT NULL, instance_id CHAR(36) NOT NULL, privacy_epoch BIGINT NOT NULL,
        connection_id CHAR(32) NOT NULL, issued_at BIGINT NOT NULL, UNIQUE(user_id,kind))".$engine);
}

function sf_vp3_listener_secret(string $prefix):string {
    return $prefix.rtrim(strtr(base64_encode(random_bytes(32)),'+/','-_'),'=');
}

function sf_vp3_listener_enabled(int $uid):bool {
    $q=sf_db()->prepare("SELECT 1 FROM users WHERE id=? AND status='active'");
    $q->execute([$uid]);
    return $q->fetchColumn()!==false&&sf_listening_playback_enabled($uid);
}

/** Consent operations and privacy changes use the same account lock. */
function sf_vp3_listener_locked(int $uid,callable $operation):mixed {
    $db=sf_db();
    $db->beginTransaction();
    try{
        sf_listening_playback_lock_user($uid);
        $result=$operation($db);
        $db->commit();
        return $result;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

function sf_vp3_listener_issue(int $uid,array $identity,bool $consent):string {
    if(!$consent)throw new SfVp3ListenerError('consent_required',403);
    return sf_vp3_listener_locked($uid,static function(PDO $db)use($uid,$identity){
        if(!sf_vp3_listener_enabled($uid))throw new SfVp3ListenerError('history_disabled',403);
        $code=sf_vp3_listener_secret('swlink_');
        $db->prepare("DELETE FROM vp3_listener_grants WHERE user_id=? AND kind='code'")->execute([$uid]);
        $q=$db->prepare("INSERT INTO vp3_listener_grants
            (fingerprint,user_id,kind,origin,instance_id,privacy_epoch,connection_id,issued_at) VALUES(?,?,'code',?,?,?,?,?)");
        $q->execute([hash('sha256',$code),$uid,$identity['origin'],$identity['instanceId'],
            sf_listening_playback_epoch($uid),bin2hex(random_bytes(16)),time()]);
        return $code;
    });
}

function sf_vp3_listener_revoke_owner(int $uid,bool $codeOnly=false):void {
    sf_vp3_listener_locked($uid,static function(PDO $db)use($uid,$codeOnly){
        $db->prepare('DELETE FROM vp3_listener_grants WHERE user_id=?'.($codeOnly?" AND kind='code'":''))->execute([$uid]);
    });
}

function sf_vp3_listener_grant(array $identity,mixed $secret,string $kind):array {
    $code=$kind==='code';
    $error=new SfVp3ListenerError($code?'invalid_pairing_code':'invalid_grant',403);
    $prefix=$code?'swlink_':'sw2_';
    if(!is_string($secret)||!preg_match('/\A'.$prefix.'[A-Za-z0-9_-]{43}\z/',$secret)
        ||!sf_migration_table_exists('vp3_listener_grants'))throw $error;
    $q=sf_db()->prepare("SELECT * FROM vp3_listener_grants WHERE fingerprint=? AND kind=?");
    $q->execute([hash('sha256',$secret),$kind]);
    $row=$q->fetch(PDO::FETCH_ASSOC);
    $q->closeCursor();
    if(!$row||$row['origin']!==$identity['origin']||$row['instance_id']!==$identity['instanceId']
        ||($code&&((int)$row['issued_at']<=time()-600||(int)$row['issued_at']>time()))
        ||!sf_vp3_listener_enabled((int)$row['user_id'])
        ||(int)$row['privacy_epoch']!==sf_listening_playback_epoch((int)$row['user_id']))throw $error;
    return $row;
}

function sf_vp3_listener_exchange(array $identity,mixed $code):array {
    $row=sf_vp3_listener_grant($identity,$code,'code');
    $uid=(int)$row['user_id'];
    return sf_vp3_listener_locked($uid,static function(PDO $db)use($uid,$identity,$code){
        $row=sf_vp3_listener_grant($identity,$code,'code');
        $token=sf_vp3_listener_secret('sw2_');
        $db->prepare("DELETE FROM vp3_listener_grants WHERE user_id=? AND kind='token'")->execute([$uid]);
        $update=$db->prepare("UPDATE vp3_listener_grants SET kind='token',fingerprint=?,issued_at=?
            WHERE fingerprint=? AND user_id=? AND kind='code'");
        $update->execute([hash('sha256',$token),time(),$row['fingerprint'],$uid]);
        if($update->rowCount()!==1)throw new SfVp3ListenerError('invalid_pairing_code',403);
        return $identity+['connectionId'=>$row['connection_id'],'accessToken'=>$token,'tokenType'=>'Bearer','scopes'=>[SF_VP3_HISTORY]];
    });
}

function sf_vp3_listener_metadata(array $track,int $length):?array {
    $title=sf_vp3_listener_text($track['title']??null,$length);
    if($title==='')return null;
    $artist=sf_vp3_listener_text($track['metadata']['performing_artist']??$track['artist']??'',160);
    return ['trackId'=>(string)$track['id'],'title'=>$title,'artist'=>$artist];
}

/** Only measured listening time from this account and current privacy epoch counts. */
function sf_vp3_listener_history(array $grant,array $request,int $now):array {
    $days=$request['days']??null;$limit=$request['limit']??null;
    if(!is_int($days)||$days<1||$days>31||!is_int($limit)||$limit<1||$limit>100)
        throw new SfVp3ListenerError('invalid_window',422);
    $q=sf_db()->prepare("SELECT play_id,track_id,listened_seconds,created_at FROM listening_playbacks
        WHERE user_id=? AND privacy_epoch=? AND listened_seconds>=1 AND created_at BETWEEN ? AND ?
        ORDER BY created_at DESC,play_id DESC LIMIT 501");
    $q->execute([$grant['user_id'],$grant['privacy_epoch'],gmdate('c',$now-$days*86400),gmdate('c',$now)]);
    $plays=[];$lookup=[];$checked=0;$truncated=false;
    while($play=$q->fetch(PDO::FETCH_ASSOC)){
        if(++$checked>500){$truncated=true;break;}
        $id=$play['track_id'];
        if(!preg_match('/\A[a-zA-Z0-9_-]{1,180}\z/',$id))continue;
        if(!array_key_exists($id,$lookup)){
            $track=sf_canvas_audio_public_track($id);
            $lookup[$id]=$track?sf_vp3_listener_metadata($track,200):null;
        }
        $stamp=strtotime($play['created_at']);
        if(!$lookup[$id]||$stamp===false||$stamp<$now-$days*86400||$stamp>$now)continue;
        if(count($plays)===$limit){$truncated=true;break;}
        $plays[]=$lookup[$id]+['id'=>$play['play_id'],'playedAt'=>gmdate('Y-m-d\TH:i:s\Z',$stamp),
            'listenedSeconds'=>(int)$play['listened_seconds']];
    }
    $q->closeCursor();
    return ['plays'=>$plays,'truncated'=>$truncated];
}

function sf_vp3_listener_track_id(mixed $value):bool {
    return is_string($value)&&preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]{0,119}\z/',$value)===1;
}

/** Both metadata resolution and byte serving use the same public local MP3 boundary. */
function sf_vp3_listener_source(mixed $id):?array {
    if(!sf_vp3_listener_track_id($id))return null;
    $track=sf_canvas_audio_public_track($id);
    if(!$track||sf_track_is_vp3_source($track))return null;
    $file=sf_canvas_audio_track_source($track)['file']??null;
    return ($file['mime']??null)==='audio/mpeg'?$file:null;
}

function sf_vp3_listener_playable(string $origin,string $id):?array {
    if(!sf_vp3_listener_source($id))return null;
    $metadata=sf_vp3_listener_metadata(sf_track_map()[$id],180);
    return $metadata?$metadata+['audioUrl'=>$origin.'/api/stoneward-vp3-audio.php?track_id='.$id,'mime'=>'audio/mpeg']:null;
}

function sf_vp3_listener_play(array $grant,array $selector,int $now):array {
    $key=count($selector)===1?array_key_first($selector):null;
    $id=null;
    if($key==='title'&&($title=sf_vp3_listener_text($selector['title'],180))!==''){
        $lower=static fn(string $s):string=>function_exists('mb_strtolower')?mb_strtolower($s,'UTF-8'):strtolower($s);
        foreach(sf_catalog() as $candidate){
            if($lower(sf_vp3_listener_text($candidate['title']??null,180))!==$lower($title))continue;
            $candidateId=(string)($candidate['id']??'');
            if(!sf_vp3_listener_track_id($candidateId)||!sf_canvas_audio_public_track($candidateId))continue;
            if($id!==null)throw new SfVp3ListenerError('ambiguous_title',409);
            $id=$candidateId;
        }
    }elseif(in_array($key,['trackId','publicTrackId'],true)&&sf_vp3_listener_track_id($selector[$key])){
        $id=$selector[$key];
        if($key==='trackId'){
            $q=sf_db()->prepare('SELECT track_id FROM listening_playbacks WHERE user_id=? AND privacy_epoch=?
                AND track_id=? AND listened_seconds>=1 AND created_at BETWEEN ? AND ? LIMIT 1');
            $q->execute([$grant['user_id'],$grant['privacy_epoch'],$id,gmdate('c',$now-31*86400),gmdate('c',$now)]);
            if($q->fetchColumn()!==$id)$id=null;
        }
    }else throw new SfVp3ListenerError('invalid_selector',422);
    $track=$id!==null?sf_vp3_listener_playable($grant['origin'],$id):null;
    if(!$track)throw new SfVp3ListenerError('track_unavailable',404);
    return ['track'=>$track];
}

function sf_vp3_listener_queue(string $origin,array $selector):array {
    if($selector&&(array_keys($selector)!==['seedTrackId']||!sf_vp3_listener_track_id($selector['seedTrackId'])))
        throw new SfVp3ListenerError('invalid_seed',422);
    $tracks=[];
    $seed=$selector['seedTrackId']??null;
    foreach(sf_track_map() as $id=>$row){
        if((string)$id===$seed||!sf_track_is_public($row)||sf_track_is_vp3_source($row)||empty($row['audio']))continue;
        $track=sf_vp3_listener_playable($origin,(string)$id);
        if($track)$tracks[]=$track;
        if(count($tracks)===3)break;
    }
    return ['tracks'=>$tracks];
}

function sf_vp3_listener_request(array $identity,array $body,?string $token):array {
    $action=$body['action']??null;
    unset($body['action']);
    if($action==='exchange'&&$token===null&&array_keys($body)===['code'])return sf_vp3_listener_exchange($identity,$body['code']);
    $grant=sf_vp3_listener_grant($identity,$token,'token');
    $reply=$identity+['connectionId'=>$grant['connection_id']];
    if($action==='revoke'&&!$body){
        $q=sf_db()->prepare("DELETE FROM vp3_listener_grants WHERE fingerprint=? AND kind='token'");
        $q->execute([$grant['fingerprint']]);
        return $reply+['revoked'=>true];
    }
    $now=time();
    $data=match($action){
        SF_VP3_HISTORY=>count($body)===2?sf_vp3_listener_history($grant,$body,$now):throw new SfVp3ListenerError('invalid_window',422),
        SF_VP3_PLAY=>sf_vp3_listener_play($grant,$body,$now),
        SF_VP3_QUEUE=>sf_vp3_listener_queue($identity['origin'],$body),
        default=>throw new SfVp3ListenerError('unsupported_action',422)
    };
    // Do not release a read if the owner withdrew consent while it was being assembled.
    sf_vp3_listener_grant($identity,$token,'token');
    return $reply+['asOf'=>gmdate('Y-m-d\TH:i:s\Z',$now),'data'=>$data];
}
