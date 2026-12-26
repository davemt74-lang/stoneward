<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

const SF_VIDEO_INTERVALS=['intelligent','1','2','3','4','5'];

// Only an explicit admin opt-out permits an artist-funded automatic render.
function sf_video_sponsored_only(array $state): bool {
    return ($state['sponsoredOnly']??true)!==false;
}

function sf_video_interval(array $state): string {
    $value=$state['videoInterval']??null;
    return in_array($value,SF_VIDEO_INTERVALS,true)?$value:'intelligent';
}

function sf_video_due(array $state,array $play): bool {
    $every=(int)sf_video_interval($state);
    return $every<=1||($state['videoCounts'][sf_runway_memory_key($play)]??0)===$every-1;
}

// Count only newly accepted main-player completions. A fixed interval of N
// starts work DURING song N, leaving time to finish before the music ends.
function sf_video_count_completion(array &$state,string $key): void {
    $every=(int)sf_video_interval($state);
    if($every<=1||$state['settings']['mode']!=='auto'||($state['storySettings'][$key]['frequency']??'auto')==='off')return;
    $count=($state['videoCounts'][$key]??0)+1;
    if($count>=$every)unset($state['videoCounts'][$key]);
    else $state['videoCounts'][$key]=$count;
}

/** Estimate wall time end-to-end (including provider queues and poll delays).
 * Fewer than three comparable successes keeps the existing halfway behavior. */
function sf_director_forecast(array $state,int $duration,string $model,?int $example=null): array {
    $duration=max(1,$duration);
    $samples=[];
    foreach($state['productionTimes']??[] as $r){
        if($r['model']===$model&&$r['at']>=time()-30*86400&&$r['seconds']>0&&$r['seconds']<=900)$samples[]=$r['seconds'];
    }
    sort($samples);
    $count=count($samples);
    $estimate=$example??($count>=3?$samples[(int)ceil($count*.8)-1]:null);
    $buffer=20;
    $half=$duration*.5;
    $adaptive=$estimate!==null&&$duration>=60;
    $start=$adaptive?max(30,min(floor($duration*.85),$duration-$estimate-$buffer)):$half;
    $minimum=round($start*.9,2);
    $slack=$estimate!==null?round($duration-$start-$estimate,1):null;
    return compact('start','minimum','duration','estimate','buffer','slack','adaptive','count','model');
}

function sf_director_clock(array $state,array $play,int $duration): array {
    $format=sf_runway_format(sf_runway_listening_format($state,$play));
    [$model]=sf_runway_pick_model($state,$format);
    $cfg=sf_story_settings($state,$play);
    if(!in_array(sf_runway_routing($state)['mode'],['auto','cinematic'],true))$model=SF_RUNWAY_AVATAR;
    return ['enabled'=>$cfg['frequency']!=='off']+sf_director_forecast($state,$duration,$model);
}

/** Only store server-derived timing, and only when this play needs a custom
 * trigger. Forecast changes during playback must not move a scheduled start. */
function sf_director_schedule(int $uid,string $id,string $token): ?array {
    if(!$uid||!is_file(SF_RUNWAY_DIR.'/index.json'))return null;
    $play=sf_runway_play($id,$uid,$token);
    if(!$play||$play['state']!=='playing')return null;
    $q=sf_db()->prepare('SELECT duration_seconds FROM listening_events WHERE play_id=? AND duration_seconds>0 ORDER BY id LIMIT 1');
    $q->execute([$id]);
    $duration=(int)$q->fetchColumn();
    if($duration<=0)return null;
    $state=sf_runway_read();
    // No adaptive timing write on intermediate songs. The ordinary midpoint
    // receipt still picks up interval changes made while the song is playing.
    if(!sf_video_due($state,$play))return null;
    $schedule=sf_director_clock($state,$play,$duration);
    if($schedule['adaptive']&&$schedule['enabled']){
        $schedule=sf_runway_update(static function(&$state)use($schedule,$id){
            if(isset($state['schedules'][$id]))return $state['schedules'][$id];
            foreach($state['schedules']??[] as $key=>$row)if($row['until']<time())unset($state['schedules'][$key]);
            $state['schedules'][$id]=['until'=>time()+86400]+$schedule;
            $state['schedules']=array_slice($state['schedules'],-2000,null,true);
            return $schedule;
        });
    }
    return array_intersect_key($schedule,array_flip(['start','minimum','enabled']));
}

function sf_director_window(array $state,array $play,int $duration): array {
    $f=$state['schedules'][$play['play_id']]??null;
    if($f&&$f['duration']===$duration&&$f['until']>time())return $f;
    // Clients already playing before the update can still request at halfway.
    $f=sf_director_clock($state,$play,$duration);
    if($f['adaptive']){
        $f['start']=$duration*.5;
        $f['minimum']=$duration*.45;
        $f['adaptive']=false;
    }
    return $f;
}

function sf_director_step(array &$state,array &$job,array $stored): void {
    if(empty($job['forecast']))return;
    $now=microtime(true);
    $stage=$stored['stage'];
    if($stage==='video'&&isset($stored['artKey'])&&empty($stored['artDone']))$stage='image';
    $delta=max(0,$now-($stored['clockAt']??$stored['created']));
    $job['clockAt']=$now;
    $job['elapsed'][$stage]=round(($stored['elapsed'][$stage]??0)+$delta,2);
    if($job['state']!=='ready'||!empty($job['reuse']))return;
    $seconds=max(1,(int)ceil(array_sum($job['elapsed'])));
    $f=$job['forecast'];
    $model=$job['model']??$job['pictureModel'];
    $elapsed=$job['elapsed'];
    arsort($elapsed);
    $ref=substr(hash('sha256','runway-debug:'.$job['id']),0,8);
    $state['productionTimes'][$ref]=compact('ref','seconds','model','elapsed')+[
        'at'=>time(),'bottleneck'=>array_key_first($elapsed),'start'=>$f['start'],'duration'=>$f['duration'],
        'estimate'=>$f['estimate'],'remaining'=>$f['remaining'],'onTime'=>!empty($job['songEnded'])?false:null];
    $state['productionTimes']=array_slice($state['productionTimes'],-160,null,true);
}

function sf_director_finish(string $id): void {
    $key=substr(hash('sha256','runway-debug:'.$id),0,8);
    $state=sf_runway_read();
    $job=$state['jobs'][$id]??[];
    if(empty($job['forecast'])||isset($job['songEnded']))return;
    sf_runway_update(static function(&$state)use($id,$key){
        if(!isset($state['jobs'][$id])||isset($state['jobs'][$id]['songEnded']))return;
        $state['jobs'][$id]['songEnded']=true;
        if(isset($state['productionTimes'][$key]))$state['productionTimes'][$key]['onTime']=true;
    });
}

function sf_director_spacing(array &$state,array $play): string {
    $settings=sf_story_settings($state,$play);
    if($settings['frequency']==='off')return 'The listener requested uninterrupted music.';
    $key=sf_runway_memory_key($play);
    $memory=$state['stories'][$key]??[];
    if($settings['frequency']==='less'&&!isset($memory['last'])){
        $delivery=sf_runway_session_read($state,$key)['delivery']['job']??'';
        if($delivery!=='')$memory['last']=$delivery;
    }
    if(($settings['frequency']==='less'||($memory['lastChoice']??'')==='later')&&isset($memory['last'])){
        if(!isset($state['storyBreaks'][$key])||$state['storyBreaks'][$key]['last']!==$memory['last'])
            $state['storyBreaks'][$key]=['last'=>$memory['last'],'plays'=>[]];
        $break=&$state['storyBreaks'][$key]['plays'];
        if(count($break)<2||isset($break[$play['play_id']])){
            $break[$play['play_id']]=true;
            return 'Respecting the listener’s music break.';
        }
    }
    if(sf_video_interval($state)!=='intelligent')
        return sf_video_due($state,$play)?'':'Waiting for the next song in the selected video interval.';
    return $settings['frequency']==='often'?'':sf_runway_spacing($state,$play);
}
