<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** Match public campaign copy to musical moments, without guessing personal
 * attributes. No cue, story seed or other private input goes in the result. */
function sf_partner_fit(array $p,array $track,string $daypart,array $context): array {
    $copy=implode(' ',[$p['brand'],$p['product'],$p['mission'],$p['description'],$p['reward']]);
    $remember=$context['memory']??true;
    $story=$remember&&is_string($context['story']??null)?$context['story']:'';
    $signals=$remember&&is_array($context['signals']??null)?array_filter($context['signals'],'is_string'):[];
    if($remember&&is_string($context['lastChoice']??null))$signals[]=$context['lastChoice'];
    $music=implode(' ',[...$signals,...($track['genres']??[]),$story]);
    $favorite=$remember&&(!empty($context['replay'])||!empty($context['liked_song']));
    $album=$remember&&(!empty($context['liked_album'])||($context['recently_viewed']??'')==='this album');
    $returning=$remember&&max((int)($context['finished']??0),(int)($context['other_recent_songs']??0))>=4;
    $reasons=[$p['anySong']?'Available for any song':'Tagged for this song'];
    $score=0;
    if($p['genres']){$score+=2;$reasons[]='Matches the song genre';}
    if($p['dayparts']){$score+=2;$reasons[]='Scheduled for the '.$daypart;}
    $moments=[
        ['morning',$daypart==='morning','morning|coffee|breakfast|espresso|roast|latte|sunrise','Fits a morning listen'],
        ['night',$daypart==='night'||$daypart==='evening','evening|night|nighttime|midnight|sunset|wind down|after dark','Fits an evening listen'],
        ['favorite',$favorite,'favorite|encore|replay|collectible|shirt|merch|apparel|keepsake|signed','Connects a favorite or repeat play to a keepsake'],
        ['loyalty',$returning,'loyalty|regular|streak|long listen|milestone|thank.you','Rewards a longer listening session'],
        ['album',$album||preg_match('/\balbum\b/i',$music),'album|vinyl|record|collection|liner notes|collectible','Matches interest in an album'],
        ['acoustic',preg_match('/\b(acoustic|folk|porch|unplugged)\b/i',$music),'acoustic|folk|guitar|strings|pick|coffee|café|cafe','Fits the acoustic setting'],
        ['studio',preg_match('/\b(studio|recording|mix|melody|lyrics)\b/i',$music),'studio|headphones|recording|notebook|music|songwriting|microphone','Connects to the studio story'],
        ['live',preg_match('/\b(live|electric|stage|backstage|tour|venue|concert)\b/i',$music),'ticket|concert|pass|stage|backstage|venue|tour|show|live','Fits the live performance scene'],
        ['discovery',preg_match('/\b(surprise|new|discover|discovery|explore)\b/i',$music),'surprise|mystery|discover|sample|trial','Matches a choice to explore'],
    ];
    $theme='listening';
    foreach($moments as [$key,$active,$pattern,$reason]){
        if(!$active||!preg_match('/\b(?:'.$pattern.')\b/iu',$copy))continue;
        $score+=$theme==='listening'?5:2;
        if($theme==='listening')$theme=$key;
        $reasons[]=$reason;
        if(count($reasons)>=5)break;
    }
    $previous=$context['previousBrand']??'';
    if($remember&&is_string($previous)&&$previous!==''&&($previous===$p['id']||strcasecmp($previous,$p['brand'])===0)){
        if(in_array('surprise',$signals,true))$score-=3;
        else{$score+=3;$reasons[]='Continues an earlier brand encounter';}
    }
    return [$score,$theme,$reasons];
}

/** Aggregate only verified exposures from this revision. Sparse evidence
 * is shrunk toward a neutral prior and never overrides exact song targeting. */
function sf_partner_learning(string $track): array {
    if(!sf_migration_table_exists('video_partner_performance'))return [];
    $sql="SELECT u.partner_id, CASE WHEN r.track_id=? THEN 1 ELSE 0 END AS same_song,
        COUNT(*) AS plays,SUM(CASE WHEN r.outcome='completed' THEN 1 ELSE 0 END) AS completions,
        SUM(CASE WHEN r.outcome='skipped' THEN 1 ELSE 0 END) AS skips,
        SUM(CASE WHEN r.choice_kind NOT IN ('','decline','later') OR v.seen=1 THEN 1 ELSE 0 END) AS responses,
        SUM(CASE WHEN v.redeemed_at<>'' THEN 1 ELSE 0 END) AS uses_count
        FROM video_partner_usage u JOIN video_partners p ON p.id=u.partner_id AND p.revision=u.revision
        JOIN video_partner_performance r ON r.render_key=u.render_key
        LEFT JOIN video_vouchers v ON v.partner_id=u.partner_id AND v.job_id=r.render_id
        WHERE u.did_shown=1 AND u.created_at>=? GROUP BY u.partner_id,same_song";
    $q=sf_db()->prepare($sql);
    $q->execute([$track,time()-30*86400]);
    $scores=[];
    foreach($q as $row){
        $n=(int)$row['plays'];
        $signal=($row['completions']+2*$row['responses']+3*$row['uses_count']-2*$row['skips']-$n)/($n+10);
        $id=$row['partner_id'];
        $scores[$id]=($scores[$id]??0)+($row['same_song']?1.25:.6)*$signal;
    }
    return $scores;
}

/** Read all holds in one query. A rehearsal cannot expire, spend or reserve
 * money. The live renderer still acquires a locked hold before any paid call. */
function sf_partner_committed(): array {
    $q=sf_db()->prepare("SELECT partner_id,SUM(runway*1000+input_count+output_count+writing+
        CASE WHEN created<? AND state NOT IN ('ready','failed','expired','sending') THEN 0 ELSE remaining_hold END) AS amount
        FROM video_partner_costs GROUP BY partner_id");
    $q->execute([time()-86520]);
    return $q->fetchAll(PDO::FETCH_KEY_PAIR);
}

function sf_partner_select(array $rows,array $track,string $matchedDaypart,int $minimum,array $context): ?array {
    if(!$rows)return null;
    $excluded=is_array($context['excluded']??null)?$context['excluded']:[];
    $used=$context['committed']??sf_partner_committed();
    $eligible=[];
    foreach($rows as $row){
        $p=sf_partner_details($row);
        $id=$p['id'];
        $spent=max(0,round(($context['spent'][$id]??0)*1000));
        if(in_array($id,$excluded,true)||!sf_partner_eligible($p,$track,$matchedDaypart)
            ||$p['budget']*1000-($used[$id]??0)-$spent<max($minimum,1)*1000)continue;
        if(!empty($p['campaign']['voucherLimit']))$context['inventory']??=sf_partner_story_inventory();
        $campaign=sf_partner_story_next($p,$context);
        if($campaign===null)continue;
        $eligible[]=[$p,$campaign];
    }
    if(!$eligible)return null;
    $learning=count($eligible)>1?($context['learning']??sf_partner_learning($track['id'])):[];
    $seed=($context['memory']??true)&&is_string($context['seed']??null)?$context['seed']:'';
    $salt=$seed.'|'.$track['id'].'|'.$matchedDaypart.'|'.($seed===''?0:(int)($context['chapter']??0));
    $winner=null;
    foreach($eligible as [$p,$campaign]){
        [$fit,$theme,$why]=sf_partner_fit($p,$track,$matchedDaypart,$context);
        if($campaign){
            $why[]='Chapter '.$campaign['step'].' of '.$campaign['total'].($campaign['rewardNow']?' · deliver reward':' · story only');
            if($campaign['step']>1)$fit+=5;
        }
        $learned=max(-2,min(3,$learning[$p['id']]??0));
        if($learned>.25)$why[]='Positive response to recent placements';
        $tie=hash('sha256',$salt.'|'.$p['id']);
        // A precise song tag wins against any broad match. Ties vary across
        // storylines, and the result remains stable for repeated requests.
        // Keep exploring close contenders. A single early click should
        // not send the whole audience down one brand's path.
        $variation=$seed!==''?hexdec(substr($tie,0,6))/0xffffff*.4:0;
        $rank=[(int)!$p['anySong'],$fit+$learned+$variation,$tie];
        if($winner===null||$rank>$best){
            $best=$rank;
            $decision=compact('why','theme')+['alternatives'=>count($eligible)-1];
            if($campaign)$decision['campaign']=$campaign;
            $winner=$p+compact('matchedDaypart','decision');
        }
    }
    return $winner;
}
