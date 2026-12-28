<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once __DIR__.'/partnerships.php';
header('Cache-Control: private, no-store');
$method=$_SERVER['REQUEST_METHOD']??'GET';
if(!in_array($method,['GET','POST'],true))sf_json_response(['ok'=>false],405);
$write=$method==='POST';
$user=sf_require_user(false,$write);
$owner=(int)$user['id'];
if($write&&(int)($_SERVER['CONTENT_LENGTH']??0)>1024)sf_json_response(['ok'=>false],413);
$input=$write?sf_request_json():$_GET;
if(($write&&($input['owner']??null)!==$owner)||(!$write&&isset($input['owner'])&&$input['owner']!==(string)$owner))
    sf_json_response(['ok'=>false,'message'=>'Your account changed. Reopen the inbox.'],409);
session_write_close();
try{
    if($write){
        $id=$input['id']??'';
        if(($input['action']??'')!=='read'||!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id))
            sf_json_response(['ok'=>false,'message'=>'Choose a voucher in your inbox.'],422);
        if(sf_migration_table_exists('video_vouchers')){
            $q=sf_db()->prepare('UPDATE video_vouchers SET seen=1 WHERE user_id=? AND id=?');
            $q->execute([$owner,$id]);
        }
    }
    $vouchers=sf_partner_inbox($owner);
    if($write&&!in_array($id,array_column($vouchers,'id'),true))
        sf_json_response(['ok'=>false,'message'=>'Voucher unavailable.'],404);
    $unread=array_sum(array_column($vouchers,'unread'));
    sf_json_response(['ok'=>true]+compact('owner','vouchers','unread'));
}catch(Throwable){
    sf_json_response(['ok'=>false,'message'=>'The voucher inbox is temporarily unavailable.'],503);
}
