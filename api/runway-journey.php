<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

require_once __DIR__.'/runway-dialogue.php';
require_once __DIR__.'/runway-knowledge.php';
require_once __DIR__.'/runway-session.php';
require_once __DIR__.'/runway-insights.php';
require_once __DIR__.'/runway-film.php';

const SF_RUNWAY_SESSIONS=[
    'acoustic'=>['The Acoustic Session','Follow stripped-back arrangements and the grain of the voice.'],
    'lyrics'=>['Behind the Lyrics','Compare images, voices and turning points in the words.'],
    'night'=>['Late Night with Stonefellow','Start quietly and follow the space between notes.'],
    'stories'=>['The Stories Behind the Songs','Hear published recording stories and find details worth a second listen.'],
    'demos'=>['The Demo Room','Explore published demos and early versions.'],
    'rediscover'=>['Rediscover Your Favorites','Return to familiar songs and try another way of listening.'],
];

function sf_runway_journey_terms(array $track): string {
    return strtolower(implode(' ',[$track['title']??'',$track['release']??'',
        ...array_filter((array)($track['genres']??[]),'is_string'),...array_filter((array)($track['moods']??[]),'is_string')]));
}

function sf_runway_journey_themes(array $tracks): array {
    $demo=false;
    foreach($tracks as $t)if(preg_match('/\b(?:demos?|outtake|rough mix)\b/',sf_runway_journey_terms($t)))$demo=true;
    $list=[];
    foreach(SF_RUNWAY_SESSIONS as $id=>[$label,$description]){
        $available=(bool)$tracks&&($id!=='demos'||$demo);
        $list[]=compact('id','label','description','available');
    }
    return $list;
}

/** No text from a listener, catalog or external model enters the art direction. */
function sf_runway_storyboard(string $theme='',bool $continuity=true): array {
    $motif=match($theme){
        'acoustic'=>'An acoustic guitar in a worn leather case anchors the set.',
        'lyrics'=>'A pocket notebook with unmarked pages catches the light.',
        'night'=>'A thin crescent moon rises over the distant ridge.',
        'stories'=>'A weathered cabin sits just beyond a line of pines.',
        'demos'=>'A silver field recorder glints on a wooden bench.',
        'rediscover'=>'A familiar red scarf hangs from a guitar case.',
        default=>'A single crimson rose sits beside the musician’s case.'
    };
    $shots=[
        ['Sunset ridge','Fading gold along a distant mountain skyline','pull','Ease back from the artist to reveal the valley and a lantern beside the path.'],
        ['Lantern path','Violet dusk with warm lantern light from the right','track','Track beside the artist on the path toward the cabin as the same ridge recedes.'],
        ['Fireside','Embers against deep twilight with a warm key from the right','arc','Arc around the seated artist beside the cabin fire. The lantern rests near the chair.'],
        ['Starlight','Cool moonlight and the last amber glow from the fire','push','Push in as the artist looks up from the same chair toward the lens. Stars soften behind the ridge.']
    ];
    $board=[];
    $wardrobe='Preserve the reference face, hair, age, clothing, textures and accessories in every shot.';
    foreach($shots as $i=>[$title,$light,$camera,$action]){
        $chapter=$i+1;
        $prompt=$continuity?$wardrobe.' '.$motif.' '.$light.'. '.$action:
            'Stay within the original reference setting. '.$wardrobe.' Keep its palette. Use a gentle camera move.';
        $board[]=compact('title','light','camera','action','wardrobe','chapter','prompt','motif');
    }
    return $board;
}

function sf_runway_journey_decide(array $events,array $options): array {
    $intent=$options['intent']??'opening';
    [$action,$reason,$cost]=match(true){
        $intent==='song'=>['play','Continue the queue immediately.',0],
        $intent==='story'=>['chat','Answer from published song information and leave the music within reach.',0],
        $intent==='chat'||($intent==='transition'&&empty($options['ready']))=>['chat','Keep talking until two independent new details emerge.',0],
        $intent==='opening'&&!empty($options['spacing'])=>['wait',$options['spacing'],0],
        ($hold=sf_runway_cadence($events))>0=>['wait','Leave '.$hold.' eligible '.($hold===1?'song':'songs').' uninterrupted.',0],
        !($options['allowed']??true)=>['wait','The render switch or spending limit prevents a purchase.',0],
        !empty($options['reuse'])=>['reuse','Use matching silent footage with a new private voice track.',(int)($options['voiceCost']??2)],
        !empty($options['reuseOnly'])=>['wait','No compatible silent footage is available.',0],
        default=>['render',$intent==='transition'?'The conversation has a new direction for the next song.':
            'Introduce the next scene with a personalized performance.',(int)($options['cost']??27)]
    };
    return compact('action','reason','cost');
}

function sf_runway_journey_facts(array $tracks): array {
    try{return sf_runway_knowledge_map($tracks);}
    catch(Throwable){return [];}
}

/** Rank only the caller's published list. Recency breaks ties without touching the player queue. */
function sf_runway_journey_rank(array $tracks,array $current,array $signals,string $theme,array $heard,array $knowledge,array $favorites=[]): array {
    $signals=sf_runway_dialogue_memory($signals);
    $preferred=match($theme){
        'night'=>['quiet','tension'],'acoustic'=>['acoustic'],'lyrics'=>['lyrics'],'stories'=>['story'],default=>[]
    };
    $cues=array_values(array_unique([...array_reverse($signals),...$preferred]));
    $rank=[];
    $recent=array_flip(array_reverse(array_slice($heard,-50)));
    foreach($tracks as $track){
        $id=$track['id'];
        if(!empty($track['teaser'])||$id===($current['id']??null))continue;
        $terms=sf_runway_journey_terms($track);
        $notes=$knowledge[$id]??[];
        $demo=preg_match('/\b(?:demos?|outtake|rough mix)\b/',$terms);
        if($theme==='demos'&&!$demo)continue;
        $score=0;$reason='';
        foreach($cues as $position=>$cue){
            $why=match($cue){
                'acoustic'=>preg_match('/\b(acoustic|folk|unplugged|americana|roots|country)\b/',$terms)?'An acoustic direction for your next listen.':'',
                'electric','lift'=>preg_match('/\b(rock|electric|punk|dance|energy|upbeat|pop|bright|joyful)\b/',$terms)?'A lift in energy from the catalog.':'',
                'quiet','tension'=>preg_match('/\b(mellow|soft|dark|ambient|slow|calm|dreamy|night|acoustic|moody|quiet|reflective)\b/',$terms)?'A quieter direction for the next track.':'',
                'story','image','lyrics','perspective'=>!empty($notes['story'])?'The artist has a story to share about this one.':'',
                'album'=>!empty($current['releaseId'])&&$current['releaseId']===($track['releaseId']??'')?'Another song from the same release.':'',
                'surprise'=>!empty($track['releaseId'])&&$track['releaseId']!==($current['releaseId']??'')?'A change of album for a different perspective.':'',
                default=>!empty($notes['moments'])?'Try the listening cue the artist marked.':''
            };
            if($why!==''){
                $score+=max(3,15-$position*3);
                if(!$reason)$reason=$why;
            }
        }
        if(!empty($notes['moments'])){
            $match=false;
            foreach($notes['moments'] as $mark){
                if(array_intersect($signals,sf_runway_dialogue_match($mark['label']))){$match=true;break;}
            }
            if($match){$score+=14;$reason='An artist-marked moment connects to your answer.';}
        }
        if($theme==='rediscover'&&(isset($recent[$id])||in_array($id,$favorites,true))){
            $score+=25;
            $reason=in_array($id,$favorites,true)?'Revisit one of your favorites.':'A song you have heard before, with room for another listen.';
        }
        if($theme==='demos')$reason='Another published demo or early mix.';
        if(isset($recent[$id]))$score-=max(1,12-$recent[$id]);
        if(!$reason)$reason='Try a different song from the catalog.';
        $rank[]=['id'=>$id,'title'=>$track['title'],'reason'=>$reason,'score'=>$score];
    }
    usort($rank,static fn($a,$b)=>$b['score']<=>$a['score']);
    return $rank;
}

function sf_runway_journey_preview(array $tracks,array $current,array $signals,string $theme,int $chapter,array $events=[],array $heard=[],array $options=[]): array {
    $facts=$options['knowledge']??sf_runway_journey_facts($tracks);
    $knowledge=($facts[$current['id']]??[])+['story'=>'','details'=>[],'moments'=>[]];
    $recommendation=sf_runway_journey_rank($tracks,$current,$signals,$theme,$heard,$facts,$options['favorites']??[])[0]??null;
    $discovery=null;
    if($recommendation){
        unset($recommendation['score']);
        $id=$recommendation['id'];
        $marks=$facts[$id]['moments']??[];
        if($marks){
            $mark=$marks[0];
            foreach($marks as $candidate){
                if(array_intersect($signals,sf_runway_dialogue_match($candidate['label']))){$mark=$candidate;break;}
            }
            $discovery=['id'=>$id,'title'=>$recommendation['title']]+$mark;
        }
    }
    $decision=sf_runway_journey_decide($events,$options);
    $storyboard=sf_runway_storyboard($theme,$options['continuity']??true);
    $scene=$storyboard[max(1,min(4,$chapter))-1];
    $learning=[];
    foreach(sf_runway_dialogue_memory($signals) as $cue)$learning[]=['label'=>SF_RUNWAY_DIALOGUE_CUES[$cue][1],'source'=>'Conversation'];
    $followup=$options['followup']??'';
    $theme=SF_RUNWAY_SESSIONS[$theme][0]??'';
    return compact('recommendation','knowledge','discovery','followup','decision','scene','theme','storyboard','learning');
}
