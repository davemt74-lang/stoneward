<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

function sf_runway_model_label(array $job): string {
    return ($job['kind']??'')==='avatar'?'Runway GWM-1 Avatar':(SF_RUNWAY_PICTURES[$job['model']??'gen4_turbo'][0]??SF_RUNWAY_MODEL_LABEL);
}

/** Keep all private production IDs out of the streaming job pool. */
function sf_runway_job_bucket(array $job): string {
    return isset($job['catalogOwner'])?'productions':(isset($job['testOwner'])?'tests':'jobs');
}

function sf_runway_job_scope(array $job): string {
    return isset($job['catalogOwner'])?'Remix':(isset($job['testOwner'])?'Test':(isset($job['play'])?'Listener':'Sample'));
}

function sf_runway_voice_labels(int $uid): array {
    $labels=array_combine(SF_RUNWAY_VOICES,SF_RUNWAY_VOICES);
    if($uid){
        foreach(sf_runway_voice_list($uid) as $clone)
            if($clone['status']==='READY')$labels[$clone['value']]=$clone['name'].' · My voice';
    }
    return $labels;
}

function sf_runway_voice_allowed(int $uid,string $voice): bool {
    return in_array($voice,SF_RUNWAY_VOICES,true)||($uid>0&&isset(sf_runway_voice_labels($uid)[$voice]));
}

/** DDD changes only the default on future jobs. The media, scripts and limits of existing jobs remain intact. */
function sf_runway_choose_voice(int $uid,string $value): void {
    if($uid<1||!sf_runway_voice_allowed($uid,$value))throw new SfRunwayError('Choose a ready voice from your saved Runway project.');
    sf_runway_update(static function(&$state)use($uid,$value){
        if(!sf_runway_voice_allowed($uid,$value))throw new SfRunwayError('Voice unavailable. Refresh and choose another.');
        $state['settings']['voice']=$value;
    });
    sf_runway_log('voice','ok','Default voice saved for new video requests.');
}

function sf_runway_production_text(mixed $value,int $min,int $max,string $label): string {
    $text=is_string($value)?trim($value):'';
    $length=sf_runway_length($text);
    if($length<$min||$length>$max||sf_runway_unsafe_text($text))
        throw new SfRunwayError('Enter a plain-text '.$label.' between '.$min.' and '.$max.' characters.');
    return $text;
}

function sf_runway_production_title(array $job): string {
    $title=trim((string)($job['title']??''));
    if($title==='')$title=(sf_runway_scenes()[$job['scene']][0]??'Hero').' · '.sf_runway_job_scope($job);
    return sf_clean_text($title,90);
}

function sf_runway_production_available(array $job,int $uid,?array $context): bool {
    if(isset($job['play'])||$uid<1)return false;
    if(isset($job['testOwner']))return $context&&sf_runway_test_valid($job,$context);
    if(isset($job['catalogOwner']))return $job['catalogOwner']===$uid&&time()-$job['created']<=86400;
    return true;
}

function sf_runway_save_render(array $user,string $id,mixed $title): void {
    $state=sf_runway_read();
    $uid=(int)$user['id'];
    $job=$state['jobs'][$id]??$state['tests'][$id]??$state['productions'][$id]??null;
    $context=isset($job['testOwner'])?sf_runway_test_context($user):null;
    if(!$job||!sf_runway_production_available($job,$uid,$context))throw new SfRunwayError('Render unavailable.');
    if($context)$job['line']=sf_runway_narration($context['first'],$job['line']);
    $name=$title===null?sf_runway_production_title($job):sf_runway_production_text($title,1,90,'title');
    sf_runway_catalog_save($uid,$job,$name);
    sf_runway_log('storage','ok','Video saved to the private catalog.');
}

function sf_runway_auto_catalog(array $job,?string $testFirst): void {
    $uid=$job['catalogOwner']??$job['testOwner']??$job['sampleOwner']??0;
    if(!$uid||isset($job['play']))return;
    // Never downgrade a paid, completed render if the separate catalog copy fails.
    try{
        if(!isset($job['catalogOwner'])&&empty(sf_runway_read()['catalogAuto'][$uid]))return;
        if(isset($job['testOwner'])){
            sf_runway_test_recheck($job);
            $job['line']=sf_runway_narration($testFirst??'',$job['line']);
        }
        sf_runway_catalog_save($uid,$job,sf_runway_production_title($job));
        sf_runway_log('storage','ok','Automatically saved the finished video to the private catalog.');
    }catch(Throwable){
        sf_runway_log('storage','warning','Render complete. Automatic save failed. Check private storage and use Save to catalog to retry.');
    }
}

function sf_runway_production_studio(array $user): array {
    $uid=(int)$user['id'];$state=sf_runway_read();$sources=sf_runway_sources();
    $renders=[];$catalog=[];$saved=[];
    foreach(array_reverse($state['listenerArchive']??[]) as $archive){
        if(isset($archive['adminOwner'])&&$archive['adminOwner']!==$uid)continue;
        $catalog[]=sf_runway_archive_view($archive);
    }
    $labels=sf_runway_voice_labels($uid);
    try{$context=empty($state['tests'])?null:sf_runway_test_context($user);}
    catch(Throwable){$context=null;}
    foreach(array_reverse($state['catalog']??[]) as $item){
        if($item['owner']!==$uid)continue;
        $saved[$item['job']]=$item['id'];
        $active=isset($sources[$item['source']])&&sf_runway_valid($item,$sources[$item['source']]);
        $catalog[]=sf_runway_catalog_view($item)+['canRemix'=>$active&&!$item['archived'],'model'=>sf_runway_model_label($item)];
    }
    foreach(['jobs','tests','productions'] as $bucket)foreach($state[$bucket]??[] as $job){
        if(!sf_runway_production_available($job,$uid,$context)||$job['state']==='draft')continue;
        $id=$job['id'];
        $source=$sources[$job['source']]??[];
        $active=$source&&sf_runway_valid($job,$source);
        $available=$active&&sf_runway_complete($job);
        $media='../api/runway-media.php?id='.$id;
        $renders[]=['id'=>$id,'scope'=>sf_runway_job_scope($job),'title'=>sf_runway_production_title($job),
            'stages'=>sf_runway_production_stages($job),'performance'=>$job['performance']??null,'regenerate'=>$job['regenerate']??null,
            'state'=>$job['state'],'stage'=>$job['designStage']??$job['stage'],'created'=>$job['created'],'progress'=>(int)$job['progress'],
            'message'=>sf_runway_debug_message($job['message']??''),'scene'=>$job['scene'],'voice'=>$job['voice'],
            'model'=>sf_runway_model_label($job),'savedId'=>$saved[$id]??'','available'=>$available,
            'poster'=>$active?sf_runway_reference($job['source'],$source)['url']:'',
            'video'=>$available?$media:'','audio'=>($available&&$job['audio'])?$media.'&voice=1':'']+sf_runway_timing($job)+($available?sf_runway_shots($job,$media):[]);
    }
    usort($renders,static fn($a,$b)=>$b['created']<=>$a['created']);
    return ['autoSave'=>!empty($state['catalogAuto'][$uid]),'voices'=>array_keys($labels),'voiceLabels'=>$labels,
        'cost'=>SF_RUNWAY_COST,'enabled'=>sf_runway_enabled(),'model'=>SF_RUNWAY_MODEL_LABEL,
        'formats'=>array_map('sf_runway_format',array_keys(SF_RUNWAY_FORMATS)),'renders'=>$renders,'catalog'=>$catalog];
}

/** Prepare the previously rendered component outside the index lock. The copy is private
 * to this remix, so removing or archiving the original later cannot break playback. */
function sf_runway_remix_copy(array $parent,string $component): string {
    $source=sf_runway_catalog_dir($parent).'/'.$component;
    $size=@filesize($source);
    if(!$size||!is_file($source)||is_link($source))
        throw new SfRunwayError('The original media is missing. Choose another video.');
    $temp=SF_RUNWAY_DIR.'/.remix-'.bin2hex(random_bytes(16));
    if(!@copy($source,$temp)||@filesize($temp)!==$size){
        @unlink($temp);
        throw new SfRunwayError('Could not copy the original media. Check available storage.');
    }
    return $temp;
}

/** The client chooses the revision. The server resolves the source, unchanged media,
 * credit amount and account on every new submission, including concurrent retries. */
function sf_runway_remix(int $uid,string $id,array $body): string {
    $token=$body['token']??null;
    if(($body['confirmed']??false)!==true||!is_string($token)||!preg_match('/^[0-9a-f]{32}$/D',$token))
        throw new SfRunwayError('Confirm the new render before submitting.');
    $mode=$body['regenerate']??'both';
    if(!in_array($mode,['voice','video','both'],true))
        throw new SfRunwayError('Choose voice, video or both.');
    $voice=$body['voice']??null;
    if(!is_string($voice)||($mode!=='video'&&!sf_runway_voice_allowed($uid,$voice)))
        throw new SfRunwayError('Choose a ready voice.');
    $edit=[
        'parent'=>$id,'regenerate'=>$mode,'voice'=>$voice,
        'title'=>sf_runway_production_text($body['title']??null,1,90,'title'),
        'prompt'=>sf_runway_production_text($body['prompt']??null,10,900,'video prompt'),
        'line'=>sf_runway_production_text($body['line']??null,4,max(array_column(SF_RUNWAY_FORMATS,'maxCharacters')),'voice script')
    ];
    $jobId=substr(hash('sha256','remix|'.$uid.'|'.$token),0,32);
    sf_runway_trace('Remix',$jobId);
    $match=static function(array $state)use($uid,$jobId,$edit): bool {
        $prior=$state['productions'][$jobId]??null;
        if(!$prior){
            // A copied production may have been cleaned up since the first confirmation.
            if(isset($state['remixConfirmations'][$jobId])||sf_runway_catalog_existing($state,$uid,$jobId))
                throw new SfRunwayError('Already submitted. Review the saved version in your catalog.');
            return false;
        }
        if($prior['catalogOwner']!==$uid||array_diff_assoc($edit,$prior+['regenerate'=>'both']))
            throw new SfRunwayError('This confirmation was used for another revision. Review the catalog.');
        return true;
    };
    $state=sf_runway_read();
    if($match($state))return $jobId;
    $original=sf_runway_catalog_owned($state,$uid,$id);
    if($original['archived'])throw new SfRunwayError('Restore this video before creating a new version.');
    if($mode!=='both'&&!in_array($original['audio'],['mp3','wav'],true))
        throw new SfRunwayError('This video has embedded audio. Regenerate both tracks.');
    if(($mode==='video'&&($edit['line']!==$original['line']||$voice!==$original['voice']))||
        ($mode==='voice'&&$edit['prompt']!==$original['prompt']))
        throw new SfRunwayError('The preserved component changed. Choose both to regenerate the entire video.');
    $spec=sf_runway_format($original['format']??'short');
    $timing=sf_runway_timing($original);
    sf_runway_production_text($edit['line'],4,$spec['maxCharacters'],'voice script');
    $speech=$mode==='video'?0:sf_runway_speech_cost($edit['line']);
    $cost=($mode==='voice'?0:$timing['seconds']*5)+$speech;
    if(!sf_runway_room($state,$cost))throw new SfRunwayError('The daily render limit or total budget has been reached.');
    $source=sf_runway_source($original['source']);
    if(!sf_runway_valid($original,$source))throw new SfRunwayError('The original published reference image has changed.');
    $image=$mode==='voice'?null:sf_runway_image($source);
    if(sf_runway_refresh_balance(true)['balance']<$cost)
        throw new SfRunwayError('The Runway balance is too low for this revision.');
    $temp=$mode==='both'?null:sf_runway_remix_copy($original,$mode==='voice'?'video':'audio');
    try{
        $job=sf_runway_update(static function(&$state)use($uid,$id,$edit,$match,$jobId,$original,$source,$voice,$cost,$speech,$mode,$temp,$timing){
            if($match($state))return null;
            $parent=sf_runway_catalog_owned($state,$uid,$id);
            if($parent!==$original||!sf_runway_valid($parent,$source)||($mode!=='video'&&!sf_runway_voice_allowed($uid,$voice)))
                throw new SfRunwayError('The selected video or voice changed. Review the catalog.');
            $job=$edit+$timing+[
                'catalogOwner'=>$uid,'id'=>$jobId,'reservation'=>sf_runway_reserve($state,$cost)+['speech'=>$speech],
                'source'=>$parent['source'],'sha'=>$parent['sha'],'scene'=>$parent['scene'],
                'auto'=>false,'state'=>'queued','progress'=>0,'stage'=>$mode==='voice'?'voice':'video',
                'created'=>time(),'next'=>0,'audio'=>$mode==='video'?$parent['audio']:''
            ];
            if(isset($parent['actionTrack']))$job['actionTrack']=$parent['actionTrack'];
            if($edit['line']===$parent['line']&&isset($parent['actions']))$job['actions']=$parent['actions'];
            if($edit['prompt']!==$parent['prompt'])$job['performance']=['topic'=>'custom','tone'=>'custom','variant'=>'custom','movement'=>'Custom motion prompt'];
            else $job+=array_intersect_key($parent,array_flip(['performance','motionVersion']));
            $job['estimatedSeconds']=max(1,(int)ceil(count(preg_split('/\s+/u',$edit['line']))/2.45));
            if($mode==='voice'){
                $job['shotIds']=$parent['shotIds']??[];
                $job['originalShot']=$parent['originalShot']??$parent['job'];
            }
            if($temp&&!@rename($temp,sf_runway_base($job).'.'.($mode==='voice'?'mp4':$parent['audio'])))
                throw new SfRunwayError('Could not keep the original media. Check available storage.');
            $state['remixConfirmations'][$jobId]=true;
            return $state['productions'][$jobId]=$job;
        });
    }finally{
        if($temp&&is_file($temp))@unlink($temp);
    }
    if($job)sf_runway_process($job,$image);
    return $jobId;
}

function sf_runway_production_step(int $uid,string $id): void {
    $job=sf_runway_read()['productions'][$id]??null;
    if(!$job||$uid<1||($job['catalogOwner']??0)!==$uid||time()-$job['created']>86400||!sf_runway_enabled())
        throw new SfRunwayError('Revision unavailable.');
    sf_runway_process($job,null);
}
