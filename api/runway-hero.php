<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/runway-scenes.php';
require_once __DIR__.'/runway-messages.php';
require_once __DIR__.'/runway-balance.php';
require_once __DIR__.'/runway-catalog.php';
require_once __DIR__.'/runway-production.php';
require_once __DIR__.'/runway-library.php';
require_once __DIR__.'/runway-direction.php';
require_once __DIR__.'/runway-performance.php';
require_once __DIR__.'/runway-voices.php';
require_once __DIR__.'/runway-quality.php';
require_once __DIR__.'/runway-conversation.php';
require_once __DIR__.'/runway-journey.php';
require_once __DIR__.'/runway-gifts.php';
require_once __DIR__.'/runway-story.php';
require_once __DIR__.'/runway-chapters.php';
require_once __DIR__.'/runway-song-film.php';
require_once __DIR__.'/runway-collection.php';
require_once __DIR__.'/runway-surprises.php';
require_once __DIR__.'/runway-schedule.php';
require_once __DIR__.'/vp3-campaigns.php';

const SF_RUNWAY_DIR=SF_ROOT.'/storage/runway';
const SF_RUNWAY_COST=26; // Five-second studio samples and pre-upgrade accounting.
const SF_RUNWAY_MOTION_VERSION=3;
const SF_RUNWAY_FORMATS=[
    'short'=>['targetSeconds'=>5,'seconds'=>5,'loop'=>false,'minWords'=>10,'maxWords'=>13,'maxCharacters'=>100],
    'long'=>['targetSeconds'=>10,'seconds'=>10,'loop'=>false,'minWords'=>18,'maxWords'=>22,'maxCharacters'=>150],
    'loop'=>['targetSeconds'=>10,'seconds'=>5,'loop'=>true,'minWords'=>18,'maxWords'=>22,'maxCharacters'=>150],
    'fifteen'=>['targetSeconds'=>15,'seconds'=>10,'loop'=>true,'minWords'=>30,'maxWords'=>38,'maxCharacters'=>260],
    'twenty'=>['targetSeconds'=>20,'seconds'=>10,'loop'=>true,'minWords'=>40,'maxWords'=>50,'maxCharacters'=>340],
    'thirty'=>['targetSeconds'=>30,'seconds'=>10,'loop'=>true,'minWords'=>60,'maxWords'=>75,'maxCharacters'=>510],
    'dynamic'=>['targetSeconds'=>0,'seconds'=>10,'loop'=>true,'minWords'=>10,'maxWords'=>75,'maxCharacters'=>510],
];
const SF_RUNWAY_DEFAULTS=['mode'=>'off','daily'=>2,'budget'=>1000,'voice'=>'Clint','variants'=>3,'format'=>'short'];
const SF_RUNWAY_MODEL_LABEL='Gen-4 Turbo';

function sf_runway_format(mixed $id): array {
    if(!is_string($id)||!isset(SF_RUNWAY_FORMATS[$id]))throw new SfRunwayError('Choose an available message format.');
    $spec=SF_RUNWAY_FORMATS[$id];
    $voiceCost=(int)ceil($spec['maxCharacters']/50);
    return $spec+['id'=>$id,'voiceCost'=>$voiceCost,'cost'=>5*$spec['seconds']+$voiceCost];
}

/** Older jobs are always five seconds. A later settings change never alters a reviewed draft. */
function sf_runway_timing(array $job): array {
    $format=$job['format']??'short';
    $spec=sf_runway_format($format);
    $seconds=$format==='dynamic'&&($job['seconds']??10)===5?5:$spec['seconds'];
    return ['format'=>$format,'seconds'=>$seconds,'loop'=>($job['kind']??'')!=='avatar'&&$spec['loop']];
}

/** State lives alongside the private media. Atomic replacements allow lock-free reads. */
function sf_runway_read(): array {
    $path=SF_RUNWAY_DIR.'/index.json';
    $state=is_file($path)?json_decode(file_get_contents($path),true,64,JSON_THROW_ON_ERROR)
        :['settings'=>SF_RUNWAY_DEFAULTS,'jobs'=>[],'reserved'=>0,'today'=>0,'date'=>''];
    if(!isset($state['jobs'],$state['settings'],$state['reserved'],$state['today'],$state['date']))
        throw new SfRunwayError('The saved Runway settings are incomplete. Restore the cache index before rendering.');
    $state['settings']+=SF_RUNWAY_DEFAULTS;
    sf_runway_upgrade_accounting($state);
    return $state;
}

/** Public switches only. Recheck at the midpoint, even when the player opened before a mode change. */
function sf_runway_stream_flags(?array $listener=null): array {
    $state=is_file(SF_RUNWAY_DIR.'/index.json')?sf_runway_read():[];
    $mode=$state['settings']['mode']??'off';
    $enabled=$mode!=='off'&&sf_runway_enabled();
    $flags=['heroVideo'=>$enabled,'songMessages'=>$enabled&&$mode==='auto'];
    if($listener&&$flags['songMessages']){
        if(!sf_video_due($state,$listener))$flags['intervalDue']=false;
        elseif(sf_video_sponsored_only($state))$flags['awaitFunding']=true;
    }
    return $flags;
}

function sf_runway_ensure_dir(): void {
    if(!is_dir(SF_RUNWAY_DIR)&&!@mkdir(SF_RUNWAY_DIR,0700,true)&&!is_dir(SF_RUNWAY_DIR))
        throw new SfRunwayError('The Runway cache directory is not writable.');
}

/** Only short local operations belong inside this lock. No network calls or transcoding. */
function sf_runway_update(callable $edit): mixed {
    sf_runway_ensure_dir();
    $lock=fopen(SF_RUNWAY_DIR.'/.lock','c');
    if(!$lock||!flock($lock,LOCK_EX))throw new SfRunwayError('Could not lock the Runway cache.');
    $tmp=SF_RUNWAY_DIR.'/.next';
    try{
        $state=sf_runway_read();
        if($state['date']!==gmdate('Y-m-d')){
            $state['date']=gmdate('Y-m-d');$state['today']=0;
            foreach($state['responseReceipts']??[] as $id=>$row)if(($row['created']??$state['jobs'][$id]['created']??0)<time()-86400)unset($state['responseReceipts'][$id]);
            foreach(['answers','conversationMemory','cadence','threads'] as $bucket){
                $cutoff=time()-($bucket==='threads'?1:30)*86400;
                foreach($state[$bucket]??[] as $key=>$entry)if(($entry['time']??0)<=$cutoff)unset($state[$bucket][$key]);
            }
            foreach($state['stories']??[] as $key=>$story){
                if($story['time']<time()-180*86400)sf_story_clear($state,$key);
            }
            foreach(array_keys($state['journeys']??[]) as $key){
                $current=sf_runway_session_read($state,$key);
                if($current)$state['journeys'][$key]=$current;
                else unset($state['journeys'][$key]);
            }
            foreach($state['rotation']??[] as $key=>$entries){
                if(($entries[0]['time']??0)<=time()-30*86400)unset($state['rotation'][$key]);
            }
        }
        // Only unfinished or abandoned work expires. The replay endpoint checks the account
        // and completed play on each request, independently of the live delivery session.
        foreach($state['jobs'] as $id=>$job){
            if(empty($job['play'])||time()-$job['created']<=86400)continue;
            if($job['state']==='ready')continue;
            if(!empty($job['experience'])&&isset($job['artKey'])){
                unset($state['artwork'][$job['artKey']]);
                @unlink(sf_runway_art_file($job['artKey'],'scene'));
            }
            foreach(['mp3','wav','lock'] as $ext)@unlink(sf_runway_base($job).'.'.$ext);
            if(!isset($state['visuals'][$id]))@unlink(sf_runway_base($job).'.mp4');
            unset($state['jobs'][$id]);
        }
        // A private Admin test never contributes a shot to the reusable pool.
        foreach($state['tests']??[] as $id=>$job){
            if(time()-$job['created']<=86400||$job['state']==='ready')continue;
            sf_runway_delete_files($job);
            unset($state['tests'][$id]);
        }
        // A production copy lives independently of its temporary rendering job.
        foreach($state['productions']??[] as $id=>$job){
            if(time()-$job['created']<=86400)continue;
            // Preserve the only copy of a ready remix when auto-save failed.
            if($job['state']==='ready'&&empty($job['libraryHidden'])&&
                !sf_runway_catalog_existing($state,$job['catalogOwner'],$id))continue;
            sf_runway_delete_files($job);
            unset($state['productions'][$id]);
        }
        $result=$edit($state);
        $raw=json_encode($state,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        if(file_put_contents($tmp,$raw)!==strlen($raw)||!rename($tmp,SF_RUNWAY_DIR.'/index.json'))
            throw new SfRunwayError('Could not save the Runway cache.');
        return $result;
    }finally{flock($lock,LOCK_UN);fclose($lock);}
}

function sf_runway_settings(array $body,int $uid=0): void {
    $body+=['variants'=>3];
    if(!is_int($body['variants'])||$body['variants']<1||$body['variants']>100
        ||!in_array($body['mode']??null,['off','library','auto'],true)
        ||!is_string($body['voice']??null)||!sf_runway_voice_allowed($uid,$body['voice'])
        ||!is_int($body['daily']??null)||$body['daily']<1||$body['daily']>100
        ||!is_int($body['budget']??null)||$body['budget']<0||$body['budget']>1000000)
        throw new SfRunwayError('Review your voice, daily limit and credit budget.');
    if($body['mode']==='auto'&&(!sf_runway_enabled()||($body['confirmed']??null)!==true))
        throw new SfRunwayError('Enable Runway and confirm automatic rendering before saving.');
    sf_runway_update(static function(&$state)use($body,$uid){
        if(!sf_runway_voice_allowed($uid,$body['voice']))throw new SfRunwayError('Choose a ready voice.');
        $state['settings']=array_intersect_key($body,array_diff_key(SF_RUNWAY_DEFAULTS,['format'=>true]))+$state['settings'];
        $state['heroUpdated']=time();
    });
}

/** Change just the listener switch and format, preserving limits, voice, and any saved library-only mode. */
function sf_runway_listener_settings(array $body,int $uid): void {
    $format=sf_runway_format($body['format']??null);
    $enabled=$body['enabled']??null;
    if(!is_bool($enabled))throw new SfRunwayError('Choose whether to play personal messages.');
    if($enabled&&(($body['confirmed']??false)!==true||!sf_runway_enabled()))
        throw new SfRunwayError('Enable Runway and confirm automatic rendering before saving.');
    $direction=array_key_exists('direction',$body)?sf_runway_preferences($body['direction']):null;
    if(array_key_exists('interval',$body)&&!in_array($body['interval'],SF_VIDEO_INTERVALS,true))
        throw new SfRunwayError('Choose Intelligent or an interval from 1 to 5 songs.');
    $interval=$body['interval']??null;
    if(array_key_exists('sponsoredOnly',$body)&&!is_bool($body['sponsoredOnly']))
        throw new SfRunwayError('Choose whether an automatic video needs a funded partner.');
    $sponsoredOnly=$body['sponsoredOnly']??null;
    sf_runway_update(static function(&$state)use($format,$enabled,$uid,$direction,$interval,$sponsoredOnly){
        if($sponsoredOnly!==null)$state['sponsoredOnly']=$sponsoredOnly;
        if($interval!==null&&$interval!==sf_video_interval($state)){
            $state['videoInterval']=$interval;
            unset($state['videoCounts']);
        }
        if($direction!==null)$state['direction']=$direction;
        $settings=&$state['settings'];
        if($enabled&&!sf_runway_voice_allowed($uid,$settings['voice']))throw new SfRunwayError('Choose a ready voice.');
        $settings['format']=$format['id'];
        $settings['mode']=$enabled?'auto':($settings['mode']==='library'?'library':'off');
        $state['heroUpdated']=time();
    });
    sf_runway_log('settings','ok',$enabled?'Personal messages enabled for eligible listens.':'Personal messages disabled. Admin tests remain available.');
}

function sf_runway_source(string $key): array {
    return sf_runway_sources()[$key]??throw new SfRunwayError('That banner is no longer published.');
}

function sf_runway_valid(array $job,array $source): bool {
    return $job['sha']===$source['sha'];
}

function sf_runway_base(array $job): string {
    return SF_RUNWAY_DIR.'/'.$job['id'];
}

function sf_runway_delete_files(array $job): void {
    $base=sf_runway_base($job);
    foreach(['mp4','wav','mp3','lock'] as $ext)if(is_file($base.'.'.$ext))@unlink($base.'.'.$ext);
}

function sf_runway_visual(array $job): string {
    return SF_RUNWAY_DIR.'/'.($job['reuse']??$job['id']).'.mp4';
}

function sf_runway_complete(array $job): bool {
    $base=sf_runway_base($job);
    return $job['state']==='ready'&&is_file(sf_runway_visual($job))&&(!$job['audio']||is_file($base.'.'.$job['audio']));
}

function sf_runway_view(array $job,bool $admin=false): array {
    $view=['id'=>$job['id'],'state'=>$job['state'],'progress'=>$job['progress'],'stage'=>$job['designStage']??$job['stage']]+sf_runway_timing($job);
    if($admin)$view+=['source'=>$job['source'],'scene'=>$job['scene'],'voice'=>$job['voice'],'message'=>$job['message']??'',
        'prompt'=>$job['prompt'],'line'=>$job['line']];
    if($job['state']==='ready'){
        if(!sf_runway_complete($job))return ['id'=>$job['id'],'state'=>'failed','message'=>'Cached media missing. Remove this clip.']+$view;
        $url=($admin?'../':'').'api/runway-media.php?id='.$job['id'];
        $view+=sf_runway_shots($job,$url);
        $view+=['video'=>$url,'audio'=>$job['audio']?$url.'&voice=1':'','line'=>$job['line']];
    }
    return $view;
}

function sf_runway_admin_state(?array $user=null): array {
    $state=sf_runway_read();
    $sources=sf_runway_sources();
    $jobs=[];
    foreach(array_reverse($state['jobs']) as $job){
        if(isset($job['play']))continue;
        $active=isset($sources[$job['source']])&&sf_runway_valid($job,$sources[$job['source']]);
        $jobs[]=sf_runway_view($job,true)+['active'=>$active];
    }
    $labels=sf_runway_voice_labels((int)($user['id']??0));
    $format=sf_runway_format($state['settings']['format']);
    $studio=['productionMode'=>$state['quality']['mode']??'cinematic','reuseOnly'=>($state['direction']['sourcing']??'auto')==='reuse','enabled'=>sf_runway_enabled(),'settings'=>$state['settings'],'voices'=>array_keys($labels),'voiceLabels'=>$labels,
        'sources'=>array_map(static fn($s)=>$s['label'],$sources),'scenes'=>array_map(static fn($s)=>$s[0],sf_runway_scenes()),
        'reserved'=>$state['reserved'],'today'=>$state['date']===gmdate('Y-m-d')?$state['today']:0,
        'visualCount'=>count(array_filter($state['visuals']??[],static fn($shot)=>($shot['motionVersion']??0)===SF_RUNWAY_MOTION_VERSION
            &&($shot['seconds']??5)===$format['seconds'])),
        'cost'=>SF_RUNWAY_COST,'personalCost'=>sf_runway_listener_cost($state,$format),'voiceCost'=>$format['voiceCost'],'jobs'=>$jobs];
    if($user){
        require_once __DIR__.'/runway-admin-test.php';
        foreach($sources as $key=>$source){
            $studio['references'][$key]=sf_runway_reference($key,$source,$state['references'][$source['sha']]??[]);
        }
        $studio['personal']=sf_runway_test_studio($user,$state);
    }
    return $studio;
}

/** Reuse studio samples only inside Admin. */
function sf_runway_find(array $state,array $source,array $matches): ?array {
    foreach($matches as $scene){
        foreach($state['jobs'] as $job){
            if(isset($job['play'])||!sf_runway_valid($job,$source)||$job['voice']!==$state['settings']['voice']||$job['scene']!==$scene)continue;
            return $job;
        }
    }
    return null;
}

function sf_runway_room(array $state,int $cost=SF_RUNWAY_COST): bool {
    return ($state['date']!==gmdate('Y-m-d')||$state['today']<$state['settings']['daily'])
        &&$state['reserved']+$cost<=$state['settings']['budget'];
}

/** Only Admin can create or look up studio samples. */
function sf_runway_start(array $body,bool $admin,int $uid): array {
    if(!$admin)return ['state'=>'still'];
    $state=sf_runway_read();
    if(!sf_runway_enabled())throw new SfRunwayError('Enable Runway ML and save its API key first.');
    $key=$body['source']??null;
    if(!is_string($key))throw new SfRunwayError('Choose a banner.');
    $source=sf_runway_source($key);
    if(!sf_runway_voice_allowed($uid,$state['settings']['voice']))throw new SfRunwayError('Choose an available voice before rendering.');
    if(($body['confirmed']??false)!==true||!is_string($body['scene']??null)||!isset(sf_runway_scenes()[$body['scene']]))
        throw new SfRunwayError('Choose a scene and confirm the render.');
    $matches=[$body['scene']];
    if($job=sf_runway_find($state,$source,$matches))return sf_runway_view($job,true);
    if(!sf_runway_room($state))throw new SfRunwayError('The daily render limit or total budget has been reached.');
    // Validate before reserving. The source bytes never enter the job index.
    $image=sf_runway_image($source);
    if(!function_exists('curl_init'))throw new SfRunwayError('Runway needs the PHP cURL extension.');
    $selected=$state['settings']['voice'];
    $job=sf_runway_update(static function(&$state)use($source,$matches,$key,$uid,$selected){
        if($state['settings']['voice']!==$selected||!sf_runway_voice_allowed($uid,$selected))throw new SfRunwayError('Voice changed. Refresh before rendering.');
        $found=sf_runway_find($state,$source,$matches);
        if($found)return $found;
        if(!sf_runway_room($state))return null;
        $id=bin2hex(random_bytes(16));
        return $state['jobs'][$id]=sf_runway_direction($matches[0],$state['references'][$source['sha']]['description']??'')+[
            'sampleOwner'=>$uid,
            'reservation'=>sf_runway_reserve($state),
            'id'=>$id,'source'=>$key,'sha'=>$source['sha'],'voice'=>$state['settings']['voice'],
            'auto'=>false,'state'=>'queued','progress'=>0,'stage'=>'video','created'=>time(),'next'=>0,'audio'=>''];
    });
    if(!$job)throw new SfRunwayError('The daily render limit or total budget has been reached.');
    return sf_runway_step($job['id'],true,$image);
}

function sf_runway_save_job(array &$job,bool $rejected=false): void {
    $amount=sf_runway_update(static function(&$state)use(&$job,$rejected){
        $bucket=sf_runway_job_bucket($job);
        $stored=$state[$bucket][$job['id']]??null;
        if(!$stored||in_array($stored['state'],['ready','failed'],true))return 0;
        $job['reservation']=$stored['reservation'];
        if(isset($job['spent'])){
            $amount=sf_runway_settle_pipeline($state,$job,$rejected);
        }else{
            if(!$rejected&&$stored['stage']==='writing'&&$job['stage']!=='writing'){
                // A listener job reserves the format maximum before writing, then only the actual text length.
                $actual=($job['avatarCost']??($job['reuse']?0:5*$job['seconds']))+$job['speechCredits'];
                $state['reserved']-=$job['reservation']['credits']-$actual;
                $job['reservation']['credits']=$actual;
                $job['reservation']['speech']=$job['speechCredits'];
            }
            // No avatar request can follow a failed voice stage. Retain any speech charge of
            // uncertain status. Before a successful handoff shrink the hold to measured audio.
            if(isset($job['avatarCost'])&&$stored['stage']==='voice'){
                if($job['stage']==='avatar'){
                    $actual=$job['avatarCost']+$job['reservation']['speech'];
                    if($actual>$job['reservation']['credits'])throw new SfRunwayError('The narration exceeds the approved avatar budget.');
                    $state['reserved']-=$job['reservation']['credits']-$actual;
                    $job['reservation']['credits']=$actual;
                }elseif($job['state']==='failed'&&!$rejected){
                    $job['reservation']['credits']-=$job['avatarCost'];
                    $state['reserved']-=$job['avatarCost'];
                }
            }
            $amount=$rejected?sf_runway_release_rejected($state,$job):0;
        }
        if(in_array($job['state'],['ready','failed','draft'],true)||($stored['state']==='sending'&&$job['state']==='pending'))
            $state['balanceChanged']=microtime(true);
        if(!empty($stored['songEnded']))$job['songEnded']=true;
        if(!isset($stored['story']))unset($job['story']);
        sf_director_step($state,$job,$stored);
        sf_surprise_settle($state,$job);
        $state[$bucket][$job['id']]=$job;
        if(isset($job['play'])&&$job['state']==='ready'){
            sf_runway_insight_record($state,$job,[]);
            $state['qualityCredits']=($state['qualityCredits']??0)+$job['reservation']['credits'];
            $baseline=empty($job['reuse'])?($job['pictureModel']??'gen4_turbo'):($job['model']??'gen4_turbo');
            $equivalent=sf_runway_picture_cost($baseline,$job['seconds']);
            $avoided=!empty($job['reuse'])?$equivalent:(isset($job['avatarCost'])?max(0,$equivalent-$job['avatarCost']-($job['spentImages']??0)):0);
            $state['qualitySavings']=($state['qualitySavings']??0)+$avoided;
        }
        if(empty($job['experience'])&&empty($job['musicFilm'])&&empty($job['story']['filmBeat'])&&isset($job['play'])&&!isset($job['avatarId'])&&empty($job['reuse'])&&$job['state']==='ready'){
            $state['visuals'][$job['id']]=['sha'=>$job['sha'],'scene'=>$job['scene'],'seconds'=>$job['seconds']??5,
                'motionVersion'=>$job['motionVersion']??1]+array_intersect_key($job,array_flip(['performance','prompt','model','cinema','filmKey','artKey']));
        }
        if(!empty($job['experience'])){
            sf_partner_budget_sync($job);
            if(isset($job['artKey'])&&($job['state']==='failed'||isset($job['task']))){
                unset($state['artwork'][$job['artKey']]);
                @unlink(sf_runway_art_file($job['artKey'],'scene'));
            }
        }
        return $amount;
    });
    if(!empty($job['experience']['offer'])){
        if(isset($job['experience']['offer']['funding'])&&in_array($job['state'],['ready','failed'],true)){
            try{sf_film_bridge_reconcile($job['id']);}
            catch(Throwable){sf_runway_log('budget','warning','Campaign receipt pending reconciliation.');}
        }
        if($job['stage']==='video'&&$job['state']==='pending'&&isset($job['task']))sf_runway_gift_record($job,'video');
        if(in_array($job['state'],['ready','failed'],true))sf_runway_gift_record($job,$job['state']);
    }
    if($amount)sf_runway_log('budget','ok','Released '.$amount.' local '.($amount===1?'credit':'credits').' for the unaccepted submission.');
}

function sf_runway_fail(array &$job,string $message,bool $rejected=false): void {
    sf_runway_problem($job['stage']==='writing'?'script':($job['designStage']??$job['stage']),new SfRunwayError($message));
    if(!$rejected&&$job['state']==='sending'&&isset($job['experience']['offer']['funding']))$job['vendorUncertain']=true;
    $unsent=$job['state']==='queued'||$job['stage']==='writing';
    $job['state']='failed';
    $job['message']=$message;
    sf_runway_save_job($job,$rejected||$unsent);
}

/** Advance just one provider operation. A process crash in a paid POST never causes an automatic resubmit. */
function sf_runway_advance(array &$job,array $source,?string $image,?string $testFirst=null): void {
    $avatar=$job['stage']==='avatar';
    $video=$avatar||$job['stage']==='video';
    if(time()-$job['created']>86400)throw new SfRunwayError('Task expired. Review Runway before removing this entry.');
    if($job['state']==='sending')throw new SfRunwayError('Submission interrupted. Check the Runway dashboard before retrying.');
    $listener=null;
    if(isset($job['play'])){
        if(isset($job['bridgeOf'])&&in_array($job['state'],['queued','preparing'],true)){
            $current=sf_runway_read();
            if(!sf_runway_video_replies($current)||!isset($current['jobs'][$job['bridgeOf']]))
                throw new SfRunwayRejected('Video replies were disabled or the original video was removed.');
        }
        $listener=sf_runway_owner($job);
        if($listener&&isset($job['sessionKey'])&&$job['state']==='queued'){
            $s=sf_runway_session_read(sf_runway_read(),sf_runway_memory_key($listener));
            if(($s['active']['id']??null)!==$job['sessionKey'])
                throw new SfRunwayRejected('The listener ended this session before submission.');
        }
        if(!$listener)throw new SfRunwayError('Playback no longer eligible.');
        $musicFilm=!empty($job['musicFilm'])||isset($job['story']['filmBeat']);
        $current=sf_runway_read();
        if(sf_video_sponsored_only($current)&&empty($job['experience']['offer']))
            throw new SfRunwayRejected('Sponsored videos only is on. No campaign funded this automatic video.');
        if(isset($job['forecast'])||$musicFilm){
            $prefs=sf_story_settings($current,$listener);
            if($prefs['frequency']==='off')throw new SfRunwayRejected('The listener has turned off personal videos.');
            if($musicFilm&&(!sf_music_films_enabled($current)||!sf_film_listener_enabled($prefs)||
                empty($job['story'])||!sf_story_current($current,$job['story'])))
                throw new SfRunwayRejected('Personalized music video production stopped before the next step.');
        }
        if(!empty($job['experience'])&&!sf_runway_experience_current($job['experience'],(int)$listener['user_id'],$listener['track_id'],$job['id'],$offer))
            throw new SfRunwayRejected('The private scene or offer is no longer available.');
        if(isset($offer)&&in_array($job['state'],['queued','preparing'],true)&&!sf_partner_budget_approved($offer,$job['id']))
            throw new SfRunwayRejected('The campaign no longer covers this production.');
        if(isset($offer)&&in_array($job['state'],['queued','preparing'],true))sf_film_bridge_authorize($job);
        if($job['stage']==='writing'){
            $job['state']='sending';
            sf_runway_save_job($job);
            sf_runway_gift_record($job,'brief');
            $job=array_replace($job,sf_runway_script($job['brief'],$source,$listener,$listener['track_id']));
            if(isset($job['canRender'])&&!$job['canRender'])throw new SfRunwayError($job['reason']);
            $job['speechCredits']=sf_runway_speech_cost(sf_runway_narration($listener['first'],$job['line']));
            $actual=isset($job['routing'])?sf_runway_route_listener($job):
                ($job['avatarCost']??(empty($job['reuse'])?5*$job['seconds']:0))+$job['speechCredits'];
            if($actual>$job['reservation']['credits'])
                throw new SfRunwayError('The new message exceeds the earlier reservation. Start a new listen.');
            $job['recipient']=hash('sha256',$listener['play_id'].'|'.$listener['first']);
            unset($job['brief']);
            $job['stage']=$job['reuse']||isset($job['avatarId'])?'voice':'video';
            $job['progress']=$job['reuse']?75:1;
            $job['state']='queued';
            $job['next']=0;
            sf_runway_save_job($job);
            if($job['reuse'])sf_runway_log('video','info','Using a matching silent video. Only the new voice is queued.');
            return;
        }
    }
    if($job['state']==='preparing')$job['state']='queued';
    if(isset($job['routing'])&&($job['state']==='queued'||isset($job['artTask']))){
        $routing=sf_runway_routing(sf_runway_read());
        if($routing!==$job['routing'])throw new SfRunwayRejected('Production settings changed before submission.');
        if(isset($job['draftStamp'])){
            sf_runway_test_recheck(['testOwner'=>$job['catalogOwner'],'id'=>$job['parent'],'stamp'=>$job['draftStamp'],
                'state'=>'draft','created'=>$job['created']]);
            if(!$video&&isset($job['voiceFrom'])){
                sf_runway_shared_voice($job);
                return;
            }
        }
        if(($video||!isset($job['group']))&&isset($job['artKey'])&&empty($job['artDone'])&&sf_runway_art_step($job,$source))return;
    }
    if($job['state']==='queued'){
        if($video&&!$avatar){
            if(($job['regenerate']??'')!=='video'&&!in_array($job['voice'],SF_RUNWAY_VOICES,true))sf_runway_voice_payload($job['voice']);
            $image??=isset($job['artKey'])?sf_runway_art_uri($job['artKey'],'scene'):sf_runway_image($source);
        }
        if(isset($job['avatarId'])&&$listener&&!isset($job['routing'])){
            $quality=sf_runway_read()['quality']??[];
            if(($quality['avatarId']??'')!==$job['avatarId']||($quality['mode']??'cinematic')!==$job['avatarMode'])
                throw new SfRunwayRejected('Avatar settings changed before submission.');
        }
        $request=$job;
        if(!$video&&isset($job['spoken']))$request['line']=$job['spoken'];
        if(!$video&&($listener||$testFirst!==null)){
            $request['line']=sf_runway_spoken((int)($listener['user_id']??$job['testOwner']),$listener['first']??$testFirst,$job['line']);
            if($listener)$job['recipient']=hash('sha256',$listener['play_id'].'|'.$listener['first']);
        }
        if(isset($job['spent'])){
            $job['exposure']=$avatar?$job['avatarCost']:($video?
                sf_runway_picture_cost($job['model'],$job['seconds']):$job['speechCredits']);
        }
        $job['state']='sending';
        sf_runway_save_job($job);
        $job['task']=$avatar?sf_runway_avatar_submit($request):sf_runway_create($request,$video?$image:null);
        if(isset($job['spent'])){
            $job['spent']+=$job['exposure'];
            unset($job['exposure']);
        }
        sf_runway_log($job['stage'],'ok',$video?'Video task accepted. Waiting for processing.':'Speech task accepted. Waiting for processing.');
        $job['state']='pending';
        $job['next']=microtime(true)+5;
        sf_runway_save_job($job);
        return;
    }
    $job['next']=microtime(true)+5;
    sf_runway_save_job($job);
    $result=sf_runway_request('tasks/'.$job['task']);
    $status=$result['status']??'';
    if(in_array($status,['PENDING','THROTTLED','RUNNING'],true)){
        $fraction=min(1,max(0,(float)($result['progress']??0)));
        $job['state']=strtolower($status);
        $job['progress']=max($job['progress'],(int)round($avatar?25+$fraction*74:(isset($job['avatarId'])?$fraction*24:($video?$fraction*75:75+$fraction*24))));
    }elseif($status==='SUCCEEDED'){
        $url=$result['output'][0]??null;
        if(!is_string($url))throw new SfRunwayError('Runway returned no playable output.');
        $base=sf_runway_base($job);
        try{$ext=sf_runway_store($url,$base,$video);}
        catch(Throwable $error){sf_runway_problem('download',$error);throw $error;}
        sf_runway_log('download','ok',$video?'Video downloaded and verified.':'Voice audio downloaded and verified.');
        unset($job['task']);
        if($avatar){
            // The returned video already contains the exact narration. Never play a second
            // voice. Keep the measured take as a small caption analysis source.
            $job['state']='ready';$job['progress']=100;
            $job['analysisExt']=$job['audio'];
            $job['audio']='';
            sf_runway_log('delivery','ok','Synchronized avatar video ready.');
        }elseif(!$video&&isset($job['group'])){
            sf_runway_attach_take($job,$ext);
        }elseif(!$video&&isset($job['avatarId'])){
            $job['audio']=$ext;
            $take=sf_runway_take($base.'.'.$ext,$ext);
            if($take['credits']>$job['avatarCost'])throw new SfRunwayError('Narration too long for this avatar budget. Only speech was submitted.');
            if(isset($job['spent']))$job['target']=$job['spent']+$take['credits'];
            $job['avatarCost']=$take['credits'];
            $job['estimatedSeconds']=(int)ceil($take['seconds']);
            $job['stage']='avatar';$job['state']='queued';$job['progress']=25;$job['next']=0;
            sf_runway_log('avatar','ok','Measured the recording. Queued the speaking portrait.');
        }elseif($video&&!empty($job['audio'])){
            if(!is_file($base.'.'.$job['audio']))throw new SfRunwayError('The saved voice is unavailable.');
            $job['state']='ready';$job['progress']=100;
            sf_runway_log('delivery','ok','Video and saved voice are ready.');
        }elseif($video){
            $job['state']='queued';$job['stage']='voice';$job['progress']=75;$job['next']=0;
        }elseif(!empty($job['previewing'])){
            $job['audio']=$ext;
            $job['previewing']=false;
            $job['state']='draft';$job['stage']='video';$job['progress']=0;$job['next']=0;
            $job['revision']++;
            sf_runway_log('voice','ok','Voice preview ready. This recording will be used for the reviewed script.');
        }else{
            $job['audio']=($listener||$testFirst!==null||isset($job['catalogOwner']))?$ext:(sf_runway_mux($base,$ext)?'':$ext);
            $job['state']='ready';$job['progress']=100;
            sf_runway_log('delivery','ok',$listener?'Media ready. Playback still requires song completion.':'Video and speech are ready for preview.');
        }
    }else throw new SfRunwayError(in_array($status,['FAILED','CANCELED','CANCELLED'],true)
        ?'Runway stopped this task. Check its status before starting another render.':'Unexpected Runway task status.');
    $job['errors']=0;
    sf_runway_save_job($job);
    if($job['state']==='ready'&&!isset($job['play']))sf_runway_auto_catalog($job,$testFirst);
}

function sf_runway_step(string $id,bool $admin,?string $image=null,bool $personal=false): array {
    $state=sf_runway_read();
    $job=$state['jobs'][$id]??null;
    if(!$job||isset($job['play'])!==$personal||($personal&&($admin||$state['settings']['voice']!==$job['voice']))||!sf_runway_enabled()||(!$admin&&(!$job['auto']||$state['settings']['mode']!=='auto')))
        throw new SfRunwayError('Render unavailable.');
    return sf_runway_view(sf_runway_process($job,$image),$admin);
}

/** Call only after authorizing the job. Both studios use the same per-render lock and retry policy. */
function sf_runway_process(array $job,?string $image,?string $testFirst=null): array {
    $id=$job['id'];
    sf_runway_trace(sf_runway_job_scope($job),$id);
    if(isset($job['testOwner'])!==($testFirst!==null))throw new SfRunwayError('Render unavailable.');
    $bucket=sf_runway_job_bucket($job);
    $source=sf_runway_source($job['source']);
    if(!sf_runway_valid($job,$source))throw new SfRunwayError('The banner has changed.');
    if($job['state']==='draft')throw new SfRunwayError('Review the script and confirm the render first.');
    if(in_array($job['state'],['failed','ready'],true)||$job['next']>microtime(true))return $job;
    $lock=fopen(sf_runway_base($job).'.lock','c');
    if(!$lock)throw new SfRunwayError('Could not lock this clip.');
    try{
        if(!flock($lock,LOCK_EX|LOCK_NB))return $job;
        $job=sf_runway_read()[$bucket][$id]??throw new SfRunwayError('Render removed.');
        if(!in_array($job['state'],['ready','failed','draft'],true)&&$job['next']<=microtime(true)){
            try{sf_runway_advance($job,$source,$image,$testFirst);}
            catch(SfRunwayTemporary){
                $job['errors']=($job['errors']??0)+1;
                if($job['state']==='sending')sf_runway_fail($job,'Submission unconfirmed. Check the Runway dashboard before retrying.');
                elseif($job['errors']>=5)sf_runway_fail($job,'Cannot retrieve output. Check Runway before starting another render.');
                else{
                    sf_runway_log('poll','warning','Retrieval interrupted. Retrying in ten seconds without a new submission.');
                    $job['next']=microtime(true)+10;$job['state']='retrying';sf_runway_save_job($job);
                }
            }catch(SfRunwayRejected $e){sf_runway_fail($job,$e->getMessage(),true);}
            catch(SfRunwayError $e){sf_runway_fail($job,$e->getMessage());}
            catch(Throwable){sf_runway_fail($job,'The render stopped. Check Runway and local media storage.');}
        }
        return $job;
    }finally{fclose($lock);}
}

function sf_runway_remove(string $id,int $testOwner=0): void {
    $bucket=$testOwner?'tests':'jobs';
    $job=sf_runway_read()[$bucket][$id]??throw new SfRunwayError('Unknown clip.');
    if($testOwner&&$job['testOwner']!==$testOwner)throw new SfRunwayError('Unknown clip.');
    if(isset($job['play']))throw new SfRunwayError('Not a shared clip.');
    $base=sf_runway_base($job);
    $lock=fopen($base.'.lock','c');
    if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))throw new SfRunwayError('This clip is being processed. Try again shortly.');
    try{
        sf_runway_update(static function(&$state)use($id,$bucket){unset($state[$bucket][$id],$state['savedVideos'][$id]);});
        sf_runway_delete_files($job);
    }finally{fclose($lock);}
}
