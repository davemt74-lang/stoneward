<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** Translate a public banner description into a small, reusable palette. Only fixed visual
 * cues enter the image prompts, never the description, listener, lyrics or writer's prose. */
function sf_runway_grade(string $description,string $scene,string $daypart): string {
    $visible=preg_replace('/\b(?:no|without|lacks?|absent|not)\b[^.,;]*/i','',$description);
    $mono=preg_match('/\b(?:monochrome|gr[ae]yscale|black[- ](?:and|&)[- ]white)\b/i',$visible);
    $color=match(true){
        $mono&&preg_match('/\b(?:red|crimson|scarlet)\b/i',$visible)=>'monochrome with selective red accents',
        (bool)$mono=>'rich monochrome',
        (bool)preg_match('/\b(?:sepia|amber|golden|sunset|sunrise)\b/i',$visible)=>'amber highlights and muted earth tones',
        (bool)preg_match('/\b(?:blue|cool|cyan|steel)\b/i',$visible)=>'cool shadows and silver highlights',
        default=>'the original color palette',
    };
    $light=match($daypart){
        'morning'=>'soft dawn light',
        'afternoon'=>'diffused daylight',
        'evening'=>'low evening light',
        'night'=>'low-key night lighting',
        default=>'the original light direction',
    };
    $texture=match($scene){
        'acoustic'=>'soft contrast and fine film grain',
        'bright'=>'luminous midtones and soft halation',
        'electric'=>'high contrast and a narrow rim light',
        'reflective'=>'deep shadows and a gentle falloff',
        default=>'natural contrast and fine grain',
    };
    return ucfirst($color).', '.$light.', '.$texture.'.';
}

/**
 * Give the wide frame and the animated shot the same depth cue. Animate only an
 * identified background layer so a portrait retains one readable performance.
 */
function sf_runway_backdrop(string $description): array {
    $visible=preg_replace('/\b(?:no|without|lacks?|absent|not)\b[^.,;]*/i','',$description);
    return match(true){
        (bool)preg_match('/\b(?:mountains?|hills?|ridges?|peaks?)\b/i',$visible)=>
            ['Layer the ridgelines in atmospheric haze.','Haze drifts across the distant ridges.'],
        (bool)preg_match('/\b(?:ocean|sea|lake|river|water|waves?)\b/i',$visible)=>
            ['Carry reflections into the distance across the water.','The reflections ripple in the distance.'],
        (bool)preg_match('/\b(?:stage|spotlights?|concert|theat(?:er|re))\b/i',$visible)=>
            ['Let the stage lights fall softly out of focus.','Soft stage lights sweep across the backdrop.'],
        (bool)preg_match('/\b(?:forest|trees?|foliage)\b/i',$visible)=>
            ['Separate the near foliage from the distant tree line.','Wind passes through the nearby leaves.'],
        (bool)preg_match('/\b(?:clouds?|cloudy)\b/i',$visible)=>
            ['Layer the sky above the distant horizon.','Cloud shadows travel across the background.'],
        default=>['Separate the foreground from the distant backdrop.',''],
    };
}

/** Use the same lighting, lens treatment and environment in both render passes.
 * The cache key covers exactly the public source image and the resulting directions. */
function sf_runway_atmosphere(array $job,array $brief=[]): array {
    $description=$job['analysis']['description']??$brief['banner_description']??'';
    $performance=$job['performance']??[];
    $topic=$performance['topic']??$brief['direction']['topic']??'';
    $tone=$performance['tone']??$brief['direction']['tone']??'auto';
    if($tone==='auto')$tone=sf_runway_performances()[$topic][1]??'warm';
    $mood=match($tone){
        'curious'=>'an expectant pause',
        'thoughtful'=>'a quiet, reflective mood',
        'playful'=>'a hint of mischief',
        'confident'=>'a poised, determined mood',
        'intimate'=>'a moment of quiet intimacy',
        'excited'=>'bright, restless energy',
        default=>'an easy, welcoming mood',
    };
    [$depth]=sf_runway_backdrop($description);
    $grade=sf_runway_grade($description,$job['scene']??'',$brief['daypart']??$job['planning']['daypart']??'');
    $atmosphere=$grade.' '.$depth.' Capture '.$mood.'.';
    [$type,$side]=sf_runway_visible_subject($description);
    $subject=$type==='portrait'?'Keep the same foreground artist'.$side.', preserving the face, hair, age, clothes and pose. ':
        'Retain all visible subjects exactly as framed and preserve their orientation. ';
    $scenePrompt='Create a wide cinematic film still from @artist. '.$subject.
        'Reveal more of the location around the original composition. Retain the horizon, distinctive details and light direction. '.
        'Natural depth, room to move, clean frame without lettering. '.$atmosphere;
    $portraitPrompt='One natural chest-up portrait of the foreground artist'.$side.' from @artist, in the exact setting of @scene. '.
        'Preserve the face, age, hair, skin texture and clothes. Match the backdrop, key light, shadows and grade of @scene. '.
        'Center the single artist facing the lens at eye level. Show the full head and shoulders, sharp eyes, relaxed closed lips and an unobstructed face. '.
        'Soft background focus, clean frame. '.$atmosphere;
    $key=hash('sha256',implode("\n",[$job['sha']??'',$scenePrompt,$portraitPrompt]));
    return compact('scenePrompt','portraitPrompt','atmosphere','key');
}
