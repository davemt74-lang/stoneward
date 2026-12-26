<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

// Only a fixed, artist-facing vocabulary can reach a later script. No browser-supplied prose.
const SF_RUNWAY_RESPONSES=[
    'lyrics'=>['Lyrics','Lyrics caught their ear first'],
    'melody'=>['Melody','The melody caught their ear first'],
    'both'=>['Both','Both lyrics and melody caught their ear'],
    'acoustic'=>['Go acoustic','They picked an acoustic track'],
    'electric'=>['Turn it up','They picked a higher energy track'],
    'album'=>['More like this','They picked another track from the same release'],
    'surprise'=>['Surprise me','They asked for a surprise track']
];

/** Reached only after the writer has rechecked personalization, history and the privacy epoch. */
function sf_runway_answer_context(array $brief,array $play,array $state): array {
    $answer=$state['answers'][sf_runway_memory_key($play)]??[];
    $previous=($answer['time']??0)>time()-30*86400?($answer['choice']??''):'';
    $context=[];
    if(isset(SF_RUNWAY_RESPONSES[$previous]))$context['previous_choice']=SF_RUNWAY_RESPONSES[$previous][1];
    $topic=$brief['direction']['topic']??'auto';
    // Leave cross-song observations available. Never ask the same preference again right after an answer.
    if(($topic==='question'||($topic==='auto'&&!empty($brief['lyrics'])&&empty($brief['recent_lyrics'])&&empty($brief['song_note'])))
        &&!in_array($previous,['lyrics','melody','both'],true))
        $context['response_options']=['Lyrics','Melody','Both'];
    elseif($topic==='invitation'||($topic==='auto'&&!$previous&&empty($brief['lyrics'])&&empty($brief['song_note']))){
        $next=sf_runway_next_songs($play);
        if(count($next)>1)$context['response_options']=array_column($next,'label');
    }
    return $context;
}

/** Keep the same choices available if the text provider is offline. Validate as normal spoken takes. */
function sf_runway_answer_takes(array $brief,string $first): array {
    $question='what caught your ear first, the lyrics or the melody?';
    $intro='Try thinking back to the very first seconds.';
    $detail='Sometimes a single word changes how the next few notes feel.';
    $challenge='Say it out loud, then try singing it to yourself.';
    if(isset($brief['response_options'])&&!in_array('Lyrics',$brief['response_options'],true)){
        $options=$brief['response_options'];
        $intro='Let’s pick the next song together for a change.';
        $detail='I love hearing two songs side by side in a different order.';
        $challenge='Listen to the space between the ending and the opening.';
        $question=match(true){
            in_array('Go acoustic',$options,true)&&in_array('Turn it up',$options,true)=>
                'should we go acoustic next or turn it up a little?',
            in_array('Go acoustic',$options,true)=>in_array('Surprise me',$options,true)?
                'want to go acoustic or let me surprise you next?':
                'should we go acoustic or stay on this record next?',
            in_array('Turn it up',$options,true)=>in_array('Surprise me',$options,true)?
                'should we turn it up or try something unexpected next?':
                'should we turn it up or stay on this record?',
            default=>'should we stay with this record or try a surprise?'
        };
    }elseif(!isset($brief['response_options'])){
        if(!isset($brief['previous_choice'])||!in_array($brief['direction']['topic'],['auto','question'],true))return [];
        $image=sf_runway_shared_image($brief);
        $question=match($brief['previous_choice']){
            SF_RUNWAY_RESPONSES['lyrics'][1]=>$image!==''?
                "you picked lyrics. Does $image feel different in this song?":
                'you picked lyrics. Did the ending change how the song began?',
            SF_RUNWAY_RESPONSES['melody'][1]=>'you picked melody. Which part can you still hum now?',
            SF_RUNWAY_RESPONSES['both'][1]=>'you chose both. Which word would sound different spoken aloud?',
            SF_RUNWAY_RESPONSES['acoustic'][1]=>'you chose acoustic. How would this sound on one guitar?',
            SF_RUNWAY_RESPONSES['electric'][1]=>'you turned it up. Where did this song gather speed?',
            SF_RUNWAY_RESPONSES['album'][1]=>'you stayed on the record. What links those two songs?',
            default=>'you asked for a surprise. What caught you off guard?'
        };
        if($brief['previous_choice']===SF_RUNWAY_RESPONSES['lyrics'][1]){
            $intro='Try picturing the first scene in this song.';
            $detail='Keep that picture in mind as the last few words fade.';
            $challenge='I wonder what you’d see from the other side now.';
        }elseif($brief['previous_choice']!==SF_RUNWAY_RESPONSES['both'][1]){
            $intro='Try playing the opening back in your head.';
            $detail='Then imagine you could play that same part just a little slower.';
            $challenge='It’s funny how much a little extra space can change.';
        }
    }
    $target=$brief['min_words']??9;
    if(($brief['format']??'')==='dynamic')$target=!empty($brief['recent_lyrics'])?39:(!empty($brief['lyrics'])?29:17);
    $parts=[];
    if($target>=17)$parts[]=$intro;
    if($target>=29)$parts[]=$detail;
    if($target>=39)$parts[]=$challenge;
    if($target>=59)$parts[]='I like to go back and listen with just that one change in mind, then let the whole song wash over me.';
    $line=implode(' ',[...$parts,$parts?ucfirst($question):$question]);
    $errors=[];
    return sf_runway_takes([$line],$brief,$first,$errors);
}

/** Build each button from the currently playable catalog. Never accept a requested URL or arbitrary song. */
function sf_runway_responses(array $job,array $play): array {
    if(preg_match('/\b(?:lyrics?|words)\b/iu',$job['line'])&&preg_match('/\b(?:melody|tune)\b/iu',$job['line'])
        &&str_contains($job['line'],'?')){
        $choices=[];
        foreach(['lyrics','melody','both'] as $id)$choices[]=['id'=>$id,'label'=>SF_RUNWAY_RESPONSES[$id][0]];
        return ['label'=>'What caught your ear?','choices'=>$choices];
    }
    $choices=sf_runway_next_songs($play);
    return $choices?['label'=>'Play next','choices'=>$choices]:[];
}

function sf_runway_next_songs(array $play): array {
    $tracks=array_column(sf_streaming_catalog(false)['tracks'],null,'id');
    $current=$tracks[$play['track_id']]??null;
    if(!$current)return [];
    unset($tracks[$current['id']]);
    if(!$tracks)return [];
    // Different jobs sample different songs. A retry of this message resolves to the same choices.
    $offset=hexdec(substr(hash('sha256',$play['play_id']??$current['id']),0,6))%count($tracks);
    $tracks=array_values($tracks);
    $candidates=[...array_slice($tracks,$offset),...array_slice($tracks,0,$offset)];
    $pick=[];
    foreach($candidates as $track){
        $tags=sf_banner_terms([$track['moods'],$track['genres'],$track['release']]);
        if(!isset($pick['acoustic'])&&isset($tags['acoustic']))$pick['acoustic']=$track;
        elseif(!isset($pick['electric'])&&array_intersect_key($tags,array_flip(['rock','electric','metal','energetic','driving','upbeat','dance','punk'])))
            $pick['electric']=$track;
        elseif(!isset($pick['album'])&&$current['releaseId']!==''&&$current['releaseId']===$track['releaseId'])$pick['album']=$track;
        if(count($pick)===3)break;
    }
    $picked=[];
    foreach(['acoustic','electric','album'] as $id)if(isset($pick[$id])&&count($picked)<2)$picked[$id]=$pick[$id];
    $pick=$picked;
    foreach($candidates as $track)if(!in_array($track['id'],array_column($pick,'id'),true)){
        $pick['surprise']=$track;
        break;
    }
    $choices=[];
    foreach($pick as $id=>$track)$choices[]=['id'=>$id,'label'=>SF_RUNWAY_RESPONSES[$id][0],'track'=>$track['id']];
    return $choices;
}

/** Cumulative counters are independent of private replay/archival records. */
function sf_runway_engagement_summary(?array $state=null): array {
    $state??=sf_runway_read();
    $stats=$state['engagement']??[];
    $summary=[];
    foreach(['shown','completed','skipped','answered'] as $field)$summary[$field]=(int)($stats[$field]??0);
    $summary['perChoice']=[];
    foreach(SF_RUNWAY_RESPONSES as $key=>[$label]){
        if(isset($stats['perChoice'][$key]))$summary['perChoice'][$label]=(int)$stats['perChoice'][$key];
    }
    return $summary;
}

function sf_runway_receipt(array &$state,array $job,string $event,string $key,?string $choice=null,?string $track=null,?string $ticket=null): bool {
    $id=$job['id'];
    $receipt=&$state['responseReceipts'][$id];
    $stats=&$state['engagement'];
    if(!isset($receipt['created'])){
        $receipt['created']=$job['created'];
        $stats['shown']=($stats['shown']??0)+1;
        sf_runway_outcome($state,$job,'shown');
    }
    if($event==='answered'){
        if(!empty($receipt['answered']))return false;
        $receipt['answered']=true;
        if($ticket)$receipt['draft']=['digest'=>hash('sha256',$ticket),'until'=>time()+300,'choice'=>$choice,'track'=>$track];
        if($choice!==null){
            $state['answers'][$key]=['time'=>time(),'choice'=>$choice];
            $stats['perChoice'][$choice]=($stats['perChoice'][$choice]??0)+1;
        }
        $stats['answered']=($stats['answered']??0)+1;
        sf_runway_outcome($state,$job,'answered');
    }elseif($event!=='shown'&&empty($receipt['outcome'])){
        $receipt['outcome']=$event;
        $stats[$event]=($stats[$event]??0)+1;
        sf_runway_outcome($state,$job,$event);
    }
    sf_runway_journey_step($state,$job,$key,$event);
    if($choice!==null){
        sf_runway_insight_record($state,$job,['choice'=>SF_RUNWAY_RESPONSES[$choice][0],'turns'=>1]);
        $row=sf_runway_session_read($state,$key);
        if(!empty($row['memory'])){
            sf_runway_learn($row,[$choice],'Conversation');
            $state['journeys'][$key]=$row;
        }
    }
    if(!isset($job['bridgeOf'])&&($state['quality']['interactions']??true)&&($state['quality']['adaptive']??true)){
        $outcome=!empty($receipt['answered'])?'answered':($receipt['outcome']??'');
        if($outcome!=='')sf_runway_cadence_add($state,$key,$id,$outcome);
    }
    return true;
}

/** A live delivery can have one impression, one terminal event, and one answer in any arrival order.
 * Admin previews and library replays have no active playback receipt and never post these events. */
function sf_runway_engage(array $body,int $uid,string $token,?array &$reply=null,bool $agent=false): bool {
    $reply=null;
    $id=$body['id']??null;
    $event=$body['event']??null;
    if(!$uid||!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)
        ||!in_array($event,['shown','answered','completed','skipped'],true))return false;
    $state=sf_runway_read();
    $job=$state['jobs'][$id]??null;
    if(!$job||$state['settings']['mode']!=='auto'||!sf_runway_complete($job)
        ||!($play=sf_runway_owner($job,$uid,$token))||!sf_runway_finished($play,$job['duration']))return false;
    $choice=$track=$ticket=null;
    if($event==='answered'){
        if(empty($job['interactive'])||!($state['quality']['interactions']??true)||!sf_runway_enabled())return false;
        $choice=$body['choice']??null;
        if(!is_string($choice)||!isset(SF_RUNWAY_RESPONSES[$choice]))return false;
        $options=sf_runway_responses($job,$play);
        $selected=array_column($options['choices']??[],null,'id')[$choice]??null;
        if(!$selected||($selected['track']??null)!==($body['track']??null))return false;
        $track=$selected['track']??$play['track_id'];
        if($agent)$ticket=bin2hex(random_bytes(16));
    }
    $key=sf_runway_memory_key($play);
    $accepted=sf_runway_update(static function(&$state)use($id,$job,$event,$key,$choice,$track,$ticket){
        if($state['settings']['mode']!=='auto'||($state['jobs'][$id]['play']??null)!==$job['play']
            ||($event==='answered'&&!($state['quality']['interactions']??true)))return false;
        return sf_runway_receipt($state,$job,$event,$key,$choice,$track,$ticket);
    });
    if($accepted&&$choice){
        $reply=['track'=>$track,'message'=>sf_runway_reply_idea($choice,$play)[0]];
        if($ticket)$reply['ticket']=$ticket;
    }
    return $accepted;
}

/** The card and the editable Agent draft use the same listening idea. No new provider request. */
function sf_runway_reply_idea(string $choice,array $play): array {
    if(in_array($choice,['lyrics','both'],true)){
        // Reuse only a broad image from two approved texts. Never copy lyrics into chat.
        try{$image=sf_runway_shared_image(sf_runway_script_context($play,$play['track_id'],[]));}
        catch(Throwable){$image='';}
        if($image!==''){
            return $choice==='lyrics'?
                ["I’m picturing $image again. What changed between this song and the other one?",
                 "The lyrics stood out to me in %s. How might the image of $image change the way I hear the ending?"]:
                ["Picture $image. Would a different tune change how it feels?",
                 "The words and melody both caught my ear in %s. How could changing the tune shift the meaning of $image?"];
        }
    }
    return match($choice){
        'lyrics'=>['Think back to the opening line. Does it mean something different now?',
            'The lyrics stood out to me in %s. How does the ending change the opening? Use the published lyrics if available.'],
        'melody'=>['Hum the first part that comes to mind. Was it the opening, or something you heard later?',
            'The melody stood out to me in %s. Suggest a song from the catalog to compare it with and one thing to listen for.'],
        'both'=>['Say one line out loud, then sing it. Which word changes the most?',
            'Both the words and melody of %s caught my ear. Give me a listening exercise to explore how they fit together.'],
        'acoustic'=>['Listen for the spaces between notes. What can you hear in the quiet?',
            'I chose an acoustic song, %s, after %s. What should I listen for in the quieter moments?'],
        'electric'=>['What gives this one its energy? Try following the rhythm before the words.',
            'I picked %s for a change of energy after %s. Suggest a follow-up track from the catalog and explain the transition.'],
        'album'=>['Listen for a thread between these two songs. Do they sound like parts of the same story?',
            'I stayed on the same record for %s after %s. What connects those two songs? Use published notes or lyrics if available.'],
        'surprise'=>['Listen to the first ten seconds. What surprised you about the change?',
            'I asked for a surprise and got %s after %s. What could I play next for another unexpected turn?']
    };
}

/** Redeem only from the same signed-in playback session. An opaque fragment never carries a
 * title, play ID, account or message. A new tab lets the streaming queue continue underneath. */
function sf_runway_agent_draft(mixed $ticket,int $uid,string $token): ?string {
    if(!$uid||!is_string($ticket)||!preg_match('/^[a-f0-9]{32}$/D',$ticket))return null;
    $state=sf_runway_read();
    if($state['settings']['mode']!=='auto'||!($state['quality']['interactions']??true)||!sf_runway_enabled())return null;
    $digest=hash('sha256',$ticket);
    foreach($state['responseReceipts']??[] as $id=>$receipt){
        $draft=$receipt['draft']??null;
        if(!$draft||$draft['until']<=time()||!hash_equals($draft['digest'],$digest))continue;
        $job=$state['jobs'][$id]??null;
        if(empty($job['interactive'])||!sf_runway_complete($job)||!($play=sf_runway_owner($job,$uid,$token))
            ||!sf_runway_finished($play,$job['duration']))return null;
        $tracks=array_column(sf_streaming_catalog(false)['tracks'],null,'id');
        $titles=[];
        foreach([$draft['track'],$play['track_id']] as $track){
            $title=sf_clean_text(sf_runway_song_plain($tracks[$track]['title']??''),90);
            if($title===''||sf_runway_unsafe_text($title))return null;
            $titles[]='“'.$title.'”';
        }
        $used=sf_runway_update(static function(&$state)use($id,$draft){
            if(($state['responseReceipts'][$id]['draft']??null)!==$draft||$draft['until']<=time()
                ||empty($state['jobs'][$id]['interactive'])||$state['settings']['mode']!=='auto'
                ||!($state['quality']['interactions']??true))return false;
            unset($state['responseReceipts'][$id]['draft']);
            return true;
        });
        return $used?sprintf(sf_runway_reply_idea($draft['choice'],$play)[1],...$titles):null;
    }
    return null;
}
