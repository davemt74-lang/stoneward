<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/api/runway-hero.php';
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
if(($_SERVER['REQUEST_METHOD']??'')!=='GET'){http_response_code(405);exit;}
$user=sf_admin_require_auth(false);
session_write_close();
try{
    $state=sf_runway_read();
    $uid=(int)$user['id'];
    $id=$_GET['id']??'';
    $part=$_GET['part']??'';
    $record=$state['productions'][$id]??null;
    if(!$record&&isset($state['tests'][$id])&&sf_runway_test_valid($state['tests'][$id],sf_runway_test_context($user)))
        $record=$state['tests'][$id]+['owner'=>$uid];
    if(!$record)$record=sf_runway_catalog_owned($state,$uid,$id);
    if(($record['catalogOwner']??$record['owner']??0)!==$uid||!empty($record['archived'])||!empty($record['libraryHidden'])||
        !sf_runway_valid($record,sf_runway_source($record['source'])))throw new SfRunwayError('Unavailable.');
    [$key]=sf_runway_design($state,$record);
    if(!sf_runway_art_exists($state,$key,$part))throw new SfRunwayError('Unavailable.');
    [$mime,$bytes]=sf_runway_art_bytes(sf_runway_art_file($key,$part));
    header('Content-Type: '.$mime);
    header('Content-Length: '.strlen($bytes));
    echo $bytes;
}catch(Throwable){http_response_code(404);}
