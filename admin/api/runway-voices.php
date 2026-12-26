<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/api/runway-hero.php';
header('Cache-Control: private, no-store');
$method=$_SERVER['REQUEST_METHOD']??'GET';
if(!in_array($method,['GET','POST'],true))sf_json_response(['ok'=>false],405);
$user=sf_admin_require_auth($method==='POST');
$csrf=sf_admin_csrf();
session_write_close();
$uid=(int)$user['id'];
try{
    if($method==='POST'){
        ignore_user_abort(true);
        $body=$_POST?:sf_request_json();
        sf_runway_manage_voice($uid,$body,$_FILES['sample']??[]);
    }
    $selected=sf_runway_read()['settings']['voice'];
    $voices=sf_runway_voice_list($uid);
    if(!in_array($selected,SF_RUNWAY_VOICES,true)&&!in_array($selected,array_column($voices,'value'),true))$selected='';
    sf_json_response(['ok'=>true,'csrf'=>$csrf,'voices'=>$voices,'selected'=>$selected,'enabled'=>sf_runway_enabled(),'presets'=>SF_RUNWAY_VOICES]);
}catch(Throwable $e){
    sf_runway_problem('voice',$e);
    if($e instanceof SfRunwayError)sf_json_response(['ok'=>false,'message'=>$e->getMessage()],422);
    sf_json_response(['ok'=>false,'message'=>'Could not update voices. Check the server and Runway project before trying again.'],500);
}
