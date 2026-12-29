<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/api/vp3-music-core.php';
header('Cache-Control: no-store, private');header('X-Content-Type-Options: nosniff');
try{
    $method=$_SERVER['REQUEST_METHOD']??'GET';
    if($method==='GET'){
        $me=sf_admin_require_auth(false);
        if(($_GET['action']??null)==='provider_artwork'){
            if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
            require_once SF_ROOT.'/api/vp3-catalog-preview.php';
            [$mime,$image]=sf_vp3_preview_read($_GET,['site_base_url'=>sf_public_base_url()]);
            header("Content-Security-Policy: default-src 'none'; sandbox");
            header('Cross-Origin-Resource-Policy: same-origin');
            header('Content-Type: '.$mime);
            header('Content-Length: '.strlen($image));
            echo $image;exit;
        }
        if(($_GET['action']??null)==='artwork'){
            if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
            require_once SF_ROOT.'/api/vp3-music-export-source.php';
            sf_vp3_mapping_serve($_GET);
        }
        if(array_diff(array_keys($_GET),['action'])||($_GET['action']??'status')!=='status')sf_vp3_music_fail('unsupported_action','Use the connection status request.');
        sf_json_response(sf_vp3_music_status((int)$me['id'],sf_public_base_url()));
    }
    if($method!=='POST')sf_json_response(['ok'=>false,'code'=>'method_not_allowed','message'=>'Use GET or POST.'],405);
    $me=sf_admin_require_auth(true);
    if($_GET)sf_vp3_music_fail('invalid_request','Send action fields in the JSON request.');
    $contentType=strtolower(trim(explode(';',(string)($_SERVER['CONTENT_TYPE']??''))[0]));
    if($contentType==='multipart/form-data'){
        $body=$_POST;
        if(($body['action']??null)!=='set_artwork'||!is_string($body['expected_revision']??null)
            ||!ctype_digit($body['expected_revision']))sf_vp3_music_fail('invalid_request','Choose an artwork file within the server upload limit.');
        $body['expected_revision']=(int)$body['expected_revision'];
    }else{
        if($contentType!=='application/json')sf_vp3_music_fail('invalid_request','Use a JSON request.',415);
        $stream=fopen('php://input','rb');$raw=stream_get_contents($stream,1048577);fclose($stream);
        if(!is_string($raw)||strlen($raw)>1048576)sf_vp3_music_fail('request_too_large','This request is too large.',413);
        try{$body=json_decode($raw,true,32,JSON_THROW_ON_ERROR);}catch(Throwable){$body=null;}
        if(strlen($raw)>65536&&(!isset($body['batch']['manifest'])||!in_array($body['action']??null,['publish','refresh_mapping'],true)))sf_vp3_music_fail('request_too_large','This request is too large.',413);
        if(!is_array($body)||array_is_list($body))sf_vp3_music_fail('invalid_request','Use a JSON object.');
    }
    // Explicit trusted PHP dependency for the isolated integration fixture; never supplied by HTTP or environment.
    $context=function_exists('sf_vp3_music_runtime_context')?sf_vp3_music_runtime_context():[];
    $context=is_array($context)?$context:[];
    if($contentType==='multipart/form-data')$context['artwork_files']=$_FILES;
    if(in_array($body['action']??null,['connect','pair_start','pair_poll','pair_cancel','disconnect','dashboard','activate_hosting','publish_catalog','publish','set_artwork','set_primary','refresh_mapping','catalog','import','resume',
        'sync_inventory','sync_preview','sync_configure','sync_run','sync_retry','sync_attach','connect_health','artist_preview','artist_submit',
        'artist_withdraw','edition_pilot','listening_report','recovery_policy','selection_patch'],true))
        $context['site_base_url']=sf_public_base_url();
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    require_once SF_ROOT.'/api/vp3-connect-tools.php';
    sf_json_response(sf_vp3_tools_dispatch($body,(int)$me['id'],$context));
}catch(SfVp3MusicException $error){
    $payload=['ok'=>false,'protocol'=>SF_VP3_MUSIC_PROTOCOL,'code'=>$error->publicCode,'message'=>$error->getMessage(),'retryable'=>$error->retryable];
    if($error->provider){
        $payload['provider']=$error->provider;
        if(isset($error->provider['retry_after']))header('Retry-After: '.$error->provider['retry_after']);
    }
    try{$payload['pending']=sf_vp3_music_pending_projection(sf_vp3_music_read_state());}catch(Throwable){}
    sf_json_response($payload,$error->httpStatus);
}catch(Throwable){sf_json_response(['ok'=>false,'protocol'=>SF_VP3_MUSIC_PROTOCOL,'code'=>'music_connection_unavailable',
    'message'=>'The music connection could not be updated. Check its status before retrying.','retryable'=>true],503);}
