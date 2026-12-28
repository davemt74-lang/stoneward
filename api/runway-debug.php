<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** Short local correlation codes only. Never persist a job ID, user ID, URL, request body or caption here. */
function sf_runway_trace(string $scope,string $id=''): void {
    $GLOBALS['sf_runway_trace']=[
        'scope'=>in_array($scope,['Studio','Test','Sample','Listener','Worker','Remix'],true)?$scope:'Studio',
        'ref'=>$id!==''?substr(hash('sha256','runway-debug:'.$id),0,8):'',
    ];
    unset($GLOBALS['sf_runway_problem']);
}

function sf_runway_debug_rows(): array {
    $file=SF_ROOT.'/storage/runway/diagnostics.json';
    $events=is_file($file)?json_decode((string)@file_get_contents($file),true):[];
    return array_values(array_filter(is_array($events)?$events:[],static fn($e)=>
        is_array($e)&&($e['time']??0)>time()-86400));
}

function sf_runway_debug_message(string $message): string {
    if(preg_match('~https?://|key_[a-z0-9]|bearer\s|@|data:|[a-z0-9_-]{40,}|[\x00-\x1f]~i',$message)||strlen($message)>500)
        return 'Details withheld. Check the provider and server configuration.';
    return $message;
}

/** Pass only fixed application messages. Keep logging isolated from paid job transactions. */
function sf_runway_log(string $stage,string $level,string $message,int $http=0,?int $elapsedMs=null): void {
    try{
        if(!in_array($stage,['settings','connection','trigger','reference','analysis','script','budget','scene','portrait','casting','video','avatar','poll','voice','download','delivery','storage','studio'],true)
            ||!in_array($level,['ok','warning','error','info'],true))return;
        $message=sf_runway_debug_message($message);
        $context=$GLOBALS['sf_runway_trace']??['scope'=>'Studio','ref'=>''];
        $entry=$context+['time'=>time(),'stage'=>$stage,'level'=>$level,'message'=>$message,
            'http'=>($http>=100&&$http<=599)?$http:null,'ms'=>$elapsedMs===null?null:max(0,$elapsedMs)];
        if($level==='error')$GLOBALS['sf_runway_problem']=$entry;
        $dir=SF_ROOT.'/storage/runway';
        if(!is_dir($dir)&&!@mkdir($dir,0700,true)&&!is_dir($dir))return;
        $lock=@fopen($dir.'/.diagnostics-lock','c');
        if(!$lock)return;
        try{
            if(!flock($lock,LOCK_EX))return;
            $events=sf_runway_debug_rows();
            array_unshift($events,$entry);
            $raw=json_encode(array_slice($events,0,120),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
            if(@file_put_contents($dir.'/.diagnostics-next',$raw)===strlen($raw))
                @rename($dir.'/.diagnostics-next',$dir.'/diagnostics.json');
        }finally{fclose($lock);}
    }catch(Throwable){/* A diagnostic write must never interrupt a paid task. */}
}

function sf_runway_problem(string $stage,Throwable $e): void {
    if(!empty($GLOBALS['sf_runway_problem']))return;
    if($e instanceof SfRunwayError)sf_runway_log($stage,'error',$e->getMessage(),(int)$e->getCode());
    elseif($e instanceof SfRunwayTemporary)sf_runway_log($stage,'error','Runway is temporarily unavailable. Check the connection before retrying.');
    else sf_runway_log($stage,'error','Could not complete this step. Check the server configuration and storage permissions.');
}

/* Only check the signed-in Admin's ability to test as a listener. Never identify a triggering account. */
function sf_runway_debug_account(int $uid): ?array {
    try{
        $q=sf_db()->prepare("SELECT u.display_name,p.listening_history_enabled,p.personalization_enabled
            FROM users u LEFT JOIN user_profiles p ON p.user_id=u.id
            WHERE u.id=? AND u.role='admin' AND u.status='active'");
        $q->execute([$uid]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        $q->closeCursor();
        if(!$row)return null;
        // A missing profile defaults to enabled, as in sf_privacy_default_profile().
        return ['history'=>(bool)($row['listening_history_enabled']??true),
            'personalization'=>(bool)($row['personalization_enabled']??true),
            'firstName'=>sf_runway_first_name($row['display_name']??'')!==''];
    }catch(Throwable){return null;}
}

function sf_runway_listener_status(int $uid,array $checks,?array $s,array $balance,array $events,int $heroUpdated): array {
    $last=null;
    $updated=max($heroUpdated,(int)strtotime($checks['updated']));
    $changed=false;
    $connection=null;
    foreach($events as $event){
        if($event['stage']==='settings'&&$event['level']==='ok')$changed=true;
        if($event['stage']==='connection'&&$connection===null&&!$changed)$connection=$event;
        if($event['stage']==='trigger'&&$last===null){
            $last=['time'=>$event['time'],'level'=>$event['level'],'message'=>sf_runway_debug_message($event['message']),
                'beforeSettings'=>$changed||$event['time']<$updated];
        }
    }
    $api=$balance['stale']?null:$balance['credits'];
    $left=$s?$s['budget']-$s['reserved']:0;
    [$status,$reason]=match(true){
        !$checks['index']||!$s=>['blocked','Check the Runway cache index.'],
        $s['mode']!=='auto'=>['off',($s['mode']==='library'?'Saved personal videos only. ':'Admin previews only. ').
            'Enable personal messages here and save to start listener renders.'],
        !$checks['configured']=>['blocked','Save your Runway developer key in AI Providers.'],
        !$checks['enabled']=>['blocked','Enable Runway ML in AI Providers.'],
        !$checks['curl']||!$checks['storage']||!$checks['banners']=>['blocked','Check the server and reference banner in Connection.'],
        $s['today']>=$s['daily']=>['blocked','Daily render limit reached. Resets at midnight UTC.'],
        $left<$s['voiceCost']=>['blocked','The local credit budget cannot reserve fresh speech.'],
        in_array($s['portraitMode']??'',['avatar','hybrid'],true)&&$left<$s['personalCost']=>['blocked','The local budget cannot reserve the avatar and voice.'],
        $api!==null&&$api<1=>['blocked','Runway has less than one API credit available.'],
        $connection&&$connection['level']==='error'&&in_array($connection['http'],[401,403],true)
            =>['blocked','Runway rejected the key. Check access in Connection.'],
        $left<$s['personalCost']||($api!==null&&$api<$s['personalCost'])=>['limited','Check the budget for a new video. A matching saved shot costs less.'],
        default=>['on','Starts halfway while learning, then adapts to measured render times.'],
    };
    return ['status'=>$status,'reason'=>$reason,'admin'=>sf_runway_debug_account($uid),'last'=>$last,
        'enabled'=>($s['mode']??null)==='auto','formats'=>array_map('sf_runway_format',array_keys(SF_RUNWAY_FORMATS))];
}

/** Read-only health projection for Admin. No network requests, media, raw provider responses or identities. */
function sf_runway_diagnostics(int $uid): array {
    $dir=SF_RUNWAY_DIR;
    $checks=['curl'=>function_exists('curl_init'),'storage'=>is_dir($dir)?is_writable($dir):is_writable(dirname($dir)),
        'index'=>false,'configured'=>false,'enabled'=>false,'updated'=>'','chat'=>[],'banners'=>null,'analyzed'=>0];
    $events=sf_runway_debug_rows();
    $settings=null;$jobs=[];
    $balance=['credits'=>null,'checkedAt'=>null,'stale'=>true];
    try{
        $key=sf_ai_provider_public('runway');
        $checks['configured']=$key['key_configured'];
        $checks['enabled']=$key['enabled'];
        $checks['updated']=$key['updated_at'];
        foreach(['openai'=>'OpenAI','anthropic'=>'Anthropic'] as $id=>$label){
            $provider=sf_ai_provider_public($id);
            if($provider['enabled']&&$provider['key_configured'])$checks['chat'][]=$label;
        }
    }catch(Throwable){}
    try{
        $sources=sf_runway_sources();
        $checks['banners']=count($sources);
    }catch(Throwable){$sources=[];}
    try{
        $state=sf_runway_read();
        $checks['index']=true;
        foreach($sources as $source)if(isset($state['references'][$source['sha']]))$checks['analyzed']++;
        $format=sf_runway_format($state['settings']['format']);
        $settings=array_intersect_key($state['settings'],SF_RUNWAY_DEFAULTS)+sf_runway_counters($state)+
            ['cost'=>SF_RUNWAY_COST,'personalCost'=>sf_runway_listener_cost($state,$format),'voiceCost'=>$format['voiceCost']];
        if(($state['quality']['mode']??'cinematic')!=='cinematic')$settings['portraitMode']=$state['quality']['mode'];
        if($checks['configured']&&$checks['enabled'])$balance=sf_runway_balance_report($state,sf_runway_balance_scope());
        if(!in_array($settings['voice'],SF_RUNWAY_VOICES,true))$settings['voice']='Custom voice';
        foreach(['jobs','tests','productions'] as $bucket)foreach($state[$bucket]??[] as $job){
            if(isset($job['catalogOwner'])&&($job['catalogOwner']!==$uid||time()-$job['created']>86400))continue;
            if(isset($job['testOwner'])&&$job['testOwner']!==$uid)continue;
            if((isset($job['play'])||isset($job['testOwner']))&&time()-$job['created']>86400)continue;
            $released=$job['reservation']['released']??0;
            $stages=sf_runway_production_stages($job,true);
            $jobs[]=['scope'=>sf_runway_job_scope($job),'stages'=>$stages,
                'words'=>empty($job['line'])?0:count(preg_split('/\s+/u',trim($job['line'])))+
                    (int)(isset($job['play'])||isset($job['testOwner'])),
                'reserved'=>($job['reservation']['credits']??0)-$released,'released'=>$released,
                'ref'=>substr(hash('sha256','runway-debug:'.$job['id']),0,8),'created'=>$job['created'],
                'stage'=>$job['state']==='draft'?'review':($job['designStage']??$job['stage']),'state'=>$job['state'],
                'progress'=>(int)$job['progress'],'retry'=>(int)($job['errors']??0),
                'reuse'=>!empty($job['reuse']),'writer'=>$job['writer']??'',
                'available'=>$job['state']==='ready'&&sf_runway_complete($job)&&isset($sources[$job['source']])
                    &&sf_runway_valid($job,$sources[$job['source']]),
                'message'=>$job['state']==='failed'?sf_runway_debug_message($job['message']??'Render failed.'):'']+sf_runway_timing($job)
                +($bucket==='jobs'&&!empty($job['auto'])&&isset($job['play'])?['playback'=>sf_runway_playback_report($state,$job)]:[]);
        }
        usort($jobs,static fn($a,$b)=>$b['created']<=>$a['created']);
    }catch(Throwable){$checks['index']=false;}
    $listener=sf_runway_listener_status($uid,$checks,$settings,$balance,$events,(int)($state['heroUpdated']??0));
    if(isset($state))foreach($listener['formats'] as $index=>$spec){
        $listener['formats'][$index]['maxCost']=sf_runway_listener_cost(['direction'=>['sourcing'=>'new']]+$state,$spec);
        if(isset($settings['portraitMode']))$listener['formats'][$index]['portraitCost']=$spec['voiceCost']+sf_runway_avatar_limit($spec);
    }
    $listener+=['interval'=>sf_video_interval($state??[]),'sponsoredOnly'=>sf_video_sponsored_only($state??[]),
        'options'=>sf_runway_direction_options(),'direction'=>sf_runway_preferences($state['direction']??[])];
    return ['time'=>time(),'checks'=>$checks,'balance'=>$balance,'settings'=>$settings,'listener'=>$listener,
        'jobs'=>array_slice($jobs,0,16),'events'=>$events];
}
