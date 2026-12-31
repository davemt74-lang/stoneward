<?php
declare(strict_types=1);
if(!defined('SF_ADMIN_CHROME_ONLY'))exit;
$adminAsset=static function(string $name):string{
    return '/admin/assets/'.$name.'?v='.substr(hash_file('sha256',SF_ROOT.'/admin/assets/'.$name),0,16);
};
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="theme-color" content="#ffffff">
<meta name="robots" content="noindex,nofollow">
<title>VP3 Builder · <?= $e($brand) ?></title>
<link rel="stylesheet" href="<?= $adminAsset('admin.css') ?>">
<link rel="stylesheet" href="<?= $adminAsset('vp3-builder-shell.css') ?>">
<script defer src="<?= $adminAsset('sidebar-accordion.js') ?>"></script>
<script defer src="<?= $adminAsset('admin.js') ?>"></script>
<?= $builderAssets ?>
</head>
<body class="sf-private-builder" data-config="<?= $e(vp3b_encode($client)) ?>">
<?php sf_admin_open_workspace($ctx['adminUser'],true); ?>
    <main aria-labelledby="viewTitle">
      <?= $builderContent ?>
    </main>
  </div>
  <button type="button" id="builderNavBackdrop" tabindex="-1" aria-label="Dismiss admin menu" hidden></button>
</div>
</body>
</html>
