<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/api/runway-hero.php';
header('Cache-Control: private, no-store');
$method=$_SERVER['REQUEST_METHOD']??'GET';
if(!in_array($method,['GET','POST'],true))sf_json_response(['ok'=>false],405);
$user=sf_admin_require_auth($method==='POST');
$uid=(int)$user['id'];
$csrf=sf_admin_csrf();
session_write_close();
$body=$method==='POST'?sf_request_json():[];
$action=$method==='GET'?'status':($body['action']??'');
$id=is_string($body['id']??null)?$body['id']:'';
try{
    ignore_user_abort(true);
    switch($action){
        case 'status':break;
        case 'settings':sf_runway_quality_settings($user,$body);break;
        case 'review':sf_runway_review($uid,$id,$body);break;
        case 'avatar':sf_runway_avatar_test($uid,$id,$body);break;
        case 'compare':sf_runway_compare($user,$id,$body);break;
        case 'poll':
            $job=sf_runway_read()['productions'][$id]??[];
            if(empty($job['group'])&&($job['kind']??'')!=='avatar')throw new SfRunwayError('Test unavailable.');
            sf_runway_production_step($uid,$id);
            break;
        default:throw new SfRunwayError('Unknown production action.');
    }
    sf_json_response(['ok'=>true,'csrf'=>$csrf,'quality'=>sf_runway_quality_studio($user)]);
}catch(Throwable $e){
    sf_runway_problem('studio',$e);
    sf_json_response(['ok'=>false,'message'=>$e instanceof SfRunwayError?$e->getMessage():'Unable to open the quality studio. Check private storage.'],$e instanceof SfRunwayError?422:500);
}
