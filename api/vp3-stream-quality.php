<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/vp3-operations.php';

// Aggregate public hosted playback only. A random receipt identifies one
// observation, never a person, song, provider ticket, IP, or browser session.
// Receipts are single use per outcome, capped and scoped to the current grant.
function sf_vp3_stream_quality_grant():?array {
    $s=sf_vp3_ops_read();
    return ($s['ops_version']??1)===2&&!empty($s['enabled'])&&empty($s['paused'])&&($s['access']??null)==='active'
        &&in_array('music',$s['scopes'],true)?$s:null;
}

function sf_vp3_stream_quality_file():string {
    $path=dirname(sf_vp3_ops_path()).'/stream-quality.json';
    if(is_link(dirname($path))||is_link($path)||is_link($path.'.lock'))throw new RuntimeException('Unsafe stream measurement file.');
    return $path;
}

// Called by the operations settings writer after consent changes. An in-flight
// update must finish before deletion. Late receipts cannot recreate the samples.
function sf_vp3_stream_quality_reset():void {
    $path=sf_vp3_stream_quality_file();
    if(!is_dir(dirname($path)))return;
    $lock=@fopen($path.'.lock','cb');
    if(!$lock)throw new RuntimeException('Unable to reset stream measurements.');
    try{
        if(!flock($lock,LOCK_EX)||(is_file($path)&&!@unlink($path)))throw new RuntimeException('Unable to reset stream measurements.');
    }finally{fclose($lock);}
}

function sf_vp3_stream_quality_read(string $grant,int $now):array {
    $path=sf_vp3_stream_quality_file();
    $saved=is_file($path)?json_decode((string)file_get_contents($path),true,12,JSON_THROW_ON_ERROR):[];
    $floor=($now-intval($now%300))-3300;
    $state=['grant'=>$grant,'since'=>$floor,'samples'=>[],'buckets'=>[]];
    if(($saved['grant']??'')!==$grant)return $state;
    $state['progress']=(int)($saved['progress']??0);
    foreach($saved['buckets'] as $at=>$bucket)if($at>=$floor&&$at<=$now)$state['buckets'][$at]=$bucket;
    foreach($saved['samples'] as $hash=>$sample)if($sample['expires']>$now&&isset($state['buckets'][$sample['bucket']]))$state['samples'][$hash]=$sample;
    return $state;
}

// Best effort. Neither a worker snapshot nor another listener can hold up a
// playback request. Atomic replacement keeps partial writes out of reports.
function sf_vp3_stream_quality_change(string $grant,callable $change):bool {
    $path=sf_vp3_stream_quality_file();
    $lock=@fopen($path.'.lock','cb');
    if(!$lock)return false;
    try{
        if(!flock($lock,LOCK_EX|LOCK_NB)||(sf_vp3_stream_quality_grant()['grant']??null)!==$grant)return false;
        $now=time();
        $state=sf_vp3_stream_quality_read($grant,$now);
        if(!$change($state,$now))return false;
        $temp=$path.'.'.bin2hex(random_bytes(12));
        $json=json_encode($state,JSON_THROW_ON_ERROR);
        if(@file_put_contents($temp,$json)!==strlen($json)||!@chmod($temp,0600))return false;
        return @rename($temp,$path);
    }finally{
        if(isset($temp)&&is_file($temp))@unlink($temp);
        fclose($lock);
    }
}

function sf_vp3_stream_quality_issue(array $connectionState,bool $failed=false):?string {
    try{
        $s=sf_vp3_stream_quality_grant();
        if(!$s)return null;
        require_once __DIR__.'/vp3-operations-worker.php';
        if(!hash_equals($s['binding'],sf_vp3_ops_binding($connectionState,[])))return null;
        $token=bin2hex(random_bytes(16));
        $capacity=false;
        $saved=sf_vp3_stream_quality_change($s['grant'],static function(array &$state,int $now)use($token,$failed,&$capacity):bool {
            // Keep the attempt denominator even when no observation receipt
            // fits. Missing outcomes must not be interpreted as starts.
            $capacity=count($state['samples'])<1024;
            $at=$now-$now%300;
            $state['buckets'][$at]??=['attempts'=>0,'starts'=>0,'failures'=>0,'stalls'=>0,'ms'=>[]];
            $state['buckets'][$at]['attempts']++;
            if($failed)$state['buckets'][$at]['failures']++;
            elseif($capacity)$state['samples'][hash('sha256',$token)]=['bucket'=>$at,'expires'=>$now+600,'outcome'=>false,'stall'=>false];
            return true;
        });
        return $saved&&!$failed&&$capacity?$token:null;
    }catch(Throwable){return null;}
}

function sf_vp3_stream_quality_observe(array $input):bool {
    if(count($input)!==3||!is_string($input['receipt']??null)||!preg_match('/^[a-f0-9]{32}$/D',$input['receipt'])
        ||!in_array($input['event']??null,['progress','failed','stall'],true)
        ||!is_int($input['ms']??null)||$input['ms']<0||$input['ms']>60000
        ||($input['event']==='progress')!==($input['ms']>0))return false;
    $s=sf_vp3_stream_quality_grant();
    if(!$s)return false;
    return sf_vp3_stream_quality_change($s['grant'],static function(array &$state,int $now)use($input):bool {
        $hash=hash('sha256',$input['receipt']);
        if(!isset($state['samples'][$hash]))return false;
        $sample=&$state['samples'][$hash];
        $bucket=&$state['buckets'][$sample['bucket']];
        if($input['event']==='stall'){
            if($sample['stall'])return false;
            $sample['stall']=true;
            $bucket['stalls']++;
        }else{
            if($sample['outcome'])return false;
            $sample['outcome']=true;
            if($input['event']==='progress'){
                $bucket['starts']++;
                // A grant-scoped counter proves later progress without exporting
                // an individual playback time, identity or recording.
                $state['progress']=($state['progress']??0)+1;
                // Upper edge of a 50ms bucket, capped at one minute.
                $ms=50*intdiv($input['ms']+49,50);
                $bucket['ms'][$ms]=($bucket['ms'][$ms]??0)+1;
            }else{
                $bucket['failures']++;
                unset($state['samples'][$hash]);
            }
        }
        if($sample['stall']&&$sample['outcome'])unset($state['samples'][$hash]);
        return true;
    });
}

// Twelve five-minute buckets, including the current partial bucket. P95 is
// measured to first forward playback progress, not a play request or seek.
function sf_vp3_stream_quality_snapshot(string $grant,bool $withProgress=false,bool $withEvidence=false):array {
    $now=time();
    $state=sf_vp3_stream_quality_read($grant,$now);
    $metrics=['stream_window_start'=>$state['since'],'stream_attempts'=>0,'stream_starts'=>0,
        'stream_failures'=>0,'stream_stalls'=>0,'stream_p95_ms'=>0];
    $hist=[];
    if($withEvidence)$metrics+=['stream_mature'=>0,'stream_missing'=>0];
    foreach($state['buckets'] as $at=>$bucket){
        // Even the last request in a five-minute bucket gets the full ten-minute
        // callback window. Keep this work entirely off the playback request.
        if($withEvidence&&$at+300+600<=$now){
            $metrics['stream_mature']+=$bucket['attempts'];
            $metrics['stream_missing']+=max(0,$bucket['attempts']-$bucket['starts']-$bucket['failures']);
        }
        foreach(['attempts','starts','failures','stalls'] as $key)$metrics['stream_'.$key]+=$bucket[$key];
        foreach($bucket['ms'] as $ms=>$qty)$hist[$ms]=($hist[$ms]??0)+$qty;
    }
    ksort($hist,SORT_NUMERIC);
    $rank=(int)ceil(.95*$metrics['stream_starts']);
    foreach($hist as $ms=>$qty)if(($rank-=$qty)<=0){$metrics['stream_p95_ms']=(int)$ms;break;}
    if($withProgress)$metrics['stream_progress']=(int)($state['progress']??0);
    return $metrics;
}
