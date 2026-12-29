<?php
declare(strict_types=1);
/** Cloud-authoritative 84B7 private media stream for one approved fan.
 * The browser never receives the Cloud bearer or the underlying file path.
 */
require __DIR__.'/bootstrap.php';
require_once __DIR__.'/homeserver-link-core.php';
require_once __DIR__.'/homeserver-music-core.php';
require_once __DIR__.'/kunaki-media-transfer.php';
if(($_SERVER['REQUEST_METHOD']??'')!=='GET')
    sf_json_response(['ok'=>false,'error'=>'method_not_allowed'],405);
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
$auth=(string)($_SERVER['HTTP_AUTHORIZATION']??($_SERVER['REDIRECT_HTTP_AUTHORIZATION']??''));
try{
    $uid=sf_homeserver_bearer($auth,'fan.library.read');
    $trackId=is_string($_GET['id']??null)?$_GET['id']:'';
    $download=($_GET['download']??'')==='1';
    $owned=sf_homeserver_user_library($uid);
    if(array_key_exists('source',$_GET)){
        if($_GET['source']!=='vp3'||array_diff(array_keys($_GET),['id','source'])||isset($_SERVER['HTTP_RANGE']))
            throw new RuntimeException('Invalid hosted request.');
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        $response=sf_hs_music_hosted_source($uid,$trackId,$owned,sf_track_map());
        // The user may have revoked access during the provider request.
        if(sf_homeserver_bearer($auth,'fan.library.read')!==$uid)throw new RuntimeException('Link changed.');
        sf_hs_music_authorized_track($uid,$trackId,sf_homeserver_user_library($uid),sf_track_map(),false);
        sf_json_response($response);
    }
    $ref=sf_hs_music_audio_reference($uid,$trackId,$owned,sf_track_map(),$download);
    // Use exactly the same vetted, private Media Library master resolver as 84B5.
    $media=sf_kunaki_media_resolve($ref,'audio');
    $size=(int)$media['size_bytes'];
    $range=sf_hs_music_range((string)($_SERVER['HTTP_RANGE']??''),$size);
    $stream=sf_hs_music_open_range((string)$media['local_path'],$range);
}catch(InvalidArgumentException $e){
    header('Content-Range: bytes */'.(int)($size??0));
    sf_json_response(['ok'=>false,'error'=>'invalid_range'],416);
}catch(Throwable $e){
    error_log('HomeServer fan audio denied: '.get_class($e));
    sf_json_response(['ok'=>false,'error'=>'unavailable_or_unauthorized'],404);
}
$ext=$media['extension'];$mime=$ext==='mp3'?'audio/mpeg':'audio/wav';
http_response_code($range['partial']?206:200);
header('Content-Type: '.$mime);
header('Accept-Ranges: bytes');
header('Content-Length: '.$range['length']);
if($range['partial'])
    header('Content-Range: bytes '.$range['start'].'-'.$range['end'].'/'.$size);
if($download)
    header('Content-Disposition: attachment; filename="stonefellow-'.$trackId.'.'.$ext.'"');
$left=$range['length'];
while($left>0&&!feof($stream)&&!connection_aborted()){
    $block=fread($stream,min(65536,$left));
    if($block===false||$block==='')break;
    echo $block;$left-=strlen($block);
}
fclose($stream);
