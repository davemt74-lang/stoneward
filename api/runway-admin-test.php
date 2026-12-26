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
    $view['cost']=$view['seconds']*5+sf_runway_speech_cost($view['line']);
    if($job['state']==='draft'){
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
    sf_runway_update(static function(&$state)use($job,$uid){
        foreach($state['tests']??[] as $id=>$old){
            if($old['testOwner']!==$uid)continue;
            if($old['state']!=='draft')throw new SfRunwayError('A render has started. Refresh to review it.');
            unset($state['tests'][$id]);
        }
        $state['tests'][$job['id']]=$job;
    });
    return sf_runway_test_view($job,$context);
}

/** Only an index into the current private draft is accepted. Changing takes cannot invoke a provider. */
function sf_runway_test_take(array $user,string $id,mixed $take): array {
    $context=sf_runway_test_context($user);
    if(!is_int($take)||$take<0||$take>2)throw new SfRunwayStaleTake();
    $job=sf_runway_update(static function(&$state)use($context,$id,$take){
        $job=$state['tests'][$id]??null;
        if(!sf_runway_test_valid($job,$context)||$job['state']!=='draft'||!isset($job['takes'][$take]))
            throw new SfRunwayStaleTake();
        $job['line']=$job['takes'][$take];
        $job['take']=$take;
        return $state['tests'][$id]=$job;
    });
    return sf_runway_test_view($job,$context);
}

/** Never accept script, scene, account, price or voice overrides at confirmation time. */
function sf_runway_test_render(array $user,string $id,bool $start,mixed $take=0): array {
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
        if(!$start)throw new SfRunwayError('Review the script and confirm the render first.');
        if(($job['take']??0)!==$take)throw new SfRunwayStaleTake();
        if($state['settings']['voice']!==$job['voice'])throw new SfRunwayError('The voice changed. Create a new draft.');
        $speech=sf_runway_speech_cost(sf_runway_narration($context['first'],$job['line']));
        $cost=sf_runway_timing($job)['seconds']*5+$speech;
        if(!sf_runway_room($state,$cost))throw new SfRunwayError('The daily render limit or total budget has been reached.');
        if(!function_exists('curl_init'))throw new SfRunwayError('Runway needs the PHP cURL extension.');
        $source=sf_runway_source($job['source']);
        if(!sf_runway_valid($job,$source))throw new SfRunwayError('The banner has changed. Create a new draft.');
        if(!in_array($job['track'],array_column(sf_streaming_catalog(false)['tracks'],'id'),true))
            throw new SfRunwayError('This song is no longer available. Create a new draft.');
        $image=sf_runway_image($source);
        // Fail before committing a reservation. The same reviewed draft can be used after correcting the key.
        try{$balance=sf_runway_refresh_balance(true)['balance'];}
        catch(Throwable $e){sf_runway_problem('connection',$e);throw $e;}
        if($balance<$cost){
            $error=new SfRunwayError('The Runway API project needs at least '.$cost.' credits for this test. Check your API balance.');
            sf_runway_problem('budget',$error);
            throw $error;
        }
        sf_runway_test_recheck($job);
        $job=sf_runway_update(static function(&$state)use($id,$context,$take,$cost,$speech){
            $current=$state['tests'][$id]??null;
            if(!sf_runway_test_valid($current,$context))throw new SfRunwayStaleTake();
            if(($current['take']??0)!==$take)throw new SfRunwayStaleTake();
            if($current['state']!=='draft')return $current;
            if($state['settings']['voice']!==$current['voice']||!sf_runway_voice_allowed($context['user_id'],$current['voice']))
                throw new SfRunwayError('The voice changed. Create a new draft.');
            $current['reservation']=sf_runway_reserve($state,$cost)+['speech'=>$speech];
            unset($current['takes'],$current['connection']);
            $current['state']='queued';
            $current['created']=time();
            return $state['tests'][$id]=$current;
        });
        sf_runway_log('budget','ok','Key and balance checked. A private render is reserved.');
    }
    $job=sf_runway_process($job,$image,$context['first']);
    sf_runway_test_recheck($job);
    return sf_runway_test_view($job,$context);
}
