<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** Same scoring and direction functions as a real delivery, with ephemeral inputs only. */
function sf_simulator_lab(mixed $input,array $state,array $session,array $quality,bool $remember): array {
    $defaults=['pace'=>'normal','audience'=>'session','playback'=>'completed','take'=>0];
    if(!is_array($input)||array_diff_key($input,$defaults))throw new SfRunwayError('Reset the rehearsal controls.');
    $controls=$input+$defaults;
    ['pace'=>$pace,'audience'=>$audience,'playback'=>$playback,'take'=>$take]=$controls;
    if(!in_array($pace,['normal','rapid','abandoned'],true)||!in_array($audience,['session','detail','choice'],true)
        ||!in_array($playback,['completed','blocked','recovered','skipped','choice','failed'],true)
        ||!is_int($take)||$take<0||$take>12)throw new SfRunwayError('Choose an available rehearsal scenario.');
    $signals=match($pace){
        'rapid'=>sf_runway_pace_event(sf_runway_pace_event([],'first',6,false,970),'second',8,false,1000),
        'abandoned'=>sf_runway_pace_event([],'suggestion',21,true,1000),
        default=>[]
    };
    $adaptive=$quality['adaptive']&&$quality['interactions']&&$remember;
    $spacing=$adaptive?sf_runway_pace_reason($signals,1000):'';
    $lines=[
        'detail'=>'did you hear the rhythm change under the voice?',
        'choice'=>'would you go acoustic next or turn it up?',
        'open'=>'what caught your ear first, the lyrics or the melody?',
        'image'=>'imagine the ending again. Which sound would you keep?'
    ];
    $sample=[];
    if($audience!=='session'){
        foreach(['detail','choice'] as $key){
            for($i=0;$i<8;$i++){
                $hit=$i<($audience===$key?7:2);
                $line=$lines[$key];
                $sample[]=sf_runway_opening_marks($line)+[
                    'question'=>sf_runway_question_label(['line'=>$line]),
                    'outcome'=>$hit?'completed':'skipped','answered'=>$hit,'turns'=>(int)$hit,
                    'recommended'=>true,'accepted'=>$hit,'afterSeconds'=>$hit?66:9,'afterSkipped'=>!$hit,
                    'gesture'=>$key==='detail'?'Lean closer':'Open palm','camera'=>$key==='detail'?'push':'arc',
                    'voice'=>$i%2?'Voice A':'Voice B','recommendation'=>$key==='detail'?'Listening moment':'Preference match'
                ];
            }
        }
    }
    $stats=$sample?sf_runway_insights($sample):$session;
    $scores=sf_runway_opening_scores($stats);
    $memory=$takes=[];
    $direction=sf_runway_preferences($state['direction']??[]);
    $brief=['direction'=>$direction,'suggestedTopic'=>'question'];
    for($i=0;$i<=$take;++$i){
        $recent=array_slice($memory,0,match($direction['variety']){'low'=>1,'high'=>12,default=>5});
        $line=sf_runway_rotate_lines(array_values($lines),$recent,$scores)[0];
        $shot=sf_runway_direct($brief,$line,'','A person facing the camera with both hands visible.','',5,false,$memory);
        $performance=$shot['performance'];
        $marks=sf_runway_opening_marks($line)+['question'=>sf_runway_question_label(['line'=>$line])];
        array_unshift($memory,$marks+$performance);
        $takes[]=compact('line')+['opening'=>$marks['opening']]+array_intersect_key($performance,array_flip(['movement','tone','camera','variant']));
    }
    $trace=sf_runway_playback_example($playback);
    return compact('controls','spacing','adaptive','trace','stats')+['takes'=>array_reverse(array_slice($takes,-3))];
}
