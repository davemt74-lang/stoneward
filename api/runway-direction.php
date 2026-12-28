<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/runway-atmosphere.php';

/** The same vocabulary drives the writer, DDD controls and reusable silent footage.
 * Each gesture is possible in a chest-up portrait. Never require a hand or an instrument. */
function sf_runway_performances(): array {
    return [
        'question'=>['Personal question','curious','push',[
            'leans toward the lens and holds eye contact',
            'tilts their head to one side and lifts their gaze',
            'turns toward the viewer, pauses and raises one eyebrow',
            'draws back to listen and then leans closer']],
        'interpretation'=>['Song interpretation','thoughtful','track',[
            'turns to look into the distance and then looks back',
            'shifts their gaze from side to side and settles on the lens',
            'angles their head toward one shoulder and looks up',
            'looks past the lens, pauses and turns back to the viewer']],
        'reflection'=>['Personal reflection','thoughtful','arc',[
            'lowers their gaze, takes a breath and looks up',
            'turns away slightly and lets their shoulders settle',
            'closes their eyes briefly before looking into the distance',
            'looks down to the side and slowly lifts their chin']],
        'appreciation'=>['Appreciation','warm','push',[
            'gives a grateful bow of the head and looks back up',
            'brings their shoulders forward in a nod of thanks',
            'inclines their head and meets the viewer’s eyes',
            'dips their chin once and breaks into a smile']],
        'recommendation'=>['Song recommendation','warm','pull',[
            'turns toward the viewer and beckons with a tilt of the head',
            'glances off to one side and nods in that direction',
            'leans back and gives an inviting sideways glance',
            'pivots their shoulders, then looks back expectantly']],
        'humor'=>['Humor','playful','handheld',[
            'shakes their head, pauses and smiles to one side',
            'raises both brows, pauses and breaks into a grin',
            'tips their head back in amusement and looks back at the lens',
            'turns aside with a grin and lifts one shoulder']],
        'encouragement'=>['Encouragement','confident','pull',[
            'straightens up and leans toward the viewer',
            'lifts their chin and gives a decisive nod',
            'squares their shoulders and meets the viewer’s gaze',
            'turns directly toward the lens with an affirming nod']],
        'storytelling'=>['Storytelling','thoughtful','arc',[
            'looks away as if remembering, then turns back to the viewer',
            'glances upward and leans closer as if sharing a memory',
            'turns into profile for a moment and then looks back',
            'looks over one shoulder and turns back toward the lens']],
        'returning'=>['Returning listener','warm','push',[
            'looks up in recognition and nods a welcome',
            'turns to meet the viewer with a familiar smile',
            'leans back in recognition and lifts their eyebrows',
            'raises their head and tips it toward the viewer in greeting']],
        'release'=>['New release','excited','track',[
            'turns toward the lens and sways their shoulders to a beat',
            'lifts their head with a quick, energetic nod',
            'shifts their shoulders forward and leans into the frame',
            'rocks back and turns toward the viewer with a lively nod']],
        'connection'=>['Emotional connection','intimate','push',[
            'takes a breath and leans closer with steady eye contact',
            'looks down briefly before meeting the viewer’s gaze',
            'tilts their head toward the viewer and relaxes their shoulders',
            'inclines their head slowly as if listening closely']],
        'invitation'=>['Call to action','confident','pull',[
            'turns their shoulders toward the lens and nods invitingly',
            'looks off to one side and gestures that way with their chin',
            'leans forward and gives a welcoming tilt of the head',
            'turns toward the viewer, then tips their head to one side']],
    ];
}

/** The speaking rhythm and visual reaction share one intention. These are writing cues,
 * never speech markup, performance directions read aloud, or assertions about a listener. */
function sf_runway_delivery(string $tone): array {
    [$delivery,$accent,$reaction]=match($tone){
        'curious'=>['Light, with a pause before the question','Stress the choice','The brows lift, then settle into an attentive gaze'],
        'thoughtful'=>['Measured, with room between observations','Let one image linger','The eyes refocus slowly and the brow relaxes'],
        'warm'=>['Conversational, with a gentle landing','Emphasize a specific detail','The eyes soften as a small smile forms'],
        'playful'=>['A short setup and a beat before the payoff','Land the surprise last','The mouth turns up at one corner before the grin spreads'],
        'confident'=>['Direct, with one clear invitation','Lead with an active verb','The gaze steadies and the chin rises slightly'],
        'intimate'=>['Quiet, with a short second thought','Give one word room to breathe','The expression softens with a slow breath'],
        'excited'=>['Lively, with a quick opening','Give the last phrase a lift','The eyes widen and a bright smile breaks through'],
    };
    return compact('delivery','accent','reaction');
}

/** A first pause moves the visual emphasis earlier or later in the take. Quantize to
 * three possible marks so shared visual prompts contain no identifying spoken text. */
function sf_runway_beat(string $line,int $seconds): float {
    $words=preg_split('/\s+/u',trim($line));
    $fraction=0.55;
    foreach($words as $i=>$word){
        if($i<2||$i===count($words)-1||!preg_match('/[.!?,…—]$/u',$word))continue;
        $position=($i+1)/count($words);
        $fraction=$position<0.45?0.35:($position>0.65?0.70:0.55);
        break;
    }
    return round($seconds*$fraction,1);
}

function sf_runway_direction_options(): array {
    $auto=['auto'=>'Automatic'];
    $topics=$auto;
    foreach(sf_runway_performances() as $key=>$profile)$topics[$key]=$profile[0];
    return [
        'topic'=>$topics,
        'tone'=>$auto+['curious'=>'Curious','thoughtful'=>'Thoughtful','warm'=>'Warm','playful'=>'Playful',
            'confident'=>'Confident','intimate'=>'Intimate','excited'=>'Excited'],
        'intensity'=>['subtle'=>'Subtle','natural'=>'Natural','expressive'=>'Expressive','cinematic'=>'Cinematic'],
        'camera'=>$auto+['push'=>'Push in','pull'=>'Pull back','track'=>'Track sideways','arc'=>'Orbit',
            'handheld'=>'Handheld','steady'=>'Steady'],
        'sourcing'=>$auto+['new'=>'Generate new','reuse'=>'Reuse existing'],
        'variety'=>['low'=>'Low','medium'=>'Medium','high'=>'High'],
    ];
}

/** Keep manual choices authoritative. Older writers and the local fallback supply no topic. */
function sf_runway_topic_key(array $brief,string $line=''): string {
    $profiles=sf_runway_performances();
    foreach([$brief['direction']['topic']??null,$brief['suggestedTopic']??null] as $id)
        if(is_string($id)&&isset($profiles[$id]))return $id;
    $next=$brief['related_song']??'';
    return match(true){
        is_string($next)&&$next!==''&&stripos($line,$next)!==false=>'recommendation',
        (bool)preg_match('/\b(?:thank(?:s|ful| you)|grateful|appreciate)\b/i',$line)=>'appreciation',
        (bool)preg_match('/\b(?:welcome back|back again|returned|came back)\b/i',$line)=>'returning',
        (bool)preg_match('/^(?:try|save|share|add|play|listen)\b/i',trim($line))=>'invitation',
        str_contains($line,'?')=>'question',
        !empty($brief['song_note'])=>'storytelling',
        !empty($brief['recent_lyrics'])&&!empty($brief['lyrics'])=>'connection',
        !empty($brief['lyrics'])=>'interpretation',
        !empty($brief['replay'])=>'returning',
        !empty($brief['liked_song'])||!empty($brief['liked_album'])=>'appreciation',
        !empty($next)=>'recommendation',
        ($brief['scene']??'')==='After hours'=>'reflection',
        ($brief['scene']??'')==='Golden hour'=>'encouragement',
        default=>'question',
    };
}

/** Only extract positive shape, position and visibility cues. No banner text is a direction.
 * Prefer a foreground close-up to a background performer, regardless of reading order. */
function sf_runway_visible_subject(string $description): array {
    $raw=strtolower($description);
    $text=preg_replace('/\b(?:people|humans?|persons?|singers?|performers?|musicians?) (?:are |is )?(?:not visible|absent|missing)\b/','',$raw);
    $text=preg_replace('/\b(?:no|without|lacks?|absent|not|neither)\b[^.,;]*|\bportrait[- ](?:orientation|oriented|format|mode|aspect|layout|image of)\b/','',$text);
    $text=preg_replace('/\b(?:looking|turning|facing|gazing) (?:off )?(?:(?:to|toward|towards) )?(?:the )?(?:left|right)\b/','',$text);
    $text=preg_replace('/\b((?:on the |at |to the )?(?:left|right|foreground))\s*,/','$1 ',$text);
    $subject='';$best=0;$figures=0;
    foreach(preg_split('/[.,;]|\b(?:and|while|beside|behind|with a second)\b/',$text) as $part){
        if(!preg_match('/\b(?:man|woman|person|people|men|women|gentleman|singers?|musicians?|performers?|guitarists?|vocalists?|human face|portrait of (?:the |an? )?artist|portrait(?! of\b))\b/',$part))continue;
        $figures++;
        $weight=3+5*preg_match('/\b(?:foreground|close[- ]?up|prominent|dominant|primary)\b/',$part)
            -2*preg_match('/\b(?:distant|background|far away|small|tiny|silhouette)\b/',$part);
        if($weight>$best){$subject=$part;$best=$weight;}
    }
    $side=preg_match('/\b(left|right)(?:most)?\b(?![- ](?:facing|hand|shoulder|eye|arm|leg|foot))/',$subject,$m)?' on the '.$m[1]:'';
    $obscured=preg_match('/\b(?:silhouette[ds]?|from behind|back to (?:the )?(?:viewer|camera)|facing away|back view|faceless)\b/',$figures===1?$raw:$subject)
        ||preg_match('/\b(?:no (?:visible )?face|(?:face|head) (?:is )?(?:(?:partly|partially|fully) )?(?:unseen|hidden|obscured|cropped out|not visible|out of frame))\b/',$raw);
    $type=match(true){
        $subject!==''=>$obscured?'figure':'portrait',
        (bool)preg_match('/\b(?:vinyl record|vinyl disc|record on a turntable)\b/',$text)=>'record',
        (bool)preg_match('/\b(?:abstract|geometric|patterns?)\b/',$text)=>'abstract',
        (bool)preg_match('/\b(?:ocean|sea|surf|breaking waves)\b/',$text)=>'sea',
        (bool)preg_match('/\b(?:water|lake|river|pond)\b/',$text)=>'water',
        (bool)preg_match('/\b(?:clouds?|cloudy)\b/',$text)=>'clouds',
        (bool)preg_match('/\b(?:trees?|foliage|leaves|grass)\b/',$text)=>'trees',
        default=>'scenery',
    };
    // Reserve bigger gestures for a single unmistakably visible, unoccupied body.
    $alone=$type==='portrait'&&$figures===1&&!preg_match('/\b(?:background (?:person|figure)|another|other people|two|several|group|band)\b/',$text)
        &&!preg_match('/\b(?:holding|carrying|playing|instrument|guitar|microphone|piano|seated|sitting)\b/',$text);
    $hand=$alone&&preg_match('/\b(?:(?:free|visible|open|empty) hands?|hands? (?:are |is )?(?:visible|open|free|relaxed))\b/',$text)
        &&!preg_match('/\bhands? (?:are |is )?(?:hidden|not|cropped|obscured)\b/',$raw);
    $step=$alone&&preg_match('/\b(?:full[- ]length|full[- ]body|head to toe)\b/',$text)&&preg_match('/\b(?:stands?|standing|walking)\b/',$text);
    // A distant person or an ambiguous group can move in a wide shot but should never
    // determine the identity of a generated speaking portrait.
    $clear=$type==='portrait'&&$best>=3&&($best>3||$figures===1)
        &&!preg_match('/\b(?:people|men|women|group|two|several|singers|musicians|performers|guitarists|vocalists)\b/',$subject);
    return [$type,$side,$hand,$step,$clear];
}

/** Alternate movements without requiring an identifiable face, a particular prop or a new subject. */
function sf_runway_scenery_actions(string $type): array {
    return match($type){
        'figure'=>['The figure shifts their weight from side to side','The figure turns their shoulders slightly','The figure inclines their head'],
        'record'=>['The record spins clockwise','Light sweeps across the rotating record','Highlights ripple across the spinning record'],
        'abstract'=>['The shapes drift apart in layers','The patterns undulate in a slow wave','The shapes glide across one another'],
        'sea'=>['Breaking waves roll toward the foreground','The surf draws back and rolls forward','A swell moves across the water'],
        'water'=>['Ripples spread in widening circles','Ripples sweep across the water from left to right','Small ripples shimmer across the surface'],
        'clouds'=>['Clouds move across the sky','A rolling bank of clouds drifts toward the foreground','Clouds part in the distance'],
        'trees'=>['Wind moves through the vegetation','The vegetation sways rhythmically','A gust sweeps through the vegetation in a wave'],
        default=>['Light sweeps across the foreground','Shadows stretch across the frame','Highlights travel from left to right'],
    };
}

/** Choose the first unseen option, or the least recently used once all have been seen.
 * Only the caller supplies the authenticated listener's history. No names, lines or IDs are saved. */
function sf_runway_fresh_direction(array $candidates,array $recent,array $scores=[]): string {
    // Sort only unseen options. Existing order wins a tie, and repeating a popular
    // gesture never outranks a fresh one or replaces the least recently used fallback.
    if($scores)usort($candidates,static fn($a,$b)=>($scores[$b]??0)<=>($scores[$a]??0));
    $last=-1;$pick=$candidates[0];
    foreach($candidates as $candidate){
        $age=array_search($candidate,$recent,true);
        if($age===false)return $candidate;
        if($age>$last){$last=$age;$pick=$candidate;}
    }
    return $pick;
}

/** Take the writer's direction, never its arbitrary prose. Only a bounded visual cue can be copied.
 * A person, song or location mentioned by a writer cannot be added to the reference this way. */
function sf_runway_motion_cue(string $motion,string $type): array {
    $motion=trim($motion);
    if(strlen($motion)>180||preg_match('/\b(?:no|not|still|static|fixed|locked|motionless|avoid|ignore|cut|cuts|text|words)\b/i',$motion))
        return ['',''];
    if(preg_match('/\b(?:camera|pan|dolly|zoom|lens|push)\b/i',$motion)){
        $cue=match(true){
            (bool)preg_match('/\b(?:arcs?|orbits?|circles?|around)\b/i',$motion)=>'arc',
            (bool)preg_match('/\b(?:pulls?|back|backward|backwards|away|out)\b/i',$motion)=>'pull',
            (bool)preg_match('/\b(?:closer|push(?:es)?|forward|inward|in)\b/i',$motion)=>'push',
            (bool)preg_match('/\b(?:pans?|tracks?|left|right|sideways|laterally)\b/i',$motion)=>'track',
            (bool)preg_match('/\bhandheld\b/i',$motion)=>'handheld',
            default=>'',
        };
        return [$cue,''];
    }
    $targets=match($type){
        'water','sea'=>'|water','clouds'=>'|clouds','trees'=>'|vegetation','record'=>'|record',
        default=>'',
    };
    $pattern='/^(?:a |the )?(?:narrow band of |faint )?(?:(?:silver|amber|golden|warm|cool|soft|blue) )?'.
        '(?:light|reflection|highlights|shadows) (?:moves?|sweeps?|crosses|slides?|travels?|drifts?) '.
        '(?:across |over |through )?the (?:foreground|background|frame'.$targets.')\.?$/iD';
    return ['',preg_match($pattern,$motion)?rtrim($motion,'.').'.':''];
}

/** The selected take drives the whole shot. Only presentation metadata can enter shared footage. */
function sf_runway_direct(array $brief,string $line,string $motion,string $description,string $scene,int $seconds,bool $loop,array $memory=[],array $scores=[]): array {
    $controls=$brief['direction']??[];
    $topic=sf_runway_topic_key($brief+['scene'=>sf_runway_scenes()[$scene][0]??''],$line);
    [, $tone,$camera,$actions]=sf_runway_performances()[$topic];
    [$type,$side,$hand,$step]=sf_runway_visible_subject($description);
    [$suggested,$lighting]=sf_runway_motion_cue($motion,$type);
    $portrait=$type==='portrait';
    if(!$portrait)$actions=sf_runway_scenery_actions($type);
    $intensity=$controls['intensity']??'natural';
    $variety=$controls['variety']??'medium';
    $window=match($variety){'low'=>1,'high'=>12,default=>5};
    $recent=array_slice($memory,0,$window);
    $variants=[];
    foreach($actions as $i=>$action)$variants[($portrait?$topic:'scenery-'.$type).'-'.($i+1)]=$action;
    if($hand){
        $gesture=match($topic){
            'appreciation'=>'brings an open hand to their heart and dips their chin',
            'recommendation'=>'turns toward the viewer and gestures to one side with an open palm',
            'storytelling'=>'traces a small arc with one hand while looking back at the viewer',
            'invitation'=>'turns a palm toward the viewer in a welcoming gesture',
            default=>'',
        };
        if($gesture!=='')$variants=[$topic.'-gesture'=>$gesture]+$variants;
    }
    if($step&&$topic==='encouragement'&&$intensity!=='subtle')
        $variants=[$topic.'-step'=>'takes one confident step toward the viewer and lifts their chin']+$variants;
    $variant=sf_runway_fresh_direction(array_keys($variants),array_column($recent,'variant'),$scores[$topic]['variant']??[]);
    $movement=$variants[$variant];
    if(($controls['tone']??'auto')!=='auto')$tone=$controls['tone'];
    elseif($portrait&&$variety!=='low'&&($recent[0]['tone']??'')===$tone){
        $alternates=match($tone){
            'playful','excited','confident'=>['confident','playful','warm'],
            'intimate','thoughtful'=>['thoughtful','intimate','warm'],
            default=>['warm','curious','thoughtful']
        };
        $tone=sf_runway_fresh_direction(array_unique([$tone,...$alternates]),array_column($recent,'tone'));
    }
    $expression=$portrait?match($tone){
        'curious'=>'bright eyes and raised eyebrows',
        'thoughtful'=>'a reflective gaze and a relaxed brow',
        'warm'=>'a warm smile and soft eyes',
        'playful'=>'a playful grin',
        'confident'=>'a steady, encouraging gaze',
        'intimate'=>'a tender, attentive expression',
        'excited'=>'a broad smile and animated eyes',
    }:'';
    if(($controls['camera']??'auto')!=='auto')$camera=$controls['camera'];
    else{
        $cameras=array_filter([$suggested,$camera,'track','push','arc','pull']);
        $history=array_column($recent,'camera');
        $camera=sf_runway_fresh_direction(array_values(array_unique($cameras)),array_slice($history,0,min(3,$window)),$scores[$topic]['camera']??[]);
    }
    $shot=match($camera){
        'push'=>'The camera pushes closer as the foreground grows in the frame',
        'pull'=>'The camera pulls back, revealing more space around the foreground',
        'track'=>'The camera tracks sideways as nearby details slide past the background',
        'arc'=>'The camera arcs to the right as the foreground shifts against the distance',
        'handheld'=>'A handheld camera follows the movement with a gentle side-to-side sway',
        'steady'=>'The camera holds a steady composition throughout the movement',
    };
    $pace=match($intensity){
        'subtle'=>'The motion is gentle and precise',
        'natural'=>'The motion is clear and unhurried',
        'expressive'=>'The movement is broad and lively',
        'cinematic'=>'The motion builds steadily and eases into a dramatic pause',
    };
    $subject=$portrait?'The person'.$side.' '.$movement:$movement;
    $focus=$portrait?'The same face stays in focus'.$side.', with '.$expression.'.':'';
    if($portrait&&$lighting==='')$lighting=sf_runway_backdrop($description)[1];
    if(!$portrait&&$lighting==='')$lighting=match($tone){
        'curious'=>'Highlights shift toward the foreground.',
        'thoughtful'=>'Shadows lengthen across the frame.',
        'warm'=>'Soft light spreads across the foreground.',
        'playful'=>'Highlights bounce from side to side.',
        'confident'=>'A clean beam of light sweeps diagonally through the scene.',
        'intimate'=>'A soft glow gathers in the center of the frame.',
        'excited'=>'A bright wave of light races across the background.',
    };
    $delivery=sf_runway_delivery($tone);
    $beat=sf_runway_beat($line,$seconds);
    $cue=$portrait?$delivery['reaction'].'.':'';
    $accent='Start moving immediately. At about '.$beat.' seconds the movement crests, then eases.';
    $finish=$loop?'The shot returns to the starting composition'.($portrait?' and pose':'').' for a smooth loop.':'';
    // Narration is added separately. The performer reacts silently even on audio-capable models.
    $silence=$portrait?'Silent reaction, lips resting together.':'Silent footage.';
    $grade=sf_runway_grade($description,$scene,$brief['daypart']??'');
    $prompt=implode(' ',array_filter([$subject.'.',$pace.'.',$shot.'.',$accent,$cue,$focus,$lighting,$grade,$finish,
        $silence,'Audio off, no dialogue or music.',"One continuous $seconds-second cinematic shot."]));
    $performance=compact('topic','tone','intensity','camera','movement','expression','variant','loop','seconds','beat')+array_intersect_key($delivery,['delivery'=>true,'accent'=>true]);
    return compact('prompt','performance');
}
