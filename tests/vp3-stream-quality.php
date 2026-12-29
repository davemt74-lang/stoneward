<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
define('SF_ROOT',sys_get_temp_dir().'/sw-stream-'.bin2hex(random_bytes(8)));
mkdir(SF_ROOT.'/storage/vp3-music',0700,true);
require_once dirname(__DIR__).'/api/vp3-stream-quality.php';
require_once dirname(__DIR__).'/api/vp3-operations-worker.php';
function sf_public_base_url():string{return 'https://music.example.com';}
function checkStream(bool $ok,string $label):void{
    if(!$ok)throw new RuntimeException($label);
    echo "PASS $label\n";
}
try{
    $state=['revision'=>12,'connection'=>['origin'=>sf_public_base_url(),'state'=>'ready','environment'=>'production',
        'installation_id'=>'install','site_id'=>'site','site_revision'=>13,'workspace_id'=>1,'provider_url'=>SF_VP3_CONNECT_PROVIDER]];
    $s=['grant'=>bin2hex(random_bytes(16)),'key'=>bin2hex(random_bytes(32)),'instance'=>bin2hex(random_bytes(16)),
        'seq'=>1,'enabled'=>true,'ops_version'=>2,'access'=>'active','scopes'=>['music'],'since'=>time(),'binding'=>sf_vp3_ops_binding($state,[])];
    checkStream(sf_vp3_stream_quality_issue($state)===null,'No measurement without a site grant');
    foreach([['enabled'=>false],['access'=>'pending'],['paused'=>true],['ops_version'=>1],['scopes'=>['health']],['binding'=>'other']] as $override){
        sf_vp3_ops_write($override+$s);
        if(sf_vp3_stream_quality_issue($state)!==null)throw new RuntimeException('Invalid scope or binding');
    }
    checkStream(!is_file(sf_vp3_stream_quality_file()),'Paused, unapproved, old-version, foreign, disabled and unshared sites stay silent');
    sf_vp3_ops_write($s);
    $submit=static fn(string $receipt,string $event,int $ms=0)=>sf_vp3_stream_quality_observe(compact('receipt','event','ms'));
    for($i=1;$i<=20;$i++){
        $token=sf_vp3_stream_quality_issue($state);
        if(!$token||!$submit($token,'progress',$i*101))throw new RuntimeException('Missing observation');
    }
    checkStream(!$submit($token,'progress',9)&&!$submit($token,'failed')&&$submit($token,'stall')&&!$submit($token,'stall'),
        'Progress and stalls are independent and each counts only once');
    $receipt=sf_vp3_stream_quality_issue($state);
    checkStream(!sf_vp3_stream_quality_observe(['receipt'=>$receipt,'event'=>'progress','ms'=>30,'name'=>'private'])
        &&!$submit($receipt,'progress',60001)&&!$submit($receipt,'progress')&&!$submit(str_repeat('b',32),'failed')
        &&!$submit($receipt,'unknown')&&$submit($receipt,'failed')&&!$submit($receipt,'failed'),'Reject unsolicited, malformed and replayed reports');
    sf_vp3_stream_quality_issue($state,true);
    $metrics=sf_vp3_stream_quality_snapshot($s['grant']);
    checkStream($metrics['stream_attempts']===22&&$metrics['stream_starts']===20&&$metrics['stream_failures']===2
        &&$metrics['stream_stalls']===1&&$metrics['stream_p95_ms']===1950&&$metrics['stream_window_start']>=time()-3600,
        'Five-minute buckets report startup p95, server and player failures and affected attempts');
    checkStream(sf_vp3_stream_quality_snapshot($s['grant'],true)['stream_progress']===20,'Only confirmed progress advances the negotiated counter');
    $text=file_get_contents(sf_vp3_stream_quality_file());
    checkStream(!str_contains($text,$token)&&!str_contains($text,$s['key'])&&!str_contains($text,'site_id')
        &&count($metrics)===6&&count(array_filter($metrics,'is_int'))===6,'No listener, recording or raw receipt data shared');
    checkStream(sf_vp3_stream_quality_snapshot('foreign')['stream_attempts']===0
        &&!sf_vp3_stream_quality_read($s['grant'],time()+3601)['buckets'],'Grant rotation and expiry isolate reports');
    $token=sf_vp3_stream_quality_issue($state);
    sf_vp3_ops_write(['scopes'=>['health']]+$s);
    checkStream(!$submit($token,'stall'),'Revocation disallows delayed observations');
    sf_vp3_stream_quality_reset();
    sf_vp3_ops_write($s);
    checkStream(!$submit($token,'stall')&&sf_vp3_stream_quality_snapshot($s['grant'])['stream_attempts']===0,
        'Reapproval cannot resurrect samples or previous receipts');
    sf_vp3_stream_quality_change($s['grant'],static function(array &$saved,int $now):bool {
        $at=$now-$now%300;
        $saved['buckets'][$at]=['attempts'=>1024,'starts'=>0,'failures'=>0,'stalls'=>0,'ms'=>[]];
        $saved['samples']=array_fill(0,1024,['bucket'=>$at,'expires'=>$now+600,'outcome'=>false,'stall'=>false]);
        return true;
    });
    checkStream(sf_vp3_stream_quality_issue($state)===null&&sf_vp3_stream_quality_snapshot($s['grant'])['stream_attempts']===1025
        &&sf_vp3_stream_quality_snapshot($s['grant'],true)['stream_progress']===0,'Receipt capacity retains missing outcomes and cannot grant recovery');
    sf_vp3_stream_quality_change($s['grant'],static function(array &$saved,int $now):bool {
        $at=$now-$now%300;
        $saved['buckets'][$at-900]=['attempts'=>10,'starts'=>6,'failures'=>1,'stalls'=>2,'ms'=>[300=>6]];
        $saved['buckets'][$at-600]=['attempts'=>3,'starts'=>0,'failures'=>0,'stalls'=>0,'ms'=>[]];
        return true;
    });
    $observed=sf_vp3_stream_quality_snapshot($s['grant'],true,true);
    checkStream($observed['stream_mature']===10&&$observed['stream_missing']===3,
        'Only settled buckets count missing outcomes, with no double count for stalls');
    checkStream(!isset(sf_vp3_stream_quality_snapshot($s['grant'],true)['stream_missing']),
        'older peers omit the callback evidence fields');
    $lock=fopen(sf_vp3_stream_quality_file().'.lock','cb');flock($lock,LOCK_EX);
    checkStream(sf_vp3_stream_quality_issue($state)===null,'Contended observation storage never blocks playback');
    fclose($lock);
}finally{
    foreach(glob(SF_ROOT.'/storage/vp3-music/*') as $file)unlink($file);
    rmdir(SF_ROOT.'/storage/vp3-music');rmdir(SF_ROOT.'/storage');rmdir(SF_ROOT);
}
