<?php
declare(strict_types=1);require __DIR__.'/bootstrap.php';
if(($_SERVER['REQUEST_METHOD']??'')!=='POST')sf_json_response(['ok'=>false,'error'=>'method_not_allowed'],405);
sf_user_session();$b=sf_request_json();$action=(string)($b['action']??'signup');
try{
    if($action==='signup'){
        if(trim((string)($b['website']??''))!=='')sf_json_response(['ok'=>true,'subscribed'=>true]);
        $now=time();$attempts=array_values(array_filter((array)($_SESSION['sf_newsletter_attempts']??[]),fn($t)=>(int)$t>$now-600));
        if(count($attempts)>=6)sf_json_response(['ok'=>false,'message'=>'Too many newsletter signup attempts. Try again later.'],429);
        $attempts[]=$now;$_SESSION['sf_newsletter_attempts']=$attempts;
        $email=sf_email((string)($b['email']??''));$name=sf_clean_text($b['name']??'',120);
        if(!filter_var($email,FILTER_VALIDATE_EMAIL))sf_json_response(['ok'=>false,'message'=>'Enter a valid email address.'],422);
        $release=null;
        if(isset($b['release_id'])){
            require_once __DIR__.'/streaming-releases.php';
            foreach(sf_stream_announcements() as $page)if($page['id']===$b['release_id']){$release=$page;break;}
            if(!$release||($b['consent']??false)!==true)
                sf_json_response(['ok'=>false,'message'=>'Confirm newsletter signup on the current release page.'],422);
        }
        $r=sf_crm_newsletter_signup($email,$name);
        if($release){
            sf_crm_log_event((int)$r['contact_id'],null,'release_newsletter_interest',
                'Release updates · '.$release['title'],'release',$release['id'],['source'=>'streaming_countdown']);
            sf_json_response(['ok'=>true,'subscribed'=>true,'message'=>'You’re on the Stonefellow list for music and release updates.']);
        }
        sf_json_response(['ok'=>true,'message'=>$r['already_subscribed']?'You’re already on the Stonefellow list.':'You’re on the list. Welcome to Stonefellow.']+$r);
    }
    if($action==='unsubscribe'){
        $ok=sf_crm_newsletter_unsubscribe((string)($b['token']??''));if(!$ok)sf_json_response(['ok'=>false,'message'=>'That unsubscribe link is invalid or has already been used.'],422);
        sf_json_response(['ok'=>true,'message'=>'You have been unsubscribed from Stonefellow newsletter email.']);
    }
    sf_json_response(['ok'=>false,'error'=>'unknown_action'],400);
}catch(Throwable $e){sf_json_response(['ok'=>false,'message'=>$e->getMessage()],422);}
