<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** Categories are public labels. Never record a personalized script, the
 * listener's name, their answers, face references or the storyline seed. */
const SF_PARTNER_SCRIPT_LABELS=[
    'question'=>'Personal question','interpretation'=>'Song interpretation','reflection'=>'Reflection',
    'appreciation'=>'Appreciation','recommendation'=>'Recommendation','humor'=>'Humor',
    'encouragement'=>'Encouragement','storytelling'=>'Storytelling','returning'=>'Welcome back',
    'release'=>'New release','connection'=>'Connection','invitation'=>'Invitation',
];
const SF_PARTNER_CHOICE_LABELS=[
    'gift'=>'Open gift','surprise'=>'Surprise me','song'=>'Play song','reply'=>'Continue conversation',
    'story'=>'Hear the story','later'=>'Save for later','decline'=>'Pass',
];

function sf_partner_performance_schema(): void {
    $db=sf_db();
    $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $storage=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin':'';
    $db->exec("CREATE TABLE IF NOT EXISTS video_partner_performance (
        render_key CHAR(64) PRIMARY KEY, render_id CHAR(32) NOT NULL UNIQUE,
        track_id VARCHAR(180) NOT NULL DEFAULT '', time_slot VARCHAR(12) NOT NULL DEFAULT '',
        script_style VARCHAR(24) NOT NULL DEFAULT '', choice_kind VARCHAR(16) NOT NULL DEFAULT '',
        outcome VARCHAR(12) NOT NULL DEFAULT '',
        FOREIGN KEY(render_key) REFERENCES video_partner_usage(render_key) ON DELETE CASCADE
    )$storage");
}

/** Attach the first verified outcome and choice, even when the receipts
 * arrive out of order. Always constrain the write to the original campaign. */
function sf_partner_measure(array $job,array $identity,string $event,array $values): void {
    $db=sf_db();
    $insert=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'INSERT IGNORE':'INSERT OR IGNORE';
    $q=$db->prepare("$insert INTO video_partner_performance(render_key,render_id)
        SELECT render_key,? FROM video_partner_usage WHERE render_key=? AND partner_id=? AND revision=? AND audience=?");
    $q->execute([$job['id'],...$identity]);
    $offer=$job['experience']['offer'];
    $track=$offer['track']??$job['actionTrack']??'';
    $time=$offer['matchedDaypart']??'';
    $style=$job['performance']['topic']??'';
    $choice=$event==='answered'?($values[0]??''):'';
    $fields=[
        'track_id'=>is_string($track)&&preg_match('/^[a-z0-9_.:-]{1,180}$/iD',$track)?$track:'',
        'time_slot'=>in_array($time,SF_PARTNER_DAYPARTS,true)?$time:'',
        'script_style'=>is_string($style)&&isset(SF_PARTNER_SCRIPT_LABELS[$style])?$style:'',
        'choice_kind'=>is_string($choice)&&isset(SF_PARTNER_CHOICE_LABELS[$choice])?$choice:'',
        'outcome'=>in_array($event,['completed','skipped'],true)?$event:'',
    ];
    $values=[];$columns=[];
    foreach($fields as $key=>$value){
        if($value==='')continue;
        $columns[]="$key=CASE WHEN $key='' THEN ? ELSE $key END";
        $values[]=$value;
    }
    if(!$values)return;
    $db->prepare('UPDATE video_partner_performance SET '.implode(',',$columns).'
        WHERE render_key IN (SELECT render_key FROM video_partner_usage WHERE render_key=? AND partner_id=? AND revision=? AND audience=?)')
        ->execute([...$values,...$identity]);
}

function sf_partner_ratio(int|float $numerator,int $denominator,int $digits=3): ?float {
    return $denominator>0?round($numerator/$denominator,$digits):null;
}

function sf_partner_metrics(array $values): array {
    $billed=$values['billed'];
    $spend=$values['units']/1000;
    unset($values['units'],$values['billed']);
    return $values+[
        'cost'=>$billed?$spend:null,
        'perRender'=>$billed?sf_partner_ratio($spend,$values['ready']):null,
        'perCompletion'=>$billed?sf_partner_ratio($spend,$values['finished']):null,
        'perEngaged'=>$billed?sf_partner_ratio($spend,$values['engaged']):null,
        'perRedemption'=>$billed?sf_partner_ratio($spend,$values['redeemed']):null,
        'completionRate'=>sf_partner_ratio(100*$values['finished'],$values['plays'],1),
        'conversion'=>sf_partner_ratio(100*$values['redeemed'],$values['issued'],1),
        'responseRate'=>sf_partner_ratio(100*$values['responses'],$values['plays'],1),
    ];
}

/** Seven UTC days including today. Use actual recorded spend and the live
 * remainder after holds. Don't predict an end date at a zero or paused pace. */
function sf_partner_forecast(array $partner,array $budget): array {
    $start=intdiv(time(),86400)*86400-6*86400;
    $q=sf_db()->prepare("SELECT SUM(runway*1000+input_count+output_count),
        SUM(CASE WHEN state='ready' THEN 1 ELSE 0 END) FROM video_partner_costs WHERE partner_id=? AND created>=?");
    $q->execute([$partner['id'],$start]);
    [$units,$renders]=array_map('intval',$q->fetch(PDO::FETCH_NUM));
    $rate=$units/7000;
    $room=$budget['remaining'];
    $active=$partner['active']&&($partner['expires']===''||$partner['expires']>=gmdate('Y-m-d'));
    $days=($active&&$rate>0)?(int)ceil($room/$rate):null;
    return ['daily'=>round($rate,3),'days'=>$days,'active'=>$active,'expires'=>$partner['expires'],
        'renders'=>$active&&$renders&&$units?(int)floor($room*1000*$renders/$units):null];
}

/** Per-render cohorts, distinct from the older voucher issue-date counts.
 * SQL groups bounded categories before they reach PHP. A clip may contribute
 * to multiple genres or reference images, but counts once in each group. */
function sf_partner_intelligence(int $days,string $id=''): array {
    $result=['overview'=>null,'songs'=>[],'genres'=>[],'scripts'=>[],'choices'=>[],'times'=>[],'assets'=>[]];
    if(!sf_migration_table_exists('video_partner_performance'))return $result;
    $since=$days?intdiv(time(),86400)*86400-($days-1)*86400:0;
    $params=[$since];
    $where=' WHERE u.created_at>=?';
    if($id!==''){$where.=' AND u.partner_id=?';$params[]=$id;}
    $from=" FROM video_partner_performance r JOIN video_partner_usage u ON r.render_key=u.render_key
        LEFT JOIN video_partner_costs c ON c.partner_id=u.partner_id AND c.render_id=r.render_id
        LEFT JOIN video_vouchers v ON v.partner_id=u.partner_id AND v.job_id=r.render_id";
    $choice="r.choice_kind NOT IN ('','later','decline')";
    $responded="u.did_shown=1 AND ($choice OR v.seen=1 OR v.redeemed_at<>'')";
    $counts="COUNT(*) AS attempts,SUM(u.did_ready) AS ready,SUM(u.did_shown) AS plays,
        SUM(CASE WHEN r.outcome='completed' AND u.did_shown=1 THEN 1 ELSE 0 END) AS finished,
        SUM(CASE WHEN r.outcome='skipped' THEN 1 ELSE 0 END) AS skips,
        SUM(CASE WHEN $responded THEN 1 ELSE 0 END) AS responses,
        COUNT(DISTINCT CASE WHEN $responded THEN u.audience ELSE NULL END) AS engaged,
        COUNT(v.job_id) AS issued,SUM(CASE WHEN v.redeemed_at<>'' THEN 1 ELSE 0 END) AS redeemed,
        COUNT(c.render_id) AS billed,SUM(COALESCE(c.runway*1000+c.input_count+c.output_count,0)) AS units";
    $group=static function(string $key='',string $extra='')use($params,$where,$from,$counts): array {
        $fields=$key!==''?"$key AS category,":'';
        $groupBy=$key!==''?" GROUP BY $key":'';
        $q=sf_db()->prepare("SELECT $fields $counts $from $extra $where $groupBy");
        $q->execute($params);
        $rows=[];
        foreach($q as $row){
            $value=$row['category']??'';
            unset($row['category']);
            $rows[$value]=array_map('intval',$row);
        }
        return $rows;
    };
    $overview=$group()['']??null;
    if(!$overview||!$overview['attempts'])return $result;
    $result['overview']=sf_partner_metrics($overview);
    $catalog=sf_partner_catalog();
    $genres=[];
    foreach($group('r.track_id') as $trackId=>$row){
        $track=$catalog[$trackId]??[];
        $result['songs'][]=['label'=>$track['title']??'Unavailable recording']+sf_partner_metrics($row);
        foreach(array_unique($track['genres']??[]) as $genre){
            foreach($row as $key=>$n)$genres[$genre][$key]=($genres[$genre][$key]??0)+$n;
        }
    }
    // Listener totals cannot be added across songs. Genre rows expose only
    // render-based outcomes, never a sum of unique listener counts.
    foreach($genres as $genre=>$row){
        $values=sf_partner_metrics($row);
        unset($values['engaged'],$values['perEngaged']);
        $result['genres'][]=['label'=>(string)$genre]+$values;
    }
    foreach(['scripts'=>['r.script_style',SF_PARTNER_SCRIPT_LABELS],'choices'=>['r.choice_kind',SF_PARTNER_CHOICE_LABELS],
        'times'=>['r.time_slot',array_combine(SF_PARTNER_DAYPARTS,array_map('ucfirst',SF_PARTNER_DAYPARTS))]] as $name=>[$field,$labels]){
        foreach($group($field) as $key=>$row){
            if($key===''||!isset($labels[$key]))continue;
            $result[$name][]=['label'=>$labels[$key]]+sf_partner_metrics($row);
        }
    }
    if($id!==''){
        foreach($group('i.photo_id','JOIN video_partner_image_usage i ON i.render_key=u.render_key') as $photo=>$row)
            $result['assets'][$photo]=sf_partner_metrics($row);
    }
    foreach(['scripts','genres','songs','choices','times'] as $field){
        // Smooth tiny samples so one accidental redemption cannot outrank
        // many successful plays. Show raw counts beside every rate.
        $quality=static fn($r)=>($r['finished']+2*$r['responses']+3*$r['redeemed'])/($r['plays']+10);
        usort($result[$field],static fn($a,$b)=>($quality($b)<=>$quality($a))?:($b['plays']<=>$a['plays'])?:strcasecmp($a['label'],$b['label']));
        $result[$field]=array_slice($result[$field],0,20);
    }
    return $result;
}
