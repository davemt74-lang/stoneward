<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once __DIR__.'/agent-runtime.php';
require_once __DIR__.'/agent-voice-validation.php';
require_once __DIR__.'/ai-token-reservations.php';

$u=sf_require_user(false,true);
sf_require_streaming_agent($u);
$b=sf_request_json();$text=sf_clean_text($b['text']??'',1800);
if($text==='')sf_json_response(['ok'=>false,'message'=>'No speech text supplied.'],422);
$v=sf_ai_resolve_voice();
if(!$v||$v['provider']!=='elevenlabs')sf_json_response(['ok'=>false,'error'=>'voice_unavailable','message'=>'ElevenLabs voice is not configured.'],503);
$cost=max(1,(int)ceil(strlen($text)/4));$allow=sf_can_use_ai($u,$cost);
if(!$allow['ok'])sf_json_response(['ok'=>false,'error'=>'active_tokens_required','message'=>'You are out of Active Tokens.'],402);
$voice=trim((string)$v['voice_id']);
if($voice==='')sf_json_response(['ok'=>false,'message'=>'Set an ElevenLabs Voice ID in Admin.'],503);
$model=trim((string)$v['model'])?:'eleven_v3';

try{$reservation=sf_ai_reserve_tokens($u,$cost,'agent-voice');}
catch(Throwable $e){sf_json_response(['ok'=>false,'error'=>'active_tokens_required','message'=>'Not enough unreserved Active Tokens remain for speech.'],402);}

$providerCompleted=false;
try{
    $audio=sf_http_binary('https://api.elevenlabs.io/v1/text-to-speech/'.rawurlencode($voice).'?output_format=mp3_44100_128',
        ['xi-api-key: '.$v['api_key']],['text'=>$text,'model_id'=>$model],50);
    if(!sf_agent_voice_valid_mp3($audio))throw new RuntimeException('Voice provider response was not valid MP3 audio.');
    $providerCompleted=true;
    $balance=sf_ai_finish_reservation($u,$reservation,$cost,
        ['provider'=>'elevenlabs','model'=>$model,'voice_chars'=>strlen($text)],'agent-voice',true);
    header('Content-Type: audio/mpeg');header('Cache-Control: no-store');
    header('X-Stonefellow-Active-Tokens: '.(($u['role']??'')==='admin'?'unlimited':(string)$balance));
    echo $audio;exit;
}catch(Throwable $e){
    // A completed provider response may have incurred cost; never refund it on
    // an accounting failure. Hold it for explicit administrator reconciliation.
    if(!$providerCompleted&&$reservation!==null){
        try{sf_ai_finish_reservation($u,$reservation,0,[],'agent-voice',false);}
        catch(Throwable $settlementError){error_log('[Stonefellow voice escrow] release failed: '.get_class($settlementError));}
    }
    error_log('[Stonefellow voice escrow] request failed: '.get_class($e));
    sf_json_response(['ok'=>false,'error'=>'voice_failed','message'=>'Voice generation is temporarily unavailable. Please try again.'],503);
}
