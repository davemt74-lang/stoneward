<?php
declare(strict_types=1);

// The authenticated private route includes this file only for the shared
// sf_admin_open_workspace() renderer. Skip the SPA bootstrap on that path.
if(defined('SF_ADMIN_CHROME_ONLY'))return;

$root=dirname(__DIR__);
define('SF_ROOT',$root);
require_once __DIR__.'/api/bootstrap.php';
if(!sf_installed()){http_response_code(503);exit('Stonefellow database configuration is unavailable.');}
$adminUser=sf_current_user();
if(!$adminUser||($adminUser['role']??'')!=='admin'){header('Location: login.php');exit;}
define('SF_ADMIN_BUILD','1.3.394');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Stonefellow-Build: '.SF_ADMIN_BUILD);
if(session_status()===PHP_SESSION_ACTIVE)session_write_close();

// Keep the signed-in shell self-contained. Optional features retain their own
// cache entries and are only requested when that workspace is opened.
$features=[];
$scripts=[];
$asset=static function(string $name,string $group='shell',?string $integrity=null)use(&$features,&$scripts):void{
    $file=__DIR__.'/'.$name;
    $css=str_ends_with($name,'.css');
    if($group==='shell'){
        if(!$css){$scripts[]=$name;return;}
        echo '<style data-source="',htmlspecialchars($name),'">';
        if(is_file($file))readfile($file);
        echo '</style>',PHP_EOL;
        return;
    }
    $digest=is_file($file)?hash_file('sha256',$file):false;
    $features[$group][]=[
        'url'=>$name.'?v='.rawurlencode(SF_ADMIN_BUILD).'-'.($digest?substr($digest,0,16):'missing'),
        'css'=>$css,
        'integrity'=>$integrity?:($digest?'sha256-'.base64_encode(hex2bin($digest)):''),
    ];
};
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
  <meta name="theme-color" content="#080d19">
  <meta name="robots" content="noindex,nofollow">
  <title>Stonefellow Admin</title>
  <?php $asset('assets/admin.css'); ?>
  <?php $asset('assets/music-analytics.css','analytics'); ?>
  <?php $asset('assets/runway.css','ai'); ?>
  <?php $asset('assets/runway-debug.css','ai'); ?>
  <?php $asset('assets/runway-director.css','ai'); ?>
  <?php $asset('assets/runway-catalog.css','ai'); ?>
  <?php $asset('assets/runway-simulator.css','ai'); ?>
  <?php $asset('assets/runway-quality.css','ai'); ?>
  <?php $asset('assets/runway-voices.css','ai'); ?>
  <?php $asset('assets/admin-confirm.css'); ?>
  <?php $asset('assets/campaigns.css','campaigns'); ?>
  <?php $asset('assets/agent-actions.css'); ?>
  <?php $asset('assets/agent-canvas.css'); ?>
  <?php $asset('assets/agent-catalog-review.css'); ?>
  <?php $asset('assets/production-review.css','production'); ?>
  <?php $asset('assets/story-assembly.css','production'); ?>
  <?php $asset('assets/media.css','media'); ?>
  <?php $asset('assets/pwa-splash.css','pwa-splash'); ?>
  <?php $asset('assets/image-generation.css','images'); ?>
  <?php $asset('assets/image-mask-editor.css','images'); ?>
  <?php $asset('assets/stem-studio.css','stem'); ?>
  <?php $asset('assets/video.css','library'); ?>
  <?php $asset('assets/gallery.css','library'); ?>
  <?php $asset('assets/canvas-gallery.css','canvas'); ?>
  <?php $asset('assets/canvas-playlists.css','canvas-playlists'); ?>
  <?php $asset('assets/products.css','products'); ?>
  <?php $asset('assets/automations.css','automations'); ?>
  <?php $asset('assets/membership.css','membership'); ?>
  <?php $asset('assets/ticketing.css','ticketing'); ?>
  <?php $asset('assets/fulfillment.css','fulfillment'); ?>
  <?php $asset('assets/operating-calendar.css','operating-calendar'); ?>
  <?php $asset('assets/rights.css','rights'); ?>
  <?php $asset('assets/distribution.css','distribution'); ?>
  <?php $asset('assets/press.css','press'); ?>
  <?php $asset('assets/inquiries.css','inquiries'); ?>
  <?php $asset('assets/homepage.css','homepage'); ?>
  <?php $asset('assets/homepage-web-editor.css','homepage'); ?>
  <?php $asset('assets/stories.css','stories'); ?>
  <?php $asset('assets/song-moments.css','moments'); ?>
  <?php $asset('assets/settings-tabs.css','settings'); ?>
  <?php $asset('assets/streaming-banners.css','streaming-banners'); ?>
  <?php $asset('assets/stripe-connect.css','stripe-connect'); ?>
  <?php $asset('assets/commerce-ops.css','commerce-ops'); ?>
  <?php $asset('assets/partnerships.css','partnerships'); ?>
  <?php $asset('assets/partnership-insights.css','partnerships'); ?>
  <?php $asset('assets/unified-ui.css'); ?>
  <?php $asset('assets/catalog-song-editor.css','editor'); ?>
  <?php $asset('assets/songbook.css','editor'); ?>
  <?php $asset('assets/theme.css','theme'); ?>
  <?php $asset('assets/agent-mesh-theme.css'); ?>
  <?php $asset('assets/vp3-music.css','vp3'); ?>
  <?php $asset('assets/vp3-connect.css','vp3'); ?>
  <?php $asset('assets/vp3-catalog-sync.css','vp3'); ?>
  <?php $asset('assets/ai-providers.css','ai'); ?>
</head>
<body>
<?php
// The private Builder uses the signed-in navigation and topbar, without
// loading the SPA canvas, chat, inline bundles or dashboard data.
function sf_admin_open_workspace(array $adminUser, bool $builder=false):void {
?>
  <div id="adminApp" class="admin-app"<?= $builder ? ' data-private-builder="1"' : '' ?> data-admin-id="<?=(int)$adminUser['id']?>" data-upload-limit="<?=(int)sf_media_upload_limit_bytes()?>">
    <aside id="sidebar" class="sidebar" aria-label="Stonefellow Admin">
      <?php if($builder): ?><button type="button" id="closeBuilderNav" class="mobile-menu" aria-label="Close admin menu">×</button><?php endif ?>
      <div class="sidebar-brand"><a href="../" target="_blank" rel="noopener">STONEFELLOW</a><span>ADMIN</span></div>
      <nav id="adminNav" aria-label="Admin navigation">
        <details class="admin-nav-category" data-nav-category="overview" open>
          <summary class="admin-nav-summary"><span>Overview</span><span class="admin-nav-chevron" aria-hidden="true"></span></summary>
          <div class="admin-nav-items">
            <button type="button" data-view="dashboard"<?= $builder ? '' : ' class="active"' ?>><span>01</span>Dashboard</button>
            <button type="button" data-view="analytics"><span>26</span>Performance Intelligence</button>
            <button type="button" data-view="calendar"><span>27</span>Operating Calendar</button>
            <a href="../jukebox.php?host=1" class="jukebox-admin-link">Jukebox</a>
          </div>
        </details>
        <details class="admin-nav-category" data-nav-category="music">
          <summary class="admin-nav-summary"><span>Music &amp; Media</span><span class="admin-nav-chevron" aria-hidden="true"></span></summary>
          <div class="admin-nav-items">
            <button type="button" data-view="catalog"><span>02</span>Catalog</button>
            <button type="button" data-view="vp3-music"><span>02A</span>VP3 Music</button>
            <a href="vp3-builder.php" class="jukebox-admin-link"<?= $builder ? ' aria-current="page"' : '' ?>>VP3 Builder</a>
            <button type="button" data-view="media"><span>03</span>Media Library</button>
            <button type="button" data-view="uploads"><span>04</span>Folder Scan & Upload</button>
            <button type="button" data-view="templates"><span>05</span>Metadata Templates</button>
            <button type="button" data-view="releases"><span>06</span>Releases</button>
            <button type="button" data-view="artist-playlists"><span>06B</span>Artist Playlists</button>
            <button type="button" data-view="shows"><span>10</span>Shows + Live</button>
          </div>
        </details>
        <details class="admin-nav-category" data-nav-category="publishing">
          <summary class="admin-nav-summary"><span>Publishing &amp; Rights</span><span class="admin-nav-chevron" aria-hidden="true"></span></summary>
          <div class="admin-nav-items">
            <button type="button" data-view="distribution"><span>07</span>Distribution + Publishing</button>
            <button type="button" data-view="press"><span>08</span>EPK + Press</button>
            <button type="button" data-view="rights"><span>09</span>Rights + Licensing</button>
          </div>
        </details>
        <details class="admin-nav-category" data-nav-category="audience">
          <summary class="admin-nav-summary"><span>Audience &amp; Marketing</span><span class="admin-nav-chevron" aria-hidden="true"></span></summary>
          <div class="admin-nav-items">
            <button type="button" data-view="crm"><span>11</span>Fans + CRM</button>
            <button type="button" data-view="song-moderation" data-song-moderation><span>11A</span>Comment Moderation</button>
            <button type="button" data-view="customer"><span>25</span>Customer Lifecycle</button>
            <button type="button" data-view="campaigns"><span>13</span>Campaigns</button>
            <button type="button" data-view="automations"><span>12</span>Segments + Automations</button>
          </div>
        </details>
        <details class="admin-nav-category" data-nav-category="commerce">
          <summary class="admin-nav-summary"><span>Commerce &amp; VIP</span><span class="admin-nav-chevron" aria-hidden="true"></span></summary>
          <div class="admin-nav-items">
            <button type="button" data-view="products"><span>14</span>Merch + Products</button>
            <button type="button" data-view="partnerships"><span>15</span>Partnerships</button>
            <button type="button" data-view="orders"><span>16</span>Orders</button>
            <button type="button" data-view="fulfillment"><span>17</span>Fulfillment + Care</button>
            <button type="button" data-view="pod"><span>18</span>POD Handoffs</button>
            <button type="button" data-view="membership"><span>21</span>Membership + VIP</button>
            <button type="button" data-view="ticketing"><span>22</span>Tickets + VIP</button>
            <button type="button" data-view="packages"><span>20</span>Monthly Packages</button>
          </div>
        </details>
        <details class="admin-nav-category" data-nav-category="agent">
          <summary class="admin-nav-summary"><span>Agent &amp; Knowledge</span><span class="admin-nav-chevron" aria-hidden="true"></span></summary>
          <div class="admin-nav-items">
            <button type="button" data-view="brain"><span>24</span>Agent Brain</button>
            <button type="button" data-view="production-review"><span>24A</span>AI Production Review</button>
            <button type="button" data-view="canvas-permissions"><span>24C</span>Canvas Permissions</button>
            <button type="button" data-view="canvas-gallery"><span>24B</span>Canvas Catalog</button>
            <button type="button" data-view="knowledge"><span>15</span>Knowledge Base</button>
            <button type="button" data-view="ai"><span>23</span>AI Providers</button>
            <button type="button" data-view="image-generation"><span>23A</span>AI Image Studio</button>
          </div>
        </details>
        <details class="admin-nav-category" data-nav-category="administration">
          <summary class="admin-nav-summary"><span>Administration</span><span class="admin-nav-chevron" aria-hidden="true"></span></summary>
          <div class="admin-nav-items">
            <button type="button" data-view="users"><span>19</span>Manage Users</button>
            <button type="button" data-view="user-create"><span>19B</span>Create User</button>
            <button type="button" data-view="team"><span>19A</span>Team Workspace + Timeline</button>
            <button type="button" data-view="operations"><span>28</span>Operations</button>
            <button type="button" data-view="settings"><span>29</span>Settings</button>
            <button type="button" data-view="pwa-splash"><span>29A</span>PWA &amp; Splash</button>
          </div>
        </details>
      </nav>
      <div class="sidebar-foot"><span id="adminStatusDot"></span><span>Local admin</span><a href="operations-health.php" title="View administrator operational diagnostics">Health</a></div>
    </aside>

    <div class="workspace">
      <header class="admin-topbar">
        <button id="sidebarToggle" class="mobile-menu" type="button" aria-label="Open admin menu">☰</button>
        <div class="admin-topbar-heading"><div class="eyebrow">STONEFELLOW ADMIN</div><div id="viewTitle" class="view-title"><?= $builder ? 'VP3 Builder' : 'Dashboard' ?></div></div>
        <div class="admin-topbar-actions">
          <button type="button" class="admin-notifications-button" id="adminNotificationsButton" aria-label="Open Agent Brain notifications and verified activity history" aria-haspopup="dialog" title="Agent Brain · Notifications · History">
            <svg viewBox="0 0 24 24" width="21" height="21" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"/><path d="M10 21h4"/></svg>
            <span class="admin-notifications-count" id="adminNotificationsCount" hidden></span>
          </button>
          <div class="admin-profile-shell" id="adminProfileShell">
            <button id="adminProfileToggle" class="admin-profile-toggle" type="button" aria-haspopup="true" aria-expanded="false" aria-controls="adminProfileDropdown" aria-label="Open account menu for <?=htmlspecialchars((string)$adminUser['display_name'],ENT_QUOTES,'UTF-8')?>">
              <img class="admin-profile-avatar" id="adminHeaderAvatar" src="api/profile-photo.php" width="38" height="38" alt="">
              <span class="admin-profile-toggle-name"><?=htmlspecialchars((string)$adminUser['display_name'],ENT_QUOTES,'UTF-8')?></span>
              <svg class="admin-profile-chevron" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="m5 7 5 5 5-5"/></svg>
            </button>
            <div id="adminProfileDropdown" class="admin-profile-dropdown" aria-label="Account and Admin menu" hidden>
              <div class="admin-profile-identity">
                <img class="admin-profile-avatar admin-profile-avatar-large" id="adminProfileAvatar" src="api/profile-photo.php" width="50" height="50" alt="Your profile picture">
                <div><strong><?=htmlspecialchars((string)$adminUser['display_name'],ENT_QUOTES,'UTF-8')?></strong><small><?=htmlspecialchars((string)$adminUser['email'],ENT_QUOTES,'UTF-8')?></small><span>Administrator</span></div>
              </div>
              <button id="adminProfileChangePhoto" type="button" class="admin-profile-photo-action">Change profile photo</button>
              <input id="adminProfilePhotoInput" type="file" accept="image/jpeg,image/png,image/webp" hidden aria-label="Upload profile photo">
              <p id="adminProfilePhotoStatus" class="admin-profile-photo-status" role="status" aria-live="polite" hidden></p>
              <div class="admin-profile-menu-group">
                <a href="../?view=account" target="_blank" rel="noopener">My Account &amp; Profile <span aria-hidden="true">↗</span></a>
                <button type="button" data-profile-view="settings">Admin Settings</button>
                <button type="button" data-profile-view="users">Users &amp; Access</button>
                <button type="button" data-profile-view="brain">Agent Brain &amp; History</button>
                <button type="button" data-profile-view="operations">Operations &amp; Health</button>
                <button type="button" data-runway-debug>Video production <span>DDD</span></button>
              </div>
              <div class="admin-profile-menu-group admin-profile-menu-group-bottom">
                <a href="../" target="_blank" rel="noopener">View Public Site <span aria-hidden="true">↗</span></a>
                <a href="logout.php" class="admin-profile-logout">Log Out</a>
              </div>
            </div>
          </div>
        </div>
      </header>

<?php
}
sf_admin_open_workspace($adminUser);
?>
      <main id="adminCanvas" class="admin-canvas" aria-live="polite"></main>

      <aside id="adminChatPopup" class="admin-chat-popup" role="dialog" aria-modal="false" aria-label="Stonefellow Admin Agent conversation" hidden>
        <header class="admin-chat-popup-head">
          <div><strong>Stonefellow Admin Agent</strong><span id="adminChatPopupState">PRIVATE CONVERSATION</span></div>
          <div class="admin-chat-popup-actions">
            <button type="button" id="adminChatPopupVoice" aria-pressed="true" aria-label="Toggle spoken Agent replies">Voice on</button>
            <button type="button" id="adminChatPopupNew">New chat</button>
            <button type="button" id="adminChatPopupFull">Full chat</button>
            <button type="button" id="adminChatPopupClose" aria-label="Close Admin Agent chat">×</button>
          </div>
        </header>
        <div id="adminChatPopupMessages" class="admin-chat-popup-messages" role="log" aria-live="polite" aria-relevant="additions text"></div>
        <p class="admin-chat-popup-hint">Type or speak using the bar below. Open Full chat to review detailed actions and approvals.</p>
      </aside>

      <footer class="admin-chat-footer" aria-label="Admin Agent sticky composer">
        <div id="adminAgentMusicBar" class="admin-agent-music-bar" aria-label="Admin Agent music player" hidden>
          <span id="adminAgentMusicTitle" class="admin-agent-music-title">No song loaded</span>
          <button id="adminAgentMusicPrevious" type="button" aria-label="Previous Stonefellow song" title="Previous song">◀◀</button>
          <button id="adminAgentMusicToggle" type="button" aria-label="Pause Stonefellow music">Ⅱ</button>
          <button id="adminAgentMusicNext" type="button" aria-label="Next Stonefellow song" title="Next song">▶▶</button>
          <label class="admin-agent-music-volume">Volume <input id="adminAgentMusicVolume" type="range" min="0" max="100" value="70" aria-label="Admin music volume"></label>
        </div>
        <audio id="adminAgentMusicAudio" preload="none"></audio>
        <div class="agent-strip"><button id="adminOrb" type="button" class="admin-orb" aria-label="Stonefellow Admin Agent"></button><span id="agentStatus">IDLE</span><p id="agentMessage">Ask me to scan a folder, create a metadata template, find missing ISRCs, or show the catalog.</p></div>
        <form id="adminChatForm" class="admin-chatbar" autocomplete="off">
          <button type="button" id="adminChatPopupToggle" class="chat-button" aria-label="Open Admin Agent conversation" aria-expanded="false" aria-controls="adminChatPopup">▤</button>
          <label class="sr-only" for="adminChatInput">Ask Stonefellow Admin</label>
          <textarea id="adminChatInput" rows="1" maxlength="4000" placeholder="Message your Admin Agent…" aria-label="Message your Admin Agent"></textarea>
          <button id="adminAgentSpeechStop" type="button" class="chat-button" hidden aria-label="Stop Admin Agent speech and resume listening" title="Stop speaking · listen">■</button>
          <button id="adminVoiceButton" type="button" class="chat-button" aria-label="Voice input">◉</button>
          <button type="submit" class="chat-button send" aria-label="Send message">↑</button>
        </form>
        <span id="adminAgentComposerStatus" class="sr-only" role="status" aria-live="polite"></span>
      </footer>
      <button id="adminFloatingAgent" class="admin-floating-agent" type="button"
              data-mode="idle" aria-label="Open or close Stonefellow Admin Agent conversation" aria-pressed="false"
              title="Toggle Admin Agent conversation · microphone available in the chat bar">
        <span class="admin-floating-ring" aria-hidden="true"></span>
        <span class="admin-floating-core" aria-hidden="true"><canvas class="admin-floating-points" aria-hidden="true"></canvas><span class="admin-floating-eyes"><i></i><i></i></span><span class="admin-floating-mouth"></span></span>
        <span class="admin-floating-caption" id="adminFloatingAgentState">READY</span>
      </button>
    </div>
  </div>

  <input id="folderInput" type="file" webkitdirectory directory multiple accept=".mp3,.wav,.wave,audio/mpeg,audio/wav" hidden>
  <?php $asset('assets/analytics.js','analytics'); ?>
  <?php $asset('assets/music-analytics.js','analytics'); ?>
  <?php $asset('assets/team-workspace.js','team'); ?>
  <?php $asset('assets/director-capture.js','team'); ?>
  <?php $asset('assets/production-review.js','production'); ?>
  <?php $asset('assets/story-assembly.js','production'); ?>
  <?php $asset('assets/settings-tabs.js','settings'); ?>
  <?php $asset('assets/streaming-banners.js','streaming-banners'); ?>
  <?php $asset('assets/sidebar-accordion.js'); ?>
  <?php $asset('../assets/js/conversation-barge-in.js'); ?>
  <?php $asset('../assets/js/speech-segments.js'); ?>
  <?php $asset('../assets/js/agent-audio-player-skill.js'); ?>
  <?php $asset('../assets/js/vp3-music-player.js'); ?>
  <?php $asset('assets/agent-music-controller.js'); ?>
  <?php $asset('assets/admin-confirm.js'); ?>
  <?php $asset('assets/streaming.js','streaming'); ?>
  <?php $asset('assets/catalog-song-editor.js','editor'); ?>
  <?php $asset('../assets/js/runway-speech.js','ai'); ?>
  <?php $asset('../assets/js/runway-video.js','ai'); ?>
  <?php $asset('assets/runway-compare.js','ai'); ?>
  <?php $asset('assets/runway.js','ai'); ?>
  <?php $asset('assets/runway-catalog.js','ai'); ?>
  <?php $asset('assets/runway-simulator-story.js','ai'); ?>
  <?php $asset('assets/runway-director.js','ai'); ?>
  <?php $asset('assets/runway-simulator.js','ai'); ?>
  <?php $asset('assets/runway-quality.js','ai'); ?>
  <?php $asset('assets/runway-voices.js','ai'); ?>
  <?php $asset('assets/runway-listener.js','ai'); ?>
  <?php $asset('assets/runway-debug.js'); ?>
  <?php $asset('assets/admin.js'); ?>
  <?php $asset('assets/vp3-music.js','vp3'); ?>
  <?php $asset('assets/vp3-connect.js','vp3'); ?>
  <?php $asset('assets/vp3-catalog-sync.js','vp3'); ?>
  <?php $asset('assets/vp3-listening-report.js','vp3'); ?>
  <?php $asset('assets/vp3-campaigns.js','vp3'); ?>
  <?php $asset('assets/vp3-connect-tools.js','vp3'); ?>
  <?php $asset('assets/song-moment-preview.js','moments'); ?>
  <?php $asset('assets/song-moments.js','moments'); ?>
  <?php $asset('assets/agent-particle-orb.js'); ?>
  <?php $asset('assets/speech-engine-pilot.js'); ?>
  <?php $asset('assets/stripe-connect.js','stripe-connect'); ?>
  <?php $asset('assets/commerce-ops.js','commerce-ops'); ?>
  <?php $asset('assets/campaigns.js','campaigns'); ?>
  <?php $asset('assets/agent-actions.js'); ?>
  <?php $asset('assets/agent-commerce-review.js'); ?>
  <?php $asset('assets/agent-catalog-review.js'); ?>
  <?php $asset('assets/agent-knowledge-review.js'); ?>
  <?php $asset('assets/agent-media-review.js'); ?>
  <?php $asset('assets/agent-media-link-review.js'); ?>
  <?php $asset('assets/agent-canvas.js'); ?>
  <?php $asset('../assets/vendor/canvas/color-thief.js','media','sha256-9KjGmp30P1mNciedabWfLZ0pVho0/pmxF0ktvJCBY+4='); ?>
  <?php $asset('../assets/js/media-artwork-palette.js','media'); ?>
  <?php $asset('assets/media.js','media'); ?>
  <?php $asset('assets/pwa-splash.js','pwa-splash'); ?>
  <?php $asset('assets/image-mask-editor.js','images'); ?>
  <?php $asset('assets/image-moodboards.js','images'); ?>
  <?php $asset('assets/image-generation.js','images'); ?>
  <?php $asset('assets/stem-waveform.js','stem'); ?>
  <?php $asset('assets/stem-timeline.js','stem'); ?>
  <?php $asset('assets/stem-fx-engine.js','stem'); ?>
  <?php $asset('assets/stem-plugin-rack.js','stem'); ?>
  <?php $asset('assets/stem-automation.js','stem'); ?>
  <?php $asset('assets/stem-mastering.js','stem'); ?>
  <?php $asset('assets/stem-intelligence.js','stem'); ?>
  <?php $asset('assets/stem-production-advisor.js','stem'); ?>
  <?php $asset('assets/stem-alignment.js','stem'); ?>
  <?php $asset('assets/stem-studio.js','stem'); ?>
  <?php $asset('assets/video.js','library'); ?>
  <?php $asset('assets/gallery.js','library'); ?>
  <?php $asset('../assets/js/canvas-audio-sdk.js','canvas'); ?>
  <?php $asset('../assets/js/vendor/acorn.js','canvas'); ?>
  <?php $asset('../assets/js/canvas-preview-guard.js','canvas'); ?>
  <?php $asset('../assets/js/canvas-library-runtime.js','canvas'); ?>
  <?php $asset('../assets/js/public-agent-canvas.js','canvas'); ?>
  <?php $asset('../assets/js/canvas-gallery.js','canvas'); ?>
  <?php $asset('assets/canvas-permissions.js','canvas-permissions'); ?>
  <?php $asset('assets/canvas-gallery.js','canvas'); ?>
  <?php $asset('assets/canvas-playlists.js','canvas-playlists'); ?>
  <?php $asset('assets/products.js','products'); ?>
  <?php $asset('assets/partnerships.js','partnerships'); ?>
  <?php $asset('assets/partnership-insights.js','partnerships'); ?>
  <?php $asset('assets/turntable-modules.js','products'); ?>
  <?php $asset('assets/automations.js','automations'); ?>
  <?php $asset('assets/membership.js','membership'); ?>
  <?php $asset('assets/ticketing.js','ticketing'); ?>
  <?php $asset('assets/fulfillment.js','fulfillment'); ?>
  <?php $asset('assets/operating-calendar.js','operating-calendar'); ?>
  <?php $asset('assets/rights.js','rights'); ?>
  <?php $asset('assets/distribution.js','distribution'); ?>
  <?php $asset('assets/press.js','press'); ?>
  <?php $asset('assets/inquiries.js','inquiries'); ?>
  <?php $asset('assets/homepage-builder.js','homepage'); ?>
  <?php $asset('assets/homepage.js','homepage'); ?>
  <?php $asset('../assets/js/artist-home-renderer.js','homepage'); ?>
  <?php $asset('assets/homepage-visual.js','homepage'); ?>
  <?php $asset('assets/homepage-web-editor.js','homepage'); ?>
  <?php $asset('assets/stories.js','stories'); ?>
  <?php $asset('assets/songbook.js','editor'); ?>
  <?php $asset('assets/theme.js','theme'); ?>
  <?php $asset('assets/unified-ui.js'); ?>
  <script type="application/json" id="adminFeatureIndex"><?=json_encode($features,JSON_HEX_TAG|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)?></script>
  <?php foreach(array_merge(['assets/admin-modules.js'],$scripts) as $name):
      $file=__DIR__.'/'.$name;
      if(!is_file($file))continue;
      $code=file_get_contents($file);
      if($code===false)continue;
  ?>
  <script data-build="<?=SF_ADMIN_BUILD?>" data-source="<?=htmlspecialchars($name)?>"><?=str_ireplace('</script','<\/script',$code)?></script>
  <?php endforeach; ?>
  <script>
    if(!window.STONEFELLOW_ADMIN_CONTEXT || !window.SFAdminModules){
      document.getElementById('adminCanvas').innerHTML='<section class="panel" role="alert"><h2>Admin files unavailable</h2><p>Check the installation and reload this page.</p><a href="">Reload Admin</a></section>';
    }
  </script>
</body>
</html>
