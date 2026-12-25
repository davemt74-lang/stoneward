<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/api/runway-hero.php';
$method=$_SERVER['REQUEST_METHOD']??'GET';
sf_admin_require_auth($method!=='GET');
session_write_close();
if(!in_array($method,['GET','POST'],true))sf_json_response(['ok'=>false],405);
$body=$method==='POST'?sf_request_json():[];
$action=$method==='POST'?($body['action']??''):'status';
$id=is_string($body['id']??null)?$body['id']:'';
try{
    ignore_user_abort(true);
    switch($action){
        case 'status':break;
        case 'check':sf_json_response(['ok'=>true,'balance'=>sf_runway_balance()]);
        case 'save':sf_runway_settings($body);break;
        case 'start':sf_json_response(['ok'=>true,'job'=>sf_runway_start($body,true,0)]);
        case 'poll':sf_json_response(['ok'=>true,'job'=>sf_runway_step($id,true)]);
        case 'remove':sf_runway_remove($id);break;
        default:throw new SfRunwayError('Unknown Runway action.');
    }
    sf_json_response(['ok'=>true,'studio'=>sf_runway_admin_state()]);
}catch(SfRunwayError $e){sf_json_response(['ok'=>false,'message'=>$e->getMessage()],422);}
catch(SfRunwayTemporary){sf_json_response(['ok'=>false,'message'=>'Runway is temporarily unavailable. Try again shortly.'],503);}
catch(Throwable){sf_json_response(['ok'=>false,'message'=>'Could not open the Runway studio. Check storage and the saved key.'],500);}
