<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** Only active listening sessions have a film. A transition stays in the same
 * location as its opening, even though the next chapter is already cued. */
function sf_runway_film(array $state,array $play,array $source,?string $parent): array {
    $row=sf_runway_session_read($state,sf_runway_memory_key($play));
    $s=$row['active']??null;
    if(!$s)return [];
    $previous=$s['previous']??[];
    if($parent){
        $opening=$state['jobs'][$parent]??[];
        if(($opening['sessionKey']??'')!==$s['id'])return [];
        $chapter=$opening['chapter'];
        $previous=$opening;
    }else $chapter=$s['chapter'];
    $theme=$s['theme'];
    $scene=sf_runway_storyboard($theme)[$chapter-1];
    $scene['cut']=(bool)$parent;
    if($parent){
        $scene['camera']=$scene['camera']==='push'?'arc':'push';
        $scene['action']='Stay in this location. Move closer as the artist turns back to the viewer for a final invitation.';
        $scene['prompt']=$scene['wardrobe'].' '.$scene['motif'].' '.$scene['light'].'. '.$scene['action'];
    }
    if(($previous['sha']??null)===$source['sha']&&($parent||($previous['chapter']??0)===$chapter-1)){
        $scene['priorCamera']=$previous['performance']['camera']??$previous['camera']??'';
        $scene['priorLight']=$previous['film']['light']??$previous['light']??'';
        $prior=empty($previous['experience'])?($previous['artKey']??null):null;
        if($prior&&sf_runway_art_exists($state,$prior,'scene')&&
            ($state['artwork'][$prior]['scope']??null)===sf_runway_balance_scope())$scene['priorArt']=$prior;
    }
    $scene['key']=hash('sha256',implode('|',['continuity-v1',$theme,$chapter,$parent?'cut':'opening',
        $source['sha'],$scene['prompt'],(int)($state['quality']['autoScene']??false)]));
    return ['sessionKey'=>$s['id'],'sessionTheme'=>$theme,'chapter'=>$chapter,'film'=>$scene];
}

/** The visual cache and the reference pipeline share no speech or private dialog. */
function sf_runway_film_still(array $job,array $film,string $description): array {
    $identity=$film['wardrobe'];
    $light=$film['light'];
    [$type,$side]=sf_runway_visible_subject($description);
    $artist=$type==='portrait';
    $continuation=isset($film['priorArt'])?' Match the geography and fixtures of @previous. Use @artist as the identity reference.':'';
    $subject=$artist?'The same foreground musician'.$side.'. '.$identity:
        'Keep the original subject and framing. Preserve the landscape without adding a performer.';
    $frame=match($film['chapter']){
        1=>'A wide view from a mountain ridge over a valley. A lantern marks a path.',
        2=>'A path leading from that ridge to a wooden cabin. The lantern illuminates the path.',
        3=>'The sheltered cabin porch, a chair beside a low fire. The lantern rests near the chair.',
        default=>'The same chair and porch. A slim rim of starlight behind the dying fire.'
    };
    $setting=$frame.' '.$film['motif'].' '.$light.'. Retain the reference color treatment, texture and film grain.';
    $scenePrompt='Compose a widescreen cinematic still from @artist. '.$subject.' '.$setting.$continuation.
        ' Natural photographic detail. Keep the subject on the right with negative space on the left, no type.';
    $portraitPrompt='One chest-up portrait of the same artist from @artist against the exact background in @scene. '.
        $identity.' '.$light.'. Match the lighting, texture and color of @scene. Relaxed lips, unobstructed eyes, full head and shoulders, direct gaze.';
    $atmosphere=$setting;
    $key=hash('sha256',implode("\n",[$job['sha'],$scenePrompt,$portraitPrompt,$film['priorArt']??'']));
    return compact('scenePrompt','portraitPrompt','atmosphere','key');
}

function sf_runway_film_direct(array $direct,array $film,array $brief,string $description,int $seconds,bool $loop): array {
    $p=$direct['performance'];
    [$type,$side]=sf_runway_visible_subject($description);
    $person=$type==='portrait';
    $art=!empty($brief['makeScene']);
    $movement=$person&&$art?$film['action']:($person?'The person'.$side.' '.$p['movement'].'.':$p['movement'].'.');
    $camera=$p['camera'];
    $shot=match($camera){
        'push'=>'The camera pushes in toward the foreground.',
        'arc'=>'The camera curves around the main subject.',
        'pull'=>'The camera pulls back to a wider view.',
        'track'=>'The camera tracks slowly to the right.',
        'handheld'=>'The camera follows with a subtle handheld sway.',
        default=>'The camera holds steady.'
    };
    if(($brief['direction']['camera']??'auto')!=='auto')$movement=$person?'The person'.$side.' '.$p['movement'].'.':$p['movement'].'.';
    $light=empty($film['priorLight'])?$film['light'].'.':
        'Carry the earlier lighting ('.$film['priorLight'].') into this shot. '.$film['light'].'.';
    $identity=$person?$film['wardrobe'].' The artist reacts silently, lips closed, '.$p['expression'].'.':
        'Keep the original subject. Preserve the unoccupied background.';
    $pace=match($p['intensity']){'subtle'=>'gentle','expressive'=>'expressive','cinematic'=>'dramatic',default=>'natural'};
    $prompt=implode(' ',array_filter([$movement,$shot,$light,$identity,
        'Immediate '.$pace.' motion with a visible change by second '.$p['beat'].'.',
        $loop?'Finish in the opening pose and framing.':'',
        "One continuous $seconds-second cinematic shot. Silent footage, no speech, music or text."]));
    return ['prompt'=>$prompt,'performance'=>['movement'=>$movement]+$p];
}

/** Re-evaluate the public information for the live recording immediately before
 * writing. A withdrawn marker or a changed master never becomes new narration. */
function sf_runway_journey_brief(array &$brief,array &$context,array $state,array $play,string $trackId,array $tracks): void {
    $tracks=$tracks?:array_column(sf_streaming_catalog(false)['tracks'],null,'id');
    if(!isset($tracks[$trackId]))return;
    $facts=sf_runway_knowledge($tracks[$trackId]);
    $note=$facts['story'];
    foreach($facts['details'] as $key=>$text){
        if($text!==$facts['story'])$note.=' '.ucfirst($key).' — '.$text.'.';
    }
    if(trim($note)!=='')$context['song_note']=sf_clean_text(trim($note),900);
    $row=sf_runway_session_read($state,sf_runway_memory_key($play));
    $followup=sf_runway_journey_followup($row,$trackId,$facts);
    if($followup&&!isset($brief['transition']))$context['listening_question']=$followup;
    if(isset($brief['sessionTheme'])){
        [$name,$focus]=SF_RUNWAY_SESSIONS[$brief['sessionTheme']];
        $context['listening_session']=$name.'. '.$focus;
        if(!isset($brief['transition'])&&$brief['direction']['topic']==='auto'){
            $brief['direction']['topic']=match($brief['sessionTheme']){
                'stories'=>!empty($context['song_note'])?'storytelling':'question',
                'rediscover'=>!empty($brief['replay'])?'returning':'invitation',
                'lyrics'=>'question',default=>'auto'
            };
        }
    }
    if(!empty($row['returned'])&&!isset($brief['transition']))$context['returning_listener']=true;
    // Use a different question family after enough evidence, within automatic direction only.
    if(empty($play['play_id'])||isset($brief['transition'])||$brief['direction']['topic']!=='auto')return;
    if(!($state['quality']['adaptive']??true)||!($state['quality']['interactions']??true))return;
    // Keep roughly one in four plays in rotation, even after the history window fills.
    if(hexdec(substr(hash('sha256',(string)$play['play_id']),0,2))%4===0)return;
    $recent=array_slice($state['insights']??[],-50);
    $groups=[];
    foreach($recent as $r){
        if(!in_array($r['outcome']??'',['skipped','completed'],true)||!empty($r['bridge']))continue;
        $topic=$r['topic'];
        $groups[$topic]??=[0,0];
        ++$groups[$topic][0];
        if(!empty($r['answered']))++$groups[$topic][1];
    }
    $best=0;
    foreach($groups as $topic=>[$n,$answers]){
        if($n<5||!isset(sf_runway_performances()[$topic])||!in_array($topic,['question','invitation','appreciation','discovery'],true))continue;
        $rate=$answers/($n+4);
        if($rate>.25&&$rate>$best){
            $brief['direction']['topic']=$topic;
            $best=$rate;
        }
    }
}
