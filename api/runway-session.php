<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

function sf_runway_session_read(array $state,string $key): array {
    $row=$state['journeys'][$key]??[];
    if(($row['time']??0)<=time()-180*86400)return [];
    if(($row['active']['started']??0)<=time()-30*86400)unset($row['active']);
    if(($row['delivery']['time']??0)<=time()-86400)unset($row['delivery']);
    if(($row['moment']['time']??0)<=time()-86400)unset($row['moment']);
    foreach($row['learned']??[] as $group=>$cue)if($cue['time']<=time()-180*86400)unset($row['learned'][$group]);
    return $row;
}

/** Explicit preferences win over inferred taste. Learning is optional and can be cleared. */
function sf_runway_session_signals(array $row): array {
    return sf_runway_dialogue_memory([...array_column($row['learned']??[],'id'),...($row['preferences']??[])]);
}

function sf_runway_learn(array &$row,array $signals,string $source): void {
    if(empty($row['memory']))return;
    foreach(sf_runway_dialogue_memory($signals) as $id){
        $dimension=SF_RUNWAY_DIALOGUE_CUES[$id][0];
        $prior=$row['learned'][$dimension]??[];
        if($source!=='Conversation'&&($prior['source']??'')==='Conversation')continue;
        $row['learned'][$dimension]=compact('id','source')+['time'=>time()];
    }
    $row['time']=time();
}

function sf_runway_journey_profile(array $body,int $uid): array {
    $op=$body['op']??'get';
    $key=sf_runway_memory_key(['user_id'=>$uid,'epoch'=>sf_listening_playback_epoch($uid)]);
    $privacy=sf_privacy_profile($uid);
    $enabled=$privacy['personalization_enabled']&&$privacy['listening_history_enabled'];
    $tracks=$enabled?sf_streaming_catalog(false)['tracks']:[];
    $themes=sf_runway_journey_themes($tracks);
    $options=[];
    foreach(SF_RUNWAY_DIALOGUE_CUES as $id=>[$group,$label])$options[]=compact('id','group','label');
    if(!in_array($op,['get','start','stop','save','clear'],true))throw new InvalidArgumentException();
    if(!$enabled&&!in_array($op,['clear','get'],true))throw new SfRunwayError('Listening history and personalization are required.');
    $prefs=$body['preferences']??[];
    $theme=$body['theme']??'';
    if($op==='start'&&(!is_string($theme)||empty(array_column($themes,null,'id')[$theme]['available'])))throw new InvalidArgumentException();
    if($op==='save'&&(!is_bool($body['memory']??null)||!is_array($prefs)||!array_is_list($prefs)||
        sf_runway_dialogue_memory($prefs)!==$prefs))throw new InvalidArgumentException();
    if($op!=='get')sf_runway_update(static function(&$state)use($key,$op,$prefs,$theme,$body){
        $row=sf_runway_session_read($state,$key);
        if($op==='clear'){
            sf_story_clear($state,$key);
            foreach(['journeys','conversationMemory','answers','cadence','rotation'] as $bucket)unset($state[$bucket][$key]);
            foreach($state['threads']??[] as $id=>$thread){
                if(($thread['owner']??'')===$key)unset($state['threads'][$id]);
            }
            return;
        }
        if($op==='stop')unset($row['active']);
        if($op==='start')$row['active']=['theme'=>$theme,'id'=>bin2hex(random_bytes(12)),
            'started'=>time(),'chapter'=>1,'count'=>0,'heard'=>[]];
        if($op==='save'){
            $row['preferences']=$prefs;
            $row['memory']=$body['memory'];
            if(!$row['memory']){
                sf_story_clear($state,$key);
                $state['storySettings'][$key]['enabled']=false;
            }
            if(!$row['memory'])unset($row['learned'],$row['evidence'],$row['shorter'],$row['pace']);
        }
        $row['time']=time();
        $state['journeys'][$key]=$row;
    });
    $state=sf_runway_read();
    $row=$enabled?sf_runway_session_read($state,$key):[];
    $preferences=$row['preferences']??[];
    $memory=$row['memory']??false;
    $learning=[];
    foreach($row['learned']??[] as $cue)$learning[]=['label'=>SF_RUNWAY_DIALOGUE_CUES[$cue['id']][1],'source'=>$cue['source']];
    if($memory&&!empty($row['shorter']))$learning[]=['label'=>'Shorter messages','source'=>'Recent skips'];
    $active=null;$order=[];
    if(isset($row['active'])){
        $s=$row['active'];
        $id=$s['theme'];$label=SF_RUNWAY_SESSIONS[$id][0];
        $chapter=$s['chapter'];$count=$s['count'];
        $scene=sf_runway_storyboard($id)[$chapter-1]['title'];
        $active=compact('id','label','chapter','count','scene');
        $heard=$s['heard'];
        $favorites=[];
        if($id==='rediscover'){
            $favorites=array_column(sf_personalization_favorites($uid)['tracks'],'id');
            $heard=array_merge(array_reverse(array_column(sf_personalization_history_page($uid,40)['rows'],'track_id')),$heard);
        }
        $ranked=sf_runway_journey_rank($tracks,[],sf_runway_session_signals($row),$id,$heard,
            sf_runway_journey_facts($tracks),$favorites);
        $ids=array_column($ranked,'id');
        $played=array_values(array_intersect(array_unique(array_reverse($s['heard'])),$ids));
        $order=array_values(array_merge(array_diff($ids,$played),array_reverse($played)));
        if(isset($s['resume'])&&in_array($s['resume'],$ids,true)){
            $order=array_values(array_unique([$s['resume'],...$order]));
        }
    }
    return compact('enabled','themes','active','memory','preferences','options','learning')+['tracks'=>$order];
}

/** Track only accepted main-app playback. Do not count client retries or player seeks as listening. */
function sf_runway_journey_observe(int $uid,array $receipt,string $event): void {
    if(!empty($receipt['replayed'])||!is_file(SF_RUNWAY_DIR.'/index.json'))return;
    $key=sf_runway_memory_key(['user_id'=>$uid,'epoch'=>$receipt['privacy_epoch']]);
    $state=sf_runway_read();
    $row=sf_runway_session_read($state,$key);
    $counting=$event==='complete'&&$state['settings']['mode']==='auto'&&(int)sf_video_interval($state)>1;
    if(!$row&&!$counting)return;
    $privacy=sf_privacy_profile($uid);
    if(!$privacy['listening_history_enabled']||!$privacy['personalization_enabled'])return;
    // The telemetry API acknowledges late events even after a play has ended.
    // Require a newly recorded canonical event before updating the session.
    $q=sf_db()->prepare("SELECT p.track_id,p.attribution_json,p.state,p.completed,p.last_position,p.listened_seconds,e.duration_seconds
        FROM listening_playbacks p JOIN listening_events e ON e.play_id=p.play_id AND e.event_id=?
        JOIN listening_audience a ON a.play_id=p.play_id AND a.preview=0 AND a.channel<>'film'
        WHERE p.play_id=? AND p.user_id=? AND p.privacy_epoch=? AND p.playback_method='main' AND e.event_type IN (?,?)");
    $q->execute([$receipt['event_id'],$receipt['play_id'],$uid,$receipt['privacy_epoch'],$event==='begin'?'start':$event,$event==='begin'?'resume':$event]);
    $play=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    if(!$play||(json_decode($play['attribution_json'],true)['kind']??'')!=='app')return;
    $id=$play['track_id'];
    $tags=[];
    $finished=$event==='complete'&&sf_runway_finished($play,(int)$play['duration_seconds']);
    if(!$row&&!$finished)return;
    if($finished&&!empty($row['memory'])){
        $track=array_column(sf_streaming_catalog(false)['tracks'],null,'id')[$id]??null;
        if($track){
            $terms=sf_runway_journey_terms($track);
            $tags=array_values(array_intersect(sf_runway_dialogue_match($terms),['acoustic','electric','quiet','lift','tension']));
        }
    }
    sf_runway_update(static function(&$state)use($event,$key,$id,$receipt,$tags,$play,$finished,$counting){
        if($finished&&$counting)sf_video_count_completion($state,$key);
        $row=sf_runway_session_read($state,$key);
        if(!$row)return;
        $isBegin=$event==='begin';
        $delivery=$row['delivery']??[];
        $source=$delivery['job']??null;
        $hash=sf_runway_insight_key($source??'');
        $pid=$receipt['play_id'];
        if($isBegin){
            if(isset($row['active'])){
                $row['active']['resume']=$id;
                $row['active']['play']=$pid;
            }
            if($source&&isset($state['insights'][$hash])&&empty($delivery['play'])&&($delivery['origin']??'')!==$pid){
                $row['delivery']['play']=$pid;
                $row['delivery']['track']=$id;
                $state['insights'][$hash]['afterSeconds']=0;
            }
            $last=$row['lastVisit']??0;
            if($last&&time()-$last>=86400)$row['returned']=true;
            $row['lastVisit']=time();
        }else{
            if(($delivery['play']??null)===$pid&&isset($state['insights'][$hash])){
                $elapsed=(int)$play['listened_seconds'];
                $state['insights'][$hash]['afterSeconds']=$elapsed;
                $state['insights'][$hash]['afterSkipped']=$event==='skip'&&$elapsed<30;
            }
            if(!empty($row['memory'])&&($state['quality']['adaptive']??true)&&($state['quality']['interactions']??true)){
                if($event==='skip'){
                    $suggestion=($delivery['play']??null)===$pid&&!empty($state['insights'][$hash]['accepted'])
                        &&($state['responseReceipts'][$source]['suggested']??null)===$id;
                    $row['pace']=sf_runway_pace_event($row['pace']??[],$pid,(int)$play['listened_seconds'],$suggestion,time());
                }elseif($finished)unset($row['pace']);
            }
            if($event!=='pause'&&($row['active']['play']??null)===$pid&&($row['active']['resume']??null)===$id){
                $s=&$row['active'];
                unset($s['resume'],$s['play']);
                $s['heard']=array_slice([...$s['heard'],$id],-100);
                if($finished){
                    ++$s['count'];
                    if($state['settings']['mode']!=='auto')$s['chapter']=$s['count']%4+1;
                }
                unset($s);
            }
            if(!empty($row['memory'])){
                foreach($tags as $cue){
                    $n=min(10,1+($row['evidence'][$cue]??0));
                    $row['evidence'][$cue]=$n;
                    if($n>=2)sf_runway_learn($row,[$cue],'Completed listens');
                }
            }
        }
        $row['time']=time();
        $state['journeys'][$key]=$row;
    });
}

/** Suggestions stay attached to the owning live play. A click records intent only.
 * Actual listening time comes from the authenticated player receipts above. */
function sf_runway_journey_event(array $body,int $uid,string $token): bool {
    $id=$body['id']??null;
    $event=$body['event']??'';
    if(!is_string($id)||!in_array($event,['accept','jump','story','dismiss'],true))return false;
    $state=sf_runway_read();
    $job=$state['jobs'][$id]??null;
    if(!$job||!sf_runway_thread_active($state,$job)||!($play=sf_runway_owner($job,$uid,$token))||
        !sf_runway_finished($play,$job['duration']))return false;
    $tracks=array_column(sf_streaming_catalog(false)['tracks'],null,'id');
    $track=in_array($event,['story','dismiss'],true)?$play['track_id']:($body['track']??'');
    if(!is_string($track)||!isset($tracks[$track]))return false;
    $mark=$body['seconds']??null;
    if($event==='jump'&&(!is_int($mark)||!in_array($mark,array_column(sf_runway_knowledge($tracks[$track])['moments'],'seconds'),true)))return false;
    if($event==='story'&&!array_filter(sf_runway_knowledge($tracks[$play['track_id']])))return false;
    $key=sf_runway_memory_key($play);
    return sf_runway_update(static function(&$state)use($id,$job,$event,$track,$mark,$key,$play){
        if(!sf_runway_thread_active($state,$job))return false;
        $receipt=&$state['responseReceipts'][$id];
        if(!empty($receipt['events'][$event]))return false;
        if($event==='accept'||($event==='jump'&&$track!==$play['track_id'])){
            if(($receipt['suggested']??null)!==$track)return false;
        }
        $receipt['events'][$event]=true;
        $fields=match($event){
            'accept'=>['accepted'=>true],'jump'=>['jump'=>true]+($track!==$play['track_id']?['accepted'=>true]:[]),
            'story'=>['story'=>true],default=>['dismissed'=>true]
        };
        if($event==='jump')$state['journeys'][$key]['moment']=['id'=>$track,'seconds'=>$mark,'time'=>time()];
        if($event==='accept'||$event==='jump'){
            $row=&$state['journeys'][$key];
            $row['time']=time();
            if(isset($row['active']))$row['active']['resume']=$track;
        }
        sf_runway_insight_record($state,$job,$fields);
        return true;
    });
}

function sf_runway_journey_step(array &$state,array $job,string $key,string $event): void {
    $id=$job['id'];
    $receipt=&$state['responseReceipts'][$id];
    $row=sf_runway_session_read($state,$key);
    $fields=[];
    if(empty($receipt['observed'])){
        $receipt['observed']=true;
        $fields['outcome']='shown';
        if(!isset($job['bridgeOf'])){
            $fields['returned']=!empty($row['returned']);
            unset($row['returned']);
            $row['lastVisit']??=time();
            $row['delivery']=['time'=>time(),'job'=>$id,'origin'=>$job['play']];
            $s=$row['active']??null;
            if($s&&($job['sessionKey']??'')===$s['id']&&($job['chapter']??0)===$s['chapter']){
                $row['active']['chapter']=$s['chapter']%4+1;
                $row['active']['previous']=array_intersect_key($job,array_flip(['source','sha','artKey','chapter','voice']));
                if(!empty($job['experience']))unset($row['active']['previous']['artKey']);
                $row['active']['previous']['camera']=$job['performance']['camera']??'';
                $row['active']['previous']['light']=$job['film']['light']??'';
            }
            $row['time']=time();
            $state['journeys'][$key]=$row;
        }
    }
    if(!empty($row['memory'])&&!empty($job['interactive'])&&!isset($job['bridgeOf'])
        &&($state['quality']['adaptive']??true)&&($state['quality']['interactions']??true)){
        if($event==='skipped'&&!empty($receipt['outcome'])){
            $prior=array_slice(array_values($state['cadence'][$key]['events']??[]),-1);
            if($prior===['skipped'])$state['journeys'][$key]['shorter']=true;
        }elseif($event==='answered')unset($state['journeys'][$key]['shorter']);
    }
    if($event==='answered')$fields['answered']=true;
    if(isset($receipt['outcome']))$fields['outcome']=$receipt['outcome'];
    sf_runway_insight_record($state,$job,$fields);
}

function sf_runway_journey_followup(array $row,string $id,array $knowledge): string {
    $moment=$row['moment']??[];
    if(($moment['id']??'')!==$id||($moment['time']??0)<time()-86400)return '';
    foreach($knowledge['moments']??[] as $cue)if($cue['seconds']===$moment['seconds'])return $cue['question'];
    return '';
}

function sf_runway_journey_live(array $state,array $job,array $play,array $dialogue,string $intent): array {
    $tracks=array_column(sf_streaming_catalog(false)['tracks'],null,'id');
    $current=$tracks[$play['track_id']]??null;
    if(!$current)return [];
    $key=sf_runway_memory_key($play);
    $row=sf_runway_session_read($state,$key);
    $s=$row['active']??[];
    $signals=sf_runway_dialogue_memory([...sf_runway_conversation_memory($state,$play),...$dialogue['signals']]);
    $facts=sf_runway_journey_facts($tracks);
    $theme=$job['sessionTheme']??$s['theme']??'';
    $heard=$s['heard']??[];
    $fav=[];
    if($theme==='rediscover'){
        $fav=array_column(sf_personalization_favorites((int)$play['user_id'])['tracks'],'id');
        $heard=array_merge(array_reverse(array_column(sf_personalization_history_page((int)$play['user_id'],40)['rows'],'track_id')),$heard);
    }
    $spec=sf_runway_format('short');
    $cost=sf_runway_listener_cost($state,$spec);
    $options=['knowledge'=>$facts,'favorites'=>$fav,'cost'=>$cost,'intent'=>$intent,'ready'=>$dialogue['ready'],
        'allowed'=>sf_runway_video_replies($state)&&sf_runway_room($state,$cost),
        'followup'=>sf_runway_journey_followup($row,$current['id'],$facts[$current['id']]??[])];
    $result=sf_runway_journey_preview($tracks,$current,$signals,$theme,$job['chapter']??1,[],$heard,$options);
    unset($result['storyboard'],$result['learning']);
    $result['scene']=isset($job['chapter'])?array_intersect_key($result['scene'],['chapter'=>true,'title'=>true]):null;
    return $result;
}

function sf_runway_suggestion(array &$state,array $job,array $view): void {
    $id=$job['id'];
    $recommendation=$view['recommendation']??null;
    if(!$recommendation)return;
    $state['responseReceipts'][$id]['suggested']=$recommendation['id'];
    $unmatched=$recommendation['reason']==='Try a different song from the catalog.';
    $kind=$unmatched?'Catalog discovery':(!empty($view['discovery'])?'Listening moment':'Preference match');
    sf_runway_insight_record($state,$job,['recommended'=>true,'recommendation'=>$kind,'ignored'=>$unmatched&&!empty($state['threads'][$id]['dialogue']['signals'])]);
}

/** An explicit question about a recording is answered from published facts, with no artist invention. */
function sf_runway_journey_intent(array $input): string {
    $text=$input['text']??'';
    if(!is_string($text))return 'chat';
    if(preg_match('/^\s*(?:please\s+)?(?:play|skip|next song|next track|keep playing)\b/iu',$text))return 'song';
    if(preg_match('/\b(?:why|when|where|who|what|tell me|how)\b.*\b(?:recorded|recording|written|wrote|song|mean|meaning|inspiration|story|lyrics|version|guitar|production)\b/iu',$text))return 'story';
    return 'chat';
}

function sf_runway_listening_format(array $state,array $play): string {
    $row=sf_runway_session_read($state,sf_runway_memory_key($play));
    $adaptive=($state['quality']['adaptive']??true)&&($state['quality']['interactions']??true);
    $cfg=sf_story_settings($state,$play);
    $limit=$state['settings']['format'];
    if($cfg['length']==='short')return 'short';
    if($cfg['length']==='long'&&in_array($limit,['dynamic','thirty','twenty','fifteen','long'],true))return 'long';
    if($adaptive&&$cfg['enabled']&&$limit==='dynamic'&&sf_story_shorter($state['stories'][sf_runway_memory_key($play)]??[]))return 'short';
    return $adaptive&&!empty($row['shorter'])&&$state['settings']['format']==='dynamic'?'short':$state['settings']['format'];
}
