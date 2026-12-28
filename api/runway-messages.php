<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/listening-playback-core.php';
require_once __DIR__.'/runway-reference.php';
require_once __DIR__.'/runway-script.php';

/** Never substitute an account email, URL or raw markup for a spoken name. */
function sf_runway_first_name(string $displayName): string {
    $first=preg_split('/\s+/u',trim($displayName))[0]??'';
    return preg_match("/^[\p{L}\p{N}][\p{L}\p{M}\p{N}’'_-]{0,23}$/uD",$first)?$first:'';
}

/** Resolve the account from an accepted playback. The browser supplies no name, position or script. */
function sf_runway_play(string $id,int $uid=0,string $token=''): ?array {
    if(!preg_match('/^[a-f0-9]{32}$/D',$id)||!sf_listening_playback_exists())return null;
    $q=sf_db()->prepare("SELECT p.*,u.display_name FROM listening_playbacks p
        JOIN listening_audience a ON a.play_id=p.play_id AND a.preview=0 AND a.channel<>'film'
        JOIN users u ON u.id=p.user_id WHERE p.play_id=? AND p.playback_method='main' AND u.status='active'");
    $q->execute([$id]);$p=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    if(!$p||($uid&&((int)$p['user_id']!==$uid||!$token||!hash_equals($p['actor_hash'],hash('sha256',$token.'|'.$id)))))return null;
    if((json_decode($p['attribution_json']??'{}',true)['kind']??'')!=='app')return null;
    $profile=sf_privacy_profile((int)$p['user_id']);
    if(!$profile['listening_history_enabled']||!$profile['personalization_enabled']||
        (int)$p['privacy_epoch']!==sf_listening_playback_epoch((int)$p['user_id']))return null;
    if($p['state']==='ended'&&!$p['completed'])return null;
    $first=sf_runway_first_name($p['display_name']??'');
    if($first==='')return null;
    $p['first']=$first;
    $p['profile']=$profile;
    return $p;
}

function sf_runway_finished(array $play,int $duration): bool {
    return $play['state']==='ended'&&!empty($play['completed'])&&$duration>0&&
        $play['last_position']>=$duration-2&&$play['listened_seconds']>=$duration*.90;
}

function sf_runway_length(string $s): int {
    return preg_match_all('/./us',$s);
}

/** Only published music and coarse signals go to the text provider. No names or raw listening logs. */
function sf_runway_brief(array $play,array $track,array $view,string $scene,string $format='short'): array {
    $spec=sf_runway_format($format);
    $uid=(int)$play['user_id'];
    $favorites=sf_personalization_favorites($uid);
    $liked=in_array($track['id'],array_column($favorites['tracks'],'id'),true);
    $album=$track['releaseId']!==''&&in_array($track['releaseId'],array_column($favorites['releases'],'id'),true);
    $events=sf_personalization_history_page($uid,24)['rows'];
    $recent=[];
    $replay=false;
    foreach($events as $event){
        if($event['track_id']===$track['id']){
            if($event['event_type']==='complete')$replay=true;
        }elseif(count($recent)<5)$recent[$event['track_id']]=true;
    }
    $viewed=match(true){
        ($view['page']??'')==='track'&&($view['id']??null)===$track['id']=>'this song',
        ($view['page']??'')==='album'&&$track['releaseId']!==''&&($view['id']??null)===$track['releaseId']=>'this album',
        default=>'none'
    };
    $profile=$play['profile'];
    $time='unspecified';
    if($profile['timezone']!==''){
        $hour=(int)(new DateTimeImmutable('now',new DateTimeZone($profile['timezone'])))->format('G');
        $time=match(true){$hour<5=>'night',$hour<12=>'morning',$hour<17=>'afternoon',$hour<21=>'evening',default=>'night'};
    }
    return ['song'=>sf_clean_text($track['title'],72),'album'=>sf_clean_text($track['release'],72),
        'scene'=>sf_runway_scenes()[$scene][0], 'locale'=>$profile['locale'],'daypart'=>$time,
        'liked_song'=>$liked,'liked_album'=>$album,'replay'=>$replay,'recently_viewed'=>$viewed,
        'other_recent_songs'=>count($recent),'format'=>$format,'shot_seconds'=>$spec['seconds'],
        'min_words'=>$spec['minWords']-1,'max_words'=>$spec['maxWords']-1,
        'max_characters'=>$spec['maxCharacters']-2-sf_runway_length($play['first'])];
}

/** Only the owner of an Admin draft can see alternate takes. Automatic renders use the lead take. */
function sf_runway_script(array $brief,array $source,array $play,string $trackId,array $tracks=[]): array {
    $unauthorized=[];
    $analysis=sf_runway_analyze($source,$unauthorized);
    $brief['direction']=sf_runway_preferences($brief['direction']??[]);
    $budgetOnly=$brief['voiceOnlyBudget']??false;
    unset($brief['voiceOnlyBudget']);
    if($analysis)$brief['banner_description']=$analysis['description'];
    $catalog=$tracks?:array_column(sf_streaming_catalog(false)['tracks'],null,'id');
    $context=sf_runway_script_context($play,$trackId,$catalog);
    $state=sf_runway_read();
    $interactive=$state['quality']['interactions']??true;
    $carry='';
    sf_runway_journey_brief($brief,$context,$state,$play,$trackId,$catalog);
    if(isset($brief['transition'])){
        $interactive=false;
        $brief['direction']['topic']='invitation';
    }elseif($interactive){
        if(empty($context['listening_question'])&&($carry=sf_runway_follow_through($state,$play,$trackId,$catalog))!=='')
            $context['listening_question']=$carry;
        $context+=sf_runway_answer_context($brief+$context,$play+['track_id'=>$trackId],$state);
        $memory=sf_runway_conversation_memory($state,$play);
        if($memory)$context['conversation_signals']=sf_runway_dialogue_memory([...($context['conversation_signals']??[]),...$memory]);
    }
    if(isset($context['listening_question'])||isset($context['listening_session']))unset($context['response_options']);
    $sources=[];
    if(isset($context['listening_question']))$sources[]='Listening cue';
    if(isset($context['listening_session']))$sources[]='Session theme';
    if(isset($context['conversation_signals']))$sources[]='Recent listening preferences';
    if(isset($context['previous_choice']))$sources[]='Previous answer';
    if(isset($context['lyrics']))$sources[]='Published lyrics';
    if(isset($context['song_note']))$sources[]='Published song note';
    if(isset($context['related_song']))$sources[]='Related song';
    if(!empty($context['recent_lyrics'])){
        $count=count($context['recent_lyrics']);
        $sources[]='Lyrics from '.$count.' recent '.($count===1?'song':'songs');
    }
    if($sources)sf_runway_log('script','info','Writing context includes '.implode(', ',$sources).'.');
    $connection='';
    $seed=$play['play_id']??$trackId;
    // A song link is a playback control. Only chat, learning and answers require interactions.
    $songs=isset($brief['transition'])?[]:sf_runway_action_options($catalog,$trackId,$brief+$context,$seed);
    $plans=[];
    $recent=array_slice(sf_runway_memory($state,$play),0,match($brief['direction']['variety']??'medium'){'low'=>1,'high'=>12,default=>5});
    $scores=$interactive?sf_runway_opening_scores(sf_runway_insights($state['insights']??[])):[];
    if(!isset($brief['transition']))$context['recent_styles']=array_slice(array_column($recent,'opening'),0,2);
    if(!empty($brief['experience'])){
        if(!sf_runway_experience_current($brief['experience'],(int)$play['user_id'],$trackId,'',$offer))
            throw new SfRunwayRejected('The private scene or offer changed while writing.');
        $context+=sf_runway_gift_brief($brief['experience'],$offer);
        if($offer){
            $carry='';
            unset($context['listening_question'],$context['response_options']);
        }
    }
    if(isset($brief['story'])&&!sf_story_current(sf_runway_read(),$brief['story']))
        throw new SfRunwayRejected('The listener reset their story.');
    $frame='';
    $written=sf_runway_write($brief+$context,$unauthorized,$play['first'],$connection,$songs,$catalog[$trackId]??[],$plans,$frame);
    if($frame!=='')$context['frame']=$frame;
    [$motion,,$writer,$original,$motionWriter]=$written;
    if(isset($brief['transition'])){
        // Discard generic takes which never lead to the chosen song.
        $title=preg_quote($brief['related_song'],'~');
        $original=$writer==='local'?[]:array_values(array_filter($original,static fn($text)=>
            str_contains($text,'?')&&preg_match('~(?:'.$title.'|\bnext (?:song|track|one)\b)~iu',$text)));
        if(!$original){
            $original=[$brief['transition']['line']];
            $writer='local';
        }
        if($motionWriter==='local')$motion=$brief['transition']['motion'];
    }
    if(isset($context['partnership'])){
        $original=sf_runway_gift_lines($original,$brief+$context,$play['first'],$writer);
        if($writer==='local')$plans=[];
        foreach($plans as $take=>$pair)foreach($pair as $button){
            if(sf_runway_commercial_claim($button['label']??''))unset($plans[$take]);
        }
    }
    if($writer==='local'&&isset($brief['story'])&&!isset($context['partnership'])&&
        !isset($context['listening_question'])&&!isset($brief['transition'])&&$carry===''&&
        ($brief['story']['number']>1||isset($brief['story']['filmBeat'])||!empty($brief['story']['moment']))&&preg_match('/^en(?:$|[-_])/i',($brief['locale']??'')?:'en')){
        $errors=[];
        $sceneLine=sf_runway_takes([sf_story_line($brief['story'],$brief)],$brief+$context,$play['first'],$errors);
        if($sceneLine)$original=$sceneLine;
    }
    $answers=!isset($context['partnership'])&&$writer==='local'&&!isset($brief['transition'])?sf_runway_answer_takes($brief+$context,$play['first']):[];
    if($answers&&empty($sceneLine))$original=array_slice(array_unique(array_merge($answers,$original)),0,3);
    $localCarry=false;
    if($carry!==''&&($brief['format']??'short')==='short'&&preg_match('/^en(?:$|[-_])/i',($brief['locale']??'')?:'en')){
        // Only this delivery's first subsequent play can continue the exchange.
        // Keep useful writer takes and their song plans. Never attach the plan
        // for an unrelated answer to a locally composed follow-through.
        $sourceId=sf_runway_session_read($state,sf_runway_memory_key($play))['delivery']['job']??'';
        $prior=strtolower(trim($state['jobs'][$sourceId]['line']??''," .?!\t\n\r"));
        $matching=array_values(array_filter($original,static fn($take)=>
            strtolower(trim($take," .?!\t\n\r"))!==$prior&&sf_runway_carry_matches($take,$carry)));
        $errors=[];
        if($matching)$original=$matching;
        elseif(sf_runway_takes([$carry],$brief+$context,$play['first'],$errors)){
            $original=[$carry];
            $writer='local';
            $localCarry=true;
            $plans=[];
        }
    }elseif($writer==='local'&&isset($context['listening_question'])){
        $question=$context['listening_question'];
        $errors=[];
        if(sf_runway_takes([$question],$brief+$context,$play['first'],$errors))$original=[$question];
    }
    $takes=sf_runway_fresh_takes(sf_runway_rotate_lines($original,$recent,$scores),$play);
    $line=$takes[0];
    if($localCarry)$brief['suggestedTopic']='question';
    elseif(in_array($line,$answers,true)){
        // A local reply can replace the original take. Direct the actual line that will play.
        $options=$context['response_options']??[];
        $brief['suggestedTopic']=$options&&!in_array('Lyrics',$options,true)?'invitation':'question';
    }elseif(isset($written[5]))$brief['suggestedTopic']=$written[5];
    $brief['voiceOnlyBudget']=$budgetOnly;
    $scene=array_search($brief['scene'],array_map(static fn($item)=>$item[0],sf_runway_scenes()),true)?:'welcome';
    $script=compact('line','writer','motionWriter','analysis','motion');
    if(isset($brief['story'])){
        $script['story']=$brief['story'];
        if(!empty($context['partnership']))$script['story']['brand']=$context['partnership']['brand'];
    }
    $timing=sf_runway_plan($script,$brief+$context,$play,$source['sha'],$scene,(bool)$tracks);
    unset($script['motion']);
    $script+=$timing;
    if(!$tracks)$script['interactive']=$interactive;
    if($songs){
        $script['actionTrack']=$trackId;
        foreach($tracks?$takes:[$line] as $index=>$take){
            $pair=$plans[$take]??sf_runway_action_fallback($take,$catalog,$trackId,$seed,$context['related_song']??'');
            if($index===0)$script['actions']=$pair;
            if($tracks)$script['takeActions'][$index]=$pair;
        }
        sf_runway_log('script','info',isset($plans[$line])?'Song buttons selected by the script writer.':
            'Song buttons matched locally to the selected take.');
    }
    sf_runway_log('script','info','Lead take has '.(1+count(preg_split('/\s+/u',$line))).' words including the name. '.
        $timing['seconds'].' seconds of video'.($timing['loop']?' on repeat.':'.'));
    if($tracks)$script+=compact('sources','takes','connection')+['take'=>0];
    return $script;
}

function sf_runway_narration(string $first,string $line): string {
    $speech=$first.', '.$line;
    if(sf_runway_length($speech)>510)throw new SfRunwayError('Narration is too long.');
    return $speech;
}

/** Only the silent visual can be shared. Build several matching shots before rotating among them. */
function sf_runway_prepare(array $body,int $uid,string $token): array {
    $none=['state'=>'still'];
    if(!$uid||!is_string($body['play']??null))return $none;
    sf_runway_trace('Listener');
    $skip=static function(string $reason)use($none): array {
        sf_runway_log('trigger','warning',$reason);
        return $none;
    };
    $state=sf_runway_read();
    if($state['settings']['mode']!=='auto')return $skip('Listener messages are disabled. Save Personal messages after songs.');
    if(!sf_runway_enabled()||!function_exists('curl_init'))return $skip('Runway is unavailable. Check the key and cURL under Connection.');
    $play=sf_runway_play($body['play'],$uid,$token);
    if(!$play)return $skip('Check the signed-in playback session, display name, history and personalization.');
    if($play['state']!=='playing'||$play['last_at_ms']<microtime(true)*1000-90000)
        return $skip('The song stopped or the latest playback report expired before the request arrived.');
    $track=array_column(sf_streaming_catalog(false)['tracks'],null,'id')[$play['track_id']]??null;
    if(!$track)return $skip('The recording is no longer in the streaming catalog.');
    $q=sf_db()->prepare('SELECT duration_seconds FROM listening_events WHERE play_id=? AND duration_seconds>0 ORDER BY id DESC LIMIT 1');
    $q->execute([$play['play_id']]);$measured=(int)$q->fetchColumn();$q->closeCursor();
    // Catalog lengths may be rounded to the next whole second.
    $duration=$track['duration'];
    if($measured&&(!$duration||abs($duration-$measured)<=2))$duration=$measured;
    // Ignore scrub distance. Allow for a small amount of timing lost to buffering and reporting.
    $forecast=sf_director_window($state,$play,$duration);
    if(!$duration||$play['last_position']<$forecast['start']||$play['last_position']>=$duration||
        $play['listened_seconds']<$forecast['minimum'])return $skip('Recorded playback has not met the '.($forecast['adaptive']?'scheduled listening':'halfway').' requirement. Check the track duration and listening time.');
    if(!sf_video_due($state,$play)){
        sf_runway_log('trigger','info','Waiting for the next song in the selected video interval.');
        return $none;
    }
    $sources=sf_runway_sources();
    $key=$body['source']??array_key_first($sources);
    $session=sf_runway_session_read($state,sf_runway_memory_key($play));
    $prior=$session['active']['previous']??[];
    if(isset($prior['source'],$sources[$prior['source']])&&$sources[$prior['source']]['sha']===$prior['sha'])
        $key=$prior['source'];
    if(!is_string($key)||!isset($sources[$key]))return $skip('The reference banner changed. Reload the listener page.');
    sf_runway_log('trigger','info',($forecast['adaptive']?'Scheduled':'Halfway').' listen verified. Checking the reference image and available budget.');
    $source=$sources[$key];
    $view=is_array($body['view']??null)?$body['view']:[];
    [$matches]=sf_runway_match($uid,['track'=>$track['id'],'playing'=>true,'view'=>$view]);
    $scene=$matches[0];
    $format=sf_runway_listening_format($state,$play);
    $brief=sf_runway_brief($play,$track,$view,$scene,$format);
    $brief['direction']=sf_runway_preferences($state['direction']??[]);
    $partnerContext=[];
    try{
        [$story,$partnerContext]=sf_story_context($state,$play,$brief,$track);
        if($story)$brief['story']=$story;
    }catch(Throwable){sf_runway_log('trigger','warning','Story direction unavailable for this listen.');}
    $brief['forecast']=$forecast+['remaining'=>max(0,(int)round($duration-$play['last_position']))];
    try{
        $experience=sf_runway_experience($play,$state,$format,$partnerContext);
        if($experience)$brief['experience']=$experience;
    }catch(Throwable){sf_runway_log('trigger','warning','Optional listener references unavailable. Continuing with the standard scene.');}
    if(sf_video_sponsored_only($state)&&empty($brief['experience']['offer'])){
        sf_runway_log('trigger','info','Sponsored videos only. No eligible funded partnership for this song. No render reserved.');
        return $none;
    }
    // Test readability before committing a reservation. Never store the image in the job index.
    sf_runway_image($source);
    $hold='';
    $job=sf_runway_update(static function(&$state)use($play,$brief,$scene,$key,$source,$duration,&$hold){
        if($state['settings']['mode']!=='auto'||sf_runway_listening_format($state,$play)!==$brief['format'])return null;
        foreach($state['jobs'] as $existing){
            if(($existing['play']??null)===$play['play_id'])return $existing;
        }
        if(($hold=sf_director_spacing($state,$play))!=='')return false;
        return sf_runway_queue_listener($state,$play,$brief,$scene,$key,$source,$duration);
    });
    if($job===false){
        sf_runway_log('trigger','info',$hold);
        return $none;
    }
    if(!$job)return $skip(sf_video_sponsored_only($state)?
        'No sponsored render reserved. Check campaign funding, availability and the Runway budget.':
        'No render reserved. Check the daily limit, remaining local budget and streaming mode.');
    sf_runway_trace('Listener',$job['id']);
    sf_runway_log('trigger','ok',($forecast['adaptive']?'Scheduled':'Halfway').' request accepted for '.(empty($job['reuse'])?'a new video and voice.':'fresh speech with a matching video.'));
    return sf_runway_message($job['id'],$uid,$token);
}

/** Primary and conversation renders draw from the same daily limit, model rotation and credit pool. */
function sf_runway_queue_listener(array &$state,array $play,array $brief,string $scene,string $key,array $source,int $duration,?string $parent=null): ?array {
    $format=sf_runway_format($brief['format']);
    if(sf_runway_preferences($state['direction']??[])!==$brief['direction'])return null;
    // The initial hold caps spending. No performance is selected before the script exists.
    $policy=$brief['direction']['sourcing'];
    $routing=sf_runway_routing($state);
    $id=bin2hex(random_bytes(16));
    $private=[];
    if(isset($brief['forecast'])){
        $private['forecast']=$brief['forecast'];
        unset($brief['forecast'],$state['schedules'][$play['play_id']]);
    }
    $cfg=sf_story_settings($state,$play);
    if($cfg['frequency']==='off')return null;
    if(!empty($brief['story'])){
        if(!sf_story_current($state,$brief['story']))return null;
        $private['story']=$brief['story'];
        $brief['chapterNotes']=$brief['story']['notes'];
    }
    $private['frameCheck']=sf_runway_frame_settings($state)+['consent'=>$cfg['review']];
    $x=$brief['experience']??[];
    unset($brief['experience']);
    // A scene uses the standard listen's one picture reservation. No second submission.
    $music=!empty($brief['story']['filmBeat']);
    if($music&&(!sf_music_films_enabled($state)||!sf_film_listener_enabled($cfg)))return null;
    if(sf_video_sponsored_only($state)&&empty($x['offer']))return null;
    if($music&&$routing['autoScene'])$x['songFilm']=true;
    if($x&&$policy!=='reuse'&&in_array($routing['mode'],['auto','cinematic'],true)){
        $prior=$state['modelCursor']??0;
        [$model,$cost]=sf_runway_pick_model($state,$format,true);
        if(!sf_runway_room($state,$cost))$x=[];
        if(isset($x['offer'])){
            $ok=false;$pending=false;
            foreach($state['jobs'] as $other){
                if(($other['experience']['audience']??null)===$x['audience']&&($other['experience']['offer']['id']??'')===$x['offer']['id']
                    &&$other['state']!=='failed'&&time()-$other['created']<86400){$pending=true;break;}
            }
            try{$ok=!$pending&&sf_partner_budget_hold($x['offer'],$id,$cost*1000,false,$x['audience']);}
            catch(Throwable){sf_runway_log('budget','warning','Partnership hold unavailable. Continuing without a sponsor.');}
            if(!$ok){
                unset($x['offer'],$x['audience']);
                if(empty($x['photos'])&&empty($x['songFilm']))$x=[];
            }
        }
        if($x){
            $brief['experience']=$x;
            $brief['pictureModel']=$model;
            if(isset($x['offer']))$brief['campaignLedger']=['job'=>$id,'offer'=>$x['offer']];
        }else $state['modelCursor']=$prior;
    }else $x=[];
    // Re-check inside the reservation lock. A race for the last voucher,
    // model or campaign credits must never become an artist-funded fallback.
    if(sf_video_sponsored_only($state)&&empty($x['offer']))return null;
    if(!$x)[$brief['pictureModel'],$cost]=sf_runway_pick_model($state,$format);
    $voiceOnly=$policy==='reuse'||($policy==='auto'&&in_array($routing['mode'],['auto','cinematic'],true)&&!sf_runway_room($state,$cost));
    if($music&&$voiceOnly){
        // The fallback may narrate a saved shot, but must never unlock a film scene.
        unset($brief['story']['filmBeat'],$brief['story']['notes']['song_film']);
        $private['story']=$brief['story'];
        $brief['chapterNotes']=$brief['story']['notes'];
    }
    if($voiceOnly){
        if(empty($state['visuals'])&&!array_filter(array_column($state['catalog']??[],'shared')))return null;
        $cost=$format['voiceCost'];
    }elseif(!$x&&$routing['mode']!=='cinematic'){
        $brief['requiresPortrait']=$routing['avatarId']==='';
        if($routing['mode']==='auto')$brief['autoRoute']=true;
        else $brief['avatarMode']=$routing['mode'];
    }
    $decision=sf_runway_journey_decide([],['intent'=>$parent?'transition':'opening','ready'=>true,
        'allowed'=>sf_runway_room($state,$cost),'cost'=>$cost,'voiceCost'=>$format['voiceCost'],'reuse'=>$voiceOnly]);
    if(!in_array($decision['action'],['render','reuse'],true))return null;
    $film=sf_runway_film($state,$play,$source,$parent);
    if($film){
        $brief['film']=$film['film'];
        $brief['makeScene']=$routing['autoScene']&&!$voiceOnly;
        $brief['sessionTheme']=$film['sessionTheme'];
    }
    // Keep film renders private even if a story reset removes their chapter metadata mid-render.
    if($music&&!$voiceOnly)$private['musicFilm']=true;
    $brief['voiceOnlyBudget']=$voiceOnly;
    $job=$private+($x?['experience'=>$x]:[])+$film+($parent?['bridgeOf'=>$parent]:[])+[
        'reservation'=>sf_runway_reserve($state,$cost),'routing'=>$routing,'pictureModel'=>$brief['pictureModel'],
        'id'=>$id,'play'=>$play['play_id'],'duration'=>$duration,'source'=>$key,'sha'=>$source['sha'],
        'scene'=>$scene,'brief'=>$brief,'voice'=>$state['settings']['voice'],'reuse'=>null,
        'auto'=>true,'state'=>'queued','progress'=>0,'stage'=>'writing','created'=>time(),'next'=>0,'audio'=>'']+sf_runway_timing($brief);
    if($revision=sf_surprise_hold($state,$job,$play))$job['bonusRevision']=$revision;
    return $state['jobs'][$id]=$job;
}

function sf_runway_owner(array $job,int $uid=0,string $token=''): ?array {
    if(empty($job['play'])||time()-$job['created']>86400)return null;
    $p=sf_runway_play($job['play'],$uid,$token);
    if(!$p||($p['state']==='ended'&&!sf_runway_finished($p,$job['duration'])))return null;
    if(isset($job['recipient'])&&!hash_equals($job['recipient'],hash('sha256',$p['play_id'].'|'.$p['first'])))return null;
    if(!empty($job['experience'])&&$job['state']==='ready'&&!sf_runway_experience_current($job['experience'],(int)$p['user_id'],$p['track_id'],$job['id']))return null;
    return $p;
}

/** Do not expose a personalized caption or media URL before an accepted completion. */
function sf_runway_message(string $id,int $uid,string $token): array {
    $none=['state'=>'still'];
    $state=sf_runway_read();
    $job=$state['jobs'][$id]??null;
    if(!$uid||!$job||$job['voice']!==$state['settings']['voice']||$state['settings']['mode']!=='auto'||
        !($listener=sf_runway_owner($job,$uid,$token)))return $none;
    if(isset($job['forecast'])&&empty($job['songEnded'])&&sf_runway_finished($listener,$job['duration']))
        sf_director_finish($id);
    $status=sf_runway_step($id,false,null,true);
    if($status['state']!=='ready')return $status;
    $state=sf_runway_read();
    $job=$state['jobs'][$id]??null;
    if(!$job||!($p=sf_runway_owner($job,$uid,$token)))return $none;
    if(!sf_runway_finished($p,$job['duration']))return ['id'=>$id,'state'=>'waiting','progress'=>100,'stage'=>'voice'];
    $status['line']=sf_runway_narration($p['first'],$job['line']);
    $status['engagement']=true;
    if(!empty($job['experience']['offer']))$status['sponsored']=true;
    if(sf_partner_reward_now($job['experience']['offer']??null))$status+=['gift'=>true,'handoff'=>true];
    if(isset($job['bridgeOf']))return $status+['bridge'=>true];
    if($story=sf_story_view($state,$job))$status['story']=$story;
    $status['actions']=sf_runway_stage_actions($job,$p['track_id']);
    if(!empty($job['interactive'])&&($state['quality']['interactions']??true)){
        try{$status['dialogue']=sf_runway_conversation_open($state,$job,$p);}
        catch(Throwable){sf_runway_log('delivery','warning','Conversation unavailable. Continuing playback.');}
        $status['interactive']=true;
        if(empty($state['responseReceipts'][$id]['answered'])){
            $status['responses']=sf_runway_responses($job,$p,$status['actions']);
        }
    }
    return $status;
}
