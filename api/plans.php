<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';

$rows=array_map('sf_package_public',sf_packages(true));
if(($_GET['entry']??'')!=='live_streaming')sf_json_response(['ok'=>true,'plans'=>$rows]);

// Keep billing configuration, Stripe identifiers and the account ledger off the pricing page.
$ready=sf_stripe_configured();
foreach($rows as &$plan){
    $plan['checkout_ready']=$plan['monthly_price_cents']===0||($ready&&trim($plan['provider_price_id'])!=='');
    unset($plan['provider_price_id']);
}
unset($plan);
$user=sf_current_user();
$account=null;
if($user){
    $sub=sf_billing_subscription_row((int)$user['id'])??[];
    $account=[
        'id'=>(int)$user['id'],'email'=>$user['email'],'verified'=>!empty($user['email_verified_at']),
        'plan'=>(int)($sub['package_id']??0),'status'=>sf_subscription_effective_status($sub),
        'managed'=>sf_subscription_provider_linked($sub),'agent_access'=>sf_streaming_agent_allowed($user,$sub),
    ];
}
sf_json_response(['ok'=>true,'plans'=>$rows,'account'=>$account,'csrf'=>sf_user_csrf(),
    'test_mode'=>$ready&&sf_billing_settings()['mode']==='test']);
