<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/runway-adaptation.php';

/** One bounded, anonymous production row per listener render. Neither content nor
 * listener identifiers are part of the administrator's report. */
function sf_runway_insight_key(string $id): string {
    return substr(hash('sha256','audience|'.$id),0,24);
}

function sf_runway_insight_record(array &$state,array $job,array $fields): void {
    if(empty($job['auto'])||empty($job['play'])||empty($job['id']))return;
    $key=sf_runway_insight_key($job['id']);
    $performance=$job['performance']??[];
    $voice=$job['voice']??'';
    $voice=preg_match('/^[a-zA-Z ]{1,32}$/D',$voice)?$voice:'Custom voice';
    $rows=&$state['insights'];
    $row=$rows[$key]??[
        'opening'=>sf_runway_opening_marks($job['line']??'')['opening'],
        'tone'=>$performance['tone']??'','gesture'=>sf_runway_gesture_label($performance['variant']??''),
        'created'=>time(),'model'=>$job['model']??'gen4_turbo','voice'=>$voice,
        'topic'=>$performance['topic']??'other','camera'=>$performance['camera']??'other',
        'line'=>hash('sha256',strtolower(trim($job['line']??''))),
        'question'=>sf_runway_question_label($job),'credits'=>(int)($job['reservation']['credits']??0),
        'outcome'=>'ready','ignored'=>!empty($job['missedPreference']),'bridge'=>isset($job['bridgeOf'])
    ];
    $rows[$key]=$fields+$row;
    if(count($rows)>250)$state['insights']=array_slice($rows,-250,null,true);
}

function sf_runway_question_label(array $job): string {
    if(isset($job['bridgeOf']))return 'Next song';
    $line=$job['line']??'';
    if(!str_contains($line,'?'))return 'Observation';
    $ids=array_column(sf_runway_dialogue_start(['line'=>$line,'topic'=>$job['performance']['topic']??''])['choices'],'id');
    $labels=[];
    foreach($ids as $id)if(isset(SF_RUNWAY_DIALOGUE_CUES[$id]))$labels[]=SF_RUNWAY_DIALOGUE_CUES[$id][1];
    return implode(' / ',$labels)?:'Open question';
}

function sf_runway_insights(array $rows): array {
    $totals=array_fill_keys(['shown','completed','skipped','answered','turns','recommended','accepted',
        'returns','afterSeconds','credits','meaningful','afterPlays','jumps','stories','rendered'],0);
    $groups=$warnings=$lines=[];
    $ignored=$stalled=$early=$streak=0;
    $lastCamera='';$repeat=false;
    $warn=static function(string $title,string $detail)use(&$warnings){
        $warnings[$title]=compact('title','detail');
    };
    foreach($rows as $r){
        $credits=max(0,(int)($r['credits']??0));
        $totals['credits']+=$credits;
        ++$totals['rendered'];
        if(($r['outcome']??'shown')==='ready')continue;
        $completed=($r['outcome']??'')==='completed';
        $skipped=($r['outcome']??'')==='skipped';
        $answered=!empty($r['answered']);
        $turns=(int)($r['turns']??0);
        $meaningful=$answered||!empty($r['accepted'])||!empty($r['story'])||!empty($r['jump']);
        ++$totals['shown'];
        $totals['completed']+=(int)$completed;
        $totals['skipped']+=(int)$skipped;
        $totals['answered']+=(int)$answered;
        $totals['turns']+=$turns;
        $totals['meaningful']+=(int)$meaningful;
        $totals['afterSeconds']+=max(0,(int)($r['afterSeconds']??0));
        $totals['afterPlays']+=(int)isset($r['afterSeconds']);
        foreach(['recommended'=>'recommended','accepted'=>'accepted','returned'=>'returns','jump'=>'jumps','story'=>'stories'] as $k=>$target)
            if(!empty($r[$k]))++$totals[$target];
        if(!empty($r['ignored']))++$ignored;
        if(!empty($r['accepted'])&&!empty($r['afterSkipped']))++$early;
        if($turns>=2&&empty($r['accepted'])&&empty($r['afterSeconds'])&&empty($r['transition'])&&empty($r['story']))++$stalled;
        if(!empty($r['line']))$lines[$r['line']]=($lines[$r['line']]??0)+1;
        $cam=$r['camera']??'';
        $streak=$cam!==''&&$cam===$lastCamera?$streak+1:1;
        $lastCamera=$cam;
        if($streak>=3&&$cam!=='other')$repeat=true;
        foreach(['model','voice','topic','question','choice','camera','gesture','tone','opening','recommendation'] as $type){
            $label=$r[$type]??'';
            if(!is_string($label)||$label==='')continue;
            $key=$type.'|'.$label;
            $groups[$key]??=compact('type','label')+array_fill_keys(['shown','answered','completed','skipped','credits','meaningful',
                'recommended','accepted','afterPlays','retained','early','settledReplies'],0);
            $g=&$groups[$key];
            ++$g['shown'];
            $g['answered']+=(int)$answered;
            $g['completed']+=(int)$completed;
            $g['skipped']+=(int)$skipped;
            $g['credits']+=$credits;
            $g['meaningful']+=(int)$meaningful;
            $g['recommended']+=(int)!empty($r['recommended']);
            $g['accepted']+=(int)!empty($r['accepted']);
            if($completed||$skipped){
                $g['settledReplies']+=(int)$answered;
                $g['afterPlays']+=(int)isset($r['afterSeconds']);
                $g['retained']+=(int)(($r['afterSeconds']??0)>=30);
                $g['early']+=(int)!empty($r['afterSkipped']);
            }
            unset($g);
        }
    }
    if($lines&&max($lines)>=3)$warn('Repeated dialogue','The same spoken line appeared at least three times. Add a story or try another opening.');
    if($repeat)$warn('Repeated camera movement','Three consecutive shots used the same camera direction. Check automatic variety.');
    if($totals['rendered']>=5&&($totals['rendered']-$totals['shown']>=3||$totals['skipped']*2>=$totals['rendered']))
        $warn('Excessive generation','Several paid clips were skipped or never shown. Consider more spacing or reuse.');
    if($stalled>=3)$warn('Stalled conversations','At least three multi-turn conversations have no recorded next step. Check the song choices.');
    if($early>=2)$warn('Recommendations skipped','At least two accepted suggestions ended within 30 seconds. Review the fit.');
    if($ignored>=2)$warn('Missed preferences','Multiple suggestions lacked a match for the recent listening cues. Check catalog tags and moments.');
    foreach($groups as $index=>$g){
        $groups[$index]['score']=sf_runway_signal_score($g);
        if($g['shown']<4)continue;
        if($g['type']==='question'&&$g['label']!=='Observation'&&$g['label']!=='Next song'&&$g['answered']*5<$g['shown'])
            $warn('Low response rate','Try a different question. “'.$g['label'].'” received '.$g['answered'].' replies in '.$g['shown'].' deliveries.');
        if($g['type']==='model'&&$g['credits']>=100&&$g['meaningful']*4<$g['shown'])
            $warn('Costly engagement',$g['label'].' used '.$g['credits'].' estimated credits for '.$g['meaningful'].' meaningful interactions.');
    }
    $totals['creditsPerInteraction']=$totals['meaningful']?round($totals['credits']/$totals['meaningful'],1):null;
    $totals['depth']=$totals['answered']?round($totals['turns']/$totals['answered'],1):0;
    return $totals+['groups'=>array_values($groups),'warnings'=>array_values($warnings)];
}
