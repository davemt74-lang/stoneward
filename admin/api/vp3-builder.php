<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/includes/vp3-builder-host.php';

vp3b_private_headers();
// Shared controller checks its own X-VP3-Builder header against sf_admin_csrf().
$user=sf_admin_require_auth(false);
try {
    vp3b_api(sf_builder_context($user));
} catch (Vp3BuilderProblem $e) {
    sf_json_response(['error'=>$e->getMessage()],$e->getCode());
}
