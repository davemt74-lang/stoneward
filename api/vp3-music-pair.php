<?php
declare(strict_types=1);
// Verification reads a short-lived public commitment. Never expose the approval URL, nonce or bearer.
if(!defined('SF_ROOT'))define('SF_ROOT',dirname(__DIR__));
require_once __DIR__.'/vp3-music-core.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, no-transform');
header('X-Content-Type-Options: nosniff');
$body='{"ok":false}';
$status=404;
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'||$_GET){
    $status=405;
}else{
    try{
        $state=sf_vp3_music_read_state();$pending=$state['pairing']??null;
        if($pending&&!isset($pending['security'])&&$pending['revision']===$state['revision']&&$pending['proof']['expires_at']>time()&&!$state['pending']){
            $body=sf_vp3_music_json($pending['proof']);
            $status=200;
        }
    }catch(Throwable){}
}
// Give HTTPS clients a definite end to this small response, even on a connection close.
http_response_code($status);
if(!ini_get('zlib.output_compression'))header('Content-Length: '.strlen($body));
echo $body;
