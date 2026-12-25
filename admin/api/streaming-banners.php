<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/api/streaming-banners.php';
require_once SF_ROOT.'/api/image-generation-core.php';

$method=$_SERVER['REQUEST_METHOD']??'GET';
if(!in_array($method,['GET','POST'],true))sf_json_response(['ok'=>false],405);
$user=sf_admin_require_auth($method==='POST');
header('Cache-Control: private, no-store');
try{
    if($method==='GET'){
        if(isset($_GET['library'])){
            $query=sf_clean_text($_GET['q']??'',160);
            $eligible=array_map('sf_banner_image',sf_image_gen_available_references($query,true));
            sf_json_response(['ok'=>true,'images'=>$eligible]);
        }
        sf_json_response(['ok'=>true,'settings'=>sf_banner_settings(),'model'=>sf_image_gen_settings()['model']]);
    }
    $body=sf_request_json();
    if(($body['action']??'')!=='save')throw new InvalidArgumentException('Choose a banner action.');
    $settings=sf_banner_save($body);
    sf_log_admin_action((int)$user['id'],'streaming_banners_saved','site','streaming',
        ['placements'=>array_column($settings['images'],'enabled','id'),'match'=>$settings['match'],'seconds'=>$settings['seconds']]);
    sf_json_response(['ok'=>true,'settings'=>$settings]);
}catch(InvalidArgumentException $e){sf_json_response(['ok'=>false,'message'=>$e->getMessage()],422);}
catch(RuntimeException $e){
    $message=$e instanceof PDOException?'Could not save banner settings. Reload and try again.':$e->getMessage();
    sf_json_response(['ok'=>false,'message'=>$message],409);
}
