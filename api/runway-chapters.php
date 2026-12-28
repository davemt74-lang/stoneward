<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

// A thread has a beginning, a decision, a consequence and a resolution.
// Only a delivered chapter commits a step. The next thread excludes the last one.
const SF_CHAPTER_ARCS=[
    'session'=>['The lost arrangement','Find a musical detail to build around','Try the listener’s direction with a new instrument','Return to the detail and decide what to leave out','Revisit the original detail in a final stripped-back take'],
    'encore'=>['One more song','Ask which sound should open a live set','Turn that choice into a rehearsal','Invite the listener to choose how the show ends','Bring the opening sound back for the encore'],
    'sleeve'=>['Inside the record sleeve','Pick a picture suggested by the song','Find a second image that changes its meaning','Revisit the opening image as an album cover','Reveal how the two images belong on one record'],
    'broadcast'=>['The midnight broadcast','Choose an opening dedication','Follow the dedication with a change of pace','Find a song that ties the two moods together','Close the show with a callback to the dedication'],
    'detour'=>['A song for the road','Choose a place that could hold this sound','Explore what changes along the way','Let the listener choose a sound to take home','Bring the sound back to where the trip began'],
    'bside'=>['The other side','Pick out something easy to miss in a favorite song','Follow that detail to a less familiar song','Look for a connection between the two recordings','Make the connection the reveal of a two-song pairing']
];
const SF_CHAPTER_MOMENTS=[
    'birthday'=>'Birthday dedication','anniversary'=>'Listening anniversary','return'=>'Welcome back',
    'album'=>'Album completed','release'=>'Release week','milestone'=>'Listening milestone',
    'discovery'=>'A new discovery','revisit'=>'A song rediscovered'
];
const SF_CHAPTER_TASTES=[
    'acoustic'=>'Intimate acoustic takes','lyrics'=>'Stories behind the words','energy'=>'Live arrangements',
    'discovery'=>'Finding new songs','playful'=>'Playful questions','choices'=>'Choosing the next scene',
    'short'=>'Brief messages','space'=>'More space between sponsored moments'
];

/** Recent, bounded evidence instead of a permanent classification. */
function sf_chapter_tastes(array $memory): array {
    $counts=[];$skips=0;
    foreach(array_slice($memory['history']??[],-12) as $entry){
        $skip=($entry['outcome']??null)==='skipped';
        if($skip&&!empty($entry['sponsored']))$skips++;
        if($skip)continue;
        $choice=$entry['choice']??'';
        $cue=$entry['cue']??'';
        $evidence=[];
        if($choice!==''||$cue!=='')$evidence[]='choices';
        if($choice==='porch'||$cue==='acoustic'||in_array('acoustic',$entry['heard']??[],true))$evidence[]='acoustic';
        if(in_array($cue,['lyrics','story','perspective','image'],true)||$choice==='studio')$evidence[]='lyrics';
        if(in_array($choice,['stage','rooftop','backstage'],true)||$cue==='electric')$evidence[]='energy';
        if(in_array($choice,['radio','vinyl','surprise','road'],true)||$cue==='discover')$evidence[]='discovery';
        if(($entry['tone']??'')==='humor'&&($entry['outcome']??'')==='completed')$evidence[]='playful';
        foreach($evidence as $kind)$counts[$kind]=($counts[$kind]??0)+1;
    }
    arsort($counts);
    $tastes=array_slice(array_keys(array_filter($counts,static fn($n)=>$n>=2)),0,3);
    if(sf_story_shorter($memory))$tastes[]='short';
    if($skips>=2)$tastes[]='space';
    return $tastes;
}

function sf_story_relationship(array $memory): array {
    $summary=[];
    if(isset($memory['arc']))$summary[]=$memory['arc']['name'].' · '.$memory['arc']['step'].' of '.$memory['arc']['total'];
    if(isset($memory['sets']))$summary[]=count($memory['sets']).' familiar '.(count($memory['sets'])===1?'place':'places');
    foreach(sf_chapter_tastes($memory) as $tag)$summary[]=SF_CHAPTER_TASTES[$tag];
    return $summary;
}

function sf_chapter_arc(array $m,string $seed,string $place,array $signals,string $decision): array {
    $prior=$m['arc']??null;
    if(!$prior||$prior['step']>=$prior['total']){
        $scores=[];
        foreach(SF_CHAPTER_ARCS as $key=>$beats){
            if($key===($prior['key']??''))continue;
            $scores[$key]=sf_story_hash($seed,'arc-'.$key,70);
        }
        foreach(['acoustic'=>'session','instruments'=>'session','lyrics'=>'sleeve','story'=>'detour','electric'=>'encore',
            'energy'=>'encore','chorus'=>'encore','discovery'=>'bside','voice'=>'broadcast'] as $signal=>$key){
            if(in_array($signal,$signals,true)&&isset($scores[$key]))$scores[$key]+=42;
        }
        arsort($scores);
        $key=array_key_first($scores);
        $step=1;$origin=$place;$callback='';
    }else{
        $key=$prior['key'];$step=$prior['step']+1;$origin=$prior['origin'];
        $callback=$prior['callback']?:($decision?:SF_STORY_PLACES[$origin][0]);
    }
    [$name]=SF_CHAPTER_ARCS[$key];
    $total=count(SF_CHAPTER_ARCS[$key])-1;
    $goal=SF_CHAPTER_ARCS[$key][$step];
    return compact('key','name','step','total','origin','callback','goal');
}

function sf_chapter_decorate(array $s,array $m,array $brief,array $signals): array {
    $arc=sf_chapter_arc($m,$s['seed'],$s['place'],array_merge($signals,sf_chapter_tastes($m)),$s['notes']['previous_decision']);
    $room=$m['sets'][$s['place']]??[];
    $s['light']=$room['light']??$s['light'];
    $props=['an old oak chair','a painted blue case','a worn green travel bag','a burgundy stool','a small amber lamp','a vintage microphone'];
    $detail=$room['detail']??$props[sf_story_hash($s['seed'],'set',count($props))];
    $s['set']=['name'=>SF_STORY_PLACES[$s['place']][0],'visits'=>1+($room['visits']??0),'detail'=>$detail,'light'=>$s['light']];
    $s['anchor']=$room['anchor']??'';
    $s['arc']=$arc;
    $s['moment']=SF_CHAPTER_MOMENTS[$brief['moment']??'']??null;
    $s['heard']=array_values(array_intersect(['acoustic','electric','lyrics','story','instruments'],$signals));
    $s['title']=($s['moment']?:$arc['name'].' · '.$arc['step'].'/'.$arc['total']).' · '.$s['set']['name'];
    $s['notes']+=['thread'=>$arc['name'],'part'=>$arc['step'],'parts'=>$arc['total'],'purpose'=>$arc['goal'],
        'callback'=>$arc['callback'],'returning_to'=>SF_STORY_PLACES[$arc['origin']][0],
        'set_detail'=>$detail,'prior_visits'=>$s['set']['visits']-1,'occasion'=>$s['moment'],
        'creative_preferences'=>array_map(static fn($key)=>SF_CHAPTER_TASTES[$key],sf_chapter_tastes($m))];
    return $s;
}

/** Only server-confirmed events can become surprises. No extra job, extra
 * voucher or release entitlement is created by a milestone. */
function sf_chapter_occasion(int $uid,array $cfg,array $m,array $play,array $brief,array $track,array $events): string {
    if(!$cfg['surprises'])return '';
    $now=time();
    $zone=new DateTimeZone(($play['profile']['timezone']??'')?:'UTC');
    $today=(new DateTimeImmutable('now',$zone));
    $md=$today->format('m-d');
    $last=$m['occasions']??[];
    $once=static fn($tag,$seconds)=>($last[$tag]??0)<$now-$seconds;
    if($cfg['birthday']===$md&&$once('birthday',300*86400))return 'birthday';
    if($last&&max($last)>$now-86400*2)return '';
    $q=sf_db()->prepare("SELECT COUNT(*),MIN(created_at),MAX(created_at) FROM listening_events WHERE user_id=? AND event_type='complete'");
    $q->execute([$uid]);
    [$plays,$first,$latest]=$q->fetch(PDO::FETCH_NUM);
    if($first&&($stamp=strtotime($first))&&$stamp<$now-360*86400&&
        $today->setTimestamp($stamp)->format('m-d')===$md&&$once('anniversary',300*86400))return 'anniversary';
    if($latest&&($stamp=strtotime($latest))&&$stamp<$now-14*86400&&$once('return',14*86400))return 'return';
    if(in_array((int)$plays+1,[10,25,50,100,250,500,1000],true)&&$once('milestone',14*86400))return 'milestone';
    if(!empty($track['releaseId'])&&$once('album',14*86400)){
        $album=[];
        foreach(sf_streaming_catalog(false)['tracks'] as $song)
            if(($song['releaseId']??'')===$track['releaseId'])$album[]=$song['id'];
        if(count($album)>=2&&count($album)<=100){
            $slots=implode(',',array_fill(0,count($album),'?'));
            $q=sf_db()->prepare("SELECT DISTINCT track_id FROM listening_events WHERE user_id=? AND event_type='complete' AND track_id IN ($slots)");
            $q->execute([$uid,...$album]);
            if(array_values(array_diff($album,$q->fetchAll(PDO::FETCH_COLUMN)))===[$track['id']])return 'album';
        }
    }
    if(!empty($track['date'])&&($stamp=strtotime($track['date']))&&$stamp<=$now&&$stamp>$now-7*86400&&$once('release',7*86400))return 'release';
    if(($m['chapters']??0)>=3){
        $q=sf_db()->prepare("SELECT MAX(created_at) FROM listening_events WHERE user_id=? AND event_type='complete' AND track_id=?");
        $q->execute([$uid,$track['id']]);
        $prior=$q->fetchColumn();
        if($prior&&($stamp=strtotime($prior))&&$stamp<$now-30*86400&&$once('revisit',14*86400))return 'revisit';
        if(!$prior&&$once('discovery',14*86400)&&sf_story_hash($m['path']??'','surprise',4)===0)return 'discovery';
    }
    return '';
}

function sf_chapter_remember(array &$m,array $s,?array $offer,int $now): void {
    if(!isset($s['arc'],$s['set']))return;
    $m['arc']=$s['arc'];
    $place=$s['place'];
    $m['sets'][$place]=$s['set'];
    if(!$offer)$m['sets'][$place]['anchor']=$m['last'];
    elseif(!empty($s['anchor']))$m['sets'][$place]['anchor']=$s['anchor'];
    if($s['moment']??null){
        $tag=array_search($s['moment'],SF_CHAPTER_MOMENTS,true);
        if($tag!==false)$m['occasions'][$tag]=$now;
    }
    if($offer&&!empty($offer['id'])){
        $id=$offer['id'];
        $prior=$m['campaigns'][$id]??[];
        $m['campaigns'][$id]=['step'=>$offer['decision']['campaign']['step']??1,'time'=>$now,
            'revision'=>$offer['revision']??'','skips'=>$prior['skips']??0];
        $m['campaigns']=array_slice($m['campaigns'],-64,null,true);
    }
    if(!empty($s['filmBeat']))sf_film_remember($m,$s['filmBeat']);
}
