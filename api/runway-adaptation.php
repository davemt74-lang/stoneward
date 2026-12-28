<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

const SF_RUNWAY_OPENING_TYPES=['Callback','Imagination','Listening detail','Listener choice','Open question','Observation'];

/** Keep a short, non-verbatim description of how the artist opened. */
function sf_runway_opening_marks(string $line): array {
    $words=preg_split('/[^\p{L}\p{N}]+/u',strtolower(trim($line)),-1,PREG_SPLIT_NO_EMPTY);
    $start=implode(' ',array_slice($words,0,3));
    $opening=match(true){
        (bool)preg_match('/^(imagine|picture|suppose|if|pretend|what if)\b/',$start)=>'Imagination',
        (bool)preg_match('/^(remember|last|earlier|back|you|that last)\b/',$start)=>'Callback',
        (bool)preg_match('/^(listen|hear|notice|catch|did you|can you)\b/',$start)=>'Listening detail',
        (bool)preg_match('/^(would|want|which|shall|should|how about|ready|do you)\b/',$start)=>'Listener choice',
        str_contains($line,'?')=>'Open question',
        default=>'Observation'
    };
    return ['opening'=>$opening,'intro'=>substr(hash('sha256',$start),0,20)];
}

/** A weak tie-breaker only. Incomplete impressions are neither failures nor wins.
 * More weight goes to actual replies and listening than to a button press. */
function sf_runway_signal_score(array $group): ?int {
    $n=$group['completed']+$group['skipped'];
    if($n<5)return null;
    $value=2*$group['settledReplies']+$group['completed']-$group['skipped']
        +$group['retained']-$group['early'];
    return (int)round(25*$value/($n+8));
}

function sf_runway_opening_scores(array $stats): array {
    $scores=[];
    foreach($stats['groups'] as $group){
        if(($group['type']==='opening'||$group['type']==='question')&&isset($group['score']))
            $scores[$group['type']][$group['label']]=$group['score'];
    }
    return $scores;
}

/** Prefer fresh phrasing to a popular pattern. Keep stable writer order for ties. */
function sf_runway_rotate_lines(array $takes,array $memory,array $scores): array {
    if(count($takes)<2||(!$memory&&!$scores))return $takes;
    $rank=[];
    foreach($takes as $take){
        $marks=sf_runway_opening_marks($take);
        $marks['question']=sf_runway_question_label(['line'=>$take]);
        $item=[];
        foreach(['intro','opening','question'] as $key){
            $recent=array_column($memory,$key);
            $age=array_search($marks[$key],$recent,true);
            $item[]=$age===false?PHP_INT_MAX:$age;
        }
        $item[]=($scores['opening'][$marks['opening']]??0)+($scores['question'][$marks['question']]??0);
        $rank[$take]=$item;
    }
    usort($takes,static fn($a,$b)=>$rank[$b]<=>$rank[$a]);
    return $takes;
}

/** Brief contains only a fixed vocabulary, never raw previous questions or answer text. */
function sf_runway_variety_hint(array $patterns): string {
    $labels=array_intersect(SF_RUNWAY_OPENING_TYPES,$patterns);
    if(!$labels)return '';
    return 'Vary the first three words and the question across takes. Try a different opening from these recent styles when the context permits: '.implode(', ',$labels).'.';
}

/** Two quick changes or an abandoned recommendation protect one subsequent
 * song. Playback ids are used only to deduplicate authenticated skip events. */
function sf_runway_pace_event(array $pace,string $play,int $seconds,bool $suggestion,int $now): array {
    if($seconds>=30)return [];
    $key=hash('sha256',$play);
    if(($pace['last']??null)===$key)return $pace;
    $rapid=$seconds<15&&($pace['quick']??0)>$now-90;
    $row=['last'=>$key,'quick'=>$seconds<15?$now:0];
    if($suggestion||$rapid)$row+=['reason'=>$suggestion?'abandoned':'rapid','until'=>$now+900];
    elseif(($pace['until']??0)>$now)$row+=$pace;
    return $row;
}

function sf_runway_pace_reason(array $pace,int $now): string {
    if(($pace['until']??0)<=$now)return '';
    return match($pace['reason']??''){
        'rapid'=>'Two quick song changes within 90 seconds. Leave one song uninterrupted.',
        'abandoned'=>'The listener left a suggested track within 30 seconds. Give the next song room.',
        default=>''
    };
}

function sf_runway_spacing(array &$state,array $play): string {
    if(!($state['quality']['adaptive']??true)||!($state['quality']['interactions']??true))return '';
    $key=sf_runway_memory_key($play);
    $row=sf_runway_session_read($state,$key);
    $reason=sf_runway_pace_reason($row['pace']??[],time());
    if(sf_runway_cooling($state,$play)){
        unset($state['journeys'][$key]['pace']);
        return 'An existing listening break applies to this song.';
    }
    if($reason!==''){
        unset($state['journeys'][$key]['pace']);
        sf_runway_cadence_add($state,$key,hash('sha256',$play['play_id']),'passed');
    }
    return $reason;
}

/** Use catalogued direction names only. No caption, user text or prompt fragments. */
function sf_runway_gesture_label(string $variant): string {
    if(preg_match('/^([a-z]+)-(\d+)$/D',$variant,$m)){
        $action=sf_runway_performances()[$m[1]][3][(int)$m[2]-1]??'';
        if($action!=='')return ucfirst($action);
    }
    if(str_ends_with($variant,'-gesture'))return ucfirst(str_replace('-gesture',' gesture',$variant));
    return str_replace('-',' ',$variant);
}
