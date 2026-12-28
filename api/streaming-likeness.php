<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once __DIR__.'/listener-likeness.php';
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Cross-Origin-Resource-Policy: same-origin');
header('Vary: Cookie');
$method=$_SERVER['REQUEST_METHOD']??'GET';
if(!in_array($method,['GET','POST'],true))sf_json_response(['ok'=>false],405);
$write=$method==='POST';
$user=sf_require_user(false,$write);
$owner=(int)$user['id'];
session_write_close();
if($write&&(int)($_SERVER['CONTENT_LENGTH']??0)>SF_LIKENESS_MAX_BYTES+16384)
    sf_json_response(['ok'=>false,'message'=>'Choose a photo up to 1.4 MB.'],413);
$body=$write?($_POST?:sf_request_json()):$_GET;
if(!in_array($body['owner']??null,[$owner,(string)$owner],true))
    sf_json_response(['ok'=>false,'message'=>'Your account changed. Reopen your profile.'],409);
try{
    if(!$write&&array_key_exists('slot',$body)){
        $slot=$body['slot'];$revision=$body['revision']??null;
        $image=is_string($revision)&&in_array($slot,['1','2','3'],true)
            ?sf_likeness_image($owner,$revision,(int)$slot):null;
        if(!$image)sf_json_response(['ok'=>false,'message'=>'This photo is no longer available.'],404);
        header('Content-Security-Policy: default-src \'none\'; sandbox');
        header('Content-Type: '.$image['mime']);
        echo $image['bytes'];
        exit;
    }
    $profile=$write?sf_likeness_save($owner,$body,$_FILES):sf_likeness_profile($owner);
    sf_json_response(['ok'=>true]+compact('owner','profile'));
}catch(SfLikenessConflict $e){sf_json_response(['ok'=>false,'message'=>$e->getMessage()],409);}
catch(InvalidArgumentException $e){sf_json_response(['ok'=>false,'message'=>$e->getMessage()],422);}
catch(Throwable){sf_json_response(['ok'=>false,'message'=>'Your private photos are unavailable. Try again later.'],503);}
