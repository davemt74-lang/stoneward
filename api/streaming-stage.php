<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once __DIR__.'/runway-hero.php';
if(($_SERVER['REQUEST_METHOD']??'')!=='POST')sf_json_response(['ok'=>false],405);
header('Cache-Control: private, no-store');
$user=sf_current_user();
sf_require_csrf();
$uid=(int)($user['id']??0);
$token=$_SESSION['sf_listening_token']??'';
session_write_close();
$body=sf_request_json();
if(($body['owner']??null)!==$uid)sf_json_response(['ok'=>false],409);
$library=in_array($body['action']??'',['library','played'],true);
try{
    if($library){
        require_once __DIR__.'/runway-library.php';
        $id=$body['action']==='played'&&is_string($body['id']??null)?$body['id']:'';
        sf_json_response(['ok'=>true,'items'=>sf_runway_library($uid,$token,$id)]);
    }
    ignore_user_abort(true);
    $job=match($body['action']??''){
        'prepare'=>sf_runway_prepare($body,$uid,$token),
        'message'=>is_string($body['id']??null)?sf_runway_message($body['id'],$uid,$token):['state'=>'still'],
        'match'=>sf_runway_start($body,false,$uid),
        'poll'=>$uid&&is_string($body['id']??null)?sf_runway_step($body['id'],false):['state'=>'still'],
        default=>['state'=>'still']
    };
    sf_json_response(['ok'=>true,'job'=>$job]);
}catch(Throwable $e){
    if(in_array($body['action']??'',['prepare','message'],true)&&isset($GLOBALS['sf_runway_trace']))
        sf_runway_problem('delivery',$e);
    if(!$e instanceof SfRunwayError)error_log('Hero video unavailable: '.get_class($e));
    if($library)sf_json_response(['ok'=>true,'items'=>[]]);
    sf_json_response(['ok'=>true,'job'=>['state'=>'still']]);
}
