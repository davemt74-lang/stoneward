<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** Resolve only finished app listens. Playback tokens still protect generation and live delivery.
 * Replays authenticate the account again, including its current history and privacy settings. */
function sf_runway_library_plays(array $jobs,array $user): array {
    $uid=(int)$user['id'];
    $ids=array_column($jobs,'play');
    if(!$ids||!sf_listening_playback_exists())return [];
    $first=sf_runway_first_name($user['display_name']??'');
    $privacy=sf_privacy_profile($uid);
    if($first===''||!$privacy['listening_history_enabled']||!$privacy['personalization_enabled'])return [];
    $epoch=sf_listening_playback_epoch($uid);
    $plays=[];
    foreach(array_chunk($ids,300) as $chunk){
        $slots=implode(',',array_fill(0,count($chunk),'?'));
        $q=sf_db()->prepare("SELECT play_id,track_id,attribution_json,state,completed,last_position,listened_seconds
            FROM listening_playbacks WHERE user_id=? AND privacy_epoch=? AND playback_method='main'
            AND state='ended' AND completed=1 AND play_id IN ($slots)");
        $q->execute([$uid,$epoch,...$chunk]);
        while($play=$q->fetch(PDO::FETCH_ASSOC)){
            if((json_decode($play['attribution_json']??'{}',true)['kind']??'')==='app')
                $plays[$play['play_id']]=$play+['first'=>$first];
        }
        $q->closeCursor();
    }
    return $plays;
}

/** Use the same authorization for thumbnails, playback, byte ranges and removal. No caller-supplied
 * account, display name, first-play timestamp, banner or voice setting can establish ownership. */
function sf_runway_library_records(array $state,?array $user,?string $only=null): array {
    $uid=(int)($user['id']??0);
    if(!$uid||($user['status']??'')!=='active'||($only!==null&&!preg_match('/^[a-f0-9]{32}$/D',$only)))return [];
    $rows=[];
    $jobs=$only===null?$state['jobs']:array_intersect_key($state['jobs'],[$only=>true]);
    $plays=sf_runway_library_plays($jobs,$user);
    foreach($jobs as $id=>$job){
        $play=$plays[$job['play']??'']??null;
        if(!$play||$job['id']!==$id||isset($job['testOwner'])||isset($job['catalogOwner'])||
            !sf_runway_finished($play,$job['duration'])||!sf_runway_complete($job))continue;
        if(isset($job['recipient'])&&!hash_equals($job['recipient'],hash('sha256',$job['play'].'|'.$play['first'])))continue;
        if(!empty($job['experience'])&&!sf_runway_experience_current($job['experience'],$uid,$play['track_id'],$id)){
            // Earned films can outlive the campaign. Never bypass likeness or listening permission.
            $x=$job['experience'];
            if(empty($x['offer'])||!sf_migration_table_exists('video_vouchers'))continue;
            $q=sf_db()->prepare('SELECT 1 FROM video_vouchers WHERE user_id=? AND partner_id=? AND job_id=? AND revision=?');
            $q->execute([$uid,$x['offer']['id'],$id,$x['offer']['revision']]);
            unset($x['offer']);
            if(!$q->fetchColumn()||!sf_runway_experience_current($x,$uid,$play['track_id'],$id))continue;
        }
        $rows[$id]=['bucket'=>'jobs','record'=>$job,'track'=>$play['track_id'],
            'line'=>sf_runway_narration($play['first'],$job['line'])];
    }
    if(($user['role']??'')!=='admin')return $rows;
    // A saved copy supersedes its temporary source even when the copy is archived.
    $saved=[];
    foreach($state['catalog']??[] as $id=>$record){
        if($record['owner']!==$uid||$record['id']!==$id)continue;
        $saved[$record['job']]=true;
        if($record['archived']||($only!==null&&$id!==$only))continue;
        try{$dir=sf_runway_catalog_dir($record);}catch(SfRunwayError){continue;}
        foreach($record['audio']!==''?['video','audio']:['video'] as $part){
            $path=$dir.'/'.$part;
            if(is_link($path)||!is_file($path)||!filesize($path))continue 2;
        }
        $rows[$id]=['bucket'=>'catalog','record'=>$record,'line'=>$record['line']];
    }
    foreach(['tests'=>'testOwner','productions'=>'catalogOwner'] as $bucket=>$owner){
        foreach($state[$bucket]??[] as $id=>$job){
            if(($only!==null&&$only!==$id)||$job['id']!==$id||$job[$owner]!==$uid||isset($saved[$id])||
                !empty($job['libraryHidden'])||!sf_runway_complete($job))continue;
            $line=$job['line'];
            if($bucket==='tests'){
                require_once __DIR__.'/runway-admin-test.php';
                try{$context=sf_runway_test_context($user);}catch(SfRunwayError){continue;}
                if(!sf_runway_test_valid($job,$context))continue;
                $line=sf_runway_narration($context['first'],$line);
            }
            $rows[$id]=['bucket'=>$bucket,'record'=>$job,'line'=>$line];
        }
    }
    return $rows;
}

/** The source can be replaced after a render. Only use artwork that is still published. */
function sf_runway_library_poster(array $job,array $banners): string {
    foreach($banners as $banner){
        if($banner['sha256']===$job['sha'])return sf_media_managed_url($banner,'thumb');
    }
    return 'assets/images/streaming-sunset.webp';
}

function sf_runway_library_title(array $row): string {
    if(isset($row['track'])){
        static $titles;
        $titles??=array_column(sf_streaming_catalog(false)['tracks'],'title','id');
        return $titles[$row['track']]??'Personal message';
    }
    return sf_runway_production_title($row['record']);
}

function sf_runway_library_owner_key(int $uid): string {
    return hash('sha256','private-video|'.$uid);
}

/** A bookmark belongs to one account's private clip, never to its reusable
 * picture. Keep it outside render records used for playback and story checks. */
function sf_runway_library_save_video(array $user,string $id,bool $saved): bool {
    $state=sf_runway_read();
    $row=sf_runway_library_records($state,$user,$id)[$id]??null;
    if(!$row)return false;
    $uid=(int)$user['id'];
    $key=sf_runway_library_owner_key($uid);
    if((($state['savedVideos'][$id]??null)===$key)===$saved)return true;
    return sf_runway_update(static function(&$state)use($row,$id,$uid,$key,$saved){
        if(($state[$row['bucket']][$id]??null)!==$row['record'])return false;
        // A catalog copy can supersede an Admin test while the request is in flight.
        if(in_array($row['bucket'],['tests','productions'],true)&&sf_runway_catalog_existing($state,$uid,$id))return false;
        if($saved)$state['savedVideos'][$id]=$key;
        else unset($state['savedVideos'][$id]);
        return true;
    });
}

function sf_runway_library(?array $user): array {
    if(!$user)return [];
    $state=sf_runway_read();
    $rows=sf_runway_library_records($state,$user);
    if(!$rows)return [];
    $banners=sf_stream_published_banners();
    // Replays only need the authorized recording and today's playable catalog.
    // Never resume the old live session or reserve another render.
    $tracks=array_column(sf_streaming_catalog(false)['tracks'],null,'id');
    $key=sf_runway_library_owner_key((int)$user['id']);
    $items=[];
    foreach($rows as $id=>$row){
        $record=$row['record'];
        $url='api/runway-media.php?library=1&id='.$id;
        $track=$row['track']??$record['actionTrack']??$record['track']??'';
        $actions=$tracks?sf_runway_stage_actions($record,$track,$tracks):[];
        $story=sf_story_view($state,$record);
        $saved=($state['savedVideos'][$id]??null)===$key;
        $items[]=($saved?['saved'=>true]:[])+($story?['story'=>$story]:[])+(!empty($record['experience']['offer'])?['sponsored'=>true]:[])+(sf_partner_reward_now($record['experience']['offer']??null)?['gift'=>true,'handoff'=>true]:[])+['id'=>$id,'personal'=>true,'created'=>$record['created'],'line'=>$row['line'],
            'actions'=>$actions,
            'title'=>sf_runway_library_title($row),'video'=>$url,'audio'=>$record['audio']!==''?$url.'&part=audio':'',
            'poster'=>$row['bucket']==='catalog'?$url.'&part=poster':sf_runway_library_poster($record,$banners)
        ]+sf_runway_timing($record)+sf_runway_shots($record,$url);
    }
    usort($items,static fn($a,$b)=>$b['created']<=>$a['created']?:strcmp($a['id'],$b['id']));
    return $items;
}

/** Move the reference in one index transaction. The MP4 and speech stay in place. Never remove a
 * shared silent visual, or promote a listener's narration into an Admin's personal video library. */
function sf_runway_library_archive(array $user,string $id): bool {
    $row=sf_runway_library_records(sf_runway_read(),$user,$id)[$id]??null;
    if(!$row)return false;
    $uid=(int)$user['id'];
    $title=sf_runway_library_title($row);
    return sf_runway_update(static function(&$state)use($row,$id,$uid,$title){
        $bucket=$row['bucket'];
        $record=$state[$bucket][$id]??null;
        if($record!==$row['record'])return false;
        unset($state['savedVideos'][$id]);
        if($bucket==='catalog'){
            $state['catalog'][$id]['archived']=true;
            $state['catalog'][$id]['shared']=false;
            return true;
        }
        sf_film_forget_clip($state,$record);
        if(isset($record['experience']['revision'])){
            sf_runway_delete_files($record);
            unset($state[$bucket][$id]);
            return true;
        }
        // A concurrent automatic catalog save may have committed since the initial lookup.
        if($saved=sf_runway_catalog_existing($state,$uid,$id)){
            unset($state['savedVideos'][$saved['id']]);
            $state['catalog'][$saved['id']]['archived']=true;
            $state['catalog'][$saved['id']]['shared']=false;
            return true;
        }
        $entry=array_intersect_key($record,array_flip(['id','audio','reuse','format','scene','voice','sha','created','line','seconds','shotIds','performance','estimatedSeconds','kind','leadId','analysisExt']));
        if($bucket!=='jobs')$entry['adminOwner']=$uid;
        $state['listenerArchive'][$id]=$entry+['title'=>$title,'archivedAt'=>time()];
        unset($state[$bucket][$id]);
        return true;
    });
}

/** Admin archive is deliberately read-only. Its URLs require the admin endpoint on every request. */
function sf_runway_archive_view(array $record): array {
    $url='api/runway-catalog-media.php?id='.$record['id'];
    return ['id'=>$record['id'],'title'=>$record['title'],'voice'=>$record['voice'],'created'=>$record['archivedAt'],
        'archived'=>true,'listenerArchive'=>true,'canRemix'=>false,'video'=>$url,'line'=>$record['line'],
        'audio'=>$record['audio']!==''?$url.'&part=audio':'','poster'=>'../assets/images/streaming-sunset.webp',
        'model'=>sf_runway_model_label($record)]+sf_runway_timing($record)+sf_runway_shots($record,$url);
}

/** Resolve only known parts of already authorized records. */
function sf_runway_library_file(array $record,bool $catalog,string $part): array {
    $mime=match($part){
        'video'=>'video/mp4',
        'audio'=>match($record['audio']){'mp3'=>'audio/mpeg','wav'=>'audio/wav'},
        'poster'=>match($record['posterMime']??''){'image/png','image/jpeg','image/webp'=>$record['posterMime']},
    };
    $path=$catalog?sf_runway_catalog_dir($record).'/'.$part:match($part){
        'video'=>sf_runway_visual($record),
        'audio'=>sf_runway_base($record).'.'.$record['audio']
    };
    if(is_link($path)||!is_file($path))throw new SfRunwayError('Media unavailable.');
    return [$path,$mime];
}
