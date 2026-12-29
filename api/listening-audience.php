<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** Side data follows the canonical playback lifecycle. Never persist a session token or an IP. */
function sf_audience_schema(PDO $db,string $engine):void {
    $db->exec("CREATE TABLE IF NOT EXISTS listening_audience (
        play_id CHAR(32) PRIMARY KEY, visit_key CHAR(64) NULL, channel VARCHAR(20) NOT NULL,
        release_id VARCHAR(180) NULL, preview INTEGER NOT NULL,
        FOREIGN KEY(play_id) REFERENCES listening_playbacks(play_id) ON DELETE CASCADE
    )".$engine);
    $db->exec("CREATE TABLE IF NOT EXISTS listening_jumps (
        play_id CHAR(32) NOT NULL, event_id CHAR(32) NOT NULL, origin_seconds DOUBLE NOT NULL,
        target_seconds DOUBLE NOT NULL, observed_ms BIGINT NOT NULL, PRIMARY KEY(play_id,event_id),
        FOREIGN KEY(play_id) REFERENCES listening_playbacks(play_id) ON DELETE CASCADE
    )".$engine);
    $db->exec("CREATE TABLE IF NOT EXISTS listening_referrals (
        goal_key CHAR(64) PRIMARY KEY, play_id CHAR(32) NOT NULL, registration_id BIGINT NULL,
        heard_at VARCHAR(40) NOT NULL, occurred_at VARCHAR(40) NOT NULL,
        FOREIGN KEY(play_id) REFERENCES listening_playbacks(play_id) ON DELETE CASCADE
    )".$engine);
}
function sf_audience_installed():bool {
    $db=sf_db();
    $sql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
        ?"SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='listening_referrals'"
        :"SELECT 1 FROM sqlite_master WHERE type='table' AND name='listening_referrals'";
    return (bool)$db->query($sql)->fetchColumn();
}
function sf_audience_visit(string $token):string {
    return hash('sha256','music-visit|'.$token);
}
function sf_audience_begin(array $request,array $attribution,int $uid,string $token,bool $preview,bool $siteTest=false):void {
    $channel=$attribution['kind']==='app'?($request['surface']??'app'):'canvas';
    if($siteTest)$channel='site_test';
    $album=null;
    if(!empty($request['release_id'])&&$attribution['kind']==='app'){
        foreach(sf_release_rows() as $r){
            if(($r['state']??'published')!=='published'||($r['public_visible']??true)===false)continue;
            if((string)($r['id']??'')!==$request['release_id'])continue;
            $tid=$request['track_id'];
            if(in_array($tid,(array)($r['track_ids']??[]),true)||(sf_track_map()[$tid]['release_id']??null)===$request['release_id'])
                $album=$request['release_id'];
            break;
        }
    }
    sf_db()->prepare('INSERT INTO listening_audience(play_id,visit_key,channel,release_id,preview) VALUES(?,?,?,?,?)')
        ->execute([$request['play_id'],$uid===0?sf_audience_visit($token):null,$channel,$album,(int)$preview]);
}
function sf_audience_jump(array $play,array $request,int $nowMs):void {
    if(!isset($request['seek_from_seconds'])||$play['state']==='ended')return;
    $from=$request['seek_from_seconds'];$to=$request['position_seconds'];
    $duration=$request['duration_seconds'];
    if(abs($to-$from)<1||($duration>0&&max($from,$to)>$duration+1))return;
    // Reject impossible origins. A paused play can only move via another reported seek.
    $wall=max(0,($nowMs-(int)$play['last_at_ms'])/1000);
    $progress=$play['state']==='playing'?$wall*max((float)$play['playback_rate'],$request['playback_rate']):0;
    if($from<$play['last_position']-1||$from>$play['last_position']+$progress+2)return;
    sf_db()->prepare('INSERT INTO listening_jumps(play_id,event_id,origin_seconds,target_seconds,observed_ms) VALUES(?,?,?,?,?)')
        ->execute([$request['play_id'],$request['event_id'],$from,$to,$nowMs]);
}

/** Bind one qualifying guest listen at a real signup or a newly created guest order.
 * Never copy guest history into an account. The conversion report checks payment separately. */
function sf_audience_referral(?int $registered,?string $order=null):void {
    $token=$_SESSION['sf_listening_token']??'';
    if(($_SESSION['sf_listening_stamp'][0]??null)!==0||!is_string($token)||strlen($token)!==32)return;
    try{
        if(!sf_audience_installed())return;
        $now=time();
        $q=sf_db()->prepare("SELECT e.play_id,MAX(e.created_at) heard FROM listening_audience a
            JOIN listening_events e ON e.play_id=a.play_id
            WHERE a.visit_key=? AND e.user_id IS NULL AND e.evidence='host_media_report'
            AND e.listened_seconds>0 AND e.created_at>=? AND e.created_at<=?
            GROUP BY e.play_id HAVING SUM(e.listened_seconds)>=10 ORDER BY MAX(e.id) DESC LIMIT 1");
        $q->execute([sf_audience_visit($token),gmdate('c',$now-1800),gmdate('c',$now)]);
        $row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
        if(!$row)return;
        $id=hash('sha256',$registered?'signup:'.$registered:'order:'.$order);
        sf_db()->prepare('INSERT INTO listening_referrals(goal_key,play_id,registration_id,heard_at,occurred_at) VALUES(?,?,?,?,?)')
            ->execute([$id,$row['play_id'],$registered,$row['heard'],gmdate('c',$now)]);
    }catch(Throwable $e){error_log('Listening attribution unavailable: '.get_class($e));}
}
