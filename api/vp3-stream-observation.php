<?php
declare(strict_types=1);
// A public write-only receipt endpoint. No session, credentials, or database.
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
http_response_code(204);
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||($_SERVER['HTTP_SEC_FETCH_SITE']??'same-origin')!=='same-origin'
    ||!empty($_GET)||($_SERVER['CONTENT_TYPE']??'')!=='application/json'||(int)($_SERVER['CONTENT_LENGTH']??0)>192)exit;
if(!defined('SF_ROOT'))define('SF_ROOT',dirname(__DIR__));
require_once __DIR__.'/vp3-stream-quality.php';
try{
    $raw=file_get_contents('php://input',false,null,0,193);
    if(is_string($raw)&&strlen($raw)<=192)sf_vp3_stream_quality_observe(json_decode($raw,true,3,JSON_THROW_ON_ERROR));
}catch(Throwable){} // Fail silently. No receipt oracle, retries or playback impact.
