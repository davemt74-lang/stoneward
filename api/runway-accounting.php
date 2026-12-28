<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** Local spending limits. The provider balance is independent of these estimates. */
function sf_runway_speech_cost(string $speech): int {
    return max(1,(int)ceil(sf_runway_length($speech)/50));
}

function sf_runway_reserve(array &$state,int $credits=SF_RUNWAY_COST): array {
    if(!sf_runway_room($state,$credits))throw new SfRunwayError('The daily render limit or total budget has been reached.');
    $state['reserved']+=$credits;
    ++$state['today'];
    return ['credits'=>$credits,'date'=>$state['date'],'released'=>0];
}

/** Invoke under the job-index lock, against the persisted reservation. Never infer a rejection from a failed poll. */
function sf_runway_release_rejected(array &$state,array &$job): int {
    if(!empty($job['task'])||empty($job['reservation'])||$job['reservation']['released']!==0)return 0;
    $hold=&$job['reservation'];
    // Older voice reservations were one credit. A video already accepted stays charged.
    $amount=$job['stage']==='voice'?($hold['speech']??1):$hold['credits'];
    if(isset($job['avatarCost'])){
        // A rejected first-stage voice request leaves the entire avatar hold unused.
        $amount=$job['stage']==='avatar'?$job['avatarCost']:$hold['credits'];
    }
    if($amount<1||$amount>$hold['credits']||$amount>$state['reserved'])return 0;
    $hold['released']=$amount;
    $state['reserved']-=$amount;
    $state['released']+=$amount;
    if($amount===$hold['credits']&&$hold['date']===$state['date']&&$state['today']>0)--$state['today'];
    return $amount;
}

function sf_runway_rejection_code(int $http): bool {
    return in_array($http,[400,401,402,403,404,405,413,415,422,429],true);
}

/** Older versions retained the accepted task ID on every poll failure. Only recognize known submission errors. */
function sf_runway_old_rejection(array $job): bool {
    if($job['state']!=='failed'||!empty($job['task'])||!in_array($job['stage'],['video','voice'],true))return false;
    $message=$job['message']??'';
    if(in_array($message,[
        'Runway rejected the API key or its permissions.',
        'Check your Runway API credit balance.',
        'The saved Runway key has an invalid format. Save the full developer key starting with key_ followed by 128 lowercase hexadecimal characters.',
        'Unable to read the saved Runway key. Check your server’s application secret or save the developer key again.',
    ],true))return true;
    return preg_match('/^Runway (?:could not process this request|(?:video|voice) submission failed) \(HTTP (\d{3})\)\./D',$message,$m)
        &&sf_runway_rejection_code((int)$m[1]);
}

/** Project the upgrade for read-only views. The next atomic write freezes the pre-upgrade allowance before pruning. */
function sf_runway_upgrade_accounting(array &$state): void {
    if(isset($state['legacyUnlinked']))return;
    $state['released']=0;
    $state['legacyUnlinked']=(int)$state['reserved'];
    $state['legacyToday']=(int)$state['today'];
    $state['legacyDate']=$state['date'];
    foreach(['jobs','tests'] as $bucket){
        if(empty($state[$bucket]))continue;
        foreach($state[$bucket] as &$job){
            if($job['state']==='draft')continue;
            $cost=empty($job['reuse'])?SF_RUNWAY_COST:1;
            $date=gmdate('Y-m-d',$job['created']);
            $state['legacyUnlinked']-=$cost;
            if($date===$state['date'])--$state['legacyToday'];
            $job['reservation']=['credits'=>$cost,'date'=>$date,'released'=>0];
            if(sf_runway_old_rejection($job))sf_runway_release_rejected($state,$job);
        }
        unset($job);
    }
    // Completed listener shots can outlive their private jobs. Their cost is still accounted for.
    foreach($state['visuals']??[] as $id=>$visual)
        if(!isset($state['jobs'][$id]))$state['legacyUnlinked']-=SF_RUNWAY_COST;
    $state['legacyUnlinked']=max(0,$state['legacyUnlinked']);
    $state['legacyToday']=max(0,$state['legacyToday']);
}

function sf_runway_counters(array $state): array {
    return ['today'=>$state['date']===gmdate('Y-m-d')?$state['today']:0,'reserved'=>$state['reserved'],
        'released'=>$state['released'],'legacyUnlinked'=>$state['legacyUnlinked']];
}

/** A removed historical test has no task record. Only an Admin who verified a full rejection can correct one. */
function sf_runway_release_legacy(array $body): array {
    if(($body['confirmed']??null)!==true||!is_int($body['expected']??null))
        throw new SfRunwayError('Confirm the rejected historical render before adjusting the local budget.');
    $totals=sf_runway_update(static function(&$state)use($body){
        $unlinked=$state['legacyUnlinked'];
        if($unlinked!==$body['expected']||$unlinked<SF_RUNWAY_COST||$state['reserved']<SF_RUNWAY_COST)
            throw new SfRunwayError('The earlier balance changed or was already corrected. Refresh diagnostics.');
        // Only return a daily slot when the entire remaining historical allowance belongs to this one render.
        if($unlinked===SF_RUNWAY_COST&&$state['legacyToday']===1&&$state['legacyDate']===$state['date']&&$state['today']>0)
            --$state['today'];
        $state['legacyUnlinked']-=SF_RUNWAY_COST;
        $state['reserved']-=SF_RUNWAY_COST;
        $state['released']+=SF_RUNWAY_COST;
        return sf_runway_counters($state);
    });
    sf_runway_log('budget','ok','Admin confirmed an older rejection. Released '.SF_RUNWAY_COST.' local credits. The Runway balance is unchanged.');
    return $totals;
}
