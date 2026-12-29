<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/migrations.php';
require_once __DIR__.'/listening-playback-core.php';

/** The Jukebox is the authority for parties, including its remote player lease and revocation rules. */
function sf_music_parties(array $tracks):array {
    if(!sf_migration_table_exists('jukebox_sessions'))return [];
    require_once __DIR__.'/jukebox-core.php';
    if(!sf_migration_table_exists('jukebox_listener_players')||!sf_migration_table_exists('jukebox_schedule'))sf_jukebox_schema();
    $rows=sf_jukebox_query("SELECT s.id,s.title,s.listed,s.ended,s.paused,s.current_id,s.heartbeat,
        v.name AS venue,q.played,q.track_id,r.enabled AS remote_enabled,r.status AS remote_status,
        r.sampled_at_ms,r.position_ms,r.control_revision,j.scheduled_at,j.started_at,
        (SELECT COUNT(*) FROM jukebox_phones p WHERE p.session_id=s.id AND p.status='approved') AS phones
        FROM jukebox_sessions s
        JOIN jukebox_requests q ON q.session_id=s.id AND q.id=s.current_id AND q.status='current'
        LEFT JOIN jukebox_venues v ON v.owner_id=s.venue_id
        LEFT JOIN jukebox_remote r ON r.session_id=s.id
        LEFT JOIN jukebox_schedule j ON j.session_id=s.id
        WHERE s.heartbeat>=? AND s.ended=0 AND s.paused=0 AND q.played IS NOT NULL
        ORDER BY s.title,s.id",[time()-12])->fetchAll(PDO::FETCH_ASSOC);
    $parties=[];
    foreach($rows as $s){
        if(!sf_jukebox_player_online($s))continue;
        $remote=0;
        if($s['remote_enabled']){
            $transport=sf_jukebox_transport($s,$s,true);
            if($transport['status']!=='playing')continue;
            $remote=sf_jukebox_listener_active($s,$transport['server_time_ms']);
        }
        $parties[]=['title'=>$s['title'],'venue'=>$s['venue'],'track'=>$tracks[$s['track_id']]['title']??'Unavailable song',
            'phones'=>(int)$s['phones'],'remote'=>$remote];
    }
    return $parties;
}

function sf_music_live(int $now):array {
    $tracks=sf_track_map();
    $q=sf_db()->prepare("SELECT p.play_id,p.track_id,p.user_id,a.visit_key,a.channel,a.preview,f.country_code
        FROM listening_playbacks p LEFT JOIN listening_audience a ON a.play_id=p.play_id
        LEFT JOIN user_profiles f ON p.user_id=f.user_id AND f.listening_history_enabled=1
        WHERE p.state='playing' AND p.last_at_ms BETWEEN ? AND ?
        ORDER BY p.last_at_ms DESC,p.play_id");
    $q->execute([($now-30)*1000,$now*1000+999]);
    $seen=$songs=$places=$channels=[];
    while($r=$q->fetch(PDO::FETCH_ASSOC)){
        $key=$r['user_id']?'user:'.$r['user_id']:($r['visit_key']??$r['play_id']);
        if(isset($seen[$key]))continue;
        $seen[$key]=true;
        $tid=$r['track_id'];
        $country=strtoupper(trim((string)$r['country_code']));
        if(!preg_match('/^[A-Z]{2}$/D',$country))$country='Unknown';
        $channel=['app'=>'Main player','streaming'=>'Streaming','radio'=>'Radio','canvas'=>'Canvas','site_test'=>'Admin test'][$r['channel']]??'Other';
        $songs[$tid]??=['id'=>(string)$tid,'title'=>$tracks[$tid]['title']??'Unavailable song','listeners'=>0,'sources'=>[],'countries'=>[],'previews'=>0];
        $songs[$tid]['listeners']++;
        $songs[$tid]['previews']+=(int)$r['preview'];
        $songs[$tid]['sources'][$channel]=($songs[$tid]['sources'][$channel]??0)+1;
        $songs[$tid]['countries'][$country]=($songs[$tid]['countries'][$country]??0)+1;
        $places[$country]=($places[$country]??0)+1;
        $channels[$channel]=($channels[$channel]??0)+1;
    }
    $listeners=count($seen);
    $songs=array_values($songs);
    usort($songs,static fn($a,$b)=>$b['listeners']<=>$a['listeners']?:strcasecmp($a['title'],$b['title']));
    arsort($places);arsort($channels);
    $parties=sf_music_parties($tracks);
    return compact('listeners','songs','channels','places','parties');
}

/** Each observed event belongs to at most one release. Day zero starts at midnight UTC. */
function sf_music_releases(int $now):array {
    $albums=$titles=$membership=$primary=[];
    $excluded=$ambiguous=0;
    $first=$now;
    foreach(sf_release_rows() as $r){
        $id=(string)($r['id']??'');
        if(!$id||($r['state']??'published')!=='published'||isset($albums[$id]))continue;
        $date=(string)($r['release_date']??'');
        $start=strtotime($date.' 00:00:00 UTC');
        if($start===false||gmdate('Y-m-d',$start)!==$date||$start>$now){$excluded++;continue;}
        $first=min($start,$first);
        $title=trim((string)$r['title']);
        $albums[$id]=['id'=>$id,'title'=>$title,'type'=>$r['type']??'album','date'=>$date,'start'=>$start,'windows'=>[]];
        $titles[$title][]=$id;
        foreach((array)($r['track_ids']??[]) as $tid)$membership[$tid][$id]=true;
        foreach([7,30,90] as $span)$albums[$id]['windows'][$span]=[
            'days'=>min($span,1+intdiv($now-$start,86400)),'complete'=>$now>=$start+86400*$span,
            'starts'=>0,'seconds'=>0,'finishes'=>0,'skips'=>0,'legacy'=>0,'preview_starts'=>0,'test_starts'=>0];
    }
    foreach(sf_catalog() as $t){
        $id=$t['id'];$rid=$t['release_id']??'';
        if(isset($albums[$rid]))$primary[$id]=$rid;
        elseif(empty($membership[$id])&&!$rid){
            $matches=$titles[trim((string)($t['release']??''))]??[];
            if(count($matches)===1)$primary[$id]=$matches[0];
        }
    }
    if($albums){
        $q=sf_db()->prepare("SELECT e.track_id,a.release_id,a.preview,a.channel,SUBSTR(e.created_at,1,10) AS calendar_day,
            SUM(CASE WHEN e.event_type='start' THEN 1 ELSE 0 END) AS starts,
            SUM(CASE WHEN e.event_type='complete' THEN 1 ELSE 0 END) AS finishes,
            SUM(CASE WHEN e.event_type='skip' THEN 1 ELSE 0 END) AS skips,
            SUM(CASE WHEN e.event_type='start' AND e.evidence='legacy_unknown' THEN 1 ELSE 0 END) AS legacy,
            SUM(CASE WHEN e.evidence='host_media_report' THEN e.listened_seconds ELSE 0 END) AS measured
            FROM listening_events e LEFT JOIN listening_audience a ON a.play_id=e.play_id
            WHERE e.created_at>=? AND e.created_at<=?
            GROUP BY e.track_id,a.release_id,a.preview,a.channel,SUBSTR(e.created_at,1,10)");
        $q->execute([gmdate('c',$first),gmdate('c',$now)]);
        while($r=$q->fetch(PDO::FETCH_ASSOC)){
            $tid=$r['track_id'];
            $rid=$r['release_id']??$primary[$tid]??null;
            if(!$rid){
                $ids=$membership[$tid]??[];
                if(count($ids)>1)$ambiguous+=(int)$r['starts'];
                if(count($ids)!==1)continue;
                $rid=array_key_first($ids);
            }
            if(!isset($albums[$rid]))continue;
            $delta=strtotime($r['calendar_day'].' UTC')-$albums[$rid]['start'];
            if($delta<0)continue;
            foreach([7,30,90] as $span){
                if($delta>=$span*86400)continue;
                if(!empty($r['preview'])){$albums[$rid]['windows'][$span]['preview_starts']+=(int)$r['starts'];continue;}
                if($r['channel']==='site_test'){$albums[$rid]['windows'][$span]['test_starts']+=(int)$r['starts'];continue;}
                foreach(['starts','finishes','skips','legacy'] as $metric)$albums[$rid]['windows'][$span][$metric]+=(int)$r[$metric];
                $albums[$rid]['windows'][$span]['seconds']+=(float)$r['measured'];
            }
        }
    }
    foreach($albums as &$album)unset($album['start']);
    return ['albums'=>array_values($albums),'excluded'=>$excluded,'ambiguous'=>$ambiguous];
}
