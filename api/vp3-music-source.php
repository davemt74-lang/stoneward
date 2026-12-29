<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once __DIR__.'/vp3-listening-recovery.php';
header('Cache-Control: no-store, private');header('X-Content-Type-Options: nosniff');
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'||array_diff(array_keys($_GET),['track_id']))
    sf_json_response(['ok'=>false,'code'=>'method_not_allowed','message'=>'Use a public track identifier.'],405);
require_once __DIR__.'/vp3-hosted-playback.php';
$id=$_GET['track_id']??null;
if(!is_string($id)||!preg_match('/^[a-zA-Z0-9_-]{1,100}$/D',$id))sf_json_response(['ok'=>false,'code'=>'source_unavailable','message'=>'This song is unavailable.'],404);
try{
    $track=function_exists('sf_seo_public_track')?sf_seo_public_track($id):(sf_track_map()[$id]??null);
    $preview=function_exists('sf_guest_preview_required')&&sf_guest_preview_required();
    $hosted=is_array($track)&&sf_track_is_vp3_hosted($track);
    $siteTest=$hosted&&!$preview&&(sf_current_user()['role']??'')==='admin';
    if($preview&&!$hosted)
        sf_json_response(['ok'=>false,'code'=>'sign_in_required','message'=>'Sign in to play this provider recording.'],403);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $state=sf_vp3_music_read_state();
    $extra=[];
    $measure=$hosted&&!$siteTest&&($_SERVER['HTTP_X_STREAM_QUALITY']??'')==='1'
        &&($_SERVER['HTTP_SEC_FETCH_SITE']??'same-origin')==='same-origin'&&is_file(__DIR__.'/vp3-stream-quality.php');
    if($measure)require_once __DIR__.'/vp3-stream-quality.php';
    try{
        $source=is_array($track)?sf_vp3_music_source_for_track($track,$state):null;
        if($source&&$hosted)$source=sf_vp3_hosted_playback_source($track,$state,$source,$preview,siteTest:$siteTest);
    }catch(Throwable $error){
        if($measure)sf_vp3_stream_quality_issue($state,true);
        throw $error;
    }
    if(!$source){
        // Known hosted tracks can fail before ticket exchange. Count those
        // failures once without counting unknown or non-public identifiers.
        if($measure)sf_vp3_stream_quality_issue($state,true);
        sf_json_response(['ok'=>false,'code'=>'source_unavailable','message'=>'This VP3 song is unavailable.'],404);
    }
    if($hosted){
        if($measure&&($receipt=sf_vp3_stream_quality_issue($state)))$extra['quality_receipt']=$receipt;
    }else{
        $digest=sf_vp3_recovery_digest($state,$source,$id);
        if($digest)$source['recovery_sha256']=$digest;
    }
    sf_json_response(['ok'=>true,'protocol'=>SF_VP3_MUSIC_PROTOCOL,'source'=>$source]+$extra);
}catch(SfVp3MusicException $e){
    // Forward only a bounded category, status and retry interval. The provider
    // diagnostics, site binding and failure details belong to the admin.
    $status=$e->provider['status']??$e->httpStatus;
    if(!in_array($status,[401,403,404,406,409,410,429,500,502,503,504],true))$status=404;
    $retryable=$status===429||($status>=500&&$e->retryable);
    $code=match($status){
        401,403,406=>'source_denied',429=>'source_busy',500,502,503,504=>'source_interrupted',
        default=>'source_unavailable'
    };
    $reply=['ok'=>false,'code'=>$code,'retryable'=>$retryable,
        'message'=>$retryable?'VP3 is temporarily unavailable. Try again later.':'This VP3 song is unavailable.'];
    $delay=$e->provider['retry_after']??0;
    if($retryable&&is_int($delay)&&$delay>0){
        header('Retry-After: '.$delay);
        $reply['details']=['retry_after_seconds'=>$delay];
    }
    sf_json_response($reply,$status);
}catch(Throwable){sf_json_response(['ok'=>false,'code'=>'source_interrupted','retryable'=>true,'message'=>'Playback could not be confirmed.'],503);}
