<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
$speechCore=SF_ROOT.'/api/speech-engine-core.php';
require_once $speechCore;
$write=($_SERVER['REQUEST_METHOD']??'GET')!=='GET';sf_admin_require_auth($write);
if(!$write&&array_key_exists('coding_catalog',$_GET)){
    session_write_close();
    require_once SF_ROOT.'/api/ai-model-catalog.php';
    try{sf_json_response(['ok'=>true,'models'=>sf_ai_coding_catalog($_GET['coding_catalog'])]);}
    catch(InvalidArgumentException $e){sf_json_response(['ok'=>false,'message'=>$e->getMessage()],422);}
    catch(Throwable){sf_json_response(['ok'=>false,'message'=>'Could not load the provider model list. Check the saved API key or enter a model ID manually.'],502);}
}
if(!$write)sf_json_response(['ok'=>true]+sf_ai_state()+['speech_engine'=>sf_speech_engine_pilot_config()]);
$body=sf_request_json();$action=(string)($body['action']??'save_provider');
try{
    if($action==='save_provider'){
        $provider=(string)($body['provider']??'');
        if($provider==='runway'){
            require_once SF_ROOT.'/api/runway-debug.php';
            try{$row=sf_ai_save_provider($provider,$body);}
            catch(InvalidArgumentException $e){
                sf_runway_log('settings','error','Runway settings were rejected. Check the full developer key and enable switch in AI Providers.');
                throw $e;
            }catch(Throwable){
                $message='Could not save Runway settings. Check the server application secret and database.';
                sf_runway_log('settings','error',$message);
                sf_json_response(['ok'=>false,'message'=>$message],500);
            }
            sf_runway_log('settings','ok','Runway settings saved. Check the connection to verify access.');
        }else $row=sf_ai_save_provider($provider,$body);
        sf_json_response(['ok'=>true,'provider'=>$row,'state'=>sf_ai_state()]);
    }
    if($action==='save_routing'){$routing=sf_ai_save_routing($body);sf_json_response(['ok'=>true,'routing'=>$routing,'state'=>sf_ai_state()]);}
    if($action==='save_speech_engine'){$pilot=sf_speech_engine_save_pilot_config((string)($body['engine_id']??''),!empty($body['enabled']));sf_json_response(['ok'=>true,'speech_engine'=>$pilot,'state'=>sf_ai_state()]);}
    if($action==='test_speech_engine'){
        require_once SF_ROOT.'/api/speech-engine-health.php';
        sf_json_response(['ok'=>true,'diagnostics'=>sf_speech_engine_diagnostics()]);
    }
    sf_json_response(['ok'=>false,'message'=>'Unsupported AI settings action.'],422);
}catch(InvalidArgumentException $e){sf_json_response(['ok'=>false,'message'=>$e->getMessage()],422);}catch(Throwable $e){sf_json_response(['ok'=>false,'message'=>'Could not save AI provider settings. '.$e->getMessage()],500);}
