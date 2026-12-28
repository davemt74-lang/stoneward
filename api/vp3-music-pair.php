<?php
declare(strict_types=1);
// Verification reads a short-lived public commitment. Never expose the approval URL, nonce or bearer.
if(!defined('SF_ROOT'))define('SF_ROOT',dirname(__DIR__));
require_once __DIR__.'/vp3-music-core.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'||$_GET){http_response_code(405);exit('{"ok":false}');}
try{
    $state=sf_vp3_music_read_state();$pending=$state['pairing']??null;
    if($pending&&$pending['revision']===$state['revision']&&$pending['proof']['expires_at']>time()&&!$state['pending']){
        echo sf_vp3_music_json($pending['proof']);exit;
    }
}catch(Throwable){}
http_response_code(404);echo '{"ok":false}';
