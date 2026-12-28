<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/runway-artwork.php';
require_once __DIR__.'/runway-compare.php';

// Published 720p image-to-video prices. Keep the model, duration, server hold
// and the prices DDD offers tied to one allowlist. No input video surcharge.
const SF_RUNWAY_PICTURES=[
    'gen4_turbo'=>['Gen-4 Turbo',5],
    'seedance2_5_flash'=>['Seedance 2.5 Flash',20],
    'seedance2_6'=>['Seedance 2.6',32],
];
const SF_RUNWAY_AVATAR='gwm1_avatars';
const SF_RUNWAY_STILL=2;

function sf_runway_picture_cost(string $model,int $seconds): int {
    if(!isset(SF_RUNWAY_PICTURES[$model])||!in_array($seconds,[5,10],true))
        throw new SfRunwayError('Choose a supported model and clip duration.');
    return SF_RUNWAY_PICTURES[$model][1]*$seconds;
}

function sf_runway_picture_payload(array $job,string $image): array {
    $model=$job['model']??'gen4_turbo';
    $duration=$job['seconds']??5;
    sf_runway_picture_cost($model,$duration);
    $payload=['model'=>$model,'promptImage'=>$image,'promptText'=>$job['prompt'],'duration'=>$duration];
    // Seedance generates sound by default. All cinematic shots must remain
    // silent, including ones later approved for other listeners.
    return $payload+($model==='gen4_turbo'?['ratio'=>'1584:672']:['ratio'=>'1470:630','audio'=>false]);
}

function sf_runway_quote(int $seconds,int $avatar,int $scene,int $portrait): array {
    $quote=[];
    foreach(SF_RUNWAY_PICTURES as $key=>$_)$quote[$key]=sf_runway_picture_cost($key,$seconds);
    return $quote+[SF_RUNWAY_AVATAR=>$avatar,'scene'=>$scene,'portrait'=>$portrait];
}

function sf_runway_routing(array $state): array {
    $settings=($state['quality']??[])+SF_RUNWAY_QUALITY;
    return ['mode'=>$settings['mode'],'pictureModel'=>$settings['pictureModel'],
        'activeModels'=>$settings['activeModels']??[$settings['pictureModel']],
        'autoScene'=>$settings['autoScene'],'avatarId'=>$settings['avatarId']];
}

function sf_runway_listener_cost(array $state,array $format,?string $model=null): int {
    if(($state['direction']['sourcing']??'auto')==='reuse')return $format['voiceCost'];
    $q=sf_runway_routing($state);
    $options=$model===null?$q['activeModels']:[$model];
    $film=max(array_map(static fn($id)=>sf_runway_picture_cost($id,$format['seconds']),$options))
        +($q['autoScene']?SF_RUNWAY_STILL+sf_runway_frame_allowance($state):0);
    $speech=sf_runway_avatar_limit($format)+($q['avatarId']===''?2*SF_RUNWAY_STILL:0);
    return $format['voiceCost']+match($q['mode']){
        'cinematic'=>$film,'auto'=>max($film,$speech),default=>$speech
    };
}

/** Select just one active picture model per reservation under the same lock
 * as the budget. Skip unaffordable options and never silently enable another. */
function sf_runway_pick_model(array &$state,array $format,bool $private=false): array {
    $options=sf_runway_routing($state)['activeModels'];
    $cursor=$state['modelCursor']??0;
    $cheapest=null;
    for($i=0;$i<count($options);$i++){
        $index=($cursor+$i)%count($options);
        $model=$options[$index];
        $cost=$private?sf_runway_picture_cost($model,$format['seconds'])+SF_RUNWAY_STILL+sf_runway_frame_allowance($state)+$format['voiceCost']:
            sf_runway_listener_cost($state,$format,$model);
        if(sf_runway_room($state,$cost)){
            $state['modelCursor']=($index+1)%count($options);
            return [$model,$cost];
        }
        if($cheapest===null||$cost<$cheapest[1])$cheapest=[$model,$cost];
    }
    return $cheapest;
}

/** The listener reserves the more expensive possible route until the director
 * has seen the actual line, then immediately releases the unused allowance. */
function sf_runway_route_listener(array &$job): int {
    $routing=$job['routing'];
    if(sf_runway_routing(sf_runway_read())!==$routing)throw new SfRunwayRejected('Production preferences changed during writing.');
    $avatar=($job['kind']??'')==='avatar';
    if($avatar){
        $job['avatarCost']=sf_runway_avatar_limit(sf_runway_format($job['format']));
        $job['avatarId']=$routing['avatarId'];
        $job['avatarMode']=$routing['mode'];
        $job['model']=SF_RUNWAY_AVATAR;
    }
    $job['spent']=0;
    $picture=$job['avatarCost']??(empty($job['reuse'])?sf_runway_picture_cost($job['model'],$job['seconds']):0);
    if(($routing['autoScene']||!empty($job['experience']))&&empty($job['reuse'])&&(!$avatar||!$job['avatarId'])){
        sf_runway_apply_design($job,sf_runway_read(),$avatar);
    }
    return $job['target']=$job['speechCredits']+$picture+array_sum($job['artCosts']??[]);
}

/** A POST is first recorded as uncertain, under the job lock. A definitive
 * refusal clears that exposure. Never refund an accepted or ambiguous POST. */
function sf_runway_settle_pipeline(array &$state,array &$job,bool $rejected): int {
    $hold=&$job['reservation'];
    if(isset($job['speechCredits']))$hold['speech']=$job['speechCredits'];
    if($job['state']==='failed'){
        $keep=$job['spent']+($rejected?0:($job['exposure']??0));
        $release=max(0,$hold['credits']-$hold['released']-$keep);
        if($release>0){
            $state['reserved']-=$release;
            $hold['released']+=$release;
            $state['released']+=$release;
            if(!$keep&&$hold['date']===$state['date']&&$state['today']>0)--$state['today'];
        }
        return $release;
    }
    $amount=$job['target']??$hold['credits'];
    if($amount>$hold['credits']||$job['spent']+($job['exposure']??0)>$amount)
        throw new SfRunwayError('This request exceeds the approved production budget.');
    $state['reserved']-=$hold['credits']-$amount;
    $hold['credits']=$amount;
    return 0;
}
