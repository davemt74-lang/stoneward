<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/api/runway-hero.php';
sf_admin_require_auth();
session_write_close();
header('Cache-Control: private, no-store, no-transform');
header('X-Content-Type-Options: nosniff');
header('Cross-Origin-Resource-Policy: same-origin');
if(!in_array($_SERVER['REQUEST_METHOD']??'',['GET','HEAD'],true)){http_response_code(405);exit;}
try{
    $key=$_GET['source']??null;
    $source=is_string($key)?sf_runway_source($key):null;
    if(!$source||($_GET['v']??null)!==$source['sha'])throw new SfRunwayError('The selected banner has changed. Refresh and select it again.');
    [$mime,$bytes]=sf_runway_reference_bytes($source);
}catch(Throwable $e){
    sf_runway_problem('reference',$e);
    http_response_code(404);exit;
}
header('Content-Type: '.$mime);
header('Content-Length: '.strlen($bytes));
if($_SERVER['REQUEST_METHOD']==='GET')echo $bytes;
