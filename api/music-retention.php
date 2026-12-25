<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

// Count a play just once in each bin. A replay requires actual overlap of two heard
// intervals. A rewind by itself is never credited as additional listening.
function sf_music_retention(int $since,int $now,string $tid):array {
    $catalog=sf_track_map();
    $db=sf_db();
    $q=$db->prepare("SELECT track_id,COUNT(DISTINCT play_id) AS plays,MAX(duration_seconds) AS duration
        FROM listening_events WHERE created_at BETWEEN ? AND ? AND evidence='host_media_report'
        AND play_id IS NOT NULL GROUP BY track_id ORDER BY plays DESC,track_id");
    $dates=[gmdate('c',$since),gmdate('c',$now)];
    $q->execute($dates);$options=[];
    while($r=$q->fetch(PDO::FETCH_ASSOC)){
        $id=$r['track_id'];
        $options[$id]=['id'=>(string)$id,'title'=>$catalog[$id]['title']??'Removed song',
            'plays'=>(int)$r['plays'],'duration'=>max(1,min(86400,max((int)$r['duration'],(int)($catalog[$id]['duration']??0))))];
    }
    foreach($catalog as $song){
        $id=$song['id'];
        $options[$id]??=['id'=>(string)$id,'title'=>$song['title'],'plays'=>0,'duration'=>max(1,min(86400,(int)($song['duration']??0)))];
    }
    if($tid==='')$tid=(string)array_key_first($options);
    if($tid!==''&&!isset($options[$tid]))throw new InvalidArgumentException('Choose a song in this report.');
    $duration=$options[$tid]['duration']??1;
    $size=5;
    foreach([5,10,15,30,60,120,300,600,900] as $size)if($duration<=$size*100)break;
    $bins=[];$moments=[];
    for($i=0;$i<$duration;$i+=$size)$bins[]=['start'=>$i,'end'=>min($duration,$i+$size),'reach'=>0,'replays'=>0,
        'skips'=>0,'exits'=>0,'forward'=>0,'rewinds'=>0,'previews'=>0];
    $totals=['plays'=>0,'heard'=>0,'replays'=>0,'finishes'=>0,'skips'=>0,'exits'=>0,'forward'=>0,'rewinds'=>0,'previews'=>0,'estimated'=>0];
    $mark=static function(string $metric,float $at)use(&$moments,&$bins,&$totals,$size,$duration):void{
        $sec=min($duration,max(0,(int)$at));
        $bins[intdiv(min($sec,$duration-1),$size)][$metric]++;
        $moments[$sec][$metric]=($moments[$sec][$metric]??0)+1;
        $totals[$metric]++;
    };
    $q=$db->prepare("SELECT j.origin_seconds,j.target_seconds FROM listening_jumps j
        JOIN listening_playbacks p ON j.play_id=p.play_id
        WHERE p.track_id=? AND j.observed_ms BETWEEN ? AND ?");
    $q->execute([$tid,$since*1000,$now*1000+999]);
    while($r=$q->fetch(PDO::FETCH_ASSOC)){
        $forward=$r['target_seconds']>$r['origin_seconds'];
        $mark($forward?'forward':'rewinds',(float)$r[$forward?'origin_seconds':'target_seconds']);
    }

    $q=$db->prepare("SELECT e.play_id,e.event_type,e.position_seconds,e.duration_seconds,e.listened_seconds,
        e.heard_from,e.heard_to,e.created_at,p.last_at_ms,p.last_position,a.preview
        FROM listening_events e LEFT JOIN listening_playbacks p ON p.play_id=e.play_id
        LEFT JOIN listening_audience a ON a.play_id=e.play_id
        WHERE e.track_id=? AND e.created_at BETWEEN ? AND ? AND e.evidence='host_media_report'
        AND e.play_id IS NOT NULL ORDER BY e.play_id,e.id");
    $q->execute([$tid,...$dates]);
    $last=null;
    $finish=static function()use(&$bins,&$last,&$totals,&$heard,&$replayed,&$estimated,$mark,$now,$duration):void{
        if(!$last)return;
        $totals['plays']++;
        if($heard)$totals['heard']++;
        if($estimated)$totals['estimated']++;
        if($replayed)$totals['replays']++;
        foreach($heard as $i=>$spans)$bins[$i]['reach']++;
        foreach($replayed as $i=>$_)$bins[$i]['replays']++;
        $at=(float)($last['last_position']??$last['heard_to']??$last['position_seconds']);
        $lastTime=isset($last['last_at_ms'])?(int)($last['last_at_ms']/1000):strtotime($last['created_at']);
        $length=(int)$last['duration_seconds']?:$duration;
        if($last['event_type']==='complete')$totals['finishes']++;
        elseif($at>=59&&$at<=61&&($last['preview']||($last['preview']===null&&$length===60&&$duration>60)))$mark('previews',$at);
        elseif($last['event_type']==='skip')$mark('skips',$at);
        elseif($heard&&$lastTime<=$now-1800&&$at<$length-2)$mark('exits',$at);
    };
    while($r=$q->fetch(PDO::FETCH_ASSOC)){
        if($r['play_id']!==($last['play_id']??null)){
            $finish();$heard=$replayed=[];$estimated=false;
        }
        $last=$r;
        if((float)$r['listened_seconds']<=0)continue;
        $to=min((float)($r['heard_to']??$r['position_seconds']),$duration);
        $from=max(0,(float)($r['heard_from']??($to-$r['listened_seconds'])));
        if(!isset($r['heard_from']))$estimated=true;
        for($i=(int)floor($from/$size);$i*$size<$to;$i++){
            $lo=max($from,$i*$size);$hi=min($to,($i+1)*$size);
            $heard[$i]??=[];
            // Rounded legacy positions can overlap by a fraction of a second.
            if(!isset($r['heard_from'])||isset($replayed[$i]))continue;
            foreach($heard[$i] as [$a,$b]){
                if(min($hi,$b)-max($lo,$a)>.05){
                    $replayed[$i]=true;
                    $sec=(int)max($lo,$a);
                    $moments[$sec]['replays']=($moments[$sec]['replays']??0)+1;
                    break;
                }
            }
            $heard[$i][]=[$lo,$hi];
        }
    }
    $finish();
    ksort($moments);
    return ['songs'=>array_values($options),'id'=>$tid,'bins'=>$bins,'totals'=>$totals,'moments'=>$moments];
}
