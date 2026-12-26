<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/runway-compare-draft.php';

function sf_runway_model_options(array $state,array $item,int $voice,string $scope): array {
    [$key,$cinema]=sf_runway_design($state,$item,$scope);
    $settings=sf_runway_routing($state);
    $scene=$settings['autoScene'];
    $auto=$scene&&$settings['avatarId']==='';
    $wide=$scene&&!sf_runway_art_exists($state,$key,'scene');
    $close=$auto&&($wide||!sf_runway_art_exists($state,$key,'portrait'));
    $avatar=$auto||$settings['avatarId']!==''?$voice:0;
    $quote=sf_runway_quote($item['seconds']??5,$avatar,$wide?SF_RUNWAY_STILL:0,$close?SF_RUNWAY_STILL:0);
    if(!$voice)$quote=array_fill_keys(array_keys($quote),0);
    return ['quote'=>$quote,'autoReady'=>$auto&&!$close&&!empty($state['artwork'][$key]['avatar']),
        'model'=>$item['model']??(($item['kind']??'')==='avatar'?SF_RUNWAY_AVATAR:'gen4_turbo')]
        +sf_runway_art_links($state,$item['id'],$key)
        +array_intersect_key($cinema,array_flip(['scenePrompt','portraitPrompt','atmosphere']));
}

/** Each approved group is reserved completely or not at all. No user-supplied
 * price, source, script, owner, prompt or remote URL is trusted. */
function sf_runway_compare(array $user,string $id,array $body): void {
    $uid=(int)$user['id'];
    $token=$body['token']??null;
    $models=$body['models']??null;
    if(($body['confirmed']??null)!==true||!is_string($token)||!preg_match('/^[a-f0-9]{32}$/D',$token)
        ||!is_array($models)||!array_is_list($models)||!$models||count($models)>4)
        throw new SfRunwayError('Choose models and confirm the use of this image and recording.');
    $group=substr(hash('sha256','models|'.$uid.'|'.$token),0,32);
    $selected=[];
    foreach($models as $model){
        if(!is_string($model)||(!isset(SF_RUNWAY_PICTURES[$model])&&$model!==SF_RUNWAY_AVATAR)||isset($selected[$model]))
            throw new SfRunwayError('Choose each available model only once.');
        $selected[$model]=substr(hash('sha256',$group.'|'.$model),0,32);
    }
    $state=sf_runway_read();
    if(isset($state['comparisonTokens'][$group]))return;
    $scope=sf_runway_balance_scope();
    $draft=($body['draft']??false)===true;
    $speech=0;
    if($draft){
        $view=sf_runway_compare_draft($state,$user,$scope);
        if(!$view||$view['id']!==$id||($body['take']??null)!==$view['take']||($body['revision']??null)!==$view['revision'])
            throw new SfRunwayStaleTake();
        if(!($view['canRender']??true))throw new SfRunwayError($view['reason']??'Choose a current draft.');
        $parent=$state['tests'][$id];
        if(!in_array($parent['track'],array_column(sf_streaming_catalog(false)['tracks'],'id'),true))
            throw new SfRunwayError('The selected song is no longer published.');
        $speech=$view['quote']['voice'];
        $context=sf_runway_test_context($user);
        $extra=['line'=>$view['line'],'draftStamp'=>$parent['stamp']];
        if($speech){
            $take=['credits'=>sf_runway_avatar_limit(sf_runway_format($view['format'])),'seconds'=>$view['estimatedSeconds']??$view['seconds']];
            $extra['spoken']=sf_runway_spoken($uid,$context['first'],$parent['line']);
        }else{
            $file=sf_runway_base($parent).'.'.$parent['audio'];
            $take=sf_runway_take($file,$parent['audio']);
        }
    }else{
        $parent=sf_runway_catalog_owned($state,$uid,$id);
        if($parent['archived']||!sf_runway_valid($parent,sf_runway_source($parent['source'])))
            throw new SfRunwayError('Choose an active catalog entry with its published reference.');
        if(!$parent['audio'])throw new SfRunwayError('Choose a video with separate narration.');
        $take=sf_runway_take(sf_runway_catalog_dir($parent).'/audio',$parent['audio']);
        $extra=[];
    }
    $routing=sf_runway_routing($state);
    if($scope==='')throw new SfRunwayError('Enable Runway and save a developer key first.');
    $check=static function(array $state)use($selected,$uid,$id,$parent,$routing,$scope,$take,$body,$draft,$speech){
        if($draft){
            sf_runway_test_recheck($parent);
            if($state['settings']['voice']!==$parent['voice']||!sf_runway_voice_allowed($uid,$parent['voice']))
                throw new SfRunwayError('Review the selected voice before testing.');
        }
        $current=$draft?($state['tests'][$id]??null):sf_runway_catalog_owned($state,$uid,$id);
        if($current!==$parent||sf_runway_routing($state)!==$routing||sf_runway_balance_scope()!==$scope)
            throw new SfRunwayError('The source or settings changed. Refresh the comparison.');
        foreach($state['productions']??[] as $other){
            if($other['catalogOwner']===$uid&&($other['parent']??'')===$id&&!in_array($other['state'],['ready','failed'],true))
                throw new SfRunwayError('A render for this original is already running.');
        }
        $quote=sf_runway_model_options($state,$parent,$take['credits'],$scope)['quote'];
        $total=$speech;
        foreach($selected as $model=>$_){
            if(!$quote[$model])throw new SfRunwayError('Enable matching scenes or save a custom avatar ID.');
            $total+=$quote[$model];
        }
        $auto=isset($selected[SF_RUNWAY_AVATAR])&&$routing['avatarId']==='';
        if($auto||array_diff_key($selected,[SF_RUNWAY_AVATAR=>1]))$total+=$quote['scene'];
        if($auto)$total+=$quote['portrait'];
        if(($body['estimate']??0)!==$total)throw new SfRunwayError('The estimate changed. Refresh and check the credit total.');
        $count=$state['date']===gmdate('Y-m-d')?$state['today']:0;
        if(!sf_runway_room($state,$total)||$count+count($selected)>$state['settings']['daily'])
            throw new SfRunwayError('This comparison exceeds the daily render limit or local budget.');
        return [$quote,$total];
    };
    [,$total]=$check($state);
    sf_runway_trace('Remix',$group);
    if(sf_runway_refresh_balance(true)['balance']<$total)throw new SfRunwayError('Insufficient Runway credits for this comparison.');
    $copies=[];$moved=[];
    try{
        if(!$speech)foreach($selected as $model=>$_)
            $copies[$model]=$draft?sf_runway_test_audio_copy($file):sf_runway_remix_copy($parent,'audio');
        sf_runway_update(static function(&$state)use($uid,$id,$group,$selected,$check,$routing,$parent,$copies,&$moved,$take,$extra,$speech){
            if(isset($state['comparisonTokens'][$group]))return;
            [$quote,$total]=$check($state);
            $leader=null;
            $charged=0;
            foreach($selected as $model=>$jobId){
                $avatar=$model===SF_RUNWAY_AVATAR;
                $job=$extra+['id'=>$jobId,'catalogOwner'=>$uid,'parent'=>$id,'group'=>$group,'model'=>$model,
                    'kind'=>$avatar?'avatar':'cinematic','regenerate'=>$avatar?'avatar':'video',
                    'title'=>sf_clean_text(($avatar?'Avatar':SF_RUNWAY_PICTURES[$model][0]).' · '.$parent['title'],90),
                    'state'=>'queued','stage'=>$avatar?'avatar':'video','progress'=>0,'created'=>time(),'auto'=>false,'next'=>0,
                    'spent'=>0,'routing'=>$routing,'estimatedSeconds'=>(int)ceil($take['seconds'])]+
                    array_intersect_key($parent,array_flip(['actions','actionTrack','source','sha','scene','voice','prompt','line','audio','format','seconds','performance','motionVersion','cinema']));
                if($avatar){
                    $job['avatarCost']=$quote[$model];
                    $job['avatarId']=$routing['avatarId'];
                    $job['prompt']='Speaking portrait performing the selected recording.';
                }
                if($routing['autoScene']&&(!$avatar||!$routing['avatarId'])){
                    sf_runway_apply_design($job,$state,$avatar);
                    if($leader){
                        $job['waitFor']=$leader;
                        unset($job['artCosts']['scene']);
                    }else $leader=$jobId;
                }
                $voiceCost=0;
                if($speech){
                    $job['stage']='voice';
                    $job['audio']='';
                    if($jobId===reset($selected))$voiceCost=$job['speechCredits']=$speech;
                    else{
                        $job['voiceFrom']=reset($selected);
                        unset($job['spoken']);
                    }
                }else{
                    $dest=sf_runway_base($job).'.'.$job['audio'];
                    if(file_exists($dest)||!rename($copies[$model],$dest))throw new SfRunwayError('Unable to keep the comparison audio.');
                    $moved[]=$dest;
                }
                $charged+=$job['target']=$quote[$model]+$voiceCost+array_sum($job['artCosts']??[]);
                $job['reservation']=sf_runway_reserve($state,$job['target'])+['speech'=>$voiceCost];
                $state['productions'][$jobId]=$job;
            }
            if($charged!==$total)throw new SfRunwayError('The artwork changed. Refresh the estimate.');
            $state['comparisonTokens'][$group]=time();
        });
        $moved=[];
    }finally{foreach(array_merge($moved,$copies) as $path)if(is_file($path))@unlink($path);}
    sf_runway_log('budget','ok','The model comparison is queued. All takes use the same private recording.');
}
