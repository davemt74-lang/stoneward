<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** Narrow the search to this account before applying the full session and privacy checks. */
function sf_runway_library_plays(int $uid): array {
    if(!sf_listening_playback_exists())return [];
    $q=sf_db()->prepare("SELECT play_id FROM listening_playbacks
        WHERE user_id=? AND state='ended' AND completed=1 AND last_at_ms>=?");
    $q->execute([$uid,(time()-86401)*1000]);
    return array_fill_keys($q->fetchAll(PDO::FETCH_COLUMN),true);
}

/** Reuse the existing job and media lifetime. Never copy speech or identities into a public index. */
function sf_runway_library(int $uid,string $token,string $played=''): array {
    $state=sf_runway_read();
    $settings=$state['settings'];
    if($settings['mode']==='off'||!sf_runway_enabled())return [];
    $private=$uid&&$token!==''&&$settings['mode']==='auto';
    $jobs=[];
    foreach($state['jobs'] as $id=>$job){
        if(empty($job['firstPlayed'])&&$id!==$played)continue;
        if(isset($job['testOwner'])||isset($job['catalogOwner'])||($job['id']??'')!==$id||
            $job['voice']!==$settings['voice']||$job['state']!=='ready'||(isset($job['play'])&&!$private))continue;
        $jobs[$id]=$job;
    }
    if(!$jobs)return [];
    // An unmarked candidate must be authorized before it can enter the library.
    uasort($jobs,static fn($a,$b)=>($b['firstPlayed']??INF)<=>($a['firstPlayed']??INF));
    $sources=sf_runway_sources();
    $banners=isset($sources['default'])?[]:sf_stream_published_banners();
    $scenes=sf_runway_scenes();
    $items=[];
    foreach($jobs as $id=>$job){
        $source=$sources[$job['source']]??null;
        if(!$source||!sf_runway_valid($job,$source)||!sf_runway_complete($job))continue;
        $poster='assets/images/streaming-sunset.webp';
        if($source['id']){
            $banner=$banners[$source['id']]??null;
            if(!$banner||$banner['sha256']!==$source['sha'])continue;
            $poster=sf_media_managed_url($banner,'thumb');
        }
        $personal=isset($job['play']);
        $title=$scenes[$job['scene']][0]??'Stonefellow';
        $line=$job['line'];
        if($personal){
            $plays??=sf_runway_library_plays($uid);
            if(!isset($plays[$job['play']]))continue;
            $play=sf_runway_owner($job,$uid,$token);
            if(!$play||!sf_runway_finished($play,$job['duration']))continue;
            $tracks??=array_column(sf_streaming_catalog(false)['tracks'],'title','id');
            $title=$tracks[$play['track_id']]??$title;
            $line=sf_runway_narration($play['first'],$line);
        }
        $view=sf_runway_view($job);
        if($view['state']!=='ready')continue;
        if(empty($job['firstPlayed'])){
            // Store a single timestamp regardless of how many listeners replay a public clip.
            $marked=sf_runway_update(static function(&$current)use($id,$settings,$job){
                if($current['settings']!==$settings||!isset($current['jobs'][$id]))return false;
                if(isset($current['jobs'][$id]['firstPlayed']))return true;
                if($current['jobs'][$id]!==$job)return false;
                $current['jobs'][$id]['firstPlayed']=microtime(true);
                return true;
            });
            if(!$marked)continue;
        }
        $items[]=compact('id','title','poster','personal','line')+sf_runway_timing($job)+[
            'video'=>$view['video'],'audio'=>$view['audio']];
        if(count($items)>=24)break;
    }
    return $items;
}
