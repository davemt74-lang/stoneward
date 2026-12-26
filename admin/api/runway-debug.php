<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/api/runway-hero.php';
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET')sf_json_response(['ok'=>false],405);
$user=sf_admin_require_auth();
$csrf=sf_admin_csrf();
session_write_close();
header('Cache-Control: private, no-store');
sf_json_response(['ok'=>true,'csrf'=>$csrf,'report'=>sf_runway_diagnostics((int)$user['id'])]);
