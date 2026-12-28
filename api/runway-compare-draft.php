<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/runway-admin-test.php';

/** Describe the current account's reviewed draft without exporting the
 * privacy stamp, playback history or any other account's tests. */
function sf_runway_compare_draft(array $state,array $user,string $scope): ?array {
    try{
        $context=sf_runway_test_context($user);
        foreach($state['tests']??[] as $test){
            if(!sf_runway_test_valid($test,$context)||!in_array($test['state'],['draft','ready'],true))continue;
            $view=sf_runway_test_view($test,$context);
            $voice=empty($test['audio'])?$view['voiceCost']:0;
            $avatar=$voice?sf_runway_avatar_limit(sf_runway_format($view['format'])):
                sf_runway_take(sf_runway_base($test).'.'.$test['audio'],$test['audio'])['credits'];
            $view+=sf_runway_model_options($state,$test,$avatar,$scope);
            $view['quote']['voice']=$voice;
            $view['take']=$test['take']??0;
            if(!sf_runway_valid($test,sf_runway_source($test['source']))||$state['settings']['voice']!==$test['voice']){
                $view['canRender']=false;
                $view['reason']='The banner or voice changed. Refresh your test.';
            }
            return $view;
        }
    }catch(SfRunwayError){}
    return null;
}

function sf_runway_test_audio_copy(string $path): string {
    $copy=SF_RUNWAY_DIR.'/.compare-'.bin2hex(random_bytes(16));
    if(!is_file($path)||is_link($path)||!filesize($path)||!@copy($path,$copy)||filesize($path)!==filesize($copy)){
        @unlink($copy);
        throw new SfRunwayError('The shared recording could not be copied.');
    }
    return $copy;
}

/** A single paid narration per batch. Dependents hold their own copies
 * before rendering. A rejected voice cannot trigger any picture request. */
function sf_runway_attach_take(array &$job,string $ext): void {
    $job['audio']=$ext;
    if(isset($job['avatarCost'])){
        $take=sf_runway_take(sf_runway_base($job).'.'.$ext,$ext);
        if($take['credits']>$job['avatarCost'])throw new SfRunwayError('Speech exceeds the speaking portrait allowance.');
        $job['target']-=$job['avatarCost']-$take['credits'];
        $job['avatarCost']=$take['credits'];
        $job['estimatedSeconds']=(int)ceil($take['seconds']);
    }
    $job['stage']=isset($job['avatarCost'])?'avatar':'video';
    $job['state']='queued';
    $job['progress']=4;
    $job['next']=0;
    unset($job['spoken']);
}

function sf_runway_shared_voice(array &$job): void {
    $leader=sf_runway_read()['productions'][$job['voiceFrom']]??null;
    if(!$leader||$leader['group']!==$job['group']||$leader['catalogOwner']!==$job['catalogOwner'])
        throw new SfRunwayRejected('The original recording is no longer available.');
    $ext=$leader['analysisExt']??$leader['audio']??'';
    if(!$ext){
        if(in_array($leader['state'],['failed','ready'],true))throw new SfRunwayRejected('The shared narration failed. No video was submitted.');
        sf_runway_art_wait($job);
        return;
    }
    if(!in_array($ext,['mp3','wav'],true))throw new SfRunwayRejected('Recording unavailable.');
    $copy=sf_runway_test_audio_copy(sf_runway_base($leader).'.'.$ext);
    if(!rename($copy,sf_runway_base($job).'.'.$ext)){
        @unlink($copy);
        throw new SfRunwayRejected('Could not keep the shared narration.');
    }
    sf_runway_attach_take($job,$ext);
    sf_runway_save_job($job);
}
