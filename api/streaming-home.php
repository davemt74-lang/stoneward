<?php
declare(strict_types=1);
if(!defined('SF_BUILD'))exit;
require_once __DIR__.'/streaming-catalog.php';
$music=['tracks'=>[],'releases'=>[],'artist'=>[]];
try{$music=sf_streaming_catalog(!isset($stageTest));}
catch(Throwable $e){$music['unavailable']=true;error_log('Streaming catalog: '.get_class($e));}
$music['previews']=$siteSettings['guest_song_previews'];
$music['viewer']=$currentUser?['id'=>$currentUser['id'],'display_name'=>$currentUser['display_name'],'agentAccess'=>$agentAvailable]:null;
$music['csrf']=isset($stageTest)?null:sf_user_csrf();
$music['route']=$initialRoute;
$music['serverTime']=time();
if(isset($stageTest)){
    $music['stageTest']=$stageTest;
    $music['tracks']=array_values(array_filter($music['tracks'],static fn($track)=>
        empty($track['audio_source'])&&preg_match('~^/?api/(?:media|streaming-file)\.php\?~D',$track['audio'])));
    $music['heroVideo']=$music['songMessages']=false;
    $music['banners']=['images'=>[['url'=>$stageTest['poster'],'focus'=>50]],'scores'=>(object)[],'seconds'=>0];
    $music['upcoming']=[];
}else{
    require_once __DIR__.'/streaming-banners.php';
    try{$music['banners']=sf_stream_banners($music['tracks']);}
    catch(Throwable $e){$music['banners']=[];error_log('Streaming banners unavailable: '.get_class($e));}
    try{
        require_once __DIR__.'/runway-hero.php';
        $music+=sf_runway_stream_flags();
    }catch(Throwable){$music['heroVideo']=$music['songMessages']=false;}
    $music['upcoming']=sf_stream_announcements();
}
$pins=sf_stream_spotlight();
$music['featured']=[
    'track'=>in_array($pins['track'],array_column($music['tracks'],'id'),true)?$pins['track']:'',
    'album'=>in_array($pins['album'],array_column($music['releases'],'id'),true)?$pins['album']:''
];
if($initialView==='music'&&isset($_GET['playlist'])&&is_string($_GET['playlist'])){
    $music['route']=['view'=>'playlist','id'=>sf_clean_text($_GET['playlist'],180)];
}
?>
  <script>
    // Resolve the streaming palette before first paint, independently of the artist site theme.
    (() => {
      const key = 'stonefellow.streaming.appearance';
      const light = matchMedia('(prefers-color-scheme: light)');
      const preference = value => value === 'day' || value === 'night' ? value : null;
      let storage = null, choice = null;
      try {
        storage = window.localStorage;
        choice = preference(storage.getItem(key));
      } catch { /* Private storage may be unavailable. */ }

      function apply() {
        const mode = choice || (light.matches ? 'day' : 'night');
        document.documentElement.dataset.streamMode = mode;
        document.querySelectorAll('meta[name="theme-color"]').forEach(meta => {
          meta.content = mode === 'day' ? '#ffffff' : '#0c0c0c';
        });
        document.querySelectorAll('.appearance button').forEach(button => {
          button.setAttribute('aria-pressed', String(button.dataset.mode === mode));
        });
      }

      apply();
      light.addEventListener?.('change', () => { if (!choice) apply(); });
      window.addEventListener('storage', event => {
        if ((event.key !== key && event.key !== null) || event.storageArea !== storage) return;
        choice = preference(event.newValue);
        apply();
      });
      document.addEventListener('click', event => {
        const mode = preference(event.target.closest('.appearance button')?.dataset.mode);
        if (!mode) return;
        choice = mode;
        apply();
        try { storage?.setItem(key, choice); } catch { /* Keep the choice for this visit. */ }
      });
    })();
  </script>
  <?php if(isset($stageTest)): ?>
  <link rel="stylesheet" href="assets/css/pwa-shell.css?v=<?=SF_BUILD?>">
  <link rel="stylesheet" href="assets/css/streaming.css?v=<?=SF_BUILD?>">
  <link rel="stylesheet" href="admin/assets/runway-stage-test.css?v=<?=SF_BUILD?>">
  <?php else:
  // Keep the public player in the HTML response. A denied stylesheet or a
  // single failed dependency must not leave a partially initialized player.
  // Only bundled source files are eligible. Never include catalog or media URLs.
  $streamAsset = static function (string $name, string $type): void {
      $style = $type === 'css';
      $tag = $style ? 'style' : 'script';
      $path = "assets/$type/$name.$type";
      $bytes = @file_get_contents(SF_ROOT.'/'.$path);
      if ($bytes === false || $bytes === '' || stripos($bytes, '</'.$tag) !== false) {
          error_log('Stoneward streaming asset unavailable for embedding: '.$path);
          return;
      }
      // Inline styles resolve relative to the page's installation base.
      if ($style) $bytes = str_replace('url(../images/', 'url(assets/images/', $bytes);
      echo '<'.$tag.' data-source="'.$path.'">', "\n", $bytes, "\n</$tag>\n";
  };
  foreach (['pwa-shell','streaming','streaming-listener'] as $name) $streamAsset($name, 'css');
  endif; ?>
  <?php if(!$music['banners']): ?><link rel="preload" as="image" href="assets/images/streaming-sunset.webp"><?php endif; ?>
</head>
<body>
  <a class="skip" href="#music">Skip to music</a>
  <?php if($showLaunch)require __DIR__.'/launch-dialog.php'; ?>
  <header class="mast">
    <?php if(isset($stageTest)): ?>
    <div class="test-summary">
      <span>Private test · 0 credits</span>
      <strong id="stageTestStatus" role="status">Preparing song ending…</strong>
    </div>
    <button type="button" id="stageTestStart" hidden>Start test</button>
    <button type="button" id="stageTestClose">Exit test</button>
    <?php else: ?>
    <button class="brand" data-go="home" aria-label="Stonefellow home">
      <?php if(!empty($siteSettings['media_logo'])): ?>
        <img src="<?=sf_h($siteSettings['media_logo'])?>" alt="Stonefellow" fetchpriority="high">
      <?php endif; ?>
      <span>Stonefellow</span>
    </button>
    <label class="search"><span data-icon="search"></span><input id="find" type="search" autocomplete="off" aria-label="Search songs, albums, playlists" placeholder="Search songs, albums, playlists"></label>
    <div class="account"><button data-action="search" aria-label="Search" class="mobile" data-icon="search"></button>
      <button id="profile" data-action="account"></button>
      <button data-action="menu" aria-label="Open navigation" class="mobile" data-icon="menu"></button>
    </div>
    <?php endif; ?>
  </header>
  <aside id="rail" aria-label="Library"></aside>
  <main id="music" tabindex="-1">
    <?php if($siteSettings['announcement_enabled']&&$siteSettings['announcement_text']!==''): ?><p class="announcement"><?=sf_h($siteSettings['announcement_text'])?></p><?php endif; ?>
    <section id="content"><noscript>Enable JavaScript to play music.</noscript></section>
  </main>
  <footer id="player" aria-label="Music player">
    <audio id="persistentAudio" preload="metadata" playsinline></audio>
    <div id="playing"></div>
    <div class="transport">
      <div class="buttons">
        <button data-action="shuffle" aria-label="Shuffle" data-icon="shuffle" aria-pressed="false"></button>
        <button data-action="prev" aria-label="Previous song" data-icon="prev"></button>
        <button data-action="toggle" id="play" aria-label="Play" data-icon="play"></button>
        <button data-action="next" aria-label="Next song" data-icon="next"></button>
        <button data-action="repeat" aria-label="Repeat" data-icon="repeat" aria-pressed="false"></button>
      </div>
      <label class="timeline"><span id="position">0:00</span><input type="range" id="seek" min="0" max="1" step="0.1" value="0" aria-label="Seek"><span id="duration">0:00</span></label>
    </div>
    <div class="extras">
      <button data-action="lyrics" data-icon="lyrics" aria-label="Lyrics &amp; Credits" title="Lyrics &amp; Credits" aria-haspopup="dialog"></button>
      <button data-action="queue" data-icon="queue" aria-label="Open queue"></button>
      <button data-action="mute" data-icon="volume" aria-label="Mute"></button>
      <input aria-label="Volume" type="range" min="0" max="1" value="1" step=".01" id="volume">
      <button data-action="expand" data-icon="expand" aria-label="Expand player"></button>
    </div>
  </footer>
  <div id="notice" role="status" aria-live="polite"></div>
  <dialog id="sheet" aria-labelledby="sheet-title"></dialog>
  <script type="application/json" id="library"><?=json_encode($music,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_HEX_APOS|JSON_INVALID_UTF8_SUBSTITUTE)?></script>
  <?php
  $scripts=isset($stageTest)
      ?['player-playback-lifecycle','vp3-music-player','streaming-player','streaming-banners','runway-speech','runway-video','streaming-stage','streaming']
      :['pwa-shell','player-playback-lifecycle','vp3-music-player','listening-telemetry','streaming-player','streaming-radio','streaming-banners','runway-speech','runway-video','streaming-video-library','streaming-journey','streaming-conversation','streaming-stage','streaming-plans','streaming-shop','streaming-listener','streaming'];
  if(isset($stageTest)): ?><script defer src="admin/assets/runway-stage-test.js?v=<?=SF_BUILD?>"></script><?php endif; ?>
  <?php // The private rehearsal has its own deferred initializer. On the public
        // page all markup and the escaped library JSON precede these scripts.
        foreach($scripts as $script):
          if (!isset($stageTest)) {
              $streamAsset($script, 'js');
              continue;
          } ?>
  <script defer src="assets/js/<?=$script?>.js?v=<?=SF_BUILD?>-hosted1"></script>
  <?php endforeach; ?>
</body>
</html>
