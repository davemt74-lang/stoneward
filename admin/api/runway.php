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
    'check'=>'connection','personal_draft'=>'script','start','personal_start'=>'budget',
    'poll','personal_poll'=>'poll',default=>'studio'
};
try{
    ignore_user_abort(true);
    switch($action){
        case 'status':break;
        case 'check':sf_json_response(['ok'=>true,'balance'=>sf_runway_balance()]);
        case 'save':sf_runway_settings($body);break;
        case 'start':sf_json_response(['ok'=>true,'job'=>sf_runway_start($body,true,0)]);
        case 'poll':sf_json_response(['ok'=>true,'job'=>sf_runway_step($id,true)]);
        case 'remove':sf_runway_remove($id);break;
        case 'personal_draft':sf_json_response(['ok'=>true,'job'=>sf_runway_test_draft($user,$body)]);
        case 'personal_start':
            if(($body['confirmed']??null)!==true)throw new SfRunwayError('Confirm the private test before rendering.');
            $job=sf_runway_test_render($user,$id,true);
            $state=sf_runway_read();
            sf_json_response(['ok'=>true,'job'=>$job,'today'=>$state['today'],'reserved'=>$state['reserved']]);
        case 'personal_poll':sf_json_response(['ok'=>true,'job'=>sf_runway_test_render($user,$id,false)]);
        case 'personal_remove':sf_runway_remove($id,(int)$user['id']);break;
        default:throw new SfRunwayError('Unknown Runway action.');
    }
    sf_json_response(['ok'=>true,'studio'=>sf_runway_admin_state($user)]);
}catch(Throwable $e){
    sf_runway_problem($stage,$e);
    if($e instanceof SfRunwayError)sf_json_response(['ok'=>false,'message'=>$e->getMessage()],422);
    if($e instanceof SfRunwayTemporary)sf_json_response(['ok'=>false,'message'=>'Runway is temporarily unavailable. Try again shortly.'],503);
    sf_json_response(['ok'=>false,'message'=>'Could not open the Runway studio. Check storage and the saved key.'],500);
}
