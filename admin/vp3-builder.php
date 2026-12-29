<?php
declare(strict_types=1);
require_once __DIR__.'/api/bootstrap.php';
require_once SF_ROOT.'/includes/vp3-builder-host.php';

vp3b_private_headers();
$user=sf_current_user();
if(!$user||$user['role']!=='admin'){
    header('Location: login.php');
    exit;
}
vp3b_page(sf_builder_context($user));
