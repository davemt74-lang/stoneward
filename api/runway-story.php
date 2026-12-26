<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** The private path belongs to a listening epoch, independently of a public
 * session theme. Only the scene descriptions below enter writer requests. */
const SF_STORY_DEFAULTS=['enabled'=>true,'review'=>false,'frequency'=>'auto','length'=>'auto','film'=>true,'surprises'=>true,'birthday'=>''];
const SF_STORY_PLACES=[
    'studio'=>['The writing room','warm tape reels','Choose the first sound of a new arrangement','melody'],
    'backstage'=>['Backstage','velvet curtains','Decide how to open the set','opening'],
    'porch'=>['The cabin porch','a porch swing','Find a quieter way to play the song','acoustic'],
    'rooftop'=>['The rooftop','distant city lights','Pick a chorus for a rooftop set','chorus'],
    'road'=>['The night drive','a parked tour bus','Choose a song to carry on the road','story'],
    'vinyl'=>['The record shop','rows of vinyl','Find the other side of this record','album'],
    'stage'=>['The empty theater','a single spotlight','Build the encore together','electric'],
    'water'=>['The lakeside dock','light on the water','Listen for what the ending leaves behind','ending'],
    'radio'=>['The radio booth','a glowing dial','Choose a dedication without naming anyone','voice'],
    'workshop'=>['The guitar workshop','a wooden workbench','Trace the sound back to an instrument','instruments'],
];
const SF_STORY_MOTIFS=['a red notebook','a brass guitar pick','a blue lantern','a folded paper star','a copper harmonica',
    'a violet ribbon','a pressed leaf','a silver compass','a small wooden bird','a green cassette','a midnight-blue scarf','a sunburst guitar case'];
const SF_STORY_LIGHT=['soft amber light','warm window light','a cool blue rim light','fading gold light','deep violet shadows','soft silver light'];
const SF_STORY_TRANSITIONS=['Follow the last note','Find a new angle','Take the long way','Build the next set','Return to a detail','Start a second take','Trade a musical idea','Revisit the opening'];
const SF_STORY_CHOICES=[
    'studio'=>['Go to the studio','Next time, let’s start with one sound and build from there.'],
    'backstage'=>['Go backstage','Let’s put the first song of the set together.'],
    'porch'=>['Go acoustic','Let’s take the quieter version out to the porch.'],
    'rooftop'=>['Try the rooftop','Next time we’ll see how that chorus feels above the city.'],
    'road'=>['Hit the road','Let’s find a song for the next stretch of road.'],
    'vinyl'=>['Find a B-side','Let’s look for something you haven’t heard in a while.'],
    'stage'=>['Build an encore','Let’s see which song could close the show.'],
    'water'=>['Head to the lake','Let’s listen for the sound that hangs in the air at the end.'],
    'radio'=>['Visit the booth','Let’s pick a song for a late-night dedication.'],
    'workshop'=>['Explore the sound','Let’s get closer to the instrument behind the song.'],
    'open'=>['Open my gift','Your voucher is in your Inbox.'],
    'surprise'=>['Surprise me','I’ll take a different turn for our next scene.'],
    'stay'=>['Stay here','Let’s keep this setting and try a different take.'],
    'later'=>['More music first','I’ll give the next songs some room.'],
];

function sf_story_settings(array $state,array $play): array {
    $key=sf_runway_memory_key($play);
    $prefs=($state['storySettings'][$key]??[])+SF_STORY_DEFAULTS;
    if(isset($state['filmOptOuts'][sf_film_preference_key((int)$play['user_id'])]))$prefs['film']=false;
    // An earlier explicit session-memory opt-out also governs the new feature.
    if(!isset($state['storySettings'][$key])&&($state['journeys'][$key]['memory']??true)===false)$prefs['enabled']=false;
    return $prefs;
}

function sf_story_clear(array &$state,string $key): void {
    unset($state['stories'][$key],$state['storyBreaks'][$key]);
    $state['storyGeneration'][$key]=bin2hex(random_bytes(12));
    // Older private videos remain playable but cannot repopulate reset memory.
    foreach($state['jobs'] as &$job){
        if(($job['story']['owner']??null)!==$key)continue;
        unset($job['story'],$job['brief']['chapterNotes'],$job['brief']['story']);
    }
    unset($job);
}

function sf_story_account(array $body,int $uid): array {
    $play=['user_id'=>$uid,'epoch'=>sf_listening_playback_epoch($uid)];
    $privacy=sf_privacy_profile($uid);
    $allowed=$privacy['personalization_enabled']&&$privacy['listening_history_enabled'];
    $key=sf_runway_memory_key($play);
    if(isset($body['preferences'])||isset($body['reset'])){
        $prefs=$body['preferences']??[];
        if(!is_array($prefs)||array_diff_key($prefs,SF_STORY_DEFAULTS)||
            (isset($body['reset'])&&!is_bool($body['reset'])))throw new InvalidArgumentException();
        foreach($prefs as $field=>$value){
            $valid=match($field){
                'length'=>in_array($value,['auto','short','long'],true),
                'frequency'=>in_array($value,['auto','often','less','off'],true),
                'birthday'=>is_string($value)&&($value===''||($allowed&&preg_match('/^(\d{2})-(\d{2})$/D',$value,$md)&&checkdate((int)$md[1],(int)$md[2],2000))),
                default=>is_bool($value)
            };
            if(!$valid||(!$allowed&&$value===true))throw new InvalidArgumentException();
        }
        sf_runway_update(static function(&$state)use($body,$play,$prefs,$key){
            $config=$prefs+sf_story_settings($state,$play);
            if(!$config['enabled']||!empty($body['reset']))sf_story_clear($state,$key);
            $state['storySettings'][$key]=$config;
            $account=sf_film_preference_key((int)$play['user_id']);
            if(!$config['film'])$state['filmOptOuts'][$account]=true;
            else unset($state['filmOptOuts'][$account]);
        });
    }
    $state=sf_runway_read();
    $prefs=sf_story_settings($state,$play);
    if(!$allowed){
        $prefs['enabled']=$prefs['review']=$prefs['surprises']=$prefs['film']=false;
        $prefs['birthday']='';
    }
    $memory=$prefs['enabled']?($state['stories'][$key]??[]):[];
    $recent=[];
    foreach(array_reverse($memory['history']??[]) as $entry){
        $recent[]=['title'=>$entry['title'],'place'=>SF_STORY_PLACES[$entry['place']][0],
            'choice'=>SF_STORY_CHOICES[$entry['choice']??''][0]??($entry['answer']??''),'brand'=>$entry['brand']??''];
    }
    $chapters=$memory['chapters']??0;
    $profile=[];
    if($recent){
        $profile[]='Recurring detail · '.$memory['motif'];
        $profile[]='Last setting · '.$recent[0]['place'];
        $counts=array_count_values(array_column($memory['history'],'outcome'));
        $profile[]=($counts['completed']??0).' watched to the end · '.($counts['skipped']??0).' skipped';
        $profile[]=sf_story_shorter($memory)?'Prefers shorter videos':'Following your selected video length';
        if($memory['lastChoice']??'')$profile[]='Last choice · '.SF_STORY_CHOICES[$memory['lastChoice']][0];
        if($memory['lastProduct']??'')$profile[]='Last gift opened · '.$memory['lastProduct'];
    }
    return $prefs+compact('allowed','chapters','profile','recent')+['filmsEnabled'=>sf_music_films_enabled($state),'relationship'=>sf_story_relationship($memory)];
}

function sf_story_shorter(array $memory): bool {
    return count(array_filter(array_slice($memory['history']??[],-3),static fn($e)=>($e['outcome']??'')==='skipped'))>=2;
}

function sf_story_hash(string $seed,string $role,int $count): int {
    return hexdec(substr(hash('sha256',$seed.'|'.$role),0,7))%$count;
}

/** Rehearsal and live calls use the same deterministic branch selection. Identifiers
 * and raw listening data influence selection locally, never the visual prompt. */
function sf_story_compose(string $owner,array $memory,array $brief,array $signals,string $digest,string $generation=''): array {
    $n=($memory['chapters']??0)+1;
    $last=$memory['lastChoice']??'';
    $past=$memory['history']??[];
    $prev=$past?end($past):[];
    $root=hash('sha256',implode('|',[$owner,$generation,'artist-story']));
    $seed=hash('sha256',implode('|',[$root,$memory['path']??'',$digest,implode(',',$signals),$n,$last]));
    $motif=$memory['motif']??SF_STORY_MOTIFS[sf_story_hash($root,'motif',count(SF_STORY_MOTIFS))];
    $tastes=sf_chapter_tastes($memory);
    $pool=[];
    foreach(SF_STORY_PLACES as $id=>[,,,$focus]){
        $points=sf_story_hash($seed,$id,60);
        if(in_array($focus,$signals,true))$points+=46;
        $affinity=['porch'=>'acoustic','studio'=>'lyrics','stage'=>'energy','vinyl'=>'discovery'];
        if(in_array($affinity[$id]??'',$tastes,true))$points+=34;
        if($id==='porch'&&str_contains(strtolower($brief['album']??''),'acoustic'))$points+=24;
        if($id==='vinyl'&&!empty($brief['replay']))$points+=25;
        if($id==='radio'&&($brief['daypart']??'')==='night')$points+=26;
        if($id==='backstage'&&!empty($brief['liked_song']))$points+=23;
        if(in_array($id,array_column(array_slice($past,-3),'place'),true))$points-=80;
        $pool[$id]=$points;
    }
    arsort($pool);
    $place=match(true){
        $last==='stay'&&$prev!==[]=>$prev['place'],
        isset(SF_STORY_PLACES[$last])=>$last,
        $last==='surprise'=>array_keys($pool)[1+sf_story_hash($seed,'detour',3)],
        isset($memory['arc'])&&$memory['arc']['step']===$memory['arc']['total']-1=>$memory['arc']['origin'],
        default=>array_key_first($pool)
    };
    [$where,$object,$goal,$focus]=SF_STORY_PLACES[$place];
    $light=$place===($prev['place']??'')?$prev['light']:SF_STORY_LIGHT[sf_story_hash($seed,'light',count(SF_STORY_LIGHT))];
    $title=($n===1?'First take':SF_STORY_TRANSITIONS[sf_story_hash($seed,'beat',count(SF_STORY_TRANSITIONS))]).' · '.$where;
    $next=array_values(array_diff(array_keys($pool),[$place]));
    $options=[$next[0],$n%3===0?'stay':$next[1],$last==='surprise'?'later':'surprise'];
    $question=match($focus){
        'melody','instruments'=>'Where should we take this sound next?',
        'opening','chorus','electric'=>'Where should we try the next song?',
        default=>'Where should our next scene begin?'
    };
    $previous=$prev['id']??'';
    $continuation=$prev?SF_STORY_PLACES[$prev['place']][0]:'';
    $decision=SF_STORY_CHOICES[$last][0]??($prev['answer']??'');
    $notes=['chapter'=>$n,'setting'=>$where,'recurring_detail'=>$motif,'creative_goal'=>$goal,
        'previous_setting'=>$continuation,'previous_decision'=>$decision,'prior_gift_opened'=>$last==='open',
        'next_scene_options'=>array_map(static fn($id)=>SF_STORY_CHOICES[$id][0],$options)];
    return sf_chapter_decorate(compact('owner','generation','seed','motif','title','place','light','object','goal','focus','options',
        'question','previous','notes')+['number'=>$n],$memory,$brief,$signals);
}

function sf_story_context(array $state,array $play,array $brief,array $track): array {
    $uid=(int)$play['user_id'];
    $key=sf_runway_memory_key($play);
    $config=sf_story_settings($state,$play);
    $enabled=$config['enabled'];
    $memory=$enabled?($state['stories'][$key]??[]):[];
    $signals=sf_runway_dialogue_match(sf_runway_journey_terms($track));
    if($enabled){
        $row=sf_runway_session_read($state,$key);
        $signals=sf_runway_dialogue_memory([...$signals,...sf_runway_session_signals($row),
            ...sf_runway_conversation_memory($state,$play),...($memory['signals']??[])]);
    }
    $events=[];$finished=0;
    foreach(sf_personalization_history_page($uid,32)['rows'] as $event){
        if($event['event_type']==='complete')$finished++;
        $events[]=[$event['track_id'],$event['event_type']];
    }
    $digest=hash('sha256',json_encode([$events,$track['id'],$brief['liked_song'],$brief['recently_viewed'],$brief['daypart']]));
    if($enabled&&$config['surprises']){
        try{$brief['moment']=sf_chapter_occasion($uid,$config,$memory,$play,$brief,$track,$events);}
        catch(Throwable){sf_runway_log('trigger','warning','No milestone selected for this chapter.');}
    }
    $story=$enabled?sf_story_compose($key,$memory,$brief,$signals,$digest,$state['storyGeneration'][$key]??''):[];
    if($story&&sf_music_films_enabled($state)&&sf_film_listener_enabled($config)&&($brief['direction']['sourcing']??'auto')!=='reuse'&&
        in_array(sf_runway_routing($state)['mode'],['auto','cinematic'],true)){
        $story=sf_film_direct($story,sf_film_plan($memory,$track,$story));
    }
    $audience=hash_hmac('sha256','partnership-listener|'.$uid,sf_ai_secret_key());
    $excluded=[];
    foreach($state['jobs'] as $other){
        if(($other['experience']['audience']??'')===$audience&&$other['state']!=='failed'&&time()-$other['created']<86400)
            $excluded[]=$other['experience']['offer']['id'];
    }
    $context=$brief+compact('signals','finished','excluded')+['memory'=>$enabled,
        'now'=>time(),'campaigns'=>$memory['campaigns']??[],
        'sponsorFatigue'=>in_array('space',sf_chapter_tastes($memory),true),
        'story'=>$story?implode(' ',[$story['place'],$story['focus'],$story['goal']]):'',
        'previousBrand'=>$memory['previousBrand']??'','seed'=>$story['seed']??$digest,
        'chapter'=>$story['number']??1,'lastChoice'=>$memory['lastChoice']??''];
    return [$story,$context];
}

function sf_story_current(array $state,array $story): bool {
    $key=$story['owner'];
    return ($state['storyGeneration'][$key]??'')===$story['generation']&&($state['storySettings'][$key]['enabled']??true);
}

function sf_story_view(array $state,array $job): ?array {
    $s=$job['story']??[];
    if(!$s||!sf_story_current($state,$s)||empty($job['interactive'])||!($state['quality']['interactions']??true))return null;
    $memory=$state['stories'][$s['owner']]??[];
    $latest=$memory['last']??'';
    if(($memory['chapters']??0)>=$s['number']&&($latest!==$job['id']||!empty($memory['lastChoice'])))return null;
    $gift=sf_partner_reward_now($job['experience']['offer']??null);
    $ids=$gift?['open',$s['options'][0],'surprise']:$s['options'];
    $choices=[];
    foreach($ids as $id)$choices[]=['id'=>$id,'label'=>SF_STORY_CHOICES[$id][0]]+($id==='open'?['gift'=>true]:[]);
    return ['title'=>$s['title'],'place'=>SF_STORY_PLACES[$s['place']][0],'question'=>$gift?'Open your gift or choose our next scene?':$s['question'],'choices'=>$choices];
}

function sf_story_observe(array &$state,array $job,string $event,?string $cue=null): void {
    $s=$job['story']??[];
    if(!$s||!sf_story_current($state,$s))return;
    $key=$s['owner'];
    $m=$state['stories'][$key]??[];
    $id=$job['id'];
    if(($m['last']??null)!==$id){
        if($s['number']!==($m['chapters']??0)+1||($m['last']??'')!==$s['previous'])return;
        $m['chapters']=$s['number'];
        $m['motif']=$s['motif'];
        $m['last']=$id;
        $m['path']=$s['seed'];
        $m['lastChoice']='';
        $m['history'][]=array_intersect_key($s,array_flip(['title','place','light','brand','heard']))+
            ['id'=>$id,'outcome'=>'shown','time'=>time(),'tone'=>$job['performance']['topic']??'',
                'sponsored'=>!empty($job['experience']['offer'])];
        if(!empty($job['play'])&&isset($s['filmBeat'])&&
            (!sf_music_films_enabled($state)||!sf_film_listener_enabled(($state['storySettings'][$key]??[])+SF_STORY_DEFAULTS)))
            unset($s['filmBeat']);
        sf_chapter_remember($m,$s,$job['experience']['offer']??null,empty($job['play'])?($job['created']??time()):time());
        sf_collection_seen($state,$job);
        $m['history']=array_slice($m['history'],-12);
        unset($state['storyBreaks'][$key]);
    }
    $index=array_key_last($m['history']);
    if(in_array($event,['completed','skipped'],true)&&$m['history'][$index]['outcome']==='shown'){
        $m['history'][$index]['outcome']=$event;
        $sponsor=$job['experience']['offer']['id']??'';
        if($event==='skipped'&&isset($m['campaigns'][$sponsor]))$m['campaigns'][$sponsor]['skips']++;
    }
    if($event==='answered'&&isset(SF_RUNWAY_DIALOGUE_CUES[$cue])){
        $m['signals']=sf_runway_dialogue_memory([...($m['signals']??[]),$cue]);
        $m['history'][$index]['answer']=SF_RUNWAY_DIALOGUE_CUES[$cue][1];
        $m['history'][$index]['cue']=$cue;
    }
    if(isset($s['brand']))$m['previousBrand']=$s['brand'];
    $m['time']=time();
    $state['stories'][$key]=$m;
}

function sf_story_choose(array $body,array $user): array {
    $id=$body['id']??'';$choice=$body['choice']??'';
    if(!is_string($id)||!is_string($choice)||!isset(SF_STORY_CHOICES[$choice]))throw new InvalidArgumentException();
    $state=sf_runway_read();
    $job=sf_runway_library_records($state,$user,$id)[$id]['record']??null;
    $key=sf_runway_memory_key(['user_id'=>$user['id'],'epoch'=>sf_listening_playback_epoch((int)$user['id'])]);
    if(!$job||($job['story']['owner']??'')!==$key)throw new SfRunwayError('This scene is unavailable.');
    $voucher=null;
    if($choice==='open'){
        if(!sf_partner_reward_now($job['experience']['offer']??null))throw new InvalidArgumentException();
        $q=sf_db()->prepare("SELECT * FROM video_vouchers WHERE user_id=? AND job_id=? AND redeemed_at=''");
        $q->execute([$user['id'],$id]);
        $row=$q->fetch();
        if(!$row)throw new SfRunwayError('Wait for the handoff.');
        $voucher=sf_partner_voucher($row);
    }
    $accepted=sf_runway_update(static function(&$state)use($key,$job,$id,$choice,$voucher){
        if(($state['jobs'][$id]??null)!==$job)return false;
        $view=sf_story_view($state,$job);
        if(!$view||!in_array($choice,array_column($view['choices'],'id'),true))return false;
        sf_story_observe($state,$job,'shown');
        if(($state['stories'][$key]['last']??null)!==$id)return false;
        $m=&$state['stories'][$key];
        $m['lastChoice']=$choice;
        $m['history'][array_key_last($m['history'])]['choice']=$choice;
        if($voucher)$m['lastProduct']=$voucher['product'];
        $m['path']=hash('sha256',$m['path'].'|'.$choice);
        $m['time']=time();
        if(empty($state['responseReceipts'][$id]['answered']))sf_runway_receipt($state,$job,'answered',$key);
        return true;
    });
    if(!$accepted)return ['accepted'=>false,'reply'=>'That scene already has a direction.'];
    $type=match($choice){'open'=>'gift','surprise'=>'surprise','later'=>'later',default=>'story'};
    sf_runway_gift_record($job,'answered',[$type]);
    return ['accepted'=>true,'reply'=>SF_STORY_CHOICES[$choice][1]]+($voucher?compact('voucher'):[]);
}

/** Local short take doubles as a zero-cost audition. Use a concrete musical
 * question connected to the selected chapter. Never recite a listener log. */
function sf_story_line(array $story,array $brief): string {
    $decision=$story['notes']['previous_decision'];
    $line=match($story['place']){
        'studio'=>'In the writing room, what sound would you keep first?',
        'backstage'=>'We’re backstage. Would you open the show with that one?',
        'porch'=>'On the porch, would you strip that back to guitar?',
        'rooftop'=>'Would you sing that chorus with me up on the roof?',
        'road'=>'Which song would you take out on the road next?',
        'vinyl'=>'If that were side A, what belongs on the flip side?',
        'stage'=>'In an empty theater, would that be your encore?',
        'water'=>'Did you hear that last note drifting across the water?',
        'radio'=>'Who would you play that song for on the radio?',
        default=>'At the workbench, which instrument would you want to hear alone?'
    };
    if(isset($story['arc'])&&$story['arc']['step']===$story['arc']['total']){
        $line=match($story['arc']['key']){
            'session'=>'Would you keep that last take just as bare?',
            'encore'=>'We found our encore. Which song opens the next show?',
            'sleeve'=>'Those two images belong together. Which goes on the cover?',
            'broadcast'=>'Our last dedication is yours. Who gets the next one?',
            'detour'=>'We made it back. Which sound would you take home?',
            default=>'Those songs feel like two sides of one record, right?'
        };
    }
    if(isset($story['filmBeat']))$line=match($story['filmBeat']['number']){
        1=>'Which image would you open this song’s film with?',
        2=>'The light changes here. Should the music follow it?',
        3=>'We’re back at that first image. Does it feel different?'
    };
    $line=match($story['moment']??null){
        'Birthday dedication'=>'Happy birthday! What should we play for your birthday set?',
        'Listening anniversary'=>'Another year of songs together. Which one takes you back?',
        'Welcome back'=>'Welcome back. Should we pick up where we left off?',
        'Album completed'=>'That’s the whole album. Which song surprised you most?',
        'Release week'=>'You caught this one early. What stayed with you?',
        'Listening milestone'=>'What a run of songs. Which one deserves another spin?',
        'A new discovery'=>'What caught your ear the first time through this one?',
        'A song rediscovered'=>'Did this song sound different after some time away?',
        default=>$line
    };
    $callback=$story['arc']['callback']??'';
    if($callback!==''&&$brief['max_words']>=18)$line='I took our cue from “'.$callback.'”. '.$line;
    if(($brief['min_words']??0)>12){
        $sentences=['I keep coming back to the sound of that last phrase.',
            'Try hearing the opening against the way the whole song ends.',
            'One small change in the rhythm can turn the picture around.',
            'The space before a note can say as much as the note itself.',
            'I would love to hear which of those details you would keep.'];
        foreach($sentences as $sentence){
            if(count(preg_split('/\s+/u',$line))>=$brief['min_words'])break;
            if(count(preg_split('/\s+/u',"$sentence $line"))<=$brief['max_words'])$line="$sentence $line";
        }
    }
    return $line;
}
