<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once __DIR__.'/partnerships.php';
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; sandbox");
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){http_response_code(405);exit;}
$user=sf_require_user(false,false);
session_write_close();
$id=$_GET['id']??null;
if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)||!sf_migration_table_exists('video_vouchers')){
    http_response_code(404);exit;
}
$url='api/partner-image.php?id='.$id;
if($user['role']!=='admin'){
    $q=sf_db()->prepare('SELECT details FROM video_vouchers WHERE user_id=? AND details LIKE ?');
    $q->execute([(int)$user['id'],'%'.$id.'%']);
    $allowed=false;
    foreach($q as $row){
        $details=json_decode($row['details'],true);
        if(($details['logo']??'')===$url||in_array($url,$details['photos']??[],true)){$allowed=true;break;}
    }
    $q->closeCursor();
    if(!$allowed){http_response_code(404);exit;}
}
$uri=sf_partner_image_uri($url);
$bytes=preg_match('~^data:(image/(?:png|jpeg));base64,~D',$uri,$match)?base64_decode(substr($uri,strlen($match[0])),true):false;
if(!$bytes){http_response_code(404);exit;}
header('Content-Type: '.$match[1]);
header('Content-Length: '.strlen($bytes));
echo $bytes;
