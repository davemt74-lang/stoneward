<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/api/vp3-operations-worker.php';
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
try{
    $method=$_SERVER['REQUEST_METHOD']??'GET';
    if(!in_array($method,['GET','POST'],true))sf_vp3_music_fail('method_not_allowed','Use GET or POST.',405);
    sf_admin_require_auth($method==='POST');
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    if($_GET)sf_vp3_music_fail('invalid_request','Use the site reports panel.');
    if($method==='POST'){
        if(strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json')
            sf_vp3_music_fail('invalid_request','Use a JSON request.',415);
        $raw=file_get_contents('php://input',false,null,0,4097);
        $input=is_string($raw)&&strlen($raw)<=4096?json_decode($raw,true,8):null;
        if(!is_array($input)||!in_array($input['action']??null,['configure','disable','sync'],true))
            sf_vp3_music_fail('invalid_request','Choose a site report action.');
        sf_vp3_ops_run($input);
    }
    sf_json_response(sf_vp3_ops_status());
}catch(SfVp3MusicException $e){
    sf_json_response(['ok'=>false,'code'=>$e->publicCode,'message'=>$e->getMessage()],$e->httpStatus);
}catch(Throwable){
    sf_json_response(['ok'=>false,'code'=>'operations_unavailable','message'=>'Review the site report storage and database.'],503);
}
