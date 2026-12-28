<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once __DIR__.'/stoneward-vp3-core.php';

header('X-Content-Type-Options: nosniff');
try{
    if(!sf_installed())throw new SfVp3ListenerError('unavailable',503);
    $method=$_SERVER['REQUEST_METHOD']??'GET';
    if($_GET)throw new SfVp3ListenerError('invalid_request',400);
    if($method==='GET')sf_json_response(sf_vp3_listener_discovery(sf_vp3_listener_identity()));
    if($method!=='POST'){
        header('Allow: GET, POST');
        throw new SfVp3ListenerError('method_not_allowed',405);
    }
    if(strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json')
        throw new SfVp3ListenerError('json_required',415);
    $raw=file_get_contents('php://input',false,null,0,4097);
    if($raw===false||strlen($raw)>4096)throw new SfVp3ListenerError('invalid_request',400);
    $body=json_decode($raw,true,8);
    if(!is_array($body)||!is_string($body['action']??null))throw new SfVp3ListenerError('invalid_request',400);
    $authorization=$_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'';
    if($authorization!==''&&!preg_match('/\ABearer (sw2_[A-Za-z0-9_-]{43})\z/',$authorization,$matches))
        throw new SfVp3ListenerError('invalid_grant',403);
    sf_json_response(sf_vp3_listener_request(sf_vp3_listener_identity(),$body,$matches[1]??null));
}catch(SfVp3ListenerError $e){
    sf_json_response(['ok'=>false,'error'=>$e->getMessage()],$e->getCode());
}catch(Throwable){
    sf_json_response(['ok'=>false,'error'=>'unavailable'],503);
}
