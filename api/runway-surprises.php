<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

// Bonuses are explicit artist uploads, never inferred rights to a catalog master.
function sf_surprise_path(string $id): string {
    if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new InvalidArgumentException();
    return SF_RUNWAY_DIR.'/reward-'.$id.'.bin';
}

function sf_surprise_hold(array &$state,array $job,array $play): ?string {
    $r=$state['bonusReward']??[];
    $moment=$job['story']['moment']??null;
    $cost=$job['reservation']['credits']??0;
    if(!$moment||!$cost||empty($r['enabled'])||!empty($job['experience']['offer'])||!empty($job['bridgeOf'])
        ||$r['spent']+$cost>$r['budget']||$r['issued']>=$r['limit']||empty($job['auto'])
        ||!is_file(sf_surprise_path($r['id']))||!sf_story_settings($state,$play)['surprises'])return null;
    $event=array_search($moment,SF_CHAPTER_MOMENTS,true);
    if(!$event||($r['occasion']!=='any'&&$r['occasion']!==$event))return null;
    $key=hash_hmac('sha256',$r['id'].'|'.$play['user_id'],sf_ai_secret_key());
    if(isset($r['winners'][$key]))return null;
    foreach($r['holds'] as $id=>$hold){
        // A never-viewed job releases its delivery slot. Provider costs remain counted.
        if($hold['until']<=time()||empty($state['jobs'][$id]['story']))unset($r['holds'][$id]);
        elseif($hold['key']===$key)return null;
    }
    if($r['issued']+count($r['holds'])>=$r['limit'])return null;
    $r['spent']+=$cost;
    $r['holds'][$job['id']]=['key'=>$key,'cost'=>$cost,'until'=>time()+86400];
    $state['bonusReward']=$r;
    return $r['id'];
}

// The parent reservation is the only charge. A definitive provider rejection
// releases the same credits here as in the production ledger.
function sf_surprise_settle(array &$state,array $job): void {
    $id=$job['id'];
    if(!isset($state['bonusReward']['holds'][$id])||!in_array($job['state'],['ready','failed'],true))return;
    $r=&$state['bonusReward'];
    $held=$r['holds'][$id]['cost'];
    $actual=max(0,(int)($job['reservation']['credits']??0)-(int)($job['reservation']['released']??0));
    $r['spent']=max(0,$r['spent']+$actual-$held);
    $r['holds'][$id]['cost']=$actual;
    if($job['state']==='failed')unset($r['holds'][$id]);
}

function sf_surprise_deliver(array &$state,array $job): void {
    $id=$job['id'];
    if(!isset($state['bonusReward']['holds'][$id]))return;
    $r=&$state['bonusReward'];$h=$r['holds'][$id];
    unset($r['holds'][$id]);
    if(!$r['enabled']||($job['bonusRevision']??'')!==$r['id']||$h['until']<=time()||
        $r['issued']>=$r['limit']||isset($r['winners'][$h['key']])||
        empty($job['story']['moment'])||empty($state['jobs'][$id]['keepsake'])||
        !($state['storySettings'][$job['story']['owner']]['surprises']??true))return;
    $r['winners'][$h['key']]=true;
    $r['issued']++;
    $state['jobs'][$id]['earnedBonus']=$r['id'];
}

function sf_surprise_item(array $state,array $job): array {
    $r=$state['bonusReward']??[];
    if(empty($r['enabled'])||($job['earnedBonus']??null)!==$r['id']||!is_file(sf_surprise_path($r['id'])))return [];
    return ['bonus'=>['title'=>$r['title'],'kind'=>$r['kind'],'url'=>'api/runway-media.php?bonus=1&id='.$job['id']]];
}
