<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
sf_billing_ensure_schema();
$method=$_SERVER['REQUEST_METHOD']??'GET';$u=sf_require_user(false,$method!=='GET');$uid=(int)$u['id'];
if($method==='GET') sf_json_response(['ok'=>true,'entitlement'=>sf_entitlement_state($uid),'invoices'=>sf_billing_invoices($uid),'billing'=>sf_billing_settings()]);
$b=sf_request_json();$action=(string)($b['action']??'choose_package');
$pricing=($b['entry']??'')==='live_streaming';
try{
    if($action==='choose_package'){
        $packageId=(int)($b['package_id']??0);
        if($pricing&&!is_int($b['monthly_price_cents']??null))throw new InvalidArgumentException('Review this package first.');
        $result=sf_billing_checkout($u,$packageId,$pricing?$b['monthly_price_cents']:null);
        sf_json_response(['ok'=>true]+$result);
    }
    if($action==='portal') sf_json_response(['ok'=>true]+sf_billing_portal($u,$pricing));
    if($action==='cancel') sf_json_response(['ok'=>true,'entitlement'=>sf_billing_cancel($u)]);
    if($action==='resume') sf_json_response(['ok'=>true,'entitlement'=>sf_billing_resume($u)]);
    sf_json_response(['ok'=>false,'message'=>'Unsupported subscription action.'],422);
}catch(Throwable $e){
    $message=$pricing&&!($e instanceof InvalidArgumentException)
        ?'Billing is unavailable. Refresh your plan and try again later.':$e->getMessage();
    sf_json_response(['ok'=>false,'message'=>$message],422);
}
