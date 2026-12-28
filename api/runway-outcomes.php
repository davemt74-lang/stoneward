<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** Only successful live delivery receipts reach this function, once per event and under the
 * index lock. Group keys come from the director's finite vocabulary. Never store a listener,
 * playback, title, prompt, recording, answer text or provider task in these aggregates. */
function sf_runway_outcome(array &$state,array $job,string $event): void {
    if(empty($job['play'])||empty($job['auto'])||empty($job['id'])
        ||!in_array($event,['shown','completed','skipped','answered'],true))return;
    $model=($job['kind']??'')==='avatar'?'gwm1_avatars':($job['model']??'gen4_turbo');
    if(!in_array($model,['gen4_turbo','seedance2_5_flash','seedance2_6','gwm1_avatars'],true))return;
    $p=$job['performance']??[];
    $topic=$p['topic']??'';
    if(!is_string($topic)||!isset(sf_runway_performances()[$topic]))$topic='other';

    $summary=&$state['outcomes'];
    $history=&$summary['history'];
    $history??=[];
    $key=substr(hash('sha256','delivery|'.$job['id']),0,24);
    if(isset($history[$key])){
        // A reply and a terminal event may arrive in either order.
        if($event==='shown'||($event==='answered'?$history[$key]['answered']:$history[$key]['outcome']!=='shown'))return;
        if($event==='answered')$history[$key]['answered']=true;
        else $history[$key]['outcome']=$event;
    }elseif($event==='shown'){
        $history[$key]=['ref'=>substr($key,0,8),'time'=>time(),'model'=>$model,'topic'=>$topic,'outcome'=>'shown','answered'=>false];
        if(count($history)>40)$history=array_slice($history,-40,null,true);
    }
    // Late events on older clips still count, without reinstating them in the recent list.
    $group=&$summary['groups'][$model][$topic];
    $group['totals'][$event]=($group['totals'][$event]??0)+1;
    // Approved opening and library clips may use an editor's shot instead of the planned
    // gesture. Count their outcomes without attributing them to a generated movement.
    if($model==='gwm1_avatars'||$topic==='other'||!empty($job['approvedScene']))return;
    $camera=$p['camera']??'';
    $variant=$p['variant']??'';
    if(is_string($camera)&&$camera!=='auto'&&isset(sf_runway_direction_options()['camera'][$camera]))
        $group['camera'][$camera][$event]=($group['camera'][$camera][$event]??0)+1;
    if(is_string($variant)&&preg_match('/^(?:'.$topic.'-(?:[1-4]|gesture|step)|scenery-(?:figure|record|abstract|sea|water|clouds|trees|scenery)-[1-3])$/D',$variant))
        $group['variant'][$variant][$event]=($group['variant'][$variant][$event]??0)+1;
}

/** A stable admin projection. Historical counts outlive deletion of private media. */
function sf_runway_outcomes(array $state): array {
    $summary=$state['outcomes']??[];
    $rows=[];
    foreach($summary['groups']??[] as $model=>$groups){
        foreach($groups as $topic=>$data){
            $row=compact('model','topic');
            foreach(['shown','completed','skipped','answered'] as $event)$row[$event]=(int)($data['totals'][$event]??0);
            $rows[]=$row;
        }
    }
    usort($rows,static fn($a,$b)=>$b['shown']<=>$a['shown']);
    $history=array_values(array_reverse($summary['history']??[]));
    return compact('rows','history');
}

/** Feedback only breaks ties among eligible movements of this model and topic. Leave
 * one in four impressions unranked, shrink sparse results toward neutral and give replies
 * less weight than finishing. Unresolved impressions alone cannot penalize a performance. */
function sf_runway_direction_scores(array $state,string $model): array {
    $scores=[];
    foreach($state['outcomes']['groups'][$model]??[] as $topic=>$group){
        if(($group['totals']['shown']??0)%4===0)continue;
        foreach(['camera','variant'] as $kind){
            foreach($group[$kind]??[] as $key=>$counts){
                $complete=$counts['completed']??0;
                $skip=$counts['skipped']??0;
                $settled=$complete+$skip;
                if($settled<5)continue;
                $reply=min($settled,$counts['answered']??0);
                $score=($complete-$skip+0.25*$reply)/($settled+10);
                if(abs($score)>=0.15)$scores[$topic][$kind][$key]=$score;
            }
        }
    }
    return $scores;
}
