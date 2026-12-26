<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/runway-outcomes.php';

/** Direction is separate from the credential and billing form. No listener can set these controls. */
function sf_runway_preferences(mixed $choices): array {
    $defaults=['topic'=>'auto','tone'=>'auto','intensity'=>'natural','camera'=>'auto','sourcing'=>'auto','variety'=>'medium'];
    if(!is_array($choices)||array_diff_key($choices,$defaults))throw new SfRunwayError('Review the performance settings.');
    foreach(sf_runway_direction_options() as $field=>$options){
        $value=($choices+$defaults)[$field];
        if(!is_string($value)||!isset($options[$value]))throw new SfRunwayError('Choose an available '.$field.'.');
    }
    return $choices+$defaults;
}

/** Rotation records contain shot IDs, direction labels and non-verbatim opening marks, scoped to the current history epoch. */
function sf_runway_memory_key(array $play): string {
    return hash('sha256','stage|'.$play['user_id'].'|'.($play['epoch']??$play['privacy_epoch']));
}

function sf_runway_memory(array $state,array $play): array {
    $entries=$state['rotation'][sf_runway_memory_key($play)]??[];
    return array_values(array_filter($entries,static fn($e)=>$e['time']>time()-30*86400));
}

function sf_runway_remember(?array $user,mixed $id,mixed $extra=null): void {
    if(!$user||!is_string($id))return;
    $uid=(int)$user['id'];
    $profile=sf_privacy_profile($uid);
    if(!$profile['personalization_enabled']||!$profile['listening_history_enabled'])return;
    $key=sf_runway_memory_key(['user_id'=>$uid,'epoch'=>sf_listening_playback_epoch($uid)]);
    $row=sf_runway_library_records(sf_runway_read(),$user,$id)[$id]??null;
    if(empty($row['record']['performance']['variant']))return;
    if($extra===null)sf_runway_gift_record($row['record'],'shown');
    sf_runway_update(static function(&$state)use($key,$row,$id,$extra){
        $job=$state[$row['bucket']][$id]??null;
        if($job!==$row['record'])return;
        if($extra===null)sf_story_observe($state,$job,'shown');
        $entries=$state['rotation'][$key]??[];
        $shot=$job['leadId']??$job['reuse']??$job['originalShot']??$id;
        $performance=$job['performance'];
        if($extra!==null){
            if(!is_int($extra)||!isset($job['shotIds'][$extra]))return;
            $shot=$job['shotIds'][$extra];
            $performance=$state['visuals'][$shot]['performance']??null;
            if(!$performance)return;
        }
        if(($entries[0]['shot']??null)===$shot&&$entries[0]['time']>time()-3)return;
        $entry=['time'=>time(),'shot'=>$shot]+array_intersect_key($performance,array_flip(['topic','variant','camera','tone']));
        if($extra===null&&!empty($job['line']))
            $entry+=sf_runway_opening_marks($job['line'])+['question'=>sf_runway_question_label($job)];
        array_unshift($entries,$entry);
        $state['rotation'][$key]=array_slice($entries,0,16);
    });
}

/** Only locally generated, speech-free visuals are reusable across accounts. A private Admin test
 * may additionally reuse its owner's separate silent catalog track. Neither path reuses speech. */
function sf_runway_candidates(array $state,array $plan,array $memory,?int $admin): array {
    $wanted=$plan['performance'];
    $choices=$plan['direction'];
    $pool=$state['visuals']??[];
    if($admin){
        foreach($state['catalog']??[] as $id=>$item){
            if($item['owner']!==$admin||$item['archived']||($item['review']??'')==='rejected'||empty($item['audio'])||empty($item['performance']['variant']))continue;
            $pool[$id]=$item+['privateCopy'=>true];
        }
    }
    $ranked=[];
    $limit=match($choices['variety']){'low'=>1,'high'=>12,default=>5};
    $recent=array_slice($memory,0,$limit);
    foreach($pool as $id=>$shot){
        $p=$shot['performance']??[];
        if(($shot['filmKey']??'')!==($plan['filmKey']??''))continue;
        if(!$p||($shot['motionVersion']??0)!==SF_RUNWAY_MOTION_VERSION||$shot['sha']!==$plan['sha']||
            ($shot['model']??'gen4_turbo')!==($plan['model']??'gen4_turbo')||
            $shot['scene']!==$plan['scene']||$shot['seconds']!==$plan['seconds']||$p['intensity']!==$wanted['intensity']||
            ($choices['camera']!=='auto'&&$p['camera']!==$wanted['camera'])||
            ($choices['tone']!=='auto'&&$p['tone']!==$wanted['tone'])||
            ($plan['seconds']===10&&$plan['loop']&&!$p['loop']))continue;
        // Landscape-only footage can bridge related messages. A visible performance must fit the topic.
        if($p['topic']!==$wanted['topic']&&($choices['topic']!=='auto'||!str_starts_with($p['variant'],'scenery-')))continue;
        if($p['topic']===$wanted['topic']&&$p['tone']!==$wanted['tone'])continue;
        $private=!empty($shot['privateCopy']);
        try{$path=$private?sf_runway_catalog_dir($shot).'/video':SF_RUNWAY_DIR.'/'.$id.'.mp4';}
        catch(SfRunwayError){continue;}
        if(is_link($path)||!is_file($path)||!filesize($path))continue;
        $score=($p['topic']===$wanted['topic']?30:0)+($p['camera']===$wanted['camera']?6:0)
            +($p['loop']===$wanted['loop']?8:0)+($p['variant']===$wanted['variant']?10:0);
        foreach($recent as $i=>$view){
            $weight=($limit-$i)/$limit;
            if($view['shot']===($shot['originalShot']??$id))$score-=100*$weight;
            if($view['variant']===$p['variant'])$score-=40*$weight;
            if($view['camera']===$p['camera'])$score-=12*$weight;
        }
        $ranked[$id]=compact('score','private','shot');
    }
    uasort($ranked,static fn($a,$b)=>$b['score']<=>$a['score']);
    return $ranked;
}

/** Commit the spoken take before choosing footage. Estimate pacing for selection only.
 * Playback uses the actual decoded narration as its clock. */
function sf_runway_plan(array $script,array $brief,array $play,string $sha,string $scene,bool $test): array {
    $state=sf_runway_read();
    $memory=sf_runway_memory($state,$play);
    $choices=sf_runway_preferences($brief['direction']??[]);
    $brief['direction']=$choices;
    $film=$brief['film']??null;
    if($film&&$choices['camera']==='auto')$brief['direction']['camera']=$film['camera'];
    $spoken=sf_runway_narration($play['first'],$script['line']);
    $estimate=max(1,(int)ceil(count(preg_split('/\s+/u',$spoken))/2.45));
    $timing=sf_runway_timing($brief);
    if($timing['format']==='dynamic')$timing['seconds']=$estimate<=5?5:10;
    $scores=$test?[]:sf_runway_direction_scores($state,$brief['pictureModel']??'gen4_turbo');
    $direct=sf_runway_direct($brief,$script['line'],$script['motionWriter']==='local'&&!isset($brief['transition'])?'':$script['motion'],
        $script['analysis']['description']??'',$scene,$timing['seconds'],$timing['loop'],$memory,$scores);
    if($film){
        $brief['direction']=$choices;
        $direct=sf_runway_film_direct($direct,$film,$brief,$script['analysis']['description']??'',$timing['seconds'],$timing['loop']);
        $direct['filmKey']=$film['key'];
    }
    $plan=$direct+$timing+['sha'=>$sha,'scene'=>$scene,'direction'=>$choices,'motionVersion'=>SF_RUNWAY_MOTION_VERSION,
        'estimatedSeconds'=>$estimate,'reuse'=>null,'catalogShot'=>null,'shotIds'=>[],'canRender'=>true,'reason'=>''];
    $plan['cinema']=$film?sf_runway_film_still($plan,$film,$script['analysis']['description']??''):sf_runway_atmosphere($plan+$script,$brief);
    if(!$test||isset($brief['pictureModel']))$plan['model']=$brief['pictureModel']??'gen4_turbo';
    if(!empty($brief['experience'])||!empty($brief['story']['filmBeat']))return sf_runway_experience_plan($plan,$brief);
    if(!empty($brief['autoRoute'])){
        $face=empty($brief['requiresPortrait'])||sf_runway_visible_subject($script['analysis']['description']??'')[4];
        if($face&&in_array($plan['performance']['topic'],['question','appreciation','returning'],true))$brief['avatarMode']='hybrid';
        else unset($brief['avatarMode']);
    }
    if(!$test&&function_exists('sf_runway_cast_plan')&&($cast=sf_runway_cast_plan($state,$plan,$brief,$memory)))return $cast;
    $pool=$choices['sourcing']==='new'?[]:sf_runway_candidates($state,$plan,$memory,$test?(int)$play['user_id']:null);
    $mustReuse=$choices['sourcing']==='reuse'||!empty($brief['voiceOnlyBudget']);
    // A voice-only reservation can use another enabled engine's saved shot.
    // It can never start a new video or use a disabled model.
    if(!$test&&$mustReuse&&!$pool&&function_exists('sf_runway_cast_plan')){
        foreach($state['quality']['activeModels']??[] as $other){
            if($other===$plan['model'])continue;
            $alternate=['model'=>$other]+$plan;
            if($cast=sf_runway_cast_plan($state,$alternate,$brief,$memory))return $cast;
            if($pool=sf_runway_candidates($state,$alternate,$memory,null)){
                $plan=$alternate;
                break;
            }
        }
    }
    $threshold=$state['settings']['variants']??3;
    $confident=$film&&$pool&&reset($pool)['score']>0;
    if($pool&&($mustReuse||$confident||count($pool)>=$threshold)){
        $id=array_key_first($pool);
        $candidate=$pool[$id];
        $plan[$candidate['private']?'catalogShot':'reuse']=$id;
        if($film&&isset($candidate['shot']['artKey'])){
            $plan['artKey']=$candidate['shot']['artKey'];
            $plan['artDone']=true;
        }
        $plan['performance']=$candidate['shot']['performance'];
        $plan['prompt']=$candidate['shot']['prompt'];
        $plan['cinema']=$candidate['shot']['cinema']??sf_runway_atmosphere($plan+$script,$brief);
        unset($pool[$id]);
    }elseif($mustReuse){
        $plan['canRender']=false;
        $plan['reason']='No compatible silent footage. Choose Automatic or Generate new and check the video budget.';
    }
    // Fill long messages using compatible alternate shots, never another paid video request.
    if($timing['loop']&&$estimate>$timing['seconds']){
        $seen=[$plan['performance']['variant']];
        foreach($pool as $id=>$other){
            if($other['private']||in_array($other['shot']['performance']['variant'],$seen,true))continue;
            $plan['shotIds'][]=$id;
            $seen[]=$other['shot']['performance']['variant'];
            if(count($seen)>=min(3,ceil($estimate/$timing['seconds'])))break;
        }
    }
    if(!empty($brief['story'])&&!$film&&empty($plan['reuse'])&&empty($plan['catalogShot'])){
        $s=$brief['story'];
        $room=SF_STORY_PLACES[$s['place']][0];
        $direction="Match the artist wardrobe and identity. $room, {$s['object']}, {$s['light']}. Include {$s['motif']}.";
        if(isset($s['set']))$direction.=' Retain '.$s['set']['detail'].' at the back of the scene.';
        if(!empty($state['quality']['autoScene'])){
            $plan['cinema']['scenePrompt']="Wide cinematic photograph of @artist. $direction Keep hands and faces in the center. No captions.";
            $plan['cinema']['key']=hash('sha256',$s['seed'].'|'.$direction);
        }
        $cue=' Keep the wardrobe consistent. Preserve '.$s['light'].'.';
        if(strlen($plan['prompt'].$cue)<990)$plan['prompt'].=$cue;
    }
    if($test)$plan['planning']=['direction'=>$choices,'daypart'=>$brief['daypart']??'unspecified','suggestedTopic'=>$brief['suggestedTopic']??'',
        'format'=>$timing['format'],'motion'=>$script['motion'],'motionWriter'=>$script['motionWriter']];
    if($test&&isset($plan['model']))$plan['planning']['pictureModel']=$plan['model'];
    return $plan;
}

/** The client receives indices within the authorized video, never a reusable shot's original ID. */
function sf_runway_shots(array $job,string $url): array {
    if(($job['kind']??'')==='avatar'){
        $fields=['kind'=>'avatar'];
        if(!empty($job['leadId']))$fields['leadIn']=$url.'&lead=1';
        if(!empty($job['analysisExt']))$fields['analysisAudio']=$url.'&analysis=1';
        return $fields;
    }
    if(empty($job['shotIds']))return [];
    return ['shots'=>array_map(static fn($i)=>$url.'&shot='.$i,array_keys($job['shotIds']))];
}

function sf_runway_shot_file(array $record,mixed $index,array $state): array {
    if(!is_string($index)||!in_array($index,['0','1'],true))throw new SfRunwayError('Invalid clip.');
    $id=$record['shotIds'][(int)$index]??null;
    $shot=$state['visuals'][$id]??null;
    if(!$shot||$shot['sha']!==$record['sha']||$shot['scene']!==$record['scene'])throw new SfRunwayError('Clip unavailable.');
    $path=SF_RUNWAY_DIR.'/'.$id.'.mp4';
    if(is_link($path)||!is_file($path))throw new SfRunwayError('Clip unavailable.');
    return [$path,'video/mp4'];
}

function sf_runway_production_stages(array $job,bool $redact=false): array {
    if($job['stage']==='writing')return ['Listening context · Verified','Reference and script · '.ucfirst($job['state'])];
    $stages=['Reference image · '.(empty($job['analysis']['description'])?'Verified':'Analyzed'),
        'Script · '.ucfirst($job['writer']??'reviewed').' · about '.($job['estimatedSeconds']??$job['seconds']??5).' seconds'];
    $performance=$job['performance']??[];
    $avatar=($job['kind']??'')==='avatar'||isset($job['avatarId']);
    if($performance){
        if($redact||isset($job['play']))$stages[]='Direction · Selected';
        else{
            $stages[]='Direction · '.ucfirst($performance['topic']).' · '.ucfirst($performance['tone']);
            if(!empty($performance['delivery']))$stages[]='Speech · '.$performance['delivery'].'. '.$performance['accent'].'.';
            if(!$avatar&&isset($performance['beat']))$stages[]='Motion peak · About '.$performance['beat'].' seconds';
        }
    }
    if(isset($job['artKey'])){
        $parts=['scene'=>'Matching scene'];
        if(!empty($job['autoAvatar']))$parts+=['portrait'=>'Matching portrait','casting'=>'Avatar registration'];
        foreach($parts as $part=>$label){
            if(empty($job['artDone'])&&($job['designStage']??'scene')===$part){
                $stages[]=$label.' · '.ucfirst($job['state']);
                return $stages;
            }
            $stages[]=$label.' · Ready';
        }
    }
    if($avatar){
        if(empty($job['autoAvatar']))$stages[0]='Reference · Custom avatar';
        if(!empty($job['leadId']))$stages[]='Opening · Approved silent scene';
        $stages[]='Voice · '.($job['stage']==='voice'?ucfirst($job['state']):'Ready');
        $stages[]='Avatar lip sync · '.($job['stage']==='avatar'?ucfirst($job['state']):'Waiting');
        if($job['state']==='ready')$stages[]=isset($job['play'])?'Delivery · Requires song completion':'Delivery · Ready';
        return $stages;
    }
    $stages[]=empty($job['canRender'])&&isset($job['canRender'])?'Footage · No match':
        ((!empty($job['reuse'])||!empty($job['catalogShot'])||!empty($job['originalShot']))?'Footage · Matched saved shot':'Footage · New shot');
    if(!empty($job['shotIds']))$stages[]='Sequence · '.(1+count($job['shotIds'])).' compatible shots';
    $stages[]='Video · '.(!empty($job['previewing'])||$job['state']==='draft'?'Awaiting approval':
        ($job['stage']==='video'&&$job['state']!=='ready'?ucfirst($job['state']):'Ready'));
    $stages[]='Voice · '.(!empty($job['audio'])||$job['state']==='ready'?'Ready':($job['stage']==='voice'?ucfirst($job['state']):'Waiting'));
    if($job['state']==='ready')$stages[]=isset($job['play'])?'Delivery · Requires song completion':'Delivery · Ready';
    return $stages;
}
