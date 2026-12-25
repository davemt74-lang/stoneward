<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

// Same event ledger, evidence rules and date window as Listening & Conversion Analytics.
function sf_stream_music_report(int $days):array {
    $measure=sf_listening_measurement_sql();
    $q=sf_db()->prepare("SELECT track_id, {$measure['seconds']} seconds_heard,
        SUM(CASE WHEN event_type='start' THEN 1 ELSE 0 END) starts,
        SUM(CASE WHEN event_type='resume' THEN 1 ELSE 0 END) resumes,
        SUM(CASE WHEN event_type='complete' THEN 1 ELSE 0 END) finishes,
        SUM(CASE WHEN event_type='skip' THEN 1 ELSE 0 END) skips
        FROM listening_events WHERE created_at>=? GROUP BY track_id");
    $q->execute([gmdate('c',time()-$days*86400)]);
    $stats=[];
    foreach($q->fetchAll() as $row)$stats[$row['track_id']]=$row;
    $tracks=[];$albums=[];$byTitle=[];$members=[];
    foreach(sf_release_rows() as $release){
        if(empty($release['id'])||($release['state']??'published')==='deleted')continue;
        $id=(string)$release['id'];
        $title=(string)$release['title'];
        $albums[$id]=['title'=>$title,'type'=>$release['type']??'album','id'=>$id,'songs'=>[]];
        $byTitle[$title]=$id;
        foreach($release['track_ids']??[] as $tid)$members[$tid][]=$id;
    }
    $keys=['starts','resumes','finishes','skips','seconds_heard'];
    foreach(sf_catalog() as $track){
        $tid=(string)$track['id'];
        $name=trim((string)($track['release']??''));
        $row=['id'=>$tid,'title'=>$track['title']??$tid,'release'=>$name];
        foreach($keys as $key)$row[$key]=(int)round((float)($stats[$tid][$key]??0));
        $tracks[]=$row;
        $ids=$members[$tid]??[];
        if(!empty($track['release_id'])&&isset($albums[$track['release_id']]))$ids[]=$track['release_id'];
        if(!$ids&&$name!==''){
            $rid=$byTitle[$name]??'legacy:'.$name;
            $albums[$rid]??=['id'=>$rid,'title'=>$name,'type'=>'collection','songs'=>[]];
            $ids[]=$rid;
        }
        foreach(array_unique($ids) as $rid){
            $albums[$rid]['songs'][]=$tid;
            foreach($keys as $key)$albums[$rid][$key]=($albums[$rid][$key]??0)+$row[$key];
        }
    }
    $albums=array_values(array_filter($albums,static fn($r)=>!empty($r['songs'])));
    $sort=static fn($a,$b)=>($b['starts']<=>$a['starts'])?:strcasecmp($a['title'],$b['title']);
    usort($albums,$sort);usort($tracks,$sort);
    return compact('tracks','albums');
}
