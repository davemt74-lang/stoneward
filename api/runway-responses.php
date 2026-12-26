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
    if(isset($brief['response_options'])&&!in_array('Lyrics',$brief['response_options'],true)){
        $options=$brief['response_options'];
        $question=match(true){
            in_array('Go acoustic',$options,true)&&in_array('Turn it up',$options,true)=>
                'should we go acoustic next or turn it up a little?',
            in_array('Go acoustic',$options,true)=>
                'want to go acoustic or let me surprise you next?',
            in_array('Turn it up',$options,true)=>
                'should we turn it up or try something unexpected next?',
            default=>'should we stay with this record or try a surprise?'
        };
    }elseif(!isset($brief['response_options'])){
        if(!isset($brief['previous_choice'])||!in_array($brief['direction']['topic'],['auto','question'],true))return [];
        $question=match($brief['previous_choice']){
            SF_RUNWAY_RESPONSES['lyrics'][1]=>'you picked lyrics last time. Which words stayed with you today?',
            SF_RUNWAY_RESPONSES['melody'][1]=>'you picked melody last time. Could you hum this one now?',
            SF_RUNWAY_RESPONSES['both'][1]=>'you picked both. What tied them together in this one?',
            SF_RUNWAY_RESPONSES['acoustic'][1]=>'you chose acoustic last time. How would this sound unplugged?',
            SF_RUNWAY_RESPONSES['electric'][1]=>'you turned it up last time. What should follow this song?',
            SF_RUNWAY_RESPONSES['album'][1]=>'you chose another album track. What should come after this one?',
            default=>'you asked for a surprise last time. Ready for another one?'
        };
    }
    $target=$brief['min_words']??9;
    $parts=[];
    if($target>=17)$parts[]='I keep thinking about how this song starts.';
    if($target>=29)$parts[]='A few notes can bring back a whole room for me.';
    if($target>=39)$parts[]='Sometimes a single word can bring it all back too.';
    if($target>=59)$parts[]='I wonder how much of that room I remember because of the music and how much I’ve filled in along the way.';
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

/** A live delivery can have one impression, one terminal event, and one answer in any arrival order.
 * Admin previews and library replays have no active playback receipt and never post these events. */
function sf_runway_engage(array $body,int $uid,string $token): bool {
    $id=$body['id']??null;
    $event=$body['event']??null;
    if(!$uid||!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)
        ||!in_array($event,['shown','answered','completed','skipped'],true))return false;
    $state=sf_runway_read();
    $job=$state['jobs'][$id]??null;
    if(!$job||$state['settings']['mode']!=='auto'||!sf_runway_complete($job)
        ||!($play=sf_runway_owner($job,$uid,$token))||!sf_runway_finished($play,$job['duration']))return false;
    $choice=null;
    if($event==='answered'){
        if(empty($job['interactive'])||!($state['quality']['interactions']??true))return false;
        $choice=$body['choice']??null;
        if(!is_string($choice)||!isset(SF_RUNWAY_RESPONSES[$choice]))return false;
        $options=sf_runway_responses($job,$play);
        $selected=array_column($options['choices']??[],null,'id')[$choice]??null;
        if(!$selected||($selected['track']??null)!==($body['track']??null))return false;
    }
    $key=sf_runway_memory_key($play);
    return sf_runway_update(static function(&$state)use($id,$job,$event,$key,$choice){
        if($state['settings']['mode']!=='auto'||($state['jobs'][$id]['play']??null)!==$job['play']
            ||($event==='answered'&&!($state['quality']['interactions']??true)))return false;
        $receipt=&$state['responseReceipts'][$id];
        $stats=&$state['engagement'];
        if(!isset($receipt['created'])){
            $receipt['created']=$job['created'];
            $stats['shown']=($stats['shown']??0)+1;
        }
        if($event==='answered'){
            if(!empty($receipt['answered']))return false;
            $receipt['answered']=true;
            $state['answers'][$key]=['time'=>time(),'choice'=>$choice];
            $stats['perChoice'][$choice]=($stats['perChoice'][$choice]??0)+1;
            $stats['answered']=($stats['answered']??0)+1;
        }elseif($event!=='shown'&&empty($receipt['outcome'])){
            $receipt['outcome']=$event;
            $stats[$event]=($stats[$event]??0)+1;
        }
        return true;
    });
}
