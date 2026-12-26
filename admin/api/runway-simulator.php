<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/api/runway-hero.php';

$method=$_SERVER['REQUEST_METHOD']??'GET';
if(!in_array($method,['GET','POST'],true))sf_json_response(['ok'=>false],405);
$user=sf_admin_require_auth($method==='POST');
$csrf=sf_admin_csrf();
session_write_close();
if((int)($_SERVER['CONTENT_LENGTH']??0)>16384)sf_json_response(['ok'=>false],413);
$body=$method==='POST'?sf_request_json():[];

/** Replay a short conversation from scratch. Never use live play IDs, account
 * memory, provider credentials, reservations, logging or render endpoints. */
function sf_simulator_step(array $body,array $state,array $user): array {
    $tracks=sf_streaming_catalog(false)['tracks'];
    $example=!$tracks;
    if($example)$tracks=[
        ['id'=>'demo-1','releaseId'=>'demo','title'=>'Line In The Water','release'=>'Acoustic Demos'],
        ['id'=>'demo-2','releaseId'=>'demo','title'=>'Lowest Line Of Reason','release'=>'Acoustic Demos'],
    ];
    $ids=array_column($tracks,'id');
    $index=array_search($body['song']??$ids[0],$ids,true);
    if($index===false)throw new SfRunwayError('Choose a song from the current catalog.');
    $track=$tracks[$index];
    $next=$tracks[($index+1)%count($tracks)];
    $samples=[
        'question'=>['Lyrics or melody','what caught your ear first, the lyrics or the melody?'],
        'storytelling'=>['Song story','was it the picture, the story or the person speaking that stayed with you?'],
        'discovery'=>['Up next','would you go acoustic next, or turn it up?'],
        'continue'=>['Follow listener memory',''],
    ];
    $source=$body['source']??'question';
    if(!is_string($source))throw new SfRunwayError('Choose an opening message.');
    $first=sf_runway_first_name($user['display_name']??'')?:'Sam';
    if(isset($samples[$source])){
        $line=$samples[$source][1];
        $topic=$source;
    }else{
        $item=sf_runway_catalog_owned($state,(int)$user['id'],$source);
        if($item['archived']||empty($item['line']))throw new SfRunwayError('Choose an active script.');
        $line=preg_replace('/^'.preg_quote($first,'/').',\s*/iu','',$item['line']);
        $topic=$item['performance']['topic']??'auto';
    }
    $events=$body['events']??[];
    $memory=$body['memory']??[];
    $turns=$body['turns']??[];
    if(array_diff(array_keys($body),['song','source','turns','events','memory'])
        ||!is_array($events)||!array_is_list($events)||count($events)>24
        ||!is_array($memory)||!array_is_list($memory)||count($memory)>8
        ||!is_array($turns)||!array_is_list($turns)||count($turns)>SF_RUNWAY_TURNS)
        throw new SfRunwayError('Reset the simulator and try again.');
    foreach($events as $event)if(!in_array($event,['skipped','answered','completed','passed'],true))
        throw new SfRunwayError('Choose a valid listening outcome.');
    if(sf_runway_dialogue_memory($memory)!==$memory)
        throw new SfRunwayError('Reset the simulated listener’s memory.');

    $quality=($state['quality']??[])+SF_RUNWAY_QUALITY;
    $spec=sf_runway_format('short');
    $lyrics=!$example&&sf_runway_public_lyrics($track['id'])!=='';
    $context=['song'=>sf_clean_text($track['title'],72),'next'=>sf_clean_text($next['title'],72),
        'album'=>$track['releaseId']!==''?sf_clean_text($track['release'],72):'','format'=>$spec['id']]
        +compact('first','topic','line','lyrics','memory');
    $dialogue=sf_runway_dialogue_start($context);
    $opening=$line?:$dialogue['message'];
    $draft=null;
    foreach($turns as $input){
        if(!is_array($input)||count($input)!==1||
            !(isset($input['choice'])&&is_string($input['choice'])&&$input['choice']!=='play'&&
              in_array($input['choice'],array_column($dialogue['choices'],'id'),true)||
              isset($input['text'])&&is_string($input['text'])&&trim($input['text'])!==''&&sf_runway_length($input['text'])<=280))
            throw new SfRunwayError('Choose a current response or type a short reply.');
        $dialogue=sf_runway_dialogue_turn($context,$dialogue,$input,false);
        if($dialogue['ready'])$draft=sf_runway_dialogue_video($context,$dialogue);
    }
    $actions=sf_runway_conversation_actions($context,$dialogue);
    $routing=sf_runway_routing($state);
    $models=[];
    if(($state['direction']['sourcing']??'')==='reuse')$models[]='Existing footage';
    else{
        if(in_array($routing['mode'],['auto','cinematic'],true))
            foreach($routing['activeModels'] as $key)$models[]=SF_RUNWAY_PICTURES[$key][0];
        if($routing['mode']!=='cinematic')$models[]='Runway Avatar';
    }
    $options=[];
    if(!$body){
        $sources=[];
        foreach($samples as $id=>$sample)$sources[]=['id'=>$id,'title'=>$sample[0]];
        foreach(array_reverse($state['catalog']??[]) as $item){
            if($item['owner']!==(int)$user['id']||$item['archived']||empty($item['line']))continue;
            $sources[]=['id'=>$item['id'],'title'=>'Saved · '.$item['title']];
        }
        $options=['sources'=>$sources,'songs'=>array_map(static fn($t)=>['id'=>$t['id'],'title'=>$t['title']],$tracks)];
    }
    return $options+[
        'song'=>$track['id'],'next'=>$next['id'],'first'=>$first,'source'=>$source,
        'opening'=>$opening,'memory'=>sf_runway_dialogue_memory([...$memory,...$dialogue['signals']]),'actions'=>$actions,'draft'=>$draft,
        'dialogue'=>array_intersect_key($dialogue,array_flip(['choices','message','signals','turn','ready']))+['limit'=>$dialogue['turn']>=SF_RUNWAY_TURNS],
        'cooldown'=>sf_runway_cadence($events),'afterSkip'=>sf_runway_cadence([...$events,'skipped']),
        'adaptive'=>$quality['adaptive'],
        'interactions'=>$quality['interactions'],'videoReplies'=>$quality['videoReplies'],
        'automatic'=>$state['settings']['mode']==='auto','models'=>$models,
        'estimate'=>sf_runway_listener_cost($state,$spec),
    ];
}

try{
    $state=sf_runway_read();
    $step=sf_simulator_step($body,$state,$user);
    sf_json_response(['ok'=>true,'csrf'=>$csrf,'step'=>$step]);
}catch(InvalidArgumentException $e){
    sf_json_response(['ok'=>false,'message'=>'Choose an available reply or type a short message.'],422);
}catch(Throwable $e){
    sf_json_response(['ok'=>false,'message'=>$e instanceof SfRunwayError?$e->getMessage():'Could not start the interaction simulator.'],$e instanceof SfRunwayError?422:500);
}
