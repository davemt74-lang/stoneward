<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/api/runway-hero.php';
require_once __DIR__.'/runway-simulator-session.php';
require_once __DIR__.'/runway-simulator-lab.php';
require_once SF_ROOT.'/api/runway-knowledge.php';
require_once SF_ROOT.'/api/partnerships.php';
header('Cache-Control: private, no-store');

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
    $empty=!$tracks;
    $example=$empty||!empty($body['demo']);
    $knowledge=[];
    if($example)[$tracks,$knowledge]=sf_simulator_examples();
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
    if(array_diff(array_keys($body),['song','source','turns','events','memory','theme','chapter','mode','intent','demo',
        'history','remember','visited','continuity','queue','jumped','storySeen','lab','daypart'])
        ||!is_array($events)||!array_is_list($events)||count($events)>24
        ||!is_array($memory)||!array_is_list($memory)||count($memory)>8
        ||!is_array($turns)||!array_is_list($turns)||count($turns)>SF_RUNWAY_TURNS)
        throw new SfRunwayError('Reset the simulator and try again.');
    foreach($events as $event)if(!in_array($event,['skipped','answered','completed','passed'],true))
        throw new SfRunwayError('Choose a valid listening outcome.');
    if(sf_runway_dialogue_memory($memory)!==$memory)
        throw new SfRunwayError('Reset the simulated listener’s memory.');

    // Match the simulated song and time only. Never resolve a listener or issue a voucher.
    $daypart=$body['daypart']??'';
    if($daypart!==''&&!in_array($daypart,SF_PARTNER_DAYPARTS,true))
        throw new SfRunwayError('Choose a listening time.');
    $partner=null;
    $estimate=$state;
    $format=sf_runway_format($state['settings']['format']??'short');
    [$model,$minimum]=sf_runway_pick_model($estimate,$format,true);
    $giftPreview=null;
    if(!$example&&($match=sf_partner_preview_track($track,$daypart,$minimum))){
        $partner=array_intersect_key($match,array_flip(['brand','product','mission','reward','matchedDaypart']));
        $partner['photo']=$match['photos'][0]??'';
        // Rehearse the same local composition rules, without retrieving a real
        // listener's photos, invoking the writer, reserving money or issuing a code.
        $mock=sf_runway_gift_brief([],$match)+['daypart'=>$match['matchedDaypart'],
            'min_words'=>$format['minWords']-1,'max_words'=>$format['maxWords']-1,
            'max_characters'=>$format['maxCharacters']-2-sf_runway_length($first),'conversation_signals'=>$memory];
        $writer='local';
        $sample=sf_runway_gift_lines([],$mock,$first,$writer)[0];
        $giftPreview=['voice'=>sf_runway_narration($first,$sample),'photos'=>count($match['photos']),
            'logo'=>!empty($match['logo']),'model'=>SF_RUNWAY_PICTURES[$model][0],'production'=>$minimum];
        foreach(['camera'=>false,'listener'=>true] as $key=>$duo){
            $mock['listener_in_scene']=$duo;
            $shot=sf_runway_experience_plan(['performance'=>['camera'=>'push']],$mock);
            $giftPreview[$key]=['image'=>$shot['cinema']['scenePrompt'].($giftPreview['logo']?SF_GIFT_LOGO_CUE:''),
                'motion'=>$shot['prompt']];
        }
    }

    $quality=($state['quality']??[])+SF_RUNWAY_QUALITY;
    $spec=sf_runway_format('short');
    $rehearsal=sf_simulator_options($body,$tracks,$state,$spec,$knowledge);
    if(!$rehearsal['remember'])$memory=[];
    if($rehearsal['queue']!=='')$next=$tracks[array_search($rehearsal['queue'],$ids,true)];
    $options=$rehearsal['options'];
    $lab=sf_simulator_lab($body['lab']??[],$state,$rehearsal['insights'],$quality,$rehearsal['remember']);
    $options['spacing']=$lab['spacing'];
    $options['knowledge']??=sf_runway_journey_facts($tracks);
    $moments=static fn($t)=>$options['knowledge'][$t['id']]['moments']??[];
    $cue=$moments($track)[0]??null;
    if(isset($body['jumped'])){
        if(!is_int($body['jumped']))throw new SfRunwayError('Choose a published listening cue.');
        $cue=array_column($moments($track),null,'seconds')[$body['jumped']]??null;
        if(!$cue)throw new SfRunwayError('The selected cue is unavailable. Reset the simulator.');
        $options['followup']=$cue['question']??'';
    }
    $lyrics=!$example&&sf_runway_public_lyrics($track['id'])!=='';
    if($source==='continue'&&$memory&&!empty($body['history'])&&!$options['followup'])
        $line=sf_runway_carry_question($memory);
    $context=['song'=>sf_clean_text($track['title'],72),'next'=>sf_clean_text($next['title'],72),
        'album'=>$track['releaseId']!==''?sf_clean_text($track['release'],72):'','format'=>$spec['id']]
        +compact('first','topic','line','lyrics','memory');
    $dialogue=sf_runway_dialogue_start($context);
    $opening=$line?:$dialogue['message'];
    // Exercise the same recommendations without issuing a playback receipt or a provider request.
    $record=($item??[])+['line'=>$opening];
    $stageActions=sf_runway_stage_actions($record,$record['actionTrack']??$track['id'],array_column($tracks,null,'id'));
    $durations=array_column($tracks,'duration','id');
    foreach($stageActions as $i=>$action)$stageActions[$i]['duration']=(int)$durations[$action['track']];
    $draft=null;
    $intent='opening';
    $storySeen=false;
    foreach($turns as $input){
        if(!is_array($input)||count($input)!==1||
            !(isset($input['choice'])&&is_string($input['choice'])&&$input['choice']!=='play'&&
              in_array($input['choice'],array_column($dialogue['choices'],'id'),true)||
              isset($input['text'])&&is_string($input['text'])&&trim($input['text'])!==''&&sf_runway_length($input['text'])<=280))
            throw new SfRunwayError('Choose a current response or type a short reply.');
        $prior=$dialogue;
        $intent=sf_runway_journey_intent($input);
        $dialogue=sf_runway_dialogue_turn($context,$prior,$input,false,$intent);
        if($intent!=='chat'){
            $dialogue['ready']=false;
            $dialogue['bridged']=!empty($prior['bridged']);
            $dialogue['message']=sf_runway_journey_answer($intent,$input,$options['knowledge'][$track['id']]??[],$dialogue['message']);
            if($intent==='story')$storySeen=true;
        }elseif($dialogue['ready']){
            $draft=sf_runway_dialogue_video($context,$dialogue);
            $intent='transition';
        }
    }
    $signals=sf_runway_dialogue_memory([...$memory,...$dialogue['signals']]);
    $options['ready']=$draft!==null;
    $options['intent']=$rehearsal['intent']?:$intent;
    $plan=sf_runway_journey_preview($tracks,$track,$signals,$rehearsal['theme'],$rehearsal['chapter'],
        $quality['adaptive']?$events:[],$rehearsal['heard'],$options);
    $plan['chain']=sf_runway_dialogue_chain($context,$dialogue);
    // Keep audience results tied to the actual simulated opening, separate
    // from the alternative sample lines shown on the Test lab tab.
    $direction=sf_runway_preferences($state['direction']??[]);
    if($direction['camera']==='auto'&&$options['continuity'])$direction['camera']=$plan['scene']['camera'];
    $shot=sf_runway_direct(compact('direction'),$opening,'','A person facing the camera with both hands visible.','',5,false,$rehearsal['rotation']);
    $lab['marks']=['opening'=>sf_runway_opening_marks($opening)['opening']]
        +array_intersect_key($shot['performance'],array_flip(['variant','tone','camera']));
    $plan['lab']=$lab;
    $plan['storySeen']=$storySeen;
    $plan['currentMoment']=$cue;
    $plan['nextMoment']=($plan['discovery']['id']??'')===$next['id']?$plan['discovery']:($moments($next)[0]??null);
    $plan['nextDuration']=max(0,min(86400,(int)$next['duration']));
    $plan['replyDecision']=sf_runway_journey_decide($quality['adaptive']?$events:[],['intent'=>'transition']+$options);
    $plan['openingDecision']=sf_runway_journey_decide($quality['adaptive']?$events:[],['intent'=>'opening']+$options);
    $plan['followup']=$options['followup'];
    $plan['insights']=$rehearsal['insights'];
    $plan['warningDemo']=$rehearsal['warningDemo'];
    $plan['themeId']=$rehearsal['theme'];
    $plan['remember']=$rehearsal['remember'];
    $plan['visited']=$rehearsal['visited'];
    $plan['chapter']=$rehearsal['chapter'];
    $plan['mode']=$rehearsal['mode'];
    $plan['continuity']=$options['continuity'];
    $plan['demo']=$example;
    $plan['empty']=$empty;
    $plan['selected']=$rehearsal['queue']===($plan['recommendation']['id']??null);
    $plan['duration']=(int)($track['duration']??0);
    $actions=sf_runway_conversation_actions($context,$dialogue);
    $routing=sf_runway_routing($state);
    $models=[];
    if(($state['direction']['sourcing']??'')==='reuse')$models[]='Existing footage';
    else{
        if(in_array($routing['mode'],['auto','cinematic'],true))
            foreach($routing['activeModels'] as $key)$models[]=SF_RUNWAY_PICTURES[$key][0];
        if($routing['mode']!=='cinematic')$models[]='Runway Avatar';
    }
    $options=['themes'=>$rehearsal['themes']];
    if(!$body||array_key_exists('demo',$body)&&empty($body['song'])){
        $sources=[];
        foreach($samples as $id=>$sample)$sources[]=['id'=>$id,'title'=>$sample[0]];
        foreach(array_reverse($state['catalog']??[]) as $item){
            if($item['owner']!==(int)$user['id']||$item['archived']||empty($item['line']))continue;
            $sources[]=['id'=>$item['id'],'title'=>'Saved · '.$item['title']];
        }
        $preferences=[];
        foreach(SF_RUNWAY_DIALOGUE_CUES as $id=>[$group,$label])$preferences[]=compact('id','group','label');
        $options+=['preferences'=>$preferences,'sources'=>$sources,'songs'=>array_map(static fn($t)=>['id'=>$t['id'],'title'=>$t['title']],$tracks)];
    }
    return $options+[
        'partner'=>$partner,'daypart'=>$daypart,'giftPreview'=>$giftPreview,
        'song'=>$track['id'],'next'=>$next['id'],'first'=>$first,'source'=>$source,
        'opening'=>$opening,'stageActions'=>$stageActions,'plan'=>$plan,'memory'=>$rehearsal['remember']?$signals:[],'actions'=>$actions,'draft'=>$draft,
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
