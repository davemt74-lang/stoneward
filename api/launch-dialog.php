<?php if(!defined('SF_BUILD'))exit; ?>
  <dialog class="sf-pwa-launch" data-pwa-launch="<?=(int)$pwaSplash['revision']?>" aria-labelledby="pwa-launch-title">
    <h2 id="pwa-launch-title"><?=sf_h($launchSplash['title']?:'Welcome to Stonefellow')?></h2>
<?php if($launchSplash['message']!==''): ?>    <p><?=sf_h($launchSplash['message'])?></p>
<?php endif; sf_pwa_shell_art($launchSplash,$launchFrame); ?>
    <form method="dialog"><button type="submit" autofocus>Continue</button></form>
  </dialog>
