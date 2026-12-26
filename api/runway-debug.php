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
        if(!in_array($stage,['settings','connection','reference','analysis','script','budget','video','poll','voice','download','delivery','storage','studio'],true)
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

/** Read-only health projection for Admin. No network requests, media, raw provider responses or account data. */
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
        $settings=array_intersect_key($state['settings'],SF_RUNWAY_DEFAULTS)+sf_runway_counters($state)+['cost'=>SF_RUNWAY_COST];
        if($checks['configured']&&$checks['enabled'])$balance=sf_runway_balance_report($state,sf_runway_balance_scope());
        if(!in_array($settings['voice'],SF_RUNWAY_VOICES,true))$settings['voice']='Custom voice';
        foreach(['jobs','tests','productions'] as $bucket)foreach($state[$bucket]??[] as $job){
            if(isset($job['catalogOwner'])&&($job['catalogOwner']!==$uid||time()-$job['created']>86400))continue;
            if(isset($job['testOwner'])&&$job['testOwner']!==$uid)continue;
            if((isset($job['play'])||isset($job['testOwner']))&&time()-$job['created']>86400)continue;
            $released=$job['reservation']['released']??0;
            $jobs[]=['scope'=>sf_runway_job_scope($job),
                'reserved'=>($job['reservation']['credits']??0)-$released,'released'=>$released,
                'ref'=>substr(hash('sha256','runway-debug:'.$job['id']),0,8),'created'=>$job['created'],
                'stage'=>$job['state']==='draft'?'review':$job['stage'],'state'=>$job['state'],
                'progress'=>(int)$job['progress'],'retry'=>(int)($job['errors']??0),
                'reuse'=>!empty($job['reuse']),'writer'=>$job['writer']??'',
                'available'=>$job['state']==='ready'&&sf_runway_complete($job)&&isset($sources[$job['source']])
                    &&sf_runway_valid($job,$sources[$job['source']]),
                'message'=>$job['state']==='failed'?sf_runway_debug_message($job['message']??'Render failed.'):''];
        }
        usort($jobs,static fn($a,$b)=>$b['created']<=>$a['created']);
    }catch(Throwable){$checks['index']=false;}
    return ['time'=>time(),'checks'=>$checks,'balance'=>$balance,'settings'=>$settings,'jobs'=>array_slice($jobs,0,16),'events'=>$events];
}
