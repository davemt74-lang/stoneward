<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

final class SfRunwayStaleTake extends SfRunwayError {
    public function __construct(){
        parent::__construct('The voice script changed. Reload and review the selected take before rendering.');
    }
}

/** The host supplies the signed-in account. No playback, listener token or simulated event is created. */
function sf_runway_test_context(?array $user): array {
    if(($user['role']??'')!=='admin'||($user['status']??'')!=='active')throw new SfRunwayError('Admin access required.');
    $uid=(int)$user['id'];
    $profile=sf_privacy_profile($uid);
    if(!$profile['listening_history_enabled']||!$profile['personalization_enabled'])
        throw new SfRunwayError('Enable listening history and personalization in your account to test a personal message.');
    $first=sf_runway_first_name($user['display_name']??'');
    if($first==='')throw new SfRunwayError('Set a first name in your account display name to test the voice script.');
    return ['user_id'=>$uid,'first'=>$first,'profile'=>$profile,'epoch'=>sf_listening_playback_epoch($uid)];
}

// Bind the reviewed speech to this name and privacy epoch without caching the spoken name.
function sf_runway_test_stamp(array $context,string $id): string {
    return hash('sha256',implode('|',[$id,$context['user_id'],$context['first'],$context['epoch']]));
}

function sf_runway_test_valid(?array $job,array $context): bool {
    return $job&&$job['testOwner']===$context['user_id']&&($job['state']==='ready'||time()-$job['created']<=86400)
        &&hash_equals($job['stamp'],sf_runway_test_stamp($context,$job['id']));
}

/** A slow provider call can outlive a rename, role change or history reset. */
function sf_runway_test_recheck(array $job): void {
    $q=sf_db()->prepare('SELECT id, display_name, role, status FROM users WHERE id=?');
    $q->execute([$job['testOwner']]);
    $user=$q->fetch(PDO::FETCH_ASSOC);
    $q->closeCursor();
    if(!$user||!sf_runway_test_valid($job,sf_runway_test_context($user)))
        throw new SfRunwayError('Your account changed. Refresh and create a new draft.');
}

function sf_runway_test_tracks(int $uid): array {
    $catalog=array_column(sf_streaming_catalog(false)['tracks'],null,'id');
    $recent=[];
    foreach(sf_personalization_history_page($uid,24)['rows'] as $event){
        $id=$event['track_id'];
        if(isset($catalog[$id]))$recent[$id]=$catalog[$id];
    }
    if(!$catalog)throw new SfRunwayError('Publish a playable song before testing a personal message.');
    return [$recent?:$catalog,(bool)$recent,$catalog];
}

function sf_runway_test_view(array $job,array $context): array {
    $view=sf_runway_view($job,true);
    $view['line']=sf_runway_narration($context['first'],$job['line']);
    $view['voiceCost']=sf_runway_speech_cost($view['line']);
    $view['previewing']=!empty($job['previewing']);
    $view['reused']=!empty($job['reuse'])||!empty($job['catalogShot'])||!empty($job['originalShot']);
    $view['revision']=$job['revision']??0;
    $view['cost']=($view['reused']?0:$view['seconds']*5)+(!empty($job['audio'])&&$job['state']==='draft'?0:$view['voiceCost']);
    $view['stages']=sf_runway_production_stages($job);
    if(isset($job['actions']))$view['actions']=sf_runway_stage_actions($job,$job['track']);
    $view+=array_intersect_key($job,array_flip(['performance','estimatedSeconds','canRender','reason','direction']));
    if($job['state']==='draft'){
        if(!empty($job['audio']))$view['previewAudio']='../api/runway-media.php?id='.$job['id'].'&preview='.$view['revision'];
        $view['take']=$job['take']??0;
        $view['connection']=$job['connection']??'';
        $view['takes']=array_map(static fn($text)=>sf_runway_narration($context['first'],$text),$job['takes']??[$job['line']]);
    }
    $source=sf_runway_sources()[$job['source']]??[];
    $view['reference']=sf_runway_reference($job['source'],$source&&sf_runway_valid($job,$source)?$source:[],$job['analysis']??[]);
    return $view+array_intersect_key($job,array_flip(['writer','track','title','signals']));
}

function sf_runway_test_studio(array $user,array $state): array {
    try{
        $context=sf_runway_test_context($user);
        [$tracks,$history]=sf_runway_test_tracks($context['user_id']);
        $preview=null;
        foreach($state['tests']??[] as $job){
            if(sf_runway_test_valid($job,$context)){
                $preview=sf_runway_test_view($job,$context);
                break;
            }
        }
        $labels=array_map(static fn($t)=>$t['title'].($t['release']!==''?' · '.$t['release']:''),$tracks);
        return ['tracks'=>(object)$labels,'defaultTrack'=>(string)array_key_first($tracks),'hasHistory'=>$history,
            'first'=>$context['first'],'job'=>$preview,'reason'=>''];
    }catch(Throwable $e){
        // An unavailable personal profile must not block public settings or existing sample clips.
        return ['tracks'=>(object)[],'defaultTrack'=>'','hasHistory'=>false,'first'=>'','job'=>null,
            'reason'=>$e instanceof SfRunwayError?$e->getMessage():'Could not load your listening history. Refresh to try again.'];
    }
}

/** Write once and retain the exact reviewed text. Only a confirmed start reserves Runway credits. */
function sf_runway_test_draft(array $user,array $body): array {
    $id=bin2hex(random_bytes(16));
    sf_runway_trace('Test',$id);
    $context=sf_runway_test_context($user);
    $uid=$context['user_id'];
    [$tracks,$history,$catalog]=sf_runway_test_tracks($uid);
    $trackId=$body['track']??(string)array_key_first($tracks);
    if(!is_string($trackId)||!isset($tracks[$trackId]))throw new SfRunwayError('Choose an available song from the list.');
    $track=$tracks[$trackId];
    $sources=sf_runway_sources();
    $key=$body['source']??array_key_first($sources);
    if(!is_string($key)||!isset($sources[$key]))throw new SfRunwayError('Choose a published banner.');
    $state=sf_runway_read();
    if(!sf_runway_voice_allowed($uid,$state['settings']['voice']))throw new SfRunwayError('Choose an available voice before creating a test.');
    foreach($state['tests']??[] as $old){
        if($old['testOwner']!==$uid)continue;
        if(!sf_runway_test_valid($old,$context))sf_runway_remove($old['id'],$uid);
        elseif($old['state']!=='draft')throw new SfRunwayError('Remove your current test before creating another one.');
    }
    [$matches]=sf_runway_match($uid,['track'=>$trackId,'playing'=>true]);
    $scene=$matches[0];
    $format=sf_runway_format($body['format']??$state['settings']['format']);
    $brief=sf_runway_brief($context,$track,[],$scene,$format['id']);
    $brief['direction']=sf_runway_preferences(array_key_exists('direction',$body)?$body['direction']:($state['direction']??[]));
    $signals=[$history?'Listening history':'Catalog selection'];
    if($brief['replay'])$signals[]='Previously finished';
    if($brief['liked_song'])$signals[]='Favorite song';
    if($brief['liked_album'])$signals[]='Favorite album';
    $others=$brief['other_recent_songs'];
    if($others)$signals[]=$others.' other recent '.($others===1?'song':'songs');
    if($brief['daypart']!=='unspecified')$signals[]=ucfirst($brief['daypart']);
    if($brief['locale']!=='')$signals[]=$brief['locale'];
    $script=sf_runway_script($brief,$sources[$key],$context,$trackId,$catalog);
    $signals=array_merge($signals,$script['sources']);
    $job=$script+[
        'id'=>$id,'testOwner'=>$uid,'stamp'=>sf_runway_test_stamp($context,$id),
        'source'=>$key,'sha'=>$sources[$key]['sha'],'scene'=>$scene,'voice'=>$state['settings']['voice'],
        'track'=>$trackId,'title'=>$track['title'],'signals'=>$signals,'state'=>'draft','stage'=>'video',
        'created'=>time(),'progress'=>0,'next'=>0,'audio'=>''];
    sf_runway_test_recheck($job);
    if(!sf_runway_valid($job,sf_runway_source($key)))throw new SfRunwayError('The banner changed. Create a new draft.');
    $discard=sf_runway_update(static function(&$state)use($job,$uid){
        $oldDrafts=[];
        foreach($state['tests']??[] as $id=>$old){
            if($old['testOwner']!==$uid)continue;
            if($old['state']!=='draft')throw new SfRunwayError('A render has started. Refresh to review it.');
            $oldDrafts[]=$old;
            unset($state['tests'][$id]);
        }
        $state['tests'][$job['id']]=$job;
        return $oldDrafts;
    });
    foreach($discard as $draft)sf_runway_delete_files($draft);
    return sf_runway_test_view($job,$context);
}

/** An edit is a new review, never a paid submission. Recompute direction for a new line or take. */
function sf_runway_test_change(array $user,string $id,mixed $take,?array $edit=null,mixed $revision=0): array {
    $context=sf_runway_test_context($user);
    $prior=sf_runway_read()['tests'][$id]??null;
    if(!sf_runway_test_valid($prior,$context)||$prior['state']!=='draft')throw new SfRunwayStaleTake();
    $next=$prior;
    $oldLine=$prior['line'];
    if($edit!==null){
        if(($edit['revision']??null)!==($prior['revision']??0))throw new SfRunwayStaleTake();
        $spec=sf_runway_format($prior['format']??'short');
        $spoken=sf_runway_production_text($edit['line']??null,4,$spec['maxCharacters'],'voice script');
        $prefix=$context['first'].', ';
        if(!str_starts_with($spoken,$prefix)||trim(substr($spoken,strlen($prefix)))==='')
            throw new SfRunwayError('Keep your account first name followed by a comma at the start of the script.');
        $next['line']=trim(substr($spoken,strlen($prefix)));
        $next['takes'][$prior['take']??0]=$next['line'];
        $prompt=sf_runway_production_text($edit['prompt']??null,10,900,'video prompt');
    }else{
        if(($prior['revision']??0)!==$revision||!is_int($take)||$take<0||$take>2||!isset($prior['takes'][$take]))throw new SfRunwayStaleTake();
        $next['line']=$prior['takes'][$take];
        $next['take']=$take;
    }
    if($oldLine!==$next['line']){
        $next['audio']='';
        // A manual rewrite invalidates only this take's previous choices.
        $selected=$next['take']??0;
        if($edit!==null)unset($next['takeActions'][$selected]);
        unset($next['actions']);
        $next['actionTrack']=$prior['track'];
        $next['actions']=$next['takeActions'][$selected]??=sf_runway_stage_actions($next,$prior['track']);
        if(isset($prior['planning'])){
            $brief=$prior['planning'];
            if($edit!==null)unset($brief['suggestedTopic']);
            $plan=sf_runway_plan($next+$brief,$brief,$context,$prior['sha'],$prior['scene'],true);
            $next=array_replace($next,$plan);
        }
    }
    if(isset($prompt)&&($prompt!==$prior['prompt']||($prior['performance']['variant']??'')==='custom')){
        if(($prior['direction']['sourcing']??'')==='reuse')
            throw new SfRunwayError('Editing the motion needs a new shot. Choose Generate new for this test.');
        $next['reuse']=$next['catalogShot']=null;
        $next['shotIds']=[];
        $next['prompt']=$prompt;
        $next['performance']=['variant'=>'custom','topic'=>'custom','tone'=>'custom','movement'=>'Custom direction',
            'expression'=>'','camera'=>'custom','intensity'=>'custom','loop'=>$next['loop'],'seconds'=>$next['seconds']];
        unset($next['motionVersion']);
    }
    if($edit!==null||$next!==$prior)$next['revision']=1+($prior['revision']??0);
    sf_runway_update(static function(&$state)use($prior,$next,$id){
        if(($state['tests'][$id]??null)!==$prior)throw new SfRunwayStaleTake();
        $state['tests'][$id]=$next;
    });
    return sf_runway_test_view($next,$context);
}

/** Resolve the exact private or silent track that was shown in the test estimate. */
function sf_runway_test_stock(array $state,array $job): ?string {
    if(!empty($job['catalogShot'])){
        $record=sf_runway_catalog_owned($state,$job['testOwner'],$job['catalogShot']);
        if($record['archived']||empty($record['audio'])||$record['sha']!==$job['sha'])throw new SfRunwayStaleTake();
        return sf_runway_catalog_dir($record).'/video';
    }
    if(empty($job['reuse']))return null;
    if(($state['visuals'][$job['reuse']]['sha']??null)!==$job['sha'])throw new SfRunwayStaleTake();
    return sf_runway_visual($job);
}

/** Reserve just the missing media. Edits, take changes and stale cross-tab approvals cannot
 * change the reviewed text on an in-flight voice preview or a render. */
function sf_runway_test_render(array $user,string $id,bool $start,mixed $take=0,mixed $revision=0,bool $preview=false): array {
    $context=sf_runway_test_context($user);
    $state=sf_runway_read();
    $job=$state['tests'][$id]??null;
    if(!sf_runway_test_valid($job,$context)){
        if($start)throw new SfRunwayStaleTake();
        throw new SfRunwayError('Test unavailable. Refresh and create a new draft.');
    }
    sf_runway_trace('Test',$id);
    if(!sf_runway_enabled())throw new SfRunwayError('Enable Runway ML and save its API key first.');
    $image=null;
    if($job['state']==='draft'){
        if(!$start){
            if(!empty($job['audio']))return sf_runway_test_view($job,$context);
            throw new SfRunwayError('Review the script and confirm the render first.');
        }
        if(($job['take']??0)!==$take||($job['revision']??0)!==$revision)throw new SfRunwayStaleTake();
        if($state['settings']['voice']!==$job['voice'])throw new SfRunwayError('The voice changed. Create a new draft.');
        if(!$preview&&isset($job['canRender'])&&!$job['canRender'])throw new SfRunwayError($job['reason']);
        $hasAudio=!empty($job['audio']);
        if($hasAudio&&!is_file(sf_runway_base($job).'.'.$job['audio']))throw new SfRunwayError('Recording unavailable. Create a new draft.');
        if($hasAudio&&$preview)return sf_runway_test_view($job,$context);
        $stock=$preview?null:sf_runway_test_stock($state,$job);
        $speech=$hasAudio?0:sf_runway_speech_cost(sf_runway_narration($context['first'],$job['line']));
        $cost=($preview||$stock?0:sf_runway_timing($job)['seconds']*5)+$speech;
        if($cost&&!sf_runway_room($state,$cost))throw new SfRunwayError('The daily render limit or total budget has been reached.');
        $source=sf_runway_source($job['source']);
        if(!sf_runway_valid($job,$source))throw new SfRunwayError('The banner has changed. Create a new draft.');
        if(!in_array($job['track'],array_column(sf_streaming_catalog(false)['tracks'],'id'),true))
            throw new SfRunwayError('This song is no longer available. Create a new draft.');
        if(!$preview&&!$stock)$image=sf_runway_image($source);
        if($cost){
            if(!function_exists('curl_init'))throw new SfRunwayError('Runway needs the PHP cURL extension.');
            try{$balance=sf_runway_refresh_balance(true)['balance'];}
            catch(Throwable $e){sf_runway_problem('connection',$e);throw $e;}
            if($balance<$cost){
                $error=new SfRunwayError('The Runway API project needs at least '.$cost.' credits for this test. Check your API balance.');
                sf_runway_problem('budget',$error);
                throw $error;
            }
        }
        sf_runway_test_recheck($job);
        $temp=null;
        try{
            if($stock){
                $temp=sf_runway_base($job).'.'.bin2hex(random_bytes(6)).'.part';
                if(is_link($stock)||!is_file($stock)||!filesize($stock)||!@copy($stock,$temp)||filesize($temp)!==filesize($stock))
                    throw new SfRunwayError('Matched video unavailable. Refresh the draft.');
            }
            $job=sf_runway_update(static function(&$state)use($id,$context,$job,$cost,$speech,$preview,$stock,$temp){
                $current=$state['tests'][$id]??null;
                if(!sf_runway_test_valid($current,$context)||$current!==$job)throw new SfRunwayStaleTake();
                if($state['settings']['voice']!==$current['voice']||!sf_runway_voice_allowed($context['user_id'],$current['voice']))
                    throw new SfRunwayError('The voice changed. Create a new draft.');
                if($cost)$current['reservation']=sf_runway_reserve($state,$cost)+['speech'=>$speech];
                if($stock){
                    if(sf_runway_test_stock($state,$current)!==$stock||!rename($temp,sf_runway_base($current).'.mp4'))
                        throw new SfRunwayError('Matched video unavailable. Refresh the draft.');
                    $current['originalShot']=$current['reuse']??$current['catalogShot'];
                    $current['reuse']=$current['catalogShot']=null;
                }
                $current['previewing']=$preview;
                $current['revision']??=0;
                if(!$preview)unset($current['takes'],$current['takeActions'],$current['connection'],$current['planning']);
                $current['state']=$cost?'queued':'ready';
                $current['progress']=$cost?0:100;
                $current['stage']=$preview||$stock?'voice':'video';
                $current['next']=0;
                $current['created']=time();
                return $state['tests'][$id]=$current;
            });
        }finally{if($temp&&is_file($temp))@unlink($temp);}
        sf_runway_log('budget','ok',$cost?'Key and balance checked. A private render is reserved.':'Reusing the recorded voice and matched video without a new charge.');
        if(!$cost)sf_runway_auto_catalog($job,$context['first']);
    }
    $job=sf_runway_process($job,$image,$context['first']);
    sf_runway_test_recheck($job);
    return sf_runway_test_view($job,$context);
}
