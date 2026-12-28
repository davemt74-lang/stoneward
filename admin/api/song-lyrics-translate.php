<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/api/song-lyrics-editor.php';
header('Cache-Control: private, no-store');
if(($_SERVER['REQUEST_METHOD']??'')!=='POST')sf_json_response(['ok'=>false,'error'=>'method_not_allowed'],405);
$user=sf_admin_require_auth(true);
try{
    $raw=file_get_contents('php://input',false,null,0,262145);
    if(!is_string($raw)||strlen($raw)>262144)sf_json_response(['ok'=>false,'message'=>'Translation request is too large.'],413);
    $body=json_decode($raw,true);
    if(!is_array($body)||!is_string($body['track_id']??null)||!is_int($body['index']??null))
        throw new InvalidArgumentException('Choose a song and language.');
    $language=sf_song_editor_language($body['language']??null);
    $lyrics=sf_song_editor_text($body['lyrics']??null);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    if(function_exists('set_time_limit'))@set_time_limit(80);
    $part=sf_song_editor_translate((int)$user['id'],$body['track_id'],$lyrics,$language,$body['index']);
    sf_json_response(['ok'=>true]+$part);
}catch(InvalidArgumentException $e){sf_json_response(['ok'=>false,'message'=>$e->getMessage()],422);}
catch(SfLyricsTranslationFailure $e){sf_json_response(['ok'=>false,'message'=>$e->getMessage()],503);}
catch(Throwable $e){sf_json_response(['ok'=>false,'message'=>'Translation unavailable. Check the active text model in AI Providers.'],503);}
