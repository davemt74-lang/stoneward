<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/api/runway-hero.php';
require_once SF_ROOT.'/api/runway-admin-test.php';
$method=$_SERVER['REQUEST_METHOD']??'GET';
$user=sf_admin_require_auth($method!=='GET');
session_write_close();
header('Cache-Control: private, no-store');
if(!in_array($method,['GET','POST'],true))sf_json_response(['ok'=>false],405);
$body=$method==='POST'?sf_request_json():[];
$action=$method==='POST'?($body['action']??''):'status';
$id=is_string($body['id']??null)?$body['id']:'';
$stage=match($action){
    'check','balance'=>'connection','personal_draft','personal_take'=>'script','start','personal_start','release_legacy'=>'budget',
    'poll','personal_poll'=>'poll',default=>'studio'
};
try{
    ignore_user_abort(true);
    switch($action){
        case 'status':break;
        case 'check':sf_json_response(['ok'=>true,'balance'=>sf_runway_refresh_balance(true)['balance']]);
        case 'balance':sf_json_response(['ok'=>true]+sf_runway_refresh_balance());
        case 'release_legacy':sf_json_response(['ok'=>true]+sf_runway_release_legacy($body));
        case 'save':sf_runway_settings($body,(int)$user['id']);break;
        case 'listener_settings':sf_runway_listener_settings($body,(int)$user['id']);break;
        case 'remove':sf_runway_remove($id);break;
        case 'personal_draft':sf_json_response(['ok'=>true,'job'=>sf_runway_test_draft($user,$body)]);
        case 'personal_take':sf_json_response(['ok'=>true,'job'=>sf_runway_test_change($user,$id,$body['take']??null,null,$body['revision']??0)]);
        case 'personal_edit':sf_json_response(['ok'=>true,'job'=>sf_runway_test_change($user,$id,null,$body)]);
        case 'personal_voice':
        case 'start':
        case 'poll':
        case 'personal_poll':
        case 'personal_start':
            if(in_array($action,['personal_voice','personal_start'],true)&&($body['confirmed']??null)!==true)throw new SfRunwayError('Confirm the private test before rendering.');
            $job=match($action){
                'start'=>sf_runway_start($body,true,(int)$user['id']),'poll'=>sf_runway_step($id,true),
                default=>sf_runway_test_render($user,$id,$action!=='personal_poll',$body['take']??0,$body['revision']??0,$action==='personal_voice'),
            };
            sf_json_response(['ok'=>true,'job'=>$job]+sf_runway_counters(sf_runway_read()));
        case 'personal_remove':sf_runway_remove($id,(int)$user['id']);break;
        default:throw new SfRunwayError('Unknown Runway action.');
    }
    sf_json_response(['ok'=>true,'studio'=>sf_runway_admin_state($user)]);
}catch(Throwable $e){
    if($e instanceof SfRunwayStaleTake)sf_json_response(['ok'=>false,'stale'=>true,'message'=>$e->getMessage()],422);
    sf_runway_problem($stage,$e);
    if($e instanceof SfRunwayError)sf_json_response(['ok'=>false,'message'=>$e->getMessage()],422);
    if($e instanceof SfRunwayTemporary)sf_json_response(['ok'=>false,'message'=>'Runway is temporarily unavailable. Try again shortly.'],503);
    sf_json_response(['ok'=>false,'message'=>'Could not open the Runway studio. Check storage and the saved key.'],500);
}
