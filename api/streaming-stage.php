<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once __DIR__.'/runway-hero.php';
if(($_SERVER['REQUEST_METHOD']??'')!=='POST')sf_json_response(['ok'=>false],405);
header('Cache-Control: private, no-store');
$user=sf_current_user();
sf_require_csrf();
$uid=(int)($user['id']??0);
$token=$_SESSION['sf_listening_token']??'';
session_write_close();
$body=sf_request_json();
if(($body['owner']??null)!==$uid)sf_json_response(['ok'=>false],409);
if(($body['action']??'')==='pronunciation'){
    if(!$uid)sf_json_response(['ok'=>false],401);
    $first=sf_runway_first_name($user['display_name']??'');
    try{
        if(array_key_exists('value',$body)){
            if(!is_string($body['value']))sf_json_response(['ok'=>false,'message'=>'Enter a phonetic spelling.'],422);
            sf_runway_save_pronunciation($uid,$first,$body['value']);
        }
        sf_json_response(['ok'=>true,'first'=>$first,'value'=>sf_runway_pronunciation($uid,$first)]);
    }catch(SfRunwayError $e){sf_json_response(['ok'=>false,'message'=>$e->getMessage()],422);}
    catch(Throwable){sf_json_response(['ok'=>false,'message'=>'Your pronunciation setting is unavailable. Try again.'],503);}
}
$library=in_array($body['action']??'',['library','played','delete','save_video'],true);
try{
    if(in_array($body['action']??null,['experience','story_choice','schedule','collection'],true)){
        if(!$uid)sf_json_response(['ok'=>false],401);
        try{
            $answer=match($body['action']){
                'experience'=>['experience'=>sf_story_account($body,$uid)],
                'collection'=>sf_collection_response($body,$user),
                'schedule'=>['schedule'=>sf_director_schedule($uid,is_string($body['play']??null)?$body['play']:'',$token)],
                'story_choice'=>sf_story_choose($body,$user)
            };
            sf_json_response(['ok'=>true,'owner'=>$uid]+$answer);
        }catch(InvalidArgumentException){sf_json_response(['ok'=>false,'message'=>'Review the selected option.'],422);}
        catch(SfRunwayError){sf_json_response(['ok'=>false,'message'=>'This scene is no longer available.'],409);}
        catch(Throwable){sf_json_response(['ok'=>false,'message'=>'Story unavailable. Try again.'],503);}
    }
    if(in_array($body['action']??null,['journey','journey_event'],true)){
        if(!$uid)sf_json_response(['ok'=>false],401);
        try{
            if($body['action']==='journey_event')sf_json_response(['ok'=>true,'accepted'=>sf_runway_journey_event($body,$uid,$token)]);
            sf_json_response(['ok'=>true,'journey'=>sf_runway_journey_profile($body,$uid)]);
        }catch(InvalidArgumentException){sf_json_response(['ok'=>false,'message'=>'Review the selected session or preferences.'],422);}
        catch(SfRunwayError){sf_json_response(['ok'=>false,'message'=>'Check your account and listening settings.'],409);}
        catch(Throwable){sf_json_response(['ok'=>false,'message'=>'Listening sessions are unavailable.'],503);}
    }
    if(($body['action']??null)==='conversation'){
        if(!$uid)sf_json_response(['ok'=>false],401);
        try{sf_json_response(['ok'=>true]+sf_runway_conversation($body,$user,$token));}
        catch(InvalidArgumentException){sf_json_response(['ok'=>false,'message'=>'Choose a current reply or enter a short message.'],422);}
        catch(SfRunwayError){sf_json_response(['ok'=>false,'message'=>'This conversation is unavailable or has changed.'],409);}
    }
    if(($body['action']??null)==='engage'){
        $agent=($body['event']??null)==='answered'&&sf_streaming_agent_allowed($user);
        $accepted=sf_runway_engage($body,$uid,$token,$reply,$agent);
        sf_json_response(['ok'=>true,'accepted'=>$accepted]+($reply?['reply'=>$reply]:[]));
    }
    if(($body['action']??null)==='agent_draft'){
        $draft=sf_streaming_agent_allowed($user)?sf_runway_agent_draft($body['ticket']??null,$uid,$token):null;
        sf_json_response(['ok'=>true,'draft'=>$draft]);
    }
    if(in_array($body['action']??null,['gift_watch','gift'],true)){
        $id=$body['id']??'';
        $row=$uid&&is_string($id)?(sf_runway_library_records(sf_runway_read(),$user,$id)[$id]??null):null;
        $offer=$row['record']['experience']['offer']??null;
        if(!sf_partner_reward_now($offer)||$row['bucket']!=='jobs'||empty($row['record']['auto']))sf_json_response(['ok'=>false],404);
        require_once __DIR__.'/partner-watch.php';
        $last=$body['action']==='gift';
        $progress=null;
        if($last=== (($body['step']??null)===2)){
            $seconds=sf_runway_timing($row['record'])['seconds'];
            $progress=sf_runway_update(static function(&$state)use($uid,$id,$seconds,$body){
                $state['giftProgress']??=[];
                return sf_partner_watch($state['giftProgress'],$uid,$id,$seconds,$body,(int)round(microtime(true)*1000));
            });
        }
        if(!$progress)sf_json_response(['ok'=>false,'message'=>'Watch this film from the beginning to unlock the offer.'],409);
        if(!$last)sf_json_response(['ok'=>true]+$progress);
        $voucher=sf_partner_issue($uid,$row['track'],$offer['id'],$offer['revision'],$id,$offer['matchedDaypart']??'');
        if(!$voucher)sf_json_response(['ok'=>false],409);
        sf_json_response(['ok'=>true,'voucher'=>$voucher]);
    }
    if($library){
        if($body['action']==='played')sf_runway_remember($user,$body['id']??null,$body['shot']??null);
        if($body['action']==='save_video'){
            if(!$uid)sf_json_response(['ok'=>false],401);
            if(!is_bool($body['saved']??null))sf_json_response(['ok'=>false,'message'=>'Choose whether to save this video.'],422);
            if(!is_string($body['id']??null)||!sf_runway_library_save_video($user,$body['id'],$body['saved']))
                sf_json_response(['ok'=>false,'message'=>'This video is unavailable.'],404);
        }
        if($body['action']==='delete'){
            if(!$uid)sf_json_response(['ok'=>false],401);
            if(($body['confirmed']??false)!==true)sf_json_response(['ok'=>false,'message'=>'Confirm video deletion.'],422);
            if(!is_string($body['id']??null)||!sf_runway_library_archive($user,$body['id']))
                sf_json_response(['ok'=>false,'message'=>'This video is unavailable.'],404);
        }
        sf_json_response(['ok'=>true,'items'=>sf_runway_library($user)]);
    }
    ignore_user_abort(true);
    $job=match($body['action']??''){
        'prepare'=>sf_runway_prepare($body,$uid,$token),
        'message'=>is_string($body['id']??null)?sf_runway_message($body['id'],$uid,$token):['state'=>'still'],
        default=>['state'=>'still']
    };
    if(isset($job['dialogue']))$job['dialogue']['agent']=sf_streaming_agent_allowed($user);
    sf_json_response(['ok'=>true,'job'=>$job]);
}catch(Throwable $e){
    if(in_array($body['action']??'',['prepare','message'],true)&&isset($GLOBALS['sf_runway_trace']))
        sf_runway_problem('delivery',$e);
    if(!$e instanceof SfRunwayError)error_log('Hero video unavailable: '.get_class($e));
    if(($body['action']??null)==='conversation')sf_json_response(['ok'=>false,'message'=>'Conversation unavailable.'],503);
    if($library)sf_json_response(['ok'=>false,'message'=>'Your video library could not be updated. Refresh and try again.'],503);
    sf_json_response(['ok'=>true,'job'=>['state'=>'still']]);
}
