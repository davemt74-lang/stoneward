<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once __DIR__.'/vinyl-request-core.php';
if(($_SERVER['REQUEST_METHOD']??'')!=='POST')sf_json_response(['ok'=>false,'message'=>'POST required.'],405);
$user=sf_require_user(false,true);
$body=sf_request_json();
try{
    $action=sf_clean_text($body['action']??'',20);
    $album=sf_clean_text($body['release_id']??'',180);
    $uid=(int)$user['id'];
    if($action!=='review'&&($body['confirmed']??null)!==true)throw new InvalidArgumentException('Confirm your request.');
    $request=sf_vinyl_request_action($uid,$album,$action,$body['id']??null,(int)($body['revision']??-1));
    sf_json_response(['ok'=>true,'request'=>$request,'new_id'=>$request?null:'VR-'.bin2hex(random_bytes(12))]);
}catch(InvalidArgumentException $e){sf_json_response(['ok'=>false,'message'=>$e->getMessage()],422);}
catch(DomainException $e){sf_json_response(['ok'=>false,'message'=>$e->getMessage()],409);}
catch(Throwable){sf_json_response(['ok'=>false,'message'=>'Vinyl requests are currently unavailable.'],503);}
