<?php
declare(strict_types=1);require __DIR__.'/bootstrap.php';
header('Cache-Control: private, no-store, no-transform');
sf_media_ensure_schema(true);$id=sf_clean_text($_GET['id']??'',64);$variant=sf_clean_text($_GET['variant']??'original',20);$download=!empty($_GET['download']);$asset=sf_media_asset($id);if(!$asset){http_response_code(404);exit('Media not found.');}
require_once __DIR__.'/media-stream-range.php';
// Block legacy bookmarks, variants, HEAD and byte ranges before touching a retained recording.
if(($asset['category']??'')==='audio'&&sf_vp3_hosted_local_media($asset)){
    http_response_code(404);exit('Media not available.');
}
// A private original must remain closed even if a stale/duplicate public
// media link exists. The website owned-download endpoint verifies purchase.
if(sf_media_protected_master_asset((int)$asset['id'])){
    $viewer=sf_current_user();
    if(!$viewer||($viewer['role']??'')!=='admin'){http_response_code(404);exit('Media not available.');}
}
$trackAudio=false;$publicCacheAllowed=false;$admin=false;$u=null;try{$u=sf_current_user();$admin=$u&&($u['role']??'')==='admin';}catch(Throwable $e){}
if(!$admin){
    $query=sf_db()->prepare('SELECT entity_type,entity_id,download_allowed FROM media_links WHERE asset_id=? AND public_visible=1');
    $query->execute([(int)$asset['id']]);
    $viewAllowed=false;
    $downloadAllowed=false;
    foreach($query->fetchAll(PDO::FETCH_ASSOC) as $link){
        $type=$link['entity_type'];
        if($type==='member_content'){
            $content=function_exists('sf_membership_content_get')?sf_membership_content_get((int)$link['entity_id']):null;
            $access=$content&&function_exists('sf_membership_content_access')?sf_membership_content_access($u?(int)$u['id']:null,$content):['allowed'=>false];
            if(empty($access['allowed']))continue;
        }
        if($type==='story_entry'&&!sf_story_published_ready((string)$link['entity_id']))continue;
        $viewAllowed=true;
        if($type==='track')$trackAudio=true;
        $canDownload=!empty($link['download_allowed']);
        $downloadAllowed=$downloadAllowed||$canDownload;
        // A story or membership grant is rechecked on every request.
        if($type!=='story_entry'&&$type!=='member_content'&&(!$download||$canDownload)
            &&!($type==='site'&&$link['entity_id']==='streaming'))$publicCacheAllowed=true;
    }
    if(!$viewAllowed){http_response_code(404);exit('Media not available.');}
    if($download&&!$downloadAllowed){http_response_code(403);exit('Download not allowed.');}
}
if(($asset['category']??'')==='image'&&empty($asset['variants'][$variant]['path']))$variant='original';
$rel=(string)$asset['stored_path'];if($variant!=='original'&&!empty($asset['variants'][$variant]['path']))$rel=(string)$asset['variants'][$variant]['path'];$root=realpath(SF_ROOT.'/storage/media');$file=realpath(SF_ROOT.'/'.ltrim($rel,'/'));if(!$root||!$file||!str_starts_with($file,$root.DIRECTORY_SEPARATOR)||!is_file($file)){http_response_code(404);exit('Media file missing.');}$size=filesize($file)?:0;$mime=$variant==='original'?(string)$asset['mime_type']:(str_ends_with($file,'.webp')?'image/webp':'image/jpeg');if($variant==='original'&&strtolower((string)$asset['extension'])==='vtt')$mime='text/vtt';
if($size<1||sf_vp3_protected_file($file)){http_response_code(404);exit('Media not available.');}
if(($_GET['palette']??null)==='1'&&!$download){
    require_once __DIR__.'/media-artwork-palette.php';
    $palette=sf_media_artwork_palette($asset);
    if($palette&&!sf_media_artwork_source_matches($asset))$palette=null;
    if($palette)unset($palette['sha256']);
    sf_json_response(['ok'=>true,'palette'=>$palette]);
}
// Enforce limits after the existing published-link and protected-original decisions.
if($trackAudio && (str_starts_with(strtolower($mime),'audio/')||($asset['category']??'')==='audio')){
    $publicCacheAllowed=false;
    if(!$u&&function_exists('sf_streaming_previews_enabled')&&sf_streaming_previews_enabled()){
        require_once __DIR__.'/guest-preview.php';
        $input=@fopen($file,'rb');
        if(!$input){http_response_code(404);exit;}
        sf_send_guest_preview($input,(string)$asset['extension']);
    }
}
// Authorization is complete. Long/overlapping mobile Range requests must not hold the PHP session lock.
if(session_status()===PHP_SESSION_ACTIVE&&!session_write_close()){
    http_response_code(503);header('Cache-Control: private, no-store');exit('Media session unavailable.');
}
// Byte-range Content-Length must describe the raw file, not a compressed or
// buffered PHP response. Especially important for long MP3s on shared hosts.
@ini_set('zlib.output_compression','0');
if(function_exists('apache_setenv'))@apache_setenv('no-gzip','1');
if(function_exists('set_time_limit'))@set_time_limit(0);
while(ob_get_level()>0){
    $state=ob_get_status();
    if(!((int)($state['flags']??0)&PHP_OUTPUT_HANDLER_REMOVABLE))break;
    @ob_end_clean();
}
try{$range=sf_media_stream_range($download?'':(string)($_SERVER['HTTP_RANGE']??''),$size);}
catch(InvalidArgumentException $e){header('Content-Range: bytes */'.$size);http_response_code(416);exit;}
http_response_code($range['partial']?206:200);
header('Content-Type: '.$mime);
header('Accept-Ranges: bytes');
header('X-Content-Type-Options: nosniff');
// Avoid on-the-fly compression of byte-range audio, which invalidates offsets.
header('Cache-Control: '.($publicCacheAllowed?'public, max-age=3600':'private, no-store').', no-transform');
header('Content-Length: '.$range['length']);
if($range['partial'])header('Content-Range: bytes '.$range['start'].'-'.$range['end'].'/'.$size);
if($download)header('Content-Disposition: attachment; filename="'.preg_replace('/[^A-Za-z0-9._-]+/','-',(string)$asset['original_name']).'"');
if(($_SERVER['REQUEST_METHOD']??'GET')==='HEAD')exit;
$fh=fopen($file,'rb');if(!$fh)exit;fseek($fh,$range['start']);$left=$range['length'];
while($left>0&&!feof($fh)&&!connection_aborted()){
    $chunk=fread($fh,min(65536,$left));
    if($chunk===false||$chunk==='')break;
    echo $chunk;$left-=strlen($chunk);
    if(function_exists('flush'))@flush();
}
fclose($fh);exit;
