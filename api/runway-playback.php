<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

// Only elapsed milliseconds cross the wire. Never persist browser error text, media paths or captions.
const SF_RUNWAY_PLAYBACK_EVENTS=[
    'open'=>'Stage opened',
    'blocked'=>'Autoplay blocked',
    'interrupted'=>'Picture interrupted',
    'videoError'=>'Video could not load',
    'waiting'=>'Waiting for a tap',
    'tap'=>'Playback retry tapped',
    'frame'=>'First frame playing',
    'recovered'=>'Picture recovered',
    'voiceBlocked'=>'Narration blocked',
    'voiceError'=>'Narration unavailable',
    'voice'=>'Narration playing',
    'muted'=>'Voice muted',
    'unmuted'=>'Voice unmuted',
    'reply'=>'Reply opened',
    'song'=>'Play song tapped',
    'completed'=>'Playback completed',
    'skipped'=>'Playback skipped',
    'stalled'=>'Playback timed out',
    'failed'=>'Playback failed',
    'dismissed'=>'Stage closed before first frame',
    'firstChoice'=>'First song button selected',
    'secondChoice'=>'Second song button selected',
    'answer'=>'Quick answer selected',
    'next'=>'Next song started'
];

function sf_runway_playback_rows(array $times): array {
    $rows=[];
    foreach(SF_RUNWAY_PLAYBACK_EVENTS as $event=>$label){
        $ms=$times[$event]??null;
        if(is_int($ms)&&$ms>=0&&$ms<=600000)$rows[]=compact('ms','event','label');
    }
    usort($rows,static fn($a,$b)=>$a['ms']<=>$b['ms']);
    return $rows;
}

/** Attach a bounded snapshot to the existing receipt transaction. Never count a failed start as a view. */
function sf_runway_playback_record(array &$state,array $job,mixed $trace,string $event,?int $button): bool {
    if(empty($job['auto'])||empty($job['play'])||!is_array($trace)||($trace['open']??null)!==0)return false;
    $id=sf_runway_insight_key($job['id']);
    // Only the server can attest to a validated answer, terminal receipt or subsequent song.
    unset($trace['next'],$trace['firstChoice'],$trace['secondChoice'],$trace['answer']);
    if($event==='answered')$trace[match($button){0=>'firstChoice',1=>'secondChoice',default=>'answer'}]=$trace['choice']??null;
    foreach(['completed','skipped'] as $outcome){
        if(($state['responseReceipts'][$job['id']]['outcome']??null)!==$outcome)unset($trace[$outcome]);
    }
    $steps=array_column(sf_runway_playback_rows($trace),'ms','event');
    if($event==='playback'&&!isset($steps['waiting'])&&!isset($steps['failed'])&&!isset($steps['stalled'])&&!isset($steps['dismissed']))return false;
    $history=$state['playbackDiagnostics']??[];
    foreach($history as $key=>$row)if($row['created']<time()-86400)unset($history[$key]);
    // Late impressions cannot overwrite a terminal snapshot. Keep one observation of each kind.
    $history[$id]=['created'=>$job['created'],'steps'=>($history[$id]['steps']??[])+$steps];
    $state['playbackDiagnostics']=array_slice($history,-32,null,true);
    return true;
}

function sf_runway_playback_report(array $state,array $job): array {
    $hash=sf_runway_insight_key($job['id']);
    return ['steps'=>sf_runway_playback_rows($state['playbackDiagnostics'][$hash]['steps']??[]),
        'nextPlay'=>isset($state['insights'][$hash]['afterSeconds'])];
}

/** Synthetic examples reuse the live vocabulary, without any receipt, storage or provider calls. */
function sf_runway_playback_example(string $scenario): array {
    $playing=['open'=>0,'frame'=>180,'voice'=>220];
    $steps=match($scenario){
        'blocked'=>['open'=>0,'blocked'=>85,'waiting'=>160,'stalled'=>12160,'next'=>12400],
        'recovered'=>['open'=>0,'blocked'=>85,'waiting'=>160,'tap'=>1350,'frame'=>1480,
            'recovered'=>1480,'voice'=>1510,'completed'=>6480,'next'=>9250],
        'skipped'=>$playing+['skipped'=>1950,'next'=>2200],
        'choice'=>$playing+['firstChoice'=>3220,'next'=>3380],
        'failed'=>$playing+['videoError'=>2050,'failed'=>2050,'next'=>2350],
        default=>$playing+['completed'=>5180,'next'=>7940]
    };
    return sf_runway_playback_rows($steps);
}
