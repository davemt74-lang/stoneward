<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** Rehearsal-only catalog. All artist information below is explicitly labeled fictional.
 * Runtime and saved listener histories are never consulted. */
function sf_simulator_examples(): array {
    $tracks=$knowledge=[];
    $samples=[
        ['Line In The Water','Acoustic Demos',['acoustic','folk'],['warm','reflective'],
            'In this example the first verse began as a postcard that never got mailed.',
            'One take beside a window, with a single microphone.',27,'A second voice joins the first line.','Did the second voice change who you thought was speaking?'],
        ['Lowest Line Of Reason','Acoustic Demos',['acoustic','folk'],['quiet','night'],
            'The example narrator changes their mind halfway through the story.',
            'The quieter vocal take was chosen for the last verse.',48,'A pause before the returning guitar.','What changed when the guitar came back?'],
        ['Porch Light','High Desert',['indie','rock'],['energetic','bright'],
            'This fictional scene imagines the moment a traveler recognizes home.',
            'The beat falls away so the last word hangs in the air.',65,'The rhythm drops out.','Did you still feel the beat in the silence?'],
        ['Night Train','High Desert',['electric','rock'],['late','driving'],
            'In this fictional song two voices tell opposite sides of the same trip.',
            'The last chord echoes the opening one.',92,'The opening chord returns.','Did you hear the beginning differently this time?']
    ];
    foreach($samples as $i=>[$title,$release,$genres,$moods,$story,$production,$seconds,$label,$question]){
        $id='demo-'.($i+1);
        $tracks[]=compact('id','title','release','genres','moods')+['duration'=>160+$i*14,'releaseId'=>'demo-'.intdiv($i,2),'artwork'=>'','date'=>''];
        $knowledge[$id]=['story'=>$story,'details'=>compact('production'),'moments'=>[compact('seconds','label','question')]];
    }
    return [$tracks,$knowledge];
}

/** Compact outcomes are validated and recomputed using the same anonymous
 * rollup as live deliveries. No free text or provider identifiers are accepted. */
function sf_simulator_activity(array $body,array $catalog,array $state): array {
    $history=$body['history']??[];
    if(!is_array($history)||!array_is_list($history)||count($history)>12)
        throw new SfRunwayError('Reset the rehearsal history.');
    $rows=$heard=$rotation=[];
    $directions=sf_runway_direction_options();
    $model=sf_runway_routing($state)['activeModels'][0];
    $voice=$state['settings']['voice'];
    if(!preg_match('/^[a-zA-Z ]{1,32}$/D',$voice))$voice='Custom voice';
    foreach($history as $entry){
        if(!is_array($entry)||!array_is_list($entry)||!in_array(count($entry),[13,14],true))
            throw new SfRunwayError('Invalid rehearsal event.');
        [$id,$kind,$turns,$choice,$question,$recommended,$accepted,$returned,$seconds,$cost,$chapter,$story,$jump]=$entry;
        if(!is_string($id)||!isset($catalog[$id])||!in_array($kind,['skipped','answered','completed','passed'],true)
            ||!is_int($turns)||$turns<0||$turns>SF_RUNWAY_TURNS
            ||!is_string($choice)||($choice!==''&&!isset(SF_RUNWAY_DIALOGUE_CUES[$choice]))
            ||!is_string($question)||!in_array($question,['question','storytelling','discovery','continue','saved'],true)
            ||!is_bool($recommended)||!is_bool($accepted)||!is_bool($returned)
            ||!is_int($seconds)||$seconds<0||$seconds>86400||!is_int($cost)||$cost<0||$cost>10000
            ||!is_bool($story)||!is_bool($jump)||!is_int($chapter)||$chapter<1||$chapter>4)
            throw new SfRunwayError('Invalid rehearsal outcome.');
        $heard[]=$id;
        if($kind==='passed')continue;
        $marks=[];
        if(count($entry)===14){
            $marks=$entry[13];
            if(!is_array($marks)||count($marks)!==4||!is_string($marks['variant']??null)
                ||!preg_match('/^([a-z]+)-(?:[1-9]|gesture|step)$/D',$marks['variant'],$match)
                ||!isset($directions['topic'][$match[1]])
                ||!is_string($marks['tone']??null)||!isset($directions['tone'][$marks['tone']])
                ||!is_string($marks['camera']??null)||!isset($directions['camera'][$marks['camera']])
                ||!in_array($marks['opening']??'',SF_RUNWAY_OPENING_TYPES,true))
                throw new SfRunwayError('Choose an available rehearsal take.');
            array_unshift($rotation,$marks);
            $marks['gesture']=sf_runway_gesture_label($marks['variant']);
        }
        $rows[]=$marks+[
            'recommendation'=>$recommended?'Suggested song':'',
            'topic'=>$question,'camera'=>sf_runway_storyboard()[$chapter-1]['camera'],
            'question'=>['question'=>'Lyrics or melody','storytelling'=>'Song story','discovery'=>'Up next',
                'continue'=>'Follow listener memory','saved'=>'Saved opening'][$question],
            'line'=>$question.'|'.$choice,'choice'=>SF_RUNWAY_DIALOGUE_CUES[$choice][1]??'',
            'outcome'=>$kind==='skipped'?'skipped':'completed','answered'=>$kind==='answered',
            'afterSeconds'=>$seconds,'afterSkipped'=>$seconds<30,'ignored'=>false,
            'credits'=>$cost,
        ]+compact('model','voice','turns','recommended','accepted','returned','cost','story','jump');
    }
    // An intentionally repetitive example lets a new account inspect warnings
    // without waiting for low engagement, or generating a series of real videos.
    $example=array_fill(0,19,['model'=>$model,'voice'=>$voice,'topic'=>'question','camera'=>'wide',
        'question'=>'question','line'=>'question','choice'=>'','turns'=>0,'outcome'=>'skipped',
        'answered'=>false,'recommended'=>true,'accepted'=>false,'returned'=>false,'ignored'=>true,
        'afterSeconds'=>4,'afterSkipped'=>true,'credits'=>100,'cost'=>100]);
    for($i=0;$i<3;$i++){
        $example[]=['answered'=>true,'turns'=>3,'outcome'=>'completed','afterSeconds'=>0]+$example[0];
        $example[]=['accepted'=>true,'question'=>'Next song']+$example[0];
    }
    return [$heard,sf_runway_insights($rows),sf_runway_insights($example),$rotation];
}

function sf_simulator_options(array $body,array $tracks,array $state,array $spec,array $samples): array {
    $catalog=array_column($tracks,null,'id');
    $theme=$body['theme']??'';
    $themes=sf_runway_journey_themes($tracks);
    $chapter=$body['chapter']??1;
    $mode=$body['mode']??'normal';
    $queue=$body['queue']??'';
    $intent=$body['intent']??'';
    $visited=$body['visited']??false;
    foreach(['demo','remember','visited','continuity','storySeen'] as $key){
        if(array_key_exists($key,$body)&&!is_bool($body[$key]))throw new SfRunwayError('Review the rehearsal settings.');
    }
    if(!is_string($theme)||($theme!==''&&!in_array($theme,array_column($themes,'id'),true))
        ||!is_int($chapter)||$chapter<1||$chapter>4||!is_string($queue)||($queue!==''&&!isset($catalog[$queue]))
        ||!in_array($mode,['normal','reuse','blocked'],true)||!in_array($intent,['','story','song'],true))
        throw new SfRunwayError('Choose an available scene, session and song.');
    [$heard,$insights,$warningDemo,$rotation]=sf_simulator_activity($body,$catalog,$state);
    $remember=$body['remember']??true;
    $options=['cost'=>sf_runway_listener_cost($state,$spec),'voiceCost'=>$spec['voiceCost'],
        'continuity'=>$body['continuity']??true,'allowed'=>$mode!=='blocked','reuse'=>$mode==='reuse',
        'ready'=>false,'intent'=>'opening','followup'=>''];
    $options['reuseOnly']=($state['direction']['sourcing']??'auto')==='reuse';
    if($samples)$options['knowledge']=$samples;
    return compact('theme','themes','chapter','queue','mode','intent','options','heard','insights','warningDemo','remember','visited','rotation');
}
