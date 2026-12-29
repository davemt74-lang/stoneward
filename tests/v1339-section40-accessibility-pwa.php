<?php
declare(strict_types=1);
$root=dirname(__DIR__);
function ok40($v,$m){if(!$v){fwrite(STDERR,"FAIL: $m\n");exit(1);}echo "PASS: $m\n";}
$manifest=(string)file_get_contents($root.'/manifest.php');
$sw=(string)file_get_contents($root.'/service-worker.js');
$offline=(string)file_get_contents($root.'/offline.html');
$a11y=(string)file_get_contents($root.'/assets/js/accessibility.js');
$app=(string)file_get_contents($root.'/assets/js/app.js');
$css=(string)file_get_contents($root.'/assets/css/site.css');
$shell=(string)file_get_contents($root.'/stonefellow-v120.php');
$pwaShell=(string)file_get_contents($root.'/api/pwa-shell.php');
$ht=(string)file_get_contents($root.'/.htaccess');
$version=(string)file_get_contents($root.'/version.php');
$admin=(string)file_get_contents($root.'/admin/index.php');
$mig=(string)file_get_contents($root.'/api/migrations.php');
$wf=(string)file_get_contents($root.'/.github/workflows/release-gate.yml');
$releaseNotes=(string)file_get_contents($root.'/RELEASE-NOTES.md');

ok40(str_contains($manifest,"'name'=>'Stonefellow'")&&str_contains($manifest,"'short_name'=>'Stonefellow'"),'manifest identifies the single Stonefellow app');
ok40(str_contains($manifest,"'start_url'=>'./'")&&str_contains($manifest,"'scope'=>'./'"),'manifest is subdirectory-safe');
ok40(str_contains($manifest,"'display'=>'standalone'")&&str_contains($manifest,"'categories'=>['music','entertainment']"),'manifest is installable and music-scoped');
ok40(str_contains($manifest,"stonefellow-pwa.svg")&&str_contains($manifest,"'purpose'=>'any maskable'"),'manifest includes an app-owned maskable fallback icon');
ok40(str_contains($manifest,'sf_seo_https_url($appIcon)'),'configured app icon must be HTTPS before manifest exposure');

$swBuild='0.0.0';if(preg_match("/stonefellow-static-v([0-9.]+)/",$sw,$sm))$swBuild=$sm[1];ok40(version_compare($swBuild,'1.3.39','>='),'service worker cache remains Section 40 compatible or newer');
ok40(str_contains($sw,"const SHELL=['offline.html','assets/js/canvas-edit-drafts.js'];")&&str_contains($sw,"for(const path of SHELL)"),'installation fetches only the offline page and the draft recovery script');
ok40(str_contains($sw,"'/assets/css/site.css'")&&str_contains($sw,"'/assets/css/turntable-builder.css'")&&str_contains($sw,"'/assets/css/artist-world.css'")&&str_contains($sw,"'/assets/js/app.js'"),'public styles and app remain available for on-demand caching');
ok40(!str_contains($sw,'config.js')&&!str_contains($sw,'catalog.js')&&!str_contains($sw,'releases.js'),'generated catalog/config data is not precached');
ok40(!str_contains($sw,'/api/')&&!str_contains($sw,'/admin/'),'service worker has no API/Admin caching path');
ok40(str_contains($sw,"req.mode==='navigate'")&&str_contains($sw,"fetch(req).catch"),'navigation is network-first with offline fallback');
ok40(str_contains($sw,"await fetch(stamped?req:new Request(req,{cache:'reload'}))")
    &&str_contains($sw,'if(await usableAsset(url,cached))return cached;')&&str_contains($sw,'c.match(req)')&&!str_contains($sw,'c.match(req,{ignoreSearch:true})'),'version-query static assets are fetched first and fallback only to exact cached URL');
ok40(str_contains($sw,"/no-store/i.test"),'service worker refuses to persist no-store responses');
ok40(str_contains($offline,'Private Canvas edits typed on this device')&&str_contains($offline,'offlineEditDraft" hidden'),'offline shell explains local draft recovery and starts with the editor hidden');
ok40(str_contains($offline,'Try again'),'offline shell provides a keyboard-accessible retry action');

ok40(str_contains($shell,'sf_pwa_shell_head($pwaSplash')&&str_contains($pwaShell,'rel="manifest" href="manifest.webmanifest"'),'public shell links the web manifest');
ok40(str_contains($pwaShell,'apple-mobile-web-app-capable'),'shared PWA head includes mobile install metadata');
ok40(str_contains($shell,'class="skip-link" href="#mainContent"'),'skip navigation is present');
ok40(str_contains($shell,'id="mainContent" class="stage" tabindex="-1"'),'skip target can receive focus');
ok40(str_contains($shell,'id="a11yStatus"')&&str_contains($shell,'aria-live="polite"'),'dedicated accessibility status region exists');
ok40(str_contains($shell,'id="notificationDrawer"')&&str_contains($shell,'role="dialog" aria-modal="true" aria-labelledby="activityDrawerTitle"'),'activity drawer is a named modal dialog');
ok40(str_contains($shell,'id="queueDrawer"')&&str_contains($shell,'role="dialog" aria-modal="true" aria-labelledby="queueDrawerTitle"'),'queue drawer is a named modal dialog');
ok40(str_contains($shell,'id="installAppButton"')&&str_contains($shell,'hidden>Install Stonefellow'),'install control is progressive and hidden until eligible');
ok40(str_contains($shell,'assets/js/accessibility.js'),'accessibility/PWA runtime loads after the main app');
$publicBuild40='0.0.0';if(preg_match("/define\\('SF_BUILD', '([^']+)'\\)/",$shell,$bm40))$publicBuild40=$bm40[1];ok40(version_compare($publicBuild40,'1.3.39','>='),'public shell remains Section 40 compatible or newer');

ok40(str_contains($a11y,"e.key==='Escape'")&&str_contains($a11y,"e.key==='Tab'"),'accessibility runtime handles Escape and trapped Tab navigation');
ok40(str_contains($a11y,'focusables(dialog)')&&str_contains($a11y,'lastOpener.focus()'),'modal focus is trapped and restored to the opener');
ok40(str_contains($a11y,"setAttribute('aria-current','page')"),'SPA navigation exposes current-page semantics');
ok40(str_contains($app,"new CustomEvent('stonefellow:navigation'"),'main SPA emits navigation state for accessibility semantics');
ok40(str_contains($a11y,'beforeinstallprompt')&&str_contains($a11y,'appinstalled'),'PWA install prompt lifecycle is governed');
ok40(str_contains($a11y,"'serviceWorker' in navigator")&&str_contains($a11y,"location.protocol==='https:'"),'service worker registration is restricted to secure contexts/localhost');
ok40(str_contains($a11y,"window.addEventListener('offline'")&&str_contains($a11y,"window.addEventListener('online'"),'network status changes are announced');

ok40(str_contains($css,'.skip-link')&&str_contains($css,':focus-visible'),'visible keyboard focus and skip-link styling exist');
ok40(str_contains($css,'prefers-reduced-motion:reduce')&&str_contains($css,'animation:none!important'),'reduced-motion preference disables decorative motion');
ok40(str_contains($css,'forced-colors:active'),'forced-colors/high-contrast mode is supported');
ok40(str_contains($css,'pointer:coarse')&&str_contains($css,'min-height:44px'),'coarse-pointer controls receive 44px touch targets');

ok40(str_contains($ht,'^manifest\.webmanifest$ manifest.php'),'Apache exposes canonical manifest URL');
ok40(str_contains($ht,'<Files "service-worker.js">')&&str_contains($ht,'no-cache, no-store, must-revalidate'),'service worker itself is never served stale');
ok40(!str_contains($ht,'Service-Worker-Allowed'),'service worker cannot expand beyond its default app-root scope');
ok40(preg_match('/X-Stonefellow-Build "([0-9.]+)"/',$ht,$hm40)&&version_compare($hm40[1],'1.3.39','>='),'server build header remains Section 40 compatible or newer');

$app40='0.0.0';if(preg_match("/'stonefellow'=>'([^']+)'/",$version,$vm40))$app40=$vm40[1];ok40(version_compare($app40,'1.3.39','>='),'version endpoint remains Section 40 compatible or newer');
$schema40='0.0.0';if(preg_match("/'database_schema_target'=>'([^']+)'/",$version,$dm40))$schema40=$dm40[1];ok40(version_compare($schema40,'1.3.32','>='),'database schema remains Section 40 compatible or newer');
ok40(str_contains($version,"'pwa_install'=>'dynamic-manifest-install-prompt-standalone-shell'"),'version endpoint advertises PWA install support');
ok40(str_contains($version,"'accessibility_keyboard'=>'skip-link-dialog-focus-trap-escape-focus-return-aria-current'"),'version endpoint advertises keyboard accessibility support');
ok40(!str_contains($mig,"'app_version'=>'1.3.39'"),'Section 40 itself still introduced no unnecessary database migration');
ok40(preg_match("/define\\('SF_ADMIN_BUILD','([^']+)'\\)/",$admin,$am40)&&version_compare($am40[1],'1.3.39','>='),'Admin asset build remains Section 40 compatible or newer');
ok40(substr_count($admin,'data-view="')>=30&&str_contains($admin,'data-view="team"'),'Section 40 remains compatible with the additional Team Workspace page');
ok40(str_contains($wf,'node --check assets/js/accessibility.js')&&str_contains($wf,'php tests/v1339-section40-accessibility-pwa.php'),'release gate certifies accessibility runtime and Section 40');
ok40(!str_contains($releaseNotes,'NaN# Stonefellow'),'release notes contain no NaN/corruption artifact');

echo "Stonefellow v1.3.39 Section 40 Accessibility, PWA & Mobile Resilience audit: PASS\n";
