<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

const SF_FILM_SCENES=3;

// The administrator enables live production separately from each listener's preference.
// A missing switch (including an upgrade) never authorizes new renders.
function sf_music_films_enabled(array $state): bool {
    return ($state['musicFilmsEnabled']??false)===true;
}

function sf_film_listener_enabled(array $prefs): bool {
    return $prefs['film']===true&&$prefs['enabled']===true&&$prefs['frequency']!=='off';
}

// Unlike story progress, a listener's opt-out must survive clearing listening history.
function sf_film_preference_key(int $uid): string {
    return hash('sha256','music-films|'.$uid);
}

// Anchor changes to the start of sung phrases, favoring a breath between
// lines. A sparse or missing timeline leaves the affected cut at its third.
function sf_film_cuts(array $lines,int $duration): array {
    $cuts=[0,1/3,2/3,1];
    if($duration<12)return $cuts;
    $best=[1=>-INF,2=>-INF];$end=0;
    foreach($lines as $line){
        $at=(int)$line['at_ms'];$fraction=$at/(1000*$duration);
        $i=$fraction<.5?1:2;
        $distance=abs($fraction-$i/3);
        $score=min(1.5,max(0,$at-$end)/1000)-12*$distance;
        if($distance<=.105&&$score>$best[$i]){
            $best[$i]=$score;
            $cuts[$i]=$fraction;
        }
        $end=max($end,(int)$line['end_ms']);
    }
    return $cuts;
}

// Never open an editor draft, or initialize a missing lyrics catalog during rehearsal.
function sf_film_sources(array $track): array {
    static $cache=[];
    $id=$track['id'];
    if(isset($cache[$id]))return $cache[$id];
    $lines=[];$timed=[];
    try{
        if(sf_migration_table_exists('songbooks')){
            $book=sf_songbook_public_payload($id);
            foreach($book['sections']??[] as $section)array_push($lines,...array_column($section['lines'],'text'));
        }
        if(sf_migration_table_exists('song_timeline_moments')){
            require_once __DIR__.'/song-moments-core.php';
            foreach(sf_song_moments_public($id) as $row){
                if($row['kind']==='lyric'&&($row['lyric_state']??'')==='approved')$timed[]=$row;
            }
        }
    }catch(Throwable){ /* A catalog may have no current approved timeline. */ }
    $duration=(int)($track['duration']??0);
    $cuts=sf_film_cuts($timed,$duration);
    $text=sf_runway_song_plain(implode("\n",array_slice($lines,0,700)));
    return $cache[$id]=['words'=>preg_split('/\s+/u',$text,-1,PREG_SPLIT_NO_EMPTY)?:[],
        'timed'=>$timed,'duration'=>$duration,'cuts'=>$cuts];
}

/** Split only public Songbook / approved timeline text. Select imagery for
 * each act locally. Never put a lyric, user identity or raw signal into a film. */
function sf_film_palette(array $track,string $place,string $seed,array $cuts): array {
    $source=sf_film_sources($track);
    $words=$source['words'];
    $parts=[];
    $scenery=[
        ['rain|storm|thunder|raindrops?','a ribbon of rain on glass'],
        ['moon|stars?|night|darkness|midnight','a constellation of small silver lights'],
        ['oceans?|tide|rivers?|waves?|water|lakes?|seas?','moving reflections of water'],
        ['dawn|sunrise|sunlight|morning|daybreak','a thin line of sunrise'],
        ['road|cars?|highway|drive|driving|miles?|train','passing lights on a distant road'],
        ['memories|remember|letters?|photographs?|yesterday','soft light on a stack of old photographs'],
        ['lonely|alone|goodbye|leave|leaving|gone|lost','a slant of light on an empty chair'],
        ['fire|flames?|ashes|burn|burning|heat','a flicker of amber light'],
        ['heart|love|together|forever|kiss|hold','two overlapping circles of warm light'],
        ['home|window|door|house|return','an open doorway in the distance'],
        ['wind|air|breathe|flying|sky','a loose curtain lifting in a breeze'],
        ['trees?|forest|leaves|woods|mountains?|desert','a shadow of branches across the floor']
    ];
    for($i=0;$i<SF_FILM_SCENES;$i++){
        $from=intdiv(count($words)*$i,SF_FILM_SCENES);
        $to=intdiv(count($words)*($i+1),SF_FILM_SCENES);
        $phrases=[];
        foreach($source['timed'] as $line){
            $at=$line['at_ms']/max(1,$source['duration']*1000);
            if($at>=$cuts[$i]&&$at<$cuts[$i+1])$phrases[]=$line['body'];
        }
        $fragment=$phrases?sf_runway_song_plain(implode(' ',$phrases)):implode(' ',array_slice($words,$from,$to-$from));
        $best=0;$image='';
        foreach($scenery as [$pattern,$cue]){
            $n=preg_match_all('/\b(?:'.$pattern.')\b/iu',$fragment);
            if(!$n)continue;
            $score=$n*10+sf_story_hash($seed,$cue,8)+(in_array($cue,array_column($parts,'image'),true)?0:12);
            if($score>$best){$image=$cue;$best=$score;}
        }
        $basis=$image?'lyric imagery':($fragment!==''?'lyric pacing':'song atmosphere');
        if(!$image){
            $soft=preg_match('/folk|acoustic|gentle|calm|ballad/i',implode(' ',[...($track['genres']??[]),...($track['moods']??[])]));
            $mood=$soft?['a patch of dappled light','a slow pattern of shadows','a final stripe of gold']:
                ['a narrow shaft of white light','a sweep of color','a long shadow falling away'];
            $image=$fragment!==''&&count(preg_split('/\s+/u',$fragment))>42?'quick bands of light crossing '.SF_STORY_PLACES[$place][1]:$mood[$i];
        }
        $parts[]=compact('image','basis');
    }
    return $parts;
}

function sf_film_plan(array $memory,array $track,array $story): ?array {
    $id=(string)$track['id'];
    $prior=$memory['films'][$id]??[];
    $scenes=$prior['scenes']??[];
    $index=count($scenes);
    if($index>=SF_FILM_SCENES)return null;
    $motif=$prior['motif']??$story['motif'];
    $place=$prior['place']??$story['place'];
    $cuts=$prior['cuts']??sf_film_sources($track)['cuts'];
    $palette=sf_film_palette($track,$place,$story['seed'],$cuts);
    $titles=['First light','The turn','Home again'];
    $actions=['The artist steps into view and draws attention to the recurring object.',
        'The artist turns toward the changing light as the camera tracks past the recurring object.',
        'Pull back from the artist to reveal the opening detail again as the light settles.'];
    return ['track'=>$id,'number'=>$index+1,'total'=>SF_FILM_SCENES,'at'=>$cuts[$index],'cuts'=>$cuts,
        'title'=>$titles[$index],'detail'=>$palette[$index]['image'],'basis'=>$palette[$index]['basis'],
        'action'=>$actions[$index],'motif'=>$motif,'place'=>$place,'previous'=>$scenes?$scenes[$index-1]['id']:''];
}

function sf_film_direct(array $story,?array $plan): array {
    if(!$plan)return $story;
    $story['filmBeat']=$plan;
    $story['notes']['song_film']=[
        'scene'=>$plan['number'],'of'=>$plan['total'],'image'=>$plan['detail'],'direction'=>$plan['action'],
        'opening_location'=>SF_STORY_PLACES[$plan['place']][0],'visual_thread'=>$plan['motif']
    ];
    return $story;
}

function sf_film_remember(array &$memory,array $plan): void {
    $track=$plan['track'];
    $film=$memory['films'][$track]??['scenes'=>[],'place'=>$plan['place'],'motif'=>$plan['motif'],'cuts'=>$plan['cuts']];
    $index=count($film['scenes']);
    // Outdated recordings cannot complete a newer edit or restore a deleted clip.
    if($index>=SF_FILM_SCENES||$index+1!==$plan['number']||($film['scenes'][$index-1]['id']??'')!==$plan['previous'])return;
    $film['scenes'][]=['id'=>$memory['last']]+array_intersect_key($plan,array_flip(['title','at','detail']));
    $memory['films'][$track]=$film;
}

function sf_film_forget_clip(array &$state,array $job): void {
    $key=$job['story']['owner']??'';
    $track=$job['story']['filmBeat']['track']??'';
    $scenes=$state['stories'][$key]['films'][$track]['scenes']??[];
    foreach($scenes as $i=>$scene){
        if($scene['id']!==$job['id'])continue;
        // Removing a scene leaves any other private videos in My Videos.
        // Let a future listen replace the missing part without a broken timeline.
        if($i===0)unset($state['stories'][$key]['films'][$track]);
        else $state['stories'][$key]['films'][$track]['scenes']=array_slice($scenes,0,$i);
        break;
    }
}

/** Authorize every private scene and recheck the streaming projection. The
 * ordinary music player is the only source of song audio. No exports or muxes. */
function sf_film_collection(array $state,array $user): array {
    $uid=(int)$user['id'];
    $play=['user_id'=>$uid,'epoch'=>sf_listening_playback_epoch($uid)];
    $key=sf_runway_memory_key($play);
    $cfg=sf_story_settings($state,$play);
    $privacy=sf_privacy_profile($uid);
    $allowed=$privacy['personalization_enabled']&&$privacy['listening_history_enabled'];
    $status=['filmsEnabled'=>sf_music_films_enabled($state),'film'=>$allowed&&$cfg['film'],
        'filmAvailable'=>$allowed&&sf_film_listener_enabled($cfg)];
    // Pausing production does not remove a listener's existing private films.
    $films=[];
    if(!$allowed||!$cfg['enabled']||!$cfg['film']||empty($state['stories'][$key]['films']))return $status+compact('films');
    $library=sf_runway_library_records($state,$user);
    $tracks=array_column(sf_streaming_catalog(false)['tracks'],null,'id');
    $banners=sf_stream_published_banners();
    foreach($state['stories'][$key]['films'] as $track=>$film){
        if(!isset($tracks[$track]))continue;
        $scenes=[];
        foreach($film['scenes'] as $scene){
            $row=$library[$scene['id']]??null;
            $job=$row['record']??[];
            if(!$row||$row['bucket']!=='jobs'||$row['track']!==(string)$track||
              ($job['story']['owner']??'')!==$key||!sf_story_current($state,$job['story'])||
              ($job['story']['filmBeat']['number']??0)!==count($scenes)+1)break;
            $scenes[]=$scene+['video'=>'api/runway-media.php?library=1&id='.$job['id'],'poster'=>sf_runway_library_poster($job,$banners)];
        }
        if(!$scenes)continue;
        $count=count($scenes);
        $films[]=['track'=>(string)$track,'title'=>$tracks[$track]['title'],'total'=>SF_FILM_SCENES,
            'count'=>$count,'until'=>$film['cuts'][$count]??($count/SF_FILM_SCENES),'complete'=>$count===SF_FILM_SCENES,'scenes'=>$scenes];
    }
    return $status+['films'=>array_reverse($films)];
}
