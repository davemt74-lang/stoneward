<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/api/runway-hero.php';
require_once SF_ROOT.'/api/runway-admin-test.php';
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
$target='';
try{
    ignore_user_abort(true);
    switch($action){
        case 'status':break;
        case 'autosave':
            $enable=$body['enabled']??null;
            if(!is_bool($enable))throw new SfRunwayError('Choose whether to save future videos.');
            sf_runway_update(static function(&$state)use($uid,$enable){$state['catalogAuto'][$uid]=$enable;});
            break;
        case 'save':sf_runway_save_render($user,$id,$body['title']??null);break;
        case 'rename':
            $title=sf_runway_production_text($body['title']??null,1,90,'title');
            sf_runway_catalog_change($uid,$id,$action,$title);
            break;
        case 'delete':
            if(($body['confirmed']??false)!==true)throw new SfRunwayError('Confirm permanent catalog deletion.');
            // fall through
        case 'archive':
        case 'restore':sf_runway_catalog_change($uid,$id,$action);break;
        case 'remix':$target=sf_runway_remix($uid,$id,$body);break;
        case 'poll':
            sf_runway_production_step($uid,$id);
            $target=$id;
            break;
        default:throw new SfRunwayError('Unknown production action.');
    }
    $studio=sf_runway_production_studio($user);
    $job=$target!==''?(array_column($studio['renders'],null,'id')[$target]??null):null;
    sf_json_response(['ok'=>true,'csrf'=>$csrf,'studio'=>$studio,'job'=>$job]);
}catch(Throwable $e){
    sf_runway_problem($action==='remix'?'video':'storage',$e);
    $message=$e instanceof SfRunwayError?$e->getMessage():'Unable to open the private video catalog. Check your media storage.';
    sf_json_response(['ok'=>false,'message'=>$message],$e instanceof SfRunwayError?422:500);
}
