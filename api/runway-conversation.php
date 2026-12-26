<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/runway-dialogue.php';


/** These are suggestions only. Changes to a collection require the usual player action. */
function sf_runway_conversation_actions(array $context,array $dialogue): array {
    $actions=[];
    if(!empty($context['lyrics']))$actions['lyrics']='View lyrics';
    if(!empty($context['album']))$actions['album']='View album';
    $actions['favorite']='Favorite';
    $actions['playlist']='Add to playlist';
    $out=[];
    foreach($actions as $id=>$label)$out[]=compact('id','label');
    return $out;
}

/** A reply resets the cooldown. A skip is stronger evidence of fatigue than a passive listen. */
function sf_runway_cadence(array $events): int {
    $skips=$passive=$hold=0;
    foreach($events as $event){
        if($event==='passed'){$hold=max(0,$hold-1);continue;}
        $skips=$event==='skipped'?$skips+1:0;
        $passive=$event==='completed'?$passive+1:0;
        if($event==='answered')$hold=0;
        if($skips>=2||$passive>=3){
            $hold=$skips>=2?2:1;
            $skips=$passive=0;
        }
    }
    return $hold;
}

function sf_runway_cadence_add(array &$state,string $key,string $id,string $event): void {
    $row=$state['cadence'][$key]??[];
    $events=($row['time']??0)>time()-30*86400?$row['events']:[];
    if(($events[$id]??'')==='answered')return;
    $events[$id]=$event;
    $state['cadence'][$key]=['time'=>time(),'events'=>array_slice($events,-24,null,true)];
}

/** Count eligible songs, never page loads, polling or duplicate midpoint requests. */
function sf_runway_cooling(array &$state,array $play): bool {
    if(!($state['quality']['adaptive']??true)||!($state['quality']['interactions']??true))return false;
    $key=sf_runway_memory_key($play);
    $row=$state['cadence'][$key]??[];
    if(($row['time']??0)<=time()-30*86400)return false;
    $id=hash('sha256',$play['play_id']);
    if(isset($row['events'][$id]))return true;
    if(!sf_runway_cadence($row['events']))return false;
    sf_runway_cadence_add($state,$key,$id,'passed');
    return true;
}

/** A new answer must not refresh unrelated cues, inferred tastes, or old preferences. */
function sf_runway_reply_times(array $row): array {
    $times=[];
    foreach(sf_runway_dialogue_memory($row['signals']??[]) as $id){
        $time=$row['times'][$id]??$row['time']??0;
        if($time>time()-30*86400)$times[$id]=$time;
    }
    return $times;
}

function sf_runway_conversation_memory(array $state,array $play): array {
    $key=sf_runway_memory_key($play);
    $times=sf_runway_reply_times($state['conversationMemory'][$key]??[]);
    $profile=sf_runway_session_read($state,$key);
    return sf_runway_dialogue_memory([...array_keys($times),...sf_runway_session_signals($profile)]);
}

/** Connect only the first authenticated playback after a delivered, answered video.
 * The session observer binds it to the exact play, even when the queue changes.
 * Reopening a library item, account switches and later plays cannot claim it.
 */
function sf_runway_follow_through(array $state,array $play,string $trackId,array $catalog): string {
    if(empty($play['play_id'])||empty($play['user_id'])||!isset($play['privacy_epoch'])
        ||!isset($catalog[$trackId])||($play['track_id']??'')!==$trackId
        ||!($state['quality']['interactions']??true)||($state['settings']['mode']??'')!=='auto')return '';
    $key=sf_runway_memory_key($play);
    $delivery=sf_runway_session_read($state,$key)['delivery']??[];
    $id=$delivery['job']??'';
    $job=$state['jobs'][$id]??[];
    $thread=$state['threads'][$id]??[];
    if(($delivery['play']??'')!==$play['play_id']||($delivery['track']??'')!==$trackId
        ||empty($delivery['origin'])||$delivery['origin']===$play['play_id']||($job['play']??'')!==$delivery['origin']
        ||!empty($job['libraryHidden'])||empty($job['interactive'])||isset($job['bridgeOf'])
        ||empty($state['responseReceipts'][$id]['answered'])||($thread['owner']??'')!==$key
        ||($thread['time']??0)<=time()-86400)return '';
    return sf_runway_carry_question(array_keys($thread['dialogue']['evidence']??[]));
}

function sf_runway_video_replies(array $state): bool {
    return $state['settings']['mode']==='auto'&&($state['quality']['interactions']??true)
        &&!empty($state['quality']['videoReplies']);
}

function sf_runway_conversation_context(array $state,array $job,array $play,array $track,array $next=[]): array {
    return ['line'=>$job['line'],'song'=>sf_clean_text($track['title'],72),
        'album'=>$track['releaseId']!==''?sf_clean_text($track['release'],72):'',
        'next'=>sf_clean_text($next['title']??'',72),'first'=>$play['first'],'format'=>$job['format']??'short',
        'lyrics'=>sf_runway_public_lyrics($track['id'])!=='','topic'=>$job['performance']['topic']??'',
        'memory'=>$state['threads'][$job['id']]['baseline']??sf_runway_conversation_memory($state,$play)];
}

function sf_runway_conversation_view(array $state,array $context,array $dialogue,bool $agent): array {
    return array_intersect_key($dialogue,array_flip(['message','choices','turn','ready','writer']))+
        ['actions'=>sf_runway_conversation_actions($context,$dialogue),'agent'=>$agent,
        'videoReplies'=>sf_runway_video_replies($state),'limit'=>$dialogue['turn']>=SF_RUNWAY_TURNS];
}

function sf_runway_conversation_open(array $state,array $job,array $play): ?array {
    $track=array_column(sf_streaming_catalog(false)['tracks'],null,'id')[$play['track_id']]??null;
    if(!$track)return null;
    $context=sf_runway_conversation_context($state,$job,$play,$track);
    $prior=$state['threads'][$job['id']]['dialogue']??sf_runway_dialogue_start($context);
    // Keep direct queue picks for musical directions. Prefer the actual offered
    // answers when the artist asks a specific question about the finished song.
    $answers=array_intersect(sf_runway_dialogue_match($prior['message'],true),array_column($prior['choices'],'id'));
    $specific=str_ends_with(trim($job['line']),'?')&&count($answers)>=2
        &&!array_intersect($answers,['acoustic','electric','surprise','album']);
    $journey=sf_runway_journey_live($state,$job,$play,$prior,'chat');
    if(!empty($journey['recommendation'])&&empty($state['responseReceipts'][$job['id']]['suggested'])){
        sf_runway_update(static function(&$state)use($job,$journey){
            if(sf_runway_thread_active($state,$job)&&empty($state['responseReceipts'][$job['id']]['suggested']))
                sf_runway_suggestion($state,$job,$journey);
        });
    }
    return sf_runway_conversation_view($state,$context,$prior,false)+['preferChoices'=>$specific,'journey'=>$journey];
}

function sf_runway_thread_active(array $state,array $job): bool {
    return $state['settings']['mode']==='auto'&&($state['quality']['interactions']??true)
        &&$state['settings']['voice']===$job['voice']&&!empty($job['interactive'])&&!isset($job['bridgeOf'])
        &&empty($job['libraryHidden'])&&($state['jobs'][$job['id']]??null)===$job&&sf_runway_complete($job);
}

// Clearing taste and conversation history must not authorize another paid reply.
function sf_runway_has_reply(array $state,string $id): bool {
    if(isset($state['threads'][$id]['bridge'])||isset($state['responseReceipts'][$id]['bridge']))return true;
    foreach($state['jobs'] as $job)if(($job['bridgeOf']??'')===$id)return true;
    return false;
}

/** Build from server-side data only. The requested track has already been resolved in the live catalog. */
function sf_runway_transition(array $state,array $job,array $play,array $track,array $context,array $dialogue): ?array {
    if(!$dialogue['ready']||!sf_runway_video_replies($state)||$context['next']===''||
        sf_runway_has_reply($state,$job['id']))return null;
    $source=sf_runway_sources()[$job['source']]??null;
    if(!$source||!sf_runway_valid($job,$source))return null;
    $brief=sf_runway_brief($play,$track,[],$job['scene'],'short');
    $brief['direction']=sf_runway_preferences($state['direction']??[]);
    $brief['transition']=sf_runway_dialogue_video($context,$dialogue);
    $brief['related_song']=$context['next'];
    $brief['conversation_signals']=sf_runway_dialogue_memory($dialogue['bridgeSignals']??$dialogue['signals']);
    return compact('brief','source');
}

function sf_runway_journey_answer(string $intent,array $input,array $facts,string $fallback): string {
    if($intent==='song')return 'Choose Play song to go straight to the music.';
    if($intent==='story'){
        $field=match(true){
            (bool)preg_match('/\bwhen\b/i',$input['text'])=>'recordedOn',
            (bool)preg_match('/\bwhere\b/i',$input['text'])=>'recordedAt',
            (bool)preg_match('/\b(?:mean|meaning|lyrics)\b/i',$input['text'])=>'meaning',
            (bool)preg_match('/\b(?:guitar|production|recording)\b/i',$input['text'])=>'production',
            (bool)preg_match('/\bversion/i',$input['text'])=>'versions',
            default=>'inspiration'
        };
        $answer=$facts['details'][$field]??$facts['story']??'';
        return $answer!==''?'From the artist’s notes — '.$answer:'There’s no published artist note about that yet. What did you hear in the song?';
    }
    return $fallback;
}

/** Reserve just the current turn. Neither a text service nor a video service runs under the index lock. */
function sf_runway_conversation(array $body,array $user,string $token): array {
    $uid=(int)$user['id'];
    $id=$body['id']??null;
    $turn=$body['turn']??null;
    $next=$body['next']??'';
    $input=array_intersect_key($body,['text'=>1,'choice'=>1]);
    if(!$uid||!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)||!is_int($turn)||$turn<0||$turn>=SF_RUNWAY_TURNS
        ||!is_string($next)||count($input)!==1||!is_string(reset($input))||strlen(reset($input))>1120)
        throw new InvalidArgumentException();
    $state=sf_runway_read();
    $job=$state['jobs'][$id]??null;
    if(!$job||!sf_runway_thread_active($state,$job)||!sf_runway_enabled()||
        !($play=sf_runway_owner($job,$uid,$token))||!sf_runway_finished($play,$job['duration']))
        throw new SfRunwayError('Conversation unavailable.');
    $tracks=array_column(sf_streaming_catalog(false)['tracks'],null,'id');
    $track=$tracks[$play['track_id']]??null;
    if(!$track||($next!==''&&!isset($tracks[$next])))throw new InvalidArgumentException();
    $context=sf_runway_conversation_context($state,$job,$play,$track,$tracks[$next]??[]);
    $agent=sf_streaming_agent_allowed($user);
    $key=sf_runway_memory_key($play);
    $nonce=bin2hex(random_bytes(16));
    $initial=sf_runway_dialogue_start($context);
    $prior=sf_runway_update(static function(&$state)use($job,$id,$turn,$nonce,$initial,$context,$key){
        $thread=&$state['threads'][$id];
        $prior=$thread['dialogue']??$initial;
        if(!sf_runway_thread_active($state,$job)||$prior['turn']!==$turn||($thread['until']??0)>time())
            throw new SfRunwayError('Conversation changed.');
        $thread['time']=time();
        $thread['owner']=$key;
        $thread['baseline']??=$context['memory'];
        $thread['pending']=$nonce;
        $thread['until']=time()+45;
        return $prior;
    });
    try{
        $intent=sf_runway_journey_intent($input);
        $dialogue=sf_runway_dialogue_turn($context,$prior,$input,$agent&&$intent==='chat',$intent);
        if($dialogue['ready'])$intent='transition';
        $journey=sf_runway_journey_live($state,$job,$play,$dialogue,$intent);
        $dialogue['message']=sf_runway_journey_answer($intent,$input,$journey['knowledge']??[],$dialogue['message']);
        $transition=sf_runway_transition($state,$job,$play,$track,$context,$dialogue);
        if(!sf_runway_enabled()||!sf_runway_owner($job,$uid,$token))throw new SfRunwayError('Conversation ended.');
        return sf_runway_update(static function(&$state)use($job,$id,$nonce,$play,$dialogue,$context,$agent,$key,$transition,$journey,$input,$intent){
            $thread=&$state['threads'][$id];
            if(!sf_runway_thread_active($state,$job)||($thread['pending']??null)!==$nonce)
                throw new SfRunwayError('Conversation changed.');
            unset($thread['pending'],$thread['until']);
            $thread['dialogue']=$dialogue;
            if($intent==='story')$thread['dialogue']['message']='See the published artist notes for this recording.';
            $thread['time']=time();
            if($dialogue['changes']){
                $times=sf_runway_reply_times($state['conversationMemory'][$key]??[]);
                $signals=sf_runway_dialogue_memory([...array_keys($times),...$dialogue['changes']]);
                foreach($dialogue['changes'] as $cue)$times[$cue]=time();
                $state['conversationMemory'][$key]=['time'=>time(),'signals'=>$signals,
                    'times'=>array_intersect_key($times,array_flip($signals))];
            }
            sf_runway_receipt($state,$job,'answered',$key);
            $row=sf_runway_session_read($state,$key);
            if(!empty($row['memory'])&&$dialogue['changes']){
                sf_runway_learn($row,$dialogue['changes'],'Conversation');
                $state['journeys'][$key]=$row;
            }
            $fields=['turns'=>$dialogue['turn']];
            if($dialogue['turn']===1)$fields['choice']=SF_RUNWAY_DIALOGUE_CUES[$input['choice']??''][1]??'Written reply';
            if($intent==='story')$fields['story']=true;
            sf_runway_insight_record($state,$job,$fields);
            sf_runway_suggestion($state,$job,$journey);
            $result=['dialogue'=>sf_runway_conversation_view($state,$context,$dialogue,$agent)+['journey'=>$journey]];
            if($transition&&!sf_runway_has_reply($state,$id)&&sf_runway_video_replies($state)){
                $child=sf_runway_queue_listener($state,$play,$transition['brief'],$job['scene'],$job['source'],
                    $transition['source'],$job['duration'],$id);
                if($child){
                    $thread['bridge']=$child['id'];
                    $state['responseReceipts'][$id]['bridge']=true;
                    sf_runway_insight_record($state,$job,['transition'=>true]);
                    $result['job']=sf_runway_view($child)+['bridge'=>true];
                }
            }
            return $result;
        });
    }catch(Throwable $e){
        sf_runway_update(static function(&$state)use($id,$nonce){
            if(($state['threads'][$id]['pending']??null)===$nonce)
                unset($state['threads'][$id]['pending'],$state['threads'][$id]['until']);
        });
        throw $e;
    }
}
