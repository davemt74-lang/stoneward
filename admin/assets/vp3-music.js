(() => {
  'use strict';
  const ctx = window.STONEFELLOW_ADMIN_CONTEXT;
  if (!ctx) return;
  const { api, canvas, head, esc } = ctx;
  const state = {
    connection: { configured: false, revision: 0, state: 'disconnected' },
    catalogHash: '', items: [], selected: new Set(), savedSelection: new Set(),
    selectionRevision: null, nextOffset: null, query: '', loaded: false, needsReload: false,
    pending: null, lastImport: null, retry: null, busy: false, review: false,
    importView: 'songs', showConnection: false, error: '', notice: '', epoch: 0, publishing: false
  };
  // Separate unsent local songs from the site's imported recording selection.
  let outgoing = null;
  const $ = (selector) => canvas.querySelector(selector);
  const active = (epoch) => epoch === state.epoch && ctx.app.view === 'vp3-music';
  const isReady = (item) => item.availability === 'ready';
  const title = (item) => String(item.metadata?.title || 'Unavailable recording');
  const album = (item) => String(item.metadata?.album || 'Singles / unreleased');
  const artist = (item) => (item.metadata?.performers || []).map(p => p.name).filter(Boolean).join(', ');
  const selectedIds = () => Array.from(state.selected).sort();
  const uuid = () => {
    if (typeof crypto.randomUUID === 'function') return crypto.randomUUID();
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 15) | 64; bytes[8] = (bytes[8] & 63) | 128;
    const hex = Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
    return hex.slice(0, 8) + '-' + hex.slice(8, 12) + '-' + hex.slice(12, 16) +
      '-' + hex.slice(16, 20) + '-' + hex.slice(20);
  };
  function updateStatus(result) {
    if (state.loaded && ((typeof result.catalog_hash === 'string' && state.catalogHash && result.catalog_hash !== state.catalogHash) ||
        (Number.isInteger(result.connection?.selection_revision) && result.connection.selection_revision !== state.selectionRevision) ||
        (result.connection && result.connection.state !== 'ready'))) {
      state.needsReload = true; state.review = false;
    }
    if (result.connection) {
      const old = state.connection;
      const next = result.connection;
      if (old.revision !== next.revision || old.installation_id !== next.installation_id || old.site_id !== next.site_id) {
        resetPreviews();
        outgoing = null;
        state.loaded = false; state.items = []; state.selected = new Set();
        state.savedSelection = new Set(); state.selectionRevision = null;
        state.review = false; state.nextOffset = null; state.query = ''; state.needsReload = false;
      }
      state.connection = next;
    }
    if (typeof result.catalog_hash === 'string') state.catalogHash = result.catalog_hash;
    if (Object.hasOwn(result, 'pending')) state.pending = result.pending;
    if (state.pending) state.publishing = false;
    if (Object.hasOwn(result, 'last_import')) state.lastImport = result.last_import;
  }
  function safeHref(raw, providerOnly = false) {
    try {
      const url = new URL(String(raw));
      if (url.protocol !== 'https:' || url.username || url.password) return '';
      if (providerOnly && url.origin !== new URL(state.connection.provider_url).origin) return '';
      return url.href;
    } catch (_) { return ''; }
  }
  function providerBase() {
    const href = safeHref(state.connection.provider_url);
    return href ? href.replace(/\/api\/music-provider-v1\.php\/?$/, '').replace(/\/$/, '') : '';
  }
  function messages() {
    return '<div id="vp3MusicStatus" class="vp3-music-status" role="status" aria-live="polite">' +
      (state.notice ? '<p class="notice">' + esc(state.notice) + '</p>' : '') +
      (state.error ? '<p class="form-error" role="alert">' + esc(state.error) + '</p>' : '') +
      (state.retry ? '<p>Resolve the saved request before making another change. Retrying sends exactly the same settings or selection.</p><button type="button" class="secondary" id="vp3Retry">Retry the same request</button>' : '') +
      '</div>';
  }
  function connectionForm() {
    const connected = state.connection.configured;
    if (connected && !state.showConnection) return '';
    const intro = connected ? '<h2>Replace connection</h2>' :
      '<div class="panel-title"><h2>Connect this artist site</h2><button type="button" id="vp3Settings" class="primary">Open VP3 Connect</button></div>' +
      '<p>Start in Settings → VP3 Connect to link your artist workspace.</p>';
    return '<section class="panel vp3-connection-form">' + intro +
      '<details class="vp3-manual"' + (connected || !state.publishing ? ' open' : '') + '><summary>Advanced · Manual connection</summary>' +
      '<ol class="vp3-setup-steps"><li>In VP3, open Music Workspace → Sites &amp; streaming and register this website.</li>' +
      '<li>Copy the site verification JSON and the one-time music connection credential into the fields below.</li>' +
      '<li>Save here, choose Verify site in VP3, then return and check the connection.</li></ol>' +
      '<form id="vp3ConnectForm"><div class="vp3-form-grid">' +
      '<label class="field">VP3 address<input name="provider_url" type="url" inputmode="url" maxlength="512" required placeholder="https://your-vp3.example" value="' +
      esc(providerBase()) + '"><small>The HTTPS address of your VP3 installation.</small></label>' +
      '<label class="field">Music connection credential<input name="credential" type="password" autocomplete="off" spellcheck="false" minlength="69" maxlength="69" required placeholder="vmp1_…">' +
      '<small>Saved privately on this server. Your VP3 password is not needed.</small></label>' +
      '<label class="field vp3-full-row">Site verification JSON<textarea name="verification" rows="5" maxlength="4096" required spellcheck="false" placeholder="Paste the verification response from VP3"></textarea></label>' +
      '</div><div class="actions"><button class="primary" type="submit">Save connection</button>' +
      (connected ? '<button class="secondary" id="vp3CancelConnection" type="button">Cancel</button>' : '') +
      '</div></form></details></section>';
  }
  function connectionPanel() {
    const c = state.connection;
    if (state.pending && (!c.configured || state.pending.can_resume === false)) return '';
    if (!c.configured) return connectionForm();
    const labels = { ready: 'Connected', pending_verification: 'Verification needed', unavailable: 'Check connection', disconnected: 'Disconnected' };
    const base = providerBase();
    const href = base ? base + '/music-workspace.php' : '';
    return '<section class="panel vp3-connection"><div class="panel-title"><div><h2>VP3 connection</h2>' +
      '<p class="vp3-connection-state"><span class="badge ' + (c.state === 'ready' ? 'good' : '') + '">' +
      esc(labels[c.state] || 'Check connection') + '</span></p></div><div class="actions">' +
      '<button class="secondary" id="vp3Check" type="button">Check connection</button>' +
      '<button class="secondary" id="vp3Replace" type="button">Replace connection</button>' +
      '<button class="secondary" id="vp3Disconnect" type="button">Disconnect</button></div></div>' +
      '<dl class="vp3-connection-details"><div><dt>VP3</dt><dd>' +
      (href ? '<a href="' + esc(href) + '" target="_blank" rel="noopener noreferrer">Open VP3 Music Workspace</a><small>' + esc(base) + '</small>' : esc(c.provider_url)) +
      '</dd></div><div><dt>Artist site</dt><dd>' + esc(c.origin || '') + '</dd></div>' +
      '<div><dt>Credential</dt><dd>' + (c.credential_saved ? 'Saved privately' : 'Not configured') + '</dd></div></dl>' +
      (c.state === 'pending_verification' ? '<p class="notice">The verification response is ready on this site. Choose <strong>Verify site</strong> in VP3, then use <strong>Check connection</strong> here.</p>' : '') +
      '<p class="hint">Disconnecting removes this installation’s saved connection. '+
      (c.security ? 'Stoneward also requests revocation on VP3.' : 'Revoke the site in VP3 to stop existing provider grants.')+
      '</p></section>' + connectionForm();
  }
  function recoveryPanel() {
    if (!state.pending) return '';
    const resumable = state.connection.configured && state.pending.can_resume !== false;
    return '<section class="panel vp3-recovery" aria-labelledby="vp3RecoveryTitle"><h2 id="vp3RecoveryTitle">Finish the saved import</h2>' +
      (resumable ? '<p>Resume this import to keep the same request and selection.</p>' :
        '<p>The original connection changed. Discard this saved request before reconnecting and reviewing the current selection.</p>') +
      '<p class="hint">If the local catalog changed, discard the pending import and review a fresh selection. The VP3 selection may already have been saved; discarding does not undo that remote change.</p>' +
      '<div class="actions">' + (resumable ? '<button class="primary" id="vp3Resume" type="button">Resume saved import</button>' : '') +
      '<button class="secondary" id="vp3Discard" type="button">Discard pending import</button></div></section>';
  }
  // One selection survives moving between recordings and their albums.
  function catalogTabs(view, songs, albums) {
    return '<div class="vp3-catalog-tabs" role="tablist" aria-label="Catalog view">' +
      [['songs','Songs',songs],['albums','Albums',albums]].map(([key,label,count]) =>
        '<button type="button" role="tab" data-catalog-tab="' + key + '" id="vp3Tab-' + key +
        '" aria-controls="vp3TabPanel" aria-selected="' + (view === key) + '" tabindex="' + (view === key ? '0' : '-1') +
        '">' + label + '<span aria-hidden="true">' + count + '</span></button>').join('') + '</div>';
  }
  function tabPanel(view, body) {
    return '<div id="vp3TabPanel" role="tabpanel" aria-labelledby="vp3Tab-' + view + '">' + body + '</div>';
  }
  function bindTabs() {
    const tabs = Array.from(canvas.querySelectorAll('[data-catalog-tab]'));
    tabs.forEach((tab, index) => {
      tab.onclick = () => {
        if (state.busy || tab.getAttribute('aria-selected') === 'true') return;
        const key = tab.dataset.catalogTab;
        if (state.publishing) outgoing.view = key;
        else state.importView = key;
        paint();
        $('#vp3Tab-' + key)?.focus({preventScroll:true});
      };
      tab.onkeydown = event => {
        const keys = {ArrowRight:(index+1)%tabs.length, ArrowLeft:(index+tabs.length-1)%tabs.length, Home:0, End:tabs.length-1};
        if (!Object.hasOwn(keys,event.key)) return;
        event.preventDefault();
        tabs[keys[event.key]].click();
      };
    });
  }
  const songCount = count => count + (count === 1 ? ' song' : ' songs');
  const trackOrder = (a,b) => (Number(a.track_number) || Infinity) - (Number(b.track_number) || Infinity);
  const trackPosition = track => Number(track.track_number) > 0 ? 'Track ' + Number(track.track_number) : '';
  const effectiveTitle = track => track.album?.title || track.release || '';
  const duration = seconds => seconds > 0 ? Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0') : '';
  function albumsOf(items, remote) {
    const groups = new Map();
    for (const item of items) {
      // Distinct releases can have the same title. Never use titles for grouping.
      const key = remote ? item.album_id : item.album?.source_key;
      if (!key) continue;
      if (!groups.has(key)) groups.set(key, []);
      groups.get(key).push(item);
    }
    for (const group of groups.values()) group.sort(trackOrder);
    return groups;
  }
  function coverUrl(raw, remote) {
    if (!raw) return '';
    const provider = remote && safeHref(raw,true);
    if (provider) return provider;
    try {
      const url = new URL(raw,document.baseURI);
      const endpoint = new URL('api/vp3-music.php',document.baseURI);
      if (url.origin === endpoint.origin && url.pathname === endpoint.pathname && !url.username && !url.password &&
          url.searchParams.get('action') === (remote ? 'provider_artwork' : 'artwork')) return url.href;
    } catch (_) {}
    return '';
  }
  // One thumbnail per version, scoped to this signed-in review. Never persist private
  // artwork in browser storage, or refetch a failed image on every progress repaint.
  let previews, observer;
  function resetPreviews() {
    observer?.disconnect();
    previews?.controller.abort();
    for (const url of previews?.ready.values() || []) if (url.startsWith('blob:')) URL.revokeObjectURL(url);
    previews = { owner:ctx.app.user?.id, controller:new AbortController(), ready:new Map(), failed:new Set(),
      visible:new Map(), running:new Set(), paused:'', retryAt:0 };
  }
  function previewNotice() {
    const container = $('#vp3CoverStatus');
    if (!container) return;
    const blocked = previews.paused;
    container.hidden = !blocked && !previews.failed.size;
    container.querySelector('span').textContent = blocked || 'Some cover previews are unavailable.';
    container.querySelector('button').disabled = state.busy;
  }
  function displayPreview(pool,url) {
    if (pool!==previews || pool.owner!==ctx.app.user?.id) return;
    for (const frame of pool.visible.get(url)||[]) {
      if (!frame.isConnected || frame.querySelector('img')) continue;
      const image = new Image();
      image.alt = '';
      image.referrerPolicy = 'no-referrer';
      image.dataset.coverUrl = url;
      image.onerror = () => {
        image.remove();
        if (previews===pool) { pool.failed.add(url); previewNotice(); }
      };
      image.src = pool.ready.get(url);
      frame.prepend(image);
    }
  }
  async function previewSource(pool,url) {
    // Selected VP3 public images may be cross-origin without CORS. Use a plain image for those.
    if (new URL(url).origin!==location.origin) return url;
    const result = await fetch(url,{cache:'no-store',credentials:'same-origin',redirect:'error',
      signal:pool.controller.signal,referrerPolicy:'no-referrer'});
    const mime = (result.headers.get('Content-Type')||'').split(';')[0].trim().toLowerCase();
    if ([401,403,429].includes(result.status) || result.status>=500 || mime==='text/html') {
      const delay = result.headers.get('Retry-After')||'';
      const until = /^\d+$/.test(delay) ? Date.now()+Number(delay)*1000 : Date.parse(delay);
      pool.retryAt = Math.max(pool.retryAt,until||0,result.status===429 && !until ? Date.now()+60000 : 0);
      pool.paused = 'Cover previews paused (HTTP '+result.status+'). Check access before retrying.';
    }
    if (!result.ok || !['image/jpeg','image/png','image/webp'].includes(mime)) throw new Error('Artwork unavailable');
    const blob = await result.blob();
    if (blob.size>8388608 || !blob.size) throw new Error('Artwork unavailable');
    // Older servers without GD may supply the full image. Retain only a small copy.
    const source = URL.createObjectURL(blob);
    try {
      const image = new Image();
      image.src = source;
      await image.decode();
      if (Math.max(image.width,image.height)<=192) return URL.createObjectURL(blob);
      const canvas = document.createElement('canvas'), side = Math.min(image.width,image.height);
      canvas.width = canvas.height = 192;
      canvas.getContext('2d').drawImage(image,(image.width-side)/2,(image.height-side)/2,side,side,0,0,192,192);
      const small = await new Promise(resolve => canvas.toBlob(resolve,'image/png'));
      if (!small) throw new Error('Artwork unavailable');
      return URL.createObjectURL(small);
    } finally { URL.revokeObjectURL(source); }
  }
  function requestPreviews(pool) {
    if (pool!==previews || pool.paused || pool.owner!==ctx.app.user?.id) return;
    for (const url of pool.visible.keys()) {
      if (pool.running.size>=2) return;
      if (pool.running.has(url)||pool.ready.has(url)||pool.failed.has(url)) continue;
      pool.running.add(url);
      previewSource(pool,url).then(source => {
        if (pool!==previews || pool.owner!==ctx.app.user?.id) {
          if (source.startsWith('blob:')) URL.revokeObjectURL(source);
          return;
        }
        pool.ready.set(url,source);
        displayPreview(pool,url);
      }).catch(() => {
        if (pool===previews) { pool.failed.add(url); previewNotice(); }
      }).finally(() => { pool.running.delete(url); requestPreviews(pool); });
    }
  }
  function bindPreviews() {
    if (!previews || previews.owner!==ctx.app.user?.id) resetPreviews();
    const pool=previews;
    observer?.disconnect();
    pool.visible.clear();
    function visible(frame) {
      const url=frame.dataset.preview;
      if (!pool.visible.has(url)) pool.visible.set(url,new Set());
      pool.visible.get(url).add(frame);
      if (pool.ready.has(url) && !pool.failed.has(url)) displayPreview(pool,url);
    }
    if (window.IntersectionObserver) observer=new IntersectionObserver(entries=>{
      if (pool!==previews) return;
      for (const item of entries) if (item.isIntersecting && item.target.isConnected) visible(item.target);
      requestPreviews(pool);
    },{rootMargin:'160px'});
    canvas.querySelectorAll('.vp3-cover[data-preview]').forEach(frame => {
      if (!observer || pool.ready.has(frame.dataset.preview)) visible(frame);
      else observer.observe(frame);
    });
    $('#vp3RetryCovers').onclick=()=>{
      if (state.busy) return;
      if (Date.now()<pool.retryAt) {
        pool.paused='Wait '+Math.ceil((pool.retryAt-Date.now())/1000)+' seconds before checking covers.';
      } else {
        for (const url of pool.failed) {
          const image=pool.ready.get(url);
          if (image?.startsWith('blob:')) URL.revokeObjectURL(image);
          pool.ready.delete(url);
        }
        pool.failed.clear(); pool.paused='';
        requestPreviews(pool);
      }
      previewNotice();
    };
    previewNotice();
    requestPreviews(pool);
  }
  function coverImage(raw, remote = false) {
    const url = coverUrl(raw,remote);
    return '<span class="vp3-cover" aria-hidden="true"'+(url?' data-preview="'+esc(url)+'"':'')+'>' +
      '<svg viewBox="0 0 32 32" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.5">' +
      '<circle cx="16" cy="16" r="12"/><circle cx="16" cy="16" r="3"/><path d="M8 16a8 8 0 018-8m8 8a8 8 0 01-8 8"/></svg></span>';
  }
  function songCover(track, remote = false) {
    const image = remote ? track.artwork?.url : track.artwork;
    const albumCover = remote ? track.album_artwork?.url : track.album?.artwork;
    if (track.artwork_source !== 'song' || !coverUrl(albumCover,remote)) return coverImage(image || albumCover,remote);
    return '<span class="vp3-art-pair" role="img" aria-label="Song image and album cover">' +
      coverImage(image,remote) + coverImage(albumCover,remote) + '</span>';
  }
  function artworkLabel(track) {
    if (!coverUrl(track.artwork,false)) return 'No cover';
    return track.artwork_source === 'album' ? 'Album cover' : 'Song image';
  }
  function albumInfo(items, remote) {
    const first = items[0];
    const release = first.album;
    const image = remote ? (items.find(t => t.selected && t.album_artwork?.url) || first).album_artwork?.url : release.artwork;
    const name = remote ? album(first) : release.title;
    const info = remote ? [first.album_type, first.album_release_date, first.album_genre] : [release.type, release.release_date, release.genre];
    const artists = [...new Set(items.map(t => remote ? artist(t) : t.artist).filter(Boolean))];
    const id = remote ? first.album_id : items.find(t => t.published?.album_id)?.published.album_id;
    const description = remote ? first.album_description : release.description;
    return '<div class="vp3-release-info">' + coverImage(image,remote) +
      '<div class="vp3-track-text"><small>' + esc([id && 'VP3 album #' + id, ...info, songCount(items.length)].filter(Boolean).join(' · ')) +
      '</small><h3>' + esc(name) + '</h3><span>' + esc(artists.join(', ')) + '</span>' +
      (description ? '<details><summary>Album description</summary><p>' + esc(description) + '</p></details>' : '') +
      '</div></div>';
  }
  function trackCard(item) {
    const id = String(item.recording_id || '');
    const selected = state.selected.has(id);
    const unavailable = !isReady(item);
    return '<label class="vp3-track ' + (unavailable ? 'is-unavailable' : '') + '">' +
      '<input type="checkbox" data-vp3-recording="' + esc(id) + '" ' + (selected ? 'checked ' : '') +
      (unavailable && !selected ? 'disabled ' : '') + 'aria-label="' + esc(title(item)) + '">' +
      songCover(item,true) +
      '<span class="vp3-track-text"><strong>' + esc(title(item)) + '</strong>' +
      '<span>' + esc([artist(item), album(item), trackPosition(item), duration(Math.round(item.duration_hint_seconds))].filter(Boolean).join(' · ')) + '</span>' +
      (item.artwork_source === 'song' || item.artwork_source === 'album' ?
        '<small>' + (item.artwork_source === 'song' ? 'Song image' : 'Album cover') + '</small>' : '') +
      (item.metadata?.isrc ? '<small>ISRC ' + esc(item.metadata.isrc) + '</small>' : '') +
      (unavailable ? '<small class="vp3-unavailable">' + (item.availability_reason === 'audio_requires_repair' ? 'Repair the audio file in VP3 before importing.' : 'Unavailable for streaming. Remove it from this selection.') + '</small>' : '') +
      '</span></label>';
  }
  function catalogPanel() {
    if (!state.connection.configured || state.showConnection) return '';
    if (!state.loaded) return '<section class="panel"><h2>Select your music</h2><p>Check the connection to browse your published public songs.</p></section>';
    const unknown = selectedIds().filter(id => !state.items.some(x => x.recording_id === id &&
      (state.importView === 'songs' || x.album_id)));
    const groups = albumsOf(state.items,true);
    const canSelectAlbums = state.nextOffset === null && !state.query;
    let groupsHtml = '';
    if (state.importView === 'songs') {
      if (state.items.length) groupsHtml = '<div class="vp3-track-list">' + state.items.map(trackCard).join('') + '</div>';
    } else {
      if (!canSelectAlbums) groupsHtml = '<p class="hint">Clear the search and load all songs to select a complete album.</p>';
      for (const [key, items] of groups) {
        const candidates = items.filter(isReady);
        const all = candidates.every(t => state.selected.has(t.recording_id));
        groupsHtml += '<section class="vp3-album"><div class="vp3-album-heading">' + albumInfo(items,true) +
          (candidates.length && canSelectAlbums ? '<button class="secondary" type="button" data-vp3-album="' + esc(key) +
           '">' + (all ? 'Clear album' : 'Select album') + '</button>' : '') +
          '</div><div class="vp3-track-list">' + items.map(trackCard).join('') + '</div></section>';
      }
      if (!groups.size) groupsHtml += '<p class="empty">No albums in this view. Open Songs for standalone recordings.</p>';
    }
    return '<section class="panel vp3-catalog"><div class="panel-title"><div><h2>Choose music for this site</h2>' +
      '<p>Import published public songs as VP3-hosted streams. Local catalog edits stay in Stoneward.</p></div>' +
      '<button class="secondary" id="vp3Reload" type="button">Reload catalog</button></div>' +
      '<form id="vp3SearchForm" class="vp3-search"><label class="field">Search song titles<input name="search" type="search" maxlength="100" value="' + esc(state.query) +
      '" placeholder="Find a song"></label><button class="secondary" type="submit">Search</button></form>' +
      '<div class="vp3-selection-summary"><strong id="vp3SelectionCount">' + state.selected.size + ' selected · ' + (500 - state.selected.size) + ' of 500 remaining</strong>' +
      '<span>Up to 500 songs per site</span><button class="secondary" id="vp3ClearSelection" type="button">Clear selection</button></div>' +
      catalogTabs(state.importView,state.items.length,groups.size) +
      tabPanel(state.importView, groupsHtml || '<p class="empty">No matching public songs. Publish songs in VP3 or try another search.</p>') +
      (state.nextOffset !== null ? '<div class="actions"><button class="secondary" id="vp3LoadMore" type="button">Load more songs</button></div>' : '') +
      (unknown.length ? '<details class="vp3-other-selected"><summary>' + unknown.length + ' selected recording' + (unknown.length === 1 ? '' : 's') +
      ' outside this view</summary><p>These remain selected unless you remove them. Load more songs or clear the search to find available titles.</p>' +
      '<ul>' + unknown.map(id => '<li><span>' + esc(state.items.find(x => x.recording_id === id)?.metadata?.title || id) + '</span><button type="button" class="secondary" data-vp3-remove="' + esc(id) + '">Remove</button></li>').join('') + '</ul></details>' : '') +
      '<div class="vp3-import-footer"><p>Audio stays in VP3. Streaming imports do not enable paid downloads or manufacturing.</p>' +
      '<button class="primary" id="vp3Review" type="button" ' + (state.pending || state.retry || state.needsReload ? 'disabled ' : '') + '>Review selection</button></div></section>' +
      (state.review ? reviewPanel() : '');
  }
  function reviewPanel() {
    const ids = selectedIds();
    const lost = Array.from(state.savedSelection).filter(id => !state.selected.has(id));
    const removed = lost.length;
    return '<section class="panel vp3-review" aria-labelledby="vp3ReviewTitle"><h2 id="vp3ReviewTitle" tabindex="-1">Review this import</h2>' +
      '<p><strong>' + ids.length + ' song' + (ids.length === 1 ? '' : 's') + '</strong> will be selected for this artist site. ' +
      (removed ? '<strong>' + removed + '</strong> previously selected recording' + (removed === 1 ? '' : 's') + ' will be removed from the site’s VP3 selection. ' : '') +
      'Previously imported tracks keep their Stoneward identities and local editorial changes.</p>' +
      '<p>Playback continues for songs that stay selected. ' + (500 - ids.length) + ' of 500 spaces remain.</p>' +
      (removed ? '<p>VP3 playback will stop for these recordings</p><ul>' + lost.map(id =>
        '<li>' + esc(state.items.find(x => x.recording_id === id)?.metadata?.title || id) + '</li>').join('') + '</ul>' : '') +
      '<div class="actions"><button class="primary" id="vp3Import" type="button">Import selected songs</button>' +
      '<button class="secondary" id="vp3CancelReview" type="button">Keep choosing</button></div></section>';
  }
  function destination(url, label) {
    const href = safeHref(url, true);
    return href ? '<a href="' + esc(href) + '" target="_blank" rel="noopener noreferrer">' + label + ' ↗</a>' : '';
  }
  const needsFullCopyCheck = track => !track.published && track.requires_full_confirmation === true;
  function publishInventory(tracks, excluded) {
    const ready = tracks.filter(t => !t.published && !t.hosted && !t.mapping_block).length;
    // A changed local revision can still have a valid, published VP3 recording.
    const changed = tracks.filter(t => (refreshable(t) && t.published.status === 'changed') ||
      ['native_changed','album_changed'].includes(t.published?.metadata_state)).length;
    const published = tracks.filter(t => t.published?.audio_status === 'published' || t.published?.status === 'published' ||
      (refreshable(t) && t.published.status === 'changed')).length;
    const check = tracks.length - ready - published;
    const total = tracks.length + excluded.length;
    const summary = ['<strong>' + songCount(total) + ' checked</strong>', ready + ' eligible to publish',
      published + ' published on VP3' + (changed ? ' (' + changed + ' with changes)' : ''), check ? check + ' to review in VP3' : '',
      excluded.length ? excluded.length + ' excluded' : ''].filter(Boolean).join(' · ');
    const updates = tracks.filter(refreshable).length;
    const help = updates ? 'Use Update published to sync artwork and credits for songs already on VP3.' :
      !total ? 'No eligible songs returned. Check your Stoneward catalog and refresh songs here.' :
      !ready && excluded.length ? 'No songs are ready to publish. Check the reasons below, then refresh after making changes.' :
      !ready && published ? 'Use Import from VP3 to choose published songs for site playback.' : '';
    return '<div class="vp3-publish-summary"><p>' + summary + '</p>' + (help ? '<p>' + help + '</p>' : '') +
      (tracks.some(needsFullCopyCheck) ? '<p>Listen to each marked recording before you confirm it includes the complete song.</p>' : '') +
      (tracks.length && excluded.length ? '<button class="secondary" type="button" id="vp3ShowExcluded">Review excluded songs</button>' : '') +
      '</div>';
  }
  function excludedSongs(tracks) {
    if (!tracks.length) return '';
    return '<section class="vp3-excluded" aria-labelledby="vp3ExcludedHeading">' +
      '<h3 id="vp3ExcludedHeading" tabindex="-1">Excluded from publishing</h3><ul>' +
      tracks.map(track => '<li class="vp3-excluded-song"><div class="vp3-track-text"><strong>' +
        esc(track.title || track.track_id || 'Untitled song') + '</strong>' +
        (track.release ? '<span>' + esc(track.release) + '</span>' : '') +
        '</div><p>' + esc(track.reason) + '</p></li>').join('') + '</ul></section>';
  }
  function uploadPanel({tracks, total}) {
    return '<section id="vp3PublishPane" class="panel vp3-outbound"><h2 id="vp3PublishHeading" tabindex="-1">' + (outgoing.updating ? 'Updating VP3 catalog' : 'Publishing songs') + '</h2>' +
      '<div class="vp3-progress"><div class="vp3-transfer-now" role="status" aria-live="polite" aria-atomic="true"></div>' +
      '<div class="vp3-transfer-route" aria-hidden="true">Stoneward<i></i>VP3</div>' +
      '<progress aria-label="Songs confirmed by VP3" max="' + total + '" value="0"></progress>' +
      '<small>Keep this page open while Stoneward sends each ' + (outgoing.updating ? 'update.' : 'recording.') + '</small></div>' +
      '<ol class="vp3-transfer-queue">' + tracks.map(track => '<li>' + songCover(track) +
        '<div class="vp3-track-text"><strong>' + esc(track.title) + '</strong><small>' +
        esc([effectiveTitle(track),trackPosition(track)].filter(Boolean).join(' · ')) + '</small></div><span>Waiting</span></li>').join('') + '</ol></section>';
  }
  function announceUpload(progress, phase) {
    if (progress.updating) return; // A metadata correction is not an audio upload.
    window.dispatchEvent(new CustomEvent('sf:vp3-publish-batch', {
      detail:{phase,total:progress.total,done:progress.done}
    }));
  }
  // VP3 acknowledges whole songs. Only advance the meter after a server receipt.
  function showUpload({done, total}, track) {
    $('.vp3-transfer-now').innerHTML = (supportsArt() ? songCover(track) : '') + '<svg aria-hidden="true" viewBox="0 0 40 40" fill="none" stroke="currentColor" ' +
      'stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 26v4a4 4 0 004 4h20a4 4 0 004-4v-4"/>' +
      '<path class="vp3-transfer-arrow" d="M20 26V8m-8 8 8-8 8 8"/></svg>' +
      '<div><small>' + (outgoing.updating ? 'Updating song ' : 'Uploading song ') + (done + 1) + ' of ' + total + '</small><strong>' + esc(track.title) + '</strong>' +
      '<span>' + esc([track.artist, effectiveTitle(track), trackPosition(track), supportsArt() && artworkLabel(track)].filter(Boolean).join(' · ')) + '</span>' +
      '<span>' + done + ' of ' + total + ' confirmed on VP3</span></div>';
    bindPreviews();
    $('.vp3-progress progress').value = done;
    const queue = $('.vp3-transfer-queue');
    const row = queue.children[done];
    if (done) {
      const previous = queue.children[done-1];
      previous.className = 'vp3-confirmed';
      previous.lastElementChild.textContent = 'Confirmed';
    }
    row.className = 'vp3-sending';
    row.lastElementChild.textContent = outgoing.updating ? 'Updating' : 'Uploading';
    queue.scrollTop = row.offsetTop;
  }
  const refreshable = t => !!t.published && t.can_refresh === true;
  const selectable = t => !t.mapping_block && (outgoing.updating ? refreshable(t) : !t.published && !t.hosted);
  const supportsArt = () => !!outgoing.data.catalog_sync;
  function artButton(track,target,label) {
    const subject = target === 'album' ? track.album.title : track.title;
    return '<button type="button" class="vp3-art-action" data-art-target="' + target + '" data-art-track="' +
      esc(track.track_id) + '" aria-label="' + esc(label + ' for ' + subject) + '">' + label + '</button>';
  }
  function catalogReview(track) {
    const changes = (track.differences || []).map(([label, before, after]) =>
      '<div><dt>' + esc(label) + '</dt><dd>' + esc(before || 'Empty') + ' → ' + esc(after || 'Empty') + '</dd></div>').join('');
    const impact = track.affected_tracks || [];
    const blocked = track.mapping_block ? '<p class="hint vp3-missing">' + esc(track.mapping_block) + '</p>' : '';
    const primary = (track.placements && !outgoing.review && (!track.published || refreshable(track))) ?
      '<div class="vp3-cover-tools"><label>Primary VP3 release <select style="max-width:100%" data-vp3-primary="' +
      esc(track.track_id) + '" aria-label="' + esc('Primary release for ' + track.title) + '"><option value="">Choose a release</option>' +
      track.placements.map(p => '<option value="' + esc(p.id) + '"' + (p.id === track.primary ? ' selected' : '') + '>' +
        esc([p.title, p.date, p.number && 'Track ' + p.number, p.id].filter(Boolean).join(' · ')) + '</option>').join('') +
      '</select></label></div>' : '';
    return primary + blocked + (impact.length ? '<p class="hint">This album cover also applies to unselected songs. ' +
      'Inheriting tracks include ' + esc(impact.join(', ')) + '.</p>' : '') +
      (changes ? '<details' + (outgoing.review ? ' open' : '') + '><summary>Compare VP3 with Stoneward</summary>' +
        '<dl class="vp3-credits">' + changes + '</dl></details>' : '');
  }
  function publishSong(track) {
    const details = [track.artist, effectiveTitle(track), trackPosition(track), track.isrc && 'ISRC ' + track.isrc].filter(Boolean);
    const audio = [track.hosted ? 'Hosted on VP3' : String(track.extension || '').toUpperCase(),
      !track.hosted && track.size && (Number(track.size) / 1048576).toFixed(1) + ' MB', duration(Math.round(track.duration))];
    const status = track.published?.status || (track.hosted ? 'unavailable' : '');
    const input = '<input type="checkbox" data-vp3-song="' + esc(track.track_id) + '" aria-label="' +
      esc(track.title) + '"' + (outgoing.ids.has(track.track_id) ? ' checked' : '') + '>';
    const creditLabels = { description:'Description', genres:'Genres', words_by:'Words', music_by:'Music', performing_artist:'Performer', publisher:'Publisher',
      label:'Label', language:'Language', composition_copyright:'Composition', master_copyright:'Master',
      explicit:'Explicit content', release_date:'Release date', iswc:'ISWC', work_title:'Work title', recording_version:'Recording version' };
    const credits = !outgoing.review ? '' : Object.entries(creditLabels).map(([key, label]) => {
      const value = key === 'genres' ? track.genres?.join(', ') : key === 'description' ? track.description : track.metadata?.[key];
      return value == null || value === '' ? '' : '<div><dt>' + label + '</dt><dd>' + esc(value) + '</dd></div>';
    }).join('');
    const native = { native_changed:'Song edited in VP3 · review there', album_changed:'Album edited in VP3 · review there',
      attached:'Linked recording · read-only', shared_album:'Linked album · read-only', legacy:'Legacy publication · review mapping' };
    const stateLabel = native[track.published?.metadata_state];
    const result = stateLabel ? 'Published · ' + stateLabel : status === 'published' ? 'Published · VP3 #' + track.published.catalog_track_id :
      status === 'changed' ? (refreshable(track) ? 'Changes to sync · VP3 #' + track.published.catalog_track_id :
        'Recording changed · Review in VP3') : 'Unavailable · Review in VP3';
    const tag = !outgoing.review && selectable(track) ? 'label' : 'div';
    const art = supportsArt() ? artworkLabel(track) : '';
    let controls = '';
    if (art && !outgoing.review && (!status || refreshable(track))) {
      controls = artButton(track,'song',track.artwork_source === 'song' ? 'Change song image' : 'Upload song image');
      if (track.album?.artwork && (track.artwork_source === 'song' || track.mapping_block || track.published?.artwork_source === 'song')) controls += artButton(track,'inherit','Use album cover');
    }
    return '<article class="vp3-outgoing"><' + tag + ' class="vp3-song-face">' + (tag === 'label' ? input : '') +
      (art ? songCover(track) : '') +
      '<div class="vp3-track-text"><strong>' + esc(track.title) + '</strong><span>' + esc(details.join(' · ')) +
      '</span><small>' + esc(audio.filter(Boolean).join(' · ')) + '</small>' +
      (needsFullCopyCheck(track) ? '<span class="vp3-publication vp3-check-copy">Confirm full recording</span>' : '') +
      (status ? '<span class="vp3-publication ' + (status === 'published' ? 'published' : '') + '">' +
        esc(result + (track.published?.album_id ? ' · Album #' + track.published.album_id : '')) + '</span>' : '') +
      '</div></' + tag + '>' +
      (art ? '<div class="vp3-cover-tools"><span class="' + (art === 'No cover' ? 'vp3-missing' : '') + '">' + art + '</span>' + controls + '</div>' : '') +
      (outgoing.review && track.art_action ? '<p class="hint">' + esc(({keep:'Keep current artwork', replace:'Replace song image',
        inherit:'Inherit album cover', unavailable:'Artwork unavailable'})[track.art_action] || '') + '</p>' : '') +
      catalogReview(track) + (credits ? '<dl class="vp3-credits">' + credits + '</dl>' : '') + '</article>';
  }
  function songList(tracks) {
    return '<div class="vp3-outgoing-list">' + tracks.map(publishSong).join('') + '</div>';
  }
  function releaseList(songs, groups) {
    const solo = songs.filter(t => !t.album?.source_key);
    let body = '';
    for (const tracks of groups.values()) {
      const first = tracks.find(t => !t.published || refreshable(t));
      const cover = first?.album.artwork;
      const controls = !outgoing.review && first ?
        '<div class="vp3-release-actions">' +
          artButton(first,'album',cover ? 'Change album cover' : 'Upload album cover') +
          (tracks.some(selectable) ? '<button type="button" class="secondary" data-pick-album>Select album</button>' : '') +
        '</div>' : '';
      body += '<section class="vp3-album"><div class="vp3-album-heading">' + albumInfo(tracks,false) +
        controls + '</div>' + songList(tracks) + '</section>';
    }
    if (solo.length) body += outgoing.review ? '<h3>Standalone songs</h3>' + songList(solo) :
      '<p class="hint">' + songCount(solo.length) + ' without an album. Open Songs to choose individual recordings.</p>';
    return body;
  }
  async function saveArt(button,file) {
    if (state.busy || !outgoing || outgoing.review || !supportsArt()) return;
    const batch = outgoing, epoch = state.epoch;
    const track = batch.data.tracks.find(t => t.track_id === button.dataset.artTrack);
    if (!track) return;
    const target = button.dataset.artTarget;
    const primary = target === 'primary';
    const data = new FormData();
    data.set('action','set_artwork');
    data.set('expected_revision',String(state.connection.revision));
    data.set('track_id',track.track_id);
    data.set('revision',track.revision);
    data.set('target',target === 'album' ? 'album' : 'song');
    if (primary) { if (!button.value) return; }
    else if (target === 'inherit') data.set('use_album','1');
    else if (file) data.set('artwork',file);
    else return;
    const status = document.createElement('div');
    status.className = 'vp3-art-status';
    status.setAttribute('role','status');
    button.parentElement.querySelector('.vp3-art-status')?.remove();
    button.parentElement.append(status);
    status.textContent = primary ? 'Saving primary release…' : 'Saving artwork…';
    state.busy = true;
    const enabled = canvas.querySelectorAll('.vp3-music button:enabled,.vp3-music input:enabled,.vp3-music select:enabled,#vp3BackCatalog');
    enabled.forEach(el => { el.disabled = true; });
    try {
      if (file && (!file.size || file.size > 8*1024*1024 || (file.type && !['image/jpeg','image/png','image/webp'].includes(file.type))))
        throw new Error('Choose a JPEG, PNG or WebP image up to 8 MiB.');
      if (primary) await api('vp3-music.php', {action:'set_primary', expected_revision:state.connection.revision,
        track_id:track.track_id, revision:track.revision, release_id:button.value});
      else await ctx.uploadApi('vp3-music.php',data);
      if (!active(epoch) || batch !== outgoing) return;
      // A new album cover can change every inheriting track revision.
      status.textContent = primary ? 'Checking release…' : 'Checking artwork…';
      const fresh = await fetchInventory();
      if (!active(epoch) || batch !== outgoing) return;
      if (previews.retryAt<=Date.now()) { previews.paused=''; previews.failed.clear(); }
      batch.data = fresh;
      batch.ids = new Set(fresh.tracks.filter(t => batch.ids.has(t.track_id) && selectable(t)).map(t => t.track_id));
      state.busy = false;
      paint();
      const match = Array.from(canvas.querySelectorAll('[data-art-track]')).find(b =>
        b.dataset.artTrack === track.track_id && b.dataset.artTarget === (target === 'inherit' ? 'song' : target));
      if (match) {
        status.textContent = !batch.updating && track.published ? 'Saved. Use Update published to sync this change.' : 'Saved for the next sync.';
        match.parentElement.append(status);
        match.focus({preventScroll:true});
      }
    } catch (error) {
      if (!active(epoch) || batch !== outgoing) return;
      if (primary) button.value = track.primary || '';
      status.textContent = error.message || 'Refresh songs to check the catalog.';
      status.setAttribute('role','alert');
      enabled.forEach(el => { el.disabled = false; });
      state.busy = false;
      button.focus({preventScroll:true});
    }
  }
  function bindArtwork() {
    const picker = $('#vp3ArtPicker');
    if (!picker) return;
    canvas.querySelectorAll('[data-vp3-primary]').forEach(select => {
      select.dataset.artTrack = select.dataset.vp3Primary;
      select.onchange = () => {
        if (!select.value) { select.value = outgoing.data.tracks.find(t=>t.track_id===select.dataset.artTrack)?.primary || ''; return; }
        select.dataset.artTarget = 'primary';
        void saveArt(select);
      };
    });
    canvas.querySelectorAll('button[data-art-target]').forEach(button => {
      button.onclick = () => {
        if (button.dataset.artTarget === 'inherit') return void saveArt(button);
        picker.value = '';
        picker.onchange = () => void saveArt(button,picker.files[0]);
        picker.click();
      };
    });
  }
  const validTime = value => Number.isSafeInteger(value) && value > 0 && Number.isFinite(new Date(value).getTime());
  function hostedTitle(row) {
    const track = outgoing.data.tracks.find(t => t.track_id === row.track_id);
    if (!track || !supportsArt()) return '<span>' + esc(row.title) + '</span>';
    return '<div class="vp3-host-song">' + songCover(track) +
      '<div class="vp3-track-text"><strong>' + esc(row.title) + '</strong><span>' +
      esc([track.artist,effectiveTitle(track),trackPosition(track)].filter(Boolean).join(' · ')) + '</span></div></div>';
  }
  const repairHost = row => row.status==='pending'||row.status==='needs_verification';
  const currentHost = row => row.hosted&&(!row.status||row.status==='current');
  function hostingStatus(row) {
    if (row.error) return row.error;
    if (row.status==='pending') return 'Verification interrupted · review and resume';
    if (row.status==='needs_verification') return 'Needs re-verification · use the existing VP3 copy';
    if (row.status==='not_selected') return 'Removed from site playback · review in Import from VP3';
    if (row.status==='different_site') return 'Different site or workspace · reconnect to the original';
    if (row.status==='mismatch') return 'Recording changed · review the link';
    if (!row.available) return 'Unavailable · check connection';
    if (currentHost(row)) return 'VP3 only'+(validTime(row.verified_ms)?' · verified '+new Date(row.verified_ms).toLocaleString():'');
    return 'Linked · ready to verify';
  }
  function hostingPanel(rows) {
    if (!rows?.length) return '';
    const verified=rows.filter(currentHost).length;
    const unavailable=rows.filter(row=>!row.available).length;
    const repairs=rows.filter(repairHost).length;
    const available=rows.filter(row=>!currentHost(row)&&row.available);
    return '<section class="vp3-hosting" aria-labelledby="vp3HostTitle"><h3 id="vp3HostTitle">Streaming host</h3>'+
      '<p>'+verified+' of '+rows.length+' linked songs verified for VP3 only. '+
      (unavailable?unavailable+' unavailable. Check the connection. ':'')+
      (repairs?repairs+' need verification. Review the existing VP3 copies here without uploading audio again. ':'')+
      (available.length?'Choose songs to verify. ':'')+'Stoneward keeps your originals and sales settings.</p>'+
      (available.length?'<div class="vp3-host-actions"><button type="button" class="secondary" id="vp3HostAll">Select all eligible</button>'+
      '<button type="button" class="primary" id="vp3HostSwitch" disabled>Use VP3 for streaming</button></div>':'')+
      '<p role="status" id="vp3HostReport">'+esc(outgoing.hostReport||'')+'</p>'+
      '<div class="vp3-host-list" tabindex="0" role="group" aria-labelledby="vp3HostTitle">'+
      rows.map((row,i)=>'<label class="vp3-host-row"><input type="checkbox" data-host-row="'+i+'" '+
        (currentHost(row)||!row.available?'disabled ':'')+(currentHost(row)?'checked':'')+'>'+hostedTitle(row)+'<small>'+
        esc(hostingStatus(row))+'</small></label>').join('')+'</div></section>';
  }

  const hostKey = row=>JSON.stringify([row.track_id,row.recording_id,row.review]);
  const songFailures = new Set(['hosting_not_linked','shared_audio','recording_changed','recording_unavailable',
    'hosted_unavailable','preview_unavailable','song_unavailable','invalid_audio']);
  function onHold(batch) {
    const wait=Math.ceil((batch.retryAt-Date.now())/1000);
    if (!(wait>0)) return false;
    const note='Wait '+wait+' seconds before checking VP3 again.';
    if ($('#vp3HostReport')) $('#vp3HostReport').textContent=note;
    $('#vp3MusicStatus').textContent=note;
    return true;
  }
  function pauseTransfer(batch,error) {
    const delay=Number(error.retryAfter||error.payload?.provider?.retry_after)||(error.status===429?60:0);
    if (delay>0) batch.retryAt=Date.now()+delay*1000;
  }
  function bindHosting() {
    const submit=$('#vp3HostSwitch'), all=$('#vp3HostAll');
    if (!submit||!all) return;
    const choices=Array.from(canvas.querySelectorAll('[data-host-row]:not([disabled])'));
    const selected=()=>choices.filter(box=>box.checked);
    const original=outgoing.data.hosting;
    const rowFor=box=>original[Number(box.dataset.hostRow)];
    const update=()=>{
      const n=selected().length;
      outgoing.retryHosting=new Set(selected().map(box=>hostKey(rowFor(box))));
      submit.disabled=!n; submit.textContent=(n&&selected().every(box=>repairHost(rowFor(box)))?'Re-verify on VP3':'Use VP3 for streaming')+(n?' ('+n+')':'');
      all.textContent=n===choices.length?'Clear selection':'Select all eligible';
    };
    choices.forEach(box=>{
      box.onchange=update;
      box.checked=!!outgoing.retryHosting?.has(hostKey(rowFor(box)));
    });
    update();
    all.onclick=()=>{const value=selected().length!==choices.length;choices.forEach(box=>box.checked=value);update();};
    submit.onclick=async()=>{
      const epoch=state.epoch, batch=outgoing, picked=selected();
      const repair=picked.every(box=>repairHost(rowFor(box)));
      if(state.busy||!picked.length||onHold(batch)||!await confirm({title:repair?'Re-verify '+songCount(picked.length)+' on VP3?':'Stream '+songCount(picked.length)+' only from VP3?',
        description:'Verify the existing copies in VP3 workspace #'+batch.data.workspace_id+'. No audio is uploaded. Streaming pauses until verification finishes. Stoneward keeps the files and never falls back to them.',
        actionLabel:repair?'Re-verify':'Verify and switch'})||!active(epoch)||batch!==outgoing||state.busy)return;
      state.busy=true;
      batch.retryHosting=new Set(picked.map(box=>hostKey(rowFor(box))));
      const controls=canvas.querySelectorAll('.vp3-music button,.vp3-music input,#vp3BackCatalog');
      controls.forEach(el=>{el.disabled=true;});
      let done=0, pending=0, paused='';
      let latest;
      const report=$('#vp3HostReport');
      try{
        if(batch.reconcileHost){
          report.textContent='Checking the previous hosting result…';
          const fresh=await fetchInventory();
          if(!active(epoch)||batch!==outgoing)return;
          if(!Array.isArray(fresh.hosting)||fresh.workspace_id!==batch.data.workspace_id)
            throw new Error('The workspace or hosting list changed. Refresh songs.');
          latest=new Map(fresh.hosting.map(row=>[hostKey(row),row]));
          if(picked.some(box=>{
            const current=latest.get(hostKey(rowFor(box)));
            return current?.available!==true||typeof current.hosted!=='boolean'||(currentHost(current)&&!validTime(current.verified_ms));
          }))throw new Error('A recording or its availability changed. Refresh songs to review the links.');
          batch.reconcileHost=false;
        }
        for(const [n,box] of picked.entries()){
          if(!active(epoch)||batch!==outgoing)return;
          const row=rowFor(box);
          const status=box.closest('label').querySelector('small');
          report.textContent='Checking '+(n+1)+' of '+picked.length+' · '+row.title;
          status.textContent='Verifying audio and guest preview…';status.classList.add('checking');
          const list=box.closest('.vp3-host-list'), label=box.closest('label');
          if(label.offsetTop<list.scrollTop||label.offsetTop+label.offsetHeight>list.scrollTop+list.clientHeight)
            list.scrollTop=label.offsetTop;
          if(!n)report.scrollIntoView({block:'nearest'});
          try{
            const current=latest?.get(hostKey(row));
            const reply=current&&currentHost(current) ? current : await api('vp3-music.php',{action:'activate_hosting',confirmed:true,expected_revision:state.connection.revision,
              track_id:row.track_id,recording_id:row.recording_id,review:row.review});
            if(!active(epoch)||batch!==outgoing)return;
            if(reply.hosted!==true||reply.recording_id!==row.recording_id||!validTime(reply.verified_ms))
              throw new Error('Refresh to confirm hosting.');
            done++;batch.retryHosting.delete(hostKey(row));
            if(reply.activity_pending)pending++;
            row.hosted=true;row.status='current';row.error='';row.verified_ms=reply.verified_ms;
            const song=batch.data.tracks.find(t=>t.track_id===row.track_id);
            if(song && refreshable(song))song.hosted=true;
            else batch.data.tracks=batch.data.tracks.filter(t=>t.track_id!==row.track_id);
            batch.ids.delete(row.track_id);batch.recent.delete(row.recording_id);
            state.needsReload=true;status.textContent='Streaming from VP3';
            if(reply.pause)throw Object.assign(new Error(reply.pause.message),{status:reply.pause.status,payload:reply.pause});
          }catch(error){
            // Resume only after an explicit confirmation and a successful status read.
            // Timeouts, invalid receipts and unrecognized errors can mean the write landed.
            if(![404,409,422].includes(error.status)||!songFailures.has(error.payload?.code))throw error;
            row.error=error.message||'Check this recording before retrying.';status.textContent=row.error;
          }
          finally{status.classList.remove('checking');}
        }
        if(done && active(epoch)){
          try{const catalog=await api('catalog.php');if(active(epoch))ctx.app.catalog=catalog.catalog||[];}catch(_){}
        }
      }catch(error){
        batch.reconcileHost=true;
        pauseTransfer(batch,error);
        paused=' Paused. '+(error.message||'The last result is unknown.')+' Confirm again to check current hosting before continuing.';
      }finally{
        if(active(epoch)&&batch===outgoing){
          batch.hostReport=done+' of '+picked.length+(repair?' re-verified on VP3.':' switched to VP3.')+(paused||(done<picked.length?' Review the remaining songs and retry.':''))+
            (pending?' Chat updates are pending.':'');
          state.busy=false;paint();
          const firstRetry=$('[data-host-row]:checked:not([disabled])');
          if(firstRetry)firstRetry.closest('.vp3-host-list').scrollTop=firstRetry.closest('label').offsetTop;
          $('#vp3HostReport')?.scrollIntoView({block:'nearest'});
        }
      }
    };
  }

  function publishPanel() {
    if (state.pending || state.showConnection || !state.connection.configured) return '';
    if (state.connection.state !== 'ready') return '<p class="notice">Verify and check this connection before publishing songs.</p>';
    const data = outgoing?.data;
    const refresh = '<button type="button" id="vp3PublishRefresh" class="secondary">Refresh songs</button>';
    if (!data) return state.busy ? '<p role="status">Checking publishing access…</p>' : refresh;
    const workspace = 'VP3 workspace #' + Number(data.workspace_id);
    const settings = destination(data.site_url, 'Sites &amp; streaming');
    if (!data.enabled) return '<section class="panel vp3-outbound"><div class="panel-title"><h2>Enable publishing in VP3</h2>' + refresh +
      '</div><p>In ' + workspace + ', open Sites &amp; streaming → Site settings for <strong>' + esc(state.connection.origin) +
      '</strong>. Allow song publishing there, then refresh songs here.</p>' + settings + hostingPanel(data.hosting) + '</section>';
    const { ids, review, progress, report, updating, view } = outgoing;
    if (progress) return uploadPanel(progress);
    const songs = review ? data.tracks.filter(track => selectable(track) && ids.has(track.track_id)) :
      updating ? data.tracks.filter(refreshable) : data.tracks;
    const groups = albumsOf(songs,false);
    const updateCount = data.tracks.filter(refreshable).length;
    const mapped = supportsArt();
    const missing = mapped ? songs.filter(t => !coverUrl(t.artwork,false)).length : 0;
    const controls = !review && updateCount ?
      '<div class="vp3-sync-mode" role="group" aria-label="Catalog action">' +
      '<button type="button" id="vp3NewMode" aria-pressed="' + !updating + '">Publish new</button>' +
      '<button type="button" id="vp3UpdateMode" aria-pressed="' + updating + '">Update published (' + updateCount + ')</button></div>' : '';
    const excluded = review || updating ? [] : data.excluded || [];
    const result = review ? '' : (report ? '<p role="status" class="vp3-transfer-result ' + (report.stopped ? 'stopped' : 'complete') +
      '"><strong>' + (report.updating ? (report.stopped ? 'Update stopped' : 'Update complete') : (report.stopped ? 'Upload stopped' : 'Upload complete')) + '</strong> · ' + esc(report.message) + '</p>' : '') +
      (outgoing.recent.size ? '<div class="vp3-playback-next"><p>To use the ' + songCount(outgoing.recent.size) +
        ' confirmed on VP3 for site playback, choose <strong>Review for site playback</strong>, then <strong>Import selected songs</strong>. ' +
        'For exclusive VP3 hosting, return here and choose <strong>Use VP3 for streaming</strong>. Stoneward keeps your original recordings, song IDs and store settings.</p>' +
        '<button type="button" id="vp3UsePublished" class="primary">Review for site playback</button></div>' : '');
    const links = '<div class="vp3-destinations">' + destination(data.catalog_url, 'VP3 catalog') +
      destination(data.analytics_url, 'Listening analytics') + destination(data.earnings_url, 'Earnings') +
      destination(data.ads_url, 'Ad partnerships') + settings + '</div>';
    const back = '<button class="secondary" type="button" id="vp3PublishBack">Keep choosing</button>';
    const summary = updating ? '<p>Update album details, song credits and artwork in ' + workspace + '. Audio and streaming settings stay unchanged.</p>' : review ? '<p>Publish ' + songCount(songs.length) + ' with full audio and credits publicly to <strong>' + esc(providerBase()) +
      '</strong> in ' + workspace + '. Stoneward keeps its original recordings, playback and store settings.</p>' :
      '<p>Publish to ' + workspace + ' for public streaming. Stoneward keeps your originals.</p>';
    const pick = '<label class="field">Find songs<input type="search" id="vp3PublishSearch" placeholder="Title, artist, release or ISRC" value="' + esc(outgoing.query) + '"></label>' +
      (songs.some(selectable) ? '<div class="vp3-selection-summary"><div aria-live="polite"><strong id="vp3PublishCount">' + ids.size + ' selected</strong>' +
        '<span id="vp3PublishHidden"></span></div><button type="button" id="vp3PublishAll" class="secondary">Select all</button>' +
        '<button type="button" id="vp3PublishClear" class="secondary">Clear selection</button>' +
        '<button type="button" id="vp3PublishReview" class="primary">Review selection</button></div>' : '');
    const authorize = '<div class="vp3-authorize">' +
      (songs.some(needsFullCopyCheck) ? '<label><input type="checkbox" id="vp3PublishFullCopy">' +
        '<span>I checked that every recording marked “Confirm full recording” includes the complete song.</span></label>' : '') +
      (songs.some(t => t.rights_review) ? '<p>Composition or master ownership records are incomplete for ' +
        songs.filter(t => t.rights_review).map(t => esc(t.title)).join(', ') + '. Confirm permission before publishing. Automatic sync skips these songs.</p>' : '') +
      '<label><input type="checkbox" id="vp3PublishRights">' +
      '<span>I have permission to ' + (updating ? 'update the selected credits and artwork' : 'publish the selected recordings, credits and artwork') + ' publicly on VP3.</span></label>' +
      '<p>Ad partnerships and royalty payments require separate arrangements.</p>' +
      '<button class="primary" id="vp3PublishConfirm" type="button" disabled>' + (updating ? 'Update ' : 'Publish ') + songCount(songs.length) + '</button></div>';
    return '<section id="vp3PublishPane" class="panel vp3-outbound"><div class="panel-title"><h2 tabindex="-1" id="vp3PublishHeading">' +
      (review ? (updating ? 'Review updates' : 'Review songs') : 'Stoneward catalog') + '</h2>' + (review ? back : refresh) + '</div>' + result + summary +
      (review ? '' : links + controls + (data.hosting?.length ?
        '<button class="vp3-art-action" type="button" id="vp3JumpHost">Streaming host · ' + data.hosting.length + ' linked</button>' : '')) +
      (review || updating || (!songs.length && !excluded.length && data.hosting?.length) ? '' : publishInventory(songs,excluded)) +
      (data.catalog_sync === 0 ? '<p class="vp3-art-warning">This VP3 installation accepts songs only. Update VP3 and run Database Upgrade to send albums and artwork.</p>' : '') +
      (review && missing ? '<p class="vp3-art-warning" role="status">' + songCount(missing) +
        ' without a cover. Go back to add a song image or album cover, or continue without artwork.</p>' : '') +
      (!review && mapped && songs.length ? catalogTabs(view,songs.length,groups.size) +
        '<p class="vp3-art-guide">Songs use the album cover unless you upload a song image. JPEG, PNG or WebP up to 8 MiB.</p>' +
        '<input type="file" id="vp3ArtPicker" accept="image/jpeg,image/png,image/webp" hidden>' : '') +
      (!review && (songs.length || excluded.length) ? '<div class="vp3-outgoing-tools">' + pick + '</div>' : '') +
      (review ? (mapped && groups.size ? releaseList(songs,groups) : songList(songs)) : mapped && songs.length ?
        tabPanel(view, view === 'albums' ? releaseList(songs,groups) : songList(songs)) : songList(songs)) +
      excludedSongs(excluded) + '<p id="vp3PublishNoMatch" role="status" hidden>No songs match your search.</p>' +
      (review ? authorize : hostingPanel(data.hosting)) + '</section>';
  }
  function publishFocus() {
    const heading = $('#vp3PublishHeading');
    heading?.focus({ preventScroll:true });
    $('.vp3-modes')?.scrollIntoView({block:'start'});
  }
  async function fetchInventory() {
    const data = await api('vp3-music.php', {action:'publish_catalog',expected_revision:state.connection.revision});
    if (!Array.isArray(data.tracks) || !Array.isArray(data.excluded ?? []) || typeof data.enabled !== 'boolean')
      throw new Error('Check the VP3 publishing service.');
    return data;
  }
  async function loadPublish() {
    if (!state.publishing || state.busy || state.pending || state.retry || state.connection.state !== 'ready') return;
    const epoch = state.epoch;
    if (outgoing && onHold(outgoing)) return;
    const previous = outgoing?.recent;
    const saved = outgoing;
    state.busy = true; state.error = ''; state.notice = ''; outgoing = null; paint();
    try {
      const data = await fetchInventory();
      if (!active(epoch)) return;
      // Keep only this session's acknowledgements that VP3 still reports as published.
      const recent = new Map();
      if (previous) data.tracks.forEach(track => {
        if (track.published?.status === 'published' && previous.has(track.published.recording_id))
          recent.set(track.published.recording_id, track.title);
      });
      outgoing = { data, ids:new Set(), recent, view:'songs', updating:!data.tracks.some(t => !t.published && !t.hosted) && data.tracks.some(refreshable), review:false, report:'', progress:null, query:'' };
      const review=data.manual_batch;
      if(review?.remaining?.length || review?.changed || review?.activity_pending) {
        outgoing.batch=review;
        outgoing.updating=review.updating;
        outgoing.ids=new Set(review.remaining.map(item=>item.track_id));
        outgoing.report={updating:review.updating,stopped:true,message:review.confirmed+' of '+review.count+
          ' confirmed by VP3. '+review.remaining.length+' remaining. '+(review.changed?review.changed+' changed or unavailable. ':'')+
          (review.activity_pending?'Playlist or Chat confirmation is pending. Refresh songs to retry without uploading again.':'Review the selection before continuing.')};
      } else if(!saved && data.revisit?.ids?.length) {
        const prior = new Set(data.revisit.ids);
        outgoing.updating = !!data.revisit.updating;
        outgoing.ids = new Set(data.tracks.filter(t => prior.has(t.track_id) && selectable(t)).map(t => t.track_id));
        if(outgoing.ids.size) outgoing.report={updating:outgoing.updating,stopped:true,
          message:'Reconnected to the same site. Review the current songs, albums and artwork before confirming a new transfer.'};
      } else if(saved && data.workspace_id===saved.data.workspace_id) {
        outgoing.retryHosting=saved.retryHosting;
        outgoing.ids=new Set(data.tracks.filter(t=>saved.ids.has(t.track_id)&&selectable(t)).map(t=>t.track_id));
      }
    } catch (error) {
      if (active(epoch)) {
        if(saved) { outgoing=saved; pauseTransfer(saved,error); }
        state.error = error.message || 'Could not load songs for publishing.';
      }
    } finally {
      if (active(epoch)) { state.busy = false; paint(); }
    }
  }
  async function publishSelected() {
    if (state.busy || !outgoing?.review || onHold(outgoing) || !outgoing.data.enabled || !$('#vp3PublishRights')?.checked) return;
    const epoch = state.epoch;
    const {data, ids} = outgoing;
    const selected = data.tracks.filter(t => selectable(t) && ids.has(t.track_id));
    const tracks = supportsArt() ? [...albumsOf(selected,false).values()].flat().concat(selected.filter(t => !t.album?.source_key)) : selected;
    if (!tracks.length || (tracks.some(needsFullCopyCheck) && !$('#vp3PublishFullCopy')?.checked)) return;
    const savedBatch=outgoing.batch;
    const resume=savedBatch && savedBatch.updating===outgoing.updating && savedBatch.remaining.length===tracks.length &&
      savedBatch.remaining.every((item,i)=>item.track_id===tracks[i].track_id);
    const batch=resume ? savedBatch : {id:uuid(),count:tracks.length,updating:outgoing.updating,
      remaining:tracks.map((track,i)=>({track_id:track.track_id,position:i+1}))};
    outgoing.batch=batch;
    const progress = outgoing.progress = {done:0, total:tracks.length, tracks, updating:outgoing.updating};
    state.busy = true; state.error = ''; outgoing.report = '';
    // One request per recording. Acknowledged songs drop out of every retry.
    try {
      announceUpload(progress,'start');
      paint();
      publishFocus();
      for (const track of tracks) {
        showUpload(progress, track);
        const reply = await api('vp3-music.php', { action:progress.updating ? 'refresh_mapping' : 'publish', expected_revision:state.connection.revision,
          track_id:track.track_id, revision:track.revision, confirmed:true,
          batch:{id:batch.id,workspace:data.workspace_id,count:batch.count,position:batch.remaining[0].position,
            ...(batch.remaining[0].position===1 && batch.count===tracks.length ? {manifest:tracks.map(t=>[t.track_id,t.revision])} : {})},
          ...(progress.updating ? {mapping_review:track.mapping_review} : {}),
          ...(needsFullCopyCheck(track) ? {full_copy_confirmed:true} : {}) });
        if (reply.published?.status !== 'published' || (progress.updating &&
            reply.published.recording_id !== track.published.recording_id)) throw new Error('Refresh songs to check the publication in VP3.');
        batch.remaining.shift();
        progress.done++;
        if (!active(epoch)) return;
        track.published = reply.published;
        if (reply.mapping_review) {
          track.mapping_review = reply.mapping_review;
          track.can_refresh = reply.can_refresh !== false;
        }
        if (!progress.updating) outgoing.recent.set(track.published.recording_id, track.title);
        if (state.loaded) { state.needsReload = true; state.review = false; }
        ids.delete(track.track_id);
      }
    } catch (error) {
      if (active(epoch)) {
        pauseTransfer(outgoing,error);
        state.error = tracks[progress.done].title + ' · ' + (error.message || 'Check the VP3 result before retrying.');
      }
    } finally {
      if (active(epoch)) {
        announceUpload(progress,'end');
        state.busy = false; outgoing.progress = null; outgoing.review = false; outgoing.query = '';
        outgoing.report = {updating:progress.updating,stopped:progress.done < progress.total,
          message:progress.done + ' of ' + progress.total + ' confirmed on VP3.' +
            (ids.size ? ' Review the remaining selection to retry, or refresh for current status.' : '')};
        paint(); publishFocus();
      }
    }
  }
  function bindPublish(bind) {
    bindHosting();
    bindArtwork();
    function mode(updating) {
      if (state.busy || outgoing.updating === updating) return;
      const saved = outgoing.ids;
      outgoing.updating = updating;
      outgoing.ids = new Set(outgoing.data.tracks.filter(t => outgoing.otherIds?.has(t.track_id) && selectable(t)).map(t => t.track_id));
      outgoing.otherIds = saved;
      outgoing.report = '';
      state.error = '';
      paint();
    }
    bind('#vp3NewMode',() => mode(false));
    bind('#vp3UpdateMode',() => mode(true));
    bind('#vp3PublishRefresh', loadPublish);
    bind('#vp3JumpHost', () => $('#vp3HostTitle')?.scrollIntoView({block:'start'}));
    bind('#vp3UsePublished', async () => {
      if (state.busy || !outgoing?.recent.size) return;
      const batch = outgoing, epoch = state.epoch;
      if (JSON.stringify(selectedIds()) !== JSON.stringify(Array.from(state.savedSelection).sort()) &&
          !await confirm({title:'Reload the VP3 selection?', description:'Start from your saved site selection and add these songs. Unsaved selection edits will be lost.',actionLabel:'Review playback'})) return;
      if (!active(epoch) || batch !== outgoing) return;
      state.publishing = false;
      state.query = '';
      await loadCatalog(0, true);
      if (!active(epoch) || batch !== outgoing || state.error || !state.loaded || state.needsReload || state.pending) return;
      const ids = new Set([...state.savedSelection,...batch.recent.keys()]);
      if (ids.size > 500) {
        state.error = 'Choose up to 500 songs for this site. Remove other selections first.';
        paint(); return;
      }
      state.selected = ids;
      state.review = true;
      paint();
      const heading = $('#vp3ReviewTitle');
      if (heading) {
        const names = document.createElement('p');
        names.textContent = 'Published songs included in this selection · ' + [...batch.recent.values()].join(', ');
        heading.after(names);
        heading.focus({preventScroll:true});
        heading.scrollIntoView({block:'center'});
      }
    });
    bind('#vp3PublishReview', () => {
      if (!outgoing.ids.size || onHold(outgoing)) return;
      outgoing.review = true; outgoing.report = ''; state.error = ''; paint(); publishFocus();
    });
    bind('#vp3PublishBack', () => { outgoing.review = false; paint(); publishFocus(); });
    bind('#vp3PublishConfirm', publishSelected);
    const rights = $('#vp3PublishRights'), full = $('#vp3PublishFullCopy'), search = $('#vp3PublishSearch');
    const consent = () => { $('#vp3PublishConfirm').disabled = !rights.checked || (full && !full.checked); };
    if (rights) rights.onchange = consent;
    if (full) full.onchange = consent;
    if (!search) return;
    const rows = Array.from(canvas.querySelectorAll('.vp3-outgoing,.vp3-excluded-song'));
    const inputs = Array.from(canvas.querySelectorAll('[data-vp3-song]'));
    const excluded = $('.vp3-excluded');
    const releases = Array.from(canvas.querySelectorAll('#vp3TabPanel .vp3-album'));
    const visible = input => !input.closest('.vp3-outgoing').hidden;
    function updateSelection() {
      for (const release of releases) {
        const toggle = release.querySelector('[data-pick-album]');
        if (!toggle) continue;
        const choices = [...release.querySelectorAll('[data-vp3-song]')].filter(visible);
        const selected = choices.filter(box => box.checked).length;
        toggle.disabled = choices.length === 0;
        toggle.textContent = (search.value.trim() ? (selected === choices.length ? 'Clear matches' : 'Select matches') :
          (selected === choices.length ? 'Clear album' : 'Select album')) + ' · ' + selected + '/' + choices.length;
      }
      if (!$('#vp3PublishCount')) return;
      const selected = outgoing.ids.size;
      const matches = inputs.filter(visible);
      const hidden = selected - matches.filter(input => input.checked).length;
      $('#vp3PublishCount').textContent = selected + ' selected';
      $('#vp3PublishHidden').textContent = hidden ? hidden + (outgoing.view === 'albums' ? ' outside view' : ' outside search') : '';
      $('#vp3PublishAll').textContent = search.value.trim() ? 'Select all matching' : 'Select all';
      $('#vp3PublishAll').disabled = matches.every(input => input.checked);
      $('#vp3PublishClear').disabled = $('#vp3PublishReview').disabled = !selected;
    }
    function filterSongs() {
      outgoing.query = search.value;
      const query = search.value.trim().toLowerCase();
      rows.forEach(row => {
        const content = row.querySelector('.vp3-song-face') || row;
        row.hidden = !content.textContent.toLowerCase().includes(query);
      });
      releases.forEach(release => {
        if (query && release.querySelector('.vp3-release-info').textContent.toLowerCase().includes(query))
          release.querySelectorAll('.vp3-outgoing').forEach(row => row.hidden = false);
        release.hidden = !release.querySelector('.vp3-outgoing:not([hidden])');
      });
      $('#vp3PublishNoMatch').hidden = !query || rows.some(row => !row.hidden);
      if (excluded) excluded.hidden = !excluded.querySelector('li:not([hidden])');
      updateSelection();
    }
    releases.forEach(release => {
      const toggle = release.querySelector('[data-pick-album]');
      if (!toggle) return;
      toggle.onclick = () => {
        const choices = [...release.querySelectorAll('[data-vp3-song]')].filter(visible);
        const clear = choices.every(box => box.checked);
        choices.forEach(box => {
          box.checked = !clear;
          if (clear) outgoing.ids.delete(box.dataset.vp3Song);
          else outgoing.ids.add(box.dataset.vp3Song);
        });
        updateSelection();
      };
    });
    search.oninput = filterSongs;
    bind('#vp3ShowExcluded', () => {
      search.value = '';
      filterSongs();
      const heading = $('#vp3ExcludedHeading');
      heading.focus({ preventScroll:true });
      heading.scrollIntoView({ block:'start' });
    });
    bind('#vp3PublishAll', () => {
      inputs.filter(visible).forEach(input => {
        input.checked = true;
        outgoing.ids.add(input.dataset.vp3Song);
      });
      updateSelection();
    });
    bind('#vp3PublishClear', () => {
      inputs.forEach(input => { input.checked = false; });
      outgoing.ids.clear();
      updateSelection();
    });
    inputs.forEach(input => {
      input.onchange = () => {
        if (input.checked) outgoing.ids.add(input.dataset.vp3Song);
        else outgoing.ids.delete(input.dataset.vp3Song);
        updateSelection();
      };
    });
    filterSongs();
  }
  function paint() {
    if (ctx.app.view !== 'vp3-music') return;
    const mode = '<div class="vp3-modes" role="group" aria-label="Music transfer direction">' +
      '<button type="button" id="vp3ImportMode" aria-pressed="' + !state.publishing + '">Import from VP3</button>' +
      '<button type="button" id="vp3PublishMode" aria-pressed="' + state.publishing + '">Publish to VP3</button></div>';
    const connected = state.connection.state === 'ready' && !state.showConnection;
    canvas.innerHTML = head('CONNECTED MUSIC', 'VP3 Music',
      state.publishing ? 'Choose which Stoneward recordings to release on VP3.' :
        'Choose your catalog here. VP3 hosts the audio and receives playback reports.',
      '<button class="secondary" id="vp3BackCatalog" type="button">Back to Catalog</button>') +
      '<div class="vp3-music" aria-busy="' + (state.busy && !outgoing?.progress) + '">' + mode + messages() +
      '<div id="vp3CoverStatus" role="status" hidden><span></span> <button type="button" class="secondary" id="vp3RetryCovers">Retry previews</button></div>' +
      (state.publishing && connected ? '' : connectionPanel()) + recoveryPanel() +
      (state.publishing ? publishPanel() : catalogPanel()) + '</div>';
    $('#vp3BackCatalog').disabled = !!outgoing?.progress;
    $('#vp3BackCatalog').onclick = () => ctx.openView('catalog');
    const bind = (selector, handler) => { const el = $(selector); if (el) el.onclick = handler; };
    bind('#vp3ImportMode', () => {
      if (!state.publishing) return;
      state.publishing = false; state.error = '';
      state.notice = state.needsReload ? 'Reload the VP3 catalog to see the latest recordings.' : '';
      paint(); $('#vp3ImportMode').focus();
    });
    bind('#vp3PublishMode', () => {
      if (state.publishing) return;
      state.publishing = true; state.showConnection = false; state.error = ''; state.notice = ''; paint();
      if (!outgoing) void loadPublish();
      else $('#vp3PublishMode').focus();
    });
    bind('#vp3Settings', () => window.SFVP3Connect?.open());
    bindTabs();
    bindPublish(bind);
    bindPreviews();
    bind('#vp3Check', async () => {
      const epoch = state.epoch;
      await reloadCatalog();
      if (state.publishing && active(epoch) && !state.error) await loadPublish();
    });
    bind('#vp3Reload', reloadCatalog);
    bind('#vp3Replace', () => { state.showConnection = true; state.review = false; paint(); });
    bind('#vp3CancelConnection', () => { state.showConnection = false; paint(); });
    bind('#vp3Disconnect', disconnect);
    bind('#vp3Retry', () => { if (state.retry) void mutate(state.retry.body, state.retry.success); });
    bind('#vp3Resume', () => mutate({ action: 'resume', request_id: state.pending.request_id, expected_revision: state.connection.revision }, 'import'));
    bind('#vp3Discard', discard);
    bind('#vp3LoadMore', () => loadCatalog(state.nextOffset, false));
    bind('#vp3ClearSelection', () => { state.selected.clear(); state.review = false; paint(); });
    bind('#vp3Review', () => {
      state.review = true; state.error = ''; paint();
      $('#vp3ReviewTitle')?.focus({ preventScroll: true });
      $('#vp3ReviewTitle')?.scrollIntoView({ block: 'center', behavior: window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
    });
    bind('#vp3CancelReview', () => { state.review = false; paint(); $('#vp3Review')?.focus(); });
    bind('#vp3Import', () => mutate({
      action: 'import', request_id: uuid(), expected_revision: state.connection.revision,
      expected_selection_revision: state.selectionRevision, catalog_hash: state.catalogHash, recording_ids: selectedIds()
    }, 'import'));
    const form = $('#vp3ConnectForm');
    if (form) form.onsubmit = connect;
    const searchForm = $('#vp3SearchForm');
    if (searchForm) searchForm.onsubmit = (event) => {
      event.preventDefault(); state.query = String(new FormData(searchForm).get('search') || '').trim(); void loadCatalog(0, false);
    };
    canvas.querySelectorAll('[data-vp3-recording]').forEach(input => {
      input.onchange = () => {
        const id = input.dataset.vp3Recording;
        if (input.checked && !state.selected.has(id) && state.selected.size >= 500) {
          input.checked = false; state.error = 'Choose no more than 500 songs for this site.'; paint(); return;
        }
        if (input.checked) state.selected.add(id); else state.selected.delete(id);
        state.review = false; $('#vp3SelectionCount').textContent = state.selected.size + ' selected · ' + (500 - state.selected.size) + ' of 500 remaining';
        canvas.querySelector('.vp3-review')?.remove();
        const group = input.closest('.vp3-album');
        const toggle = group?.querySelector('[data-vp3-album]');
        if (toggle) toggle.textContent = group.querySelector('.vp3-track:not(.is-unavailable) input:not(:checked)') ? 'Select album' : 'Clear album';
      };
    });
    canvas.querySelectorAll('[data-vp3-remove]').forEach(button => {
      button.onclick = () => { state.selected.delete(button.dataset.vp3Remove); state.review = false; paint(); };
    });
    canvas.querySelectorAll('[data-vp3-album]').forEach(button => {
      button.onclick = () => {
        const items = state.items.filter(x => (x.album_id == null ? '__singles' : String(x.album_id)) === button.dataset.vp3Album && isReady(x));
        const next = new Set(state.selected);
        const clear = items.every(t => next.has(t.recording_id));
        items.forEach(t => clear ? next.delete(t.recording_id) : next.add(t.recording_id));
        if (next.size > 500) { state.error = 'This album would exceed the 500-song selection limit.'; paint(); return; }
        state.selected = next; state.review = false; paint();
      };
    });
    if (state.busy) canvas.querySelectorAll('.vp3-music button,.vp3-music input,.vp3-music textarea').forEach(el => { el.disabled = true; });
    else if (state.retry) canvas.querySelectorAll('.vp3-music button,.vp3-music input,.vp3-music textarea').forEach(el => {
      if (el.id !== 'vp3Retry') el.disabled = true;
    });
    else if (state.pending) canvas.querySelectorAll('#vp3PublishMode,#vp3Check,#vp3Replace,#vp3Disconnect,#vp3Reload,#vp3LoadMore,#vp3SearchForm button,#vp3SearchForm input').forEach(el => { el.disabled = true; });
  }
  async function confirm(options) {
    if (window.SFAdminConfirm?.ask) return window.SFAdminConfirm.ask(options);
    return window.confirm(options.title + '\n\n' + options.description);
  }
  async function reloadCatalog() {
    if (JSON.stringify(selectedIds()) !== JSON.stringify(Array.from(state.savedSelection).sort())) {
      if (!await confirm({ title: 'Reload the VP3 selection?', description: 'Unsaved song selections will be replaced with the saved VP3 selection.', actionLabel: 'Reload catalog' })) return;
    }
    state.query = ''; await loadCatalog(0, true);
  }
  async function loadCatalog(offset = 0, resetSelection = false) {
    if (state.busy || state.pending || state.retry) return;
    const epoch = state.epoch;
    const requestQuery = state.query;
    state.busy = true; state.error = ''; state.review = false; paint();
    try {
      const result = await api('vp3-music.php', { action: 'catalog', offset, search: requestQuery });
      if (!active(epoch)) return;
      if (state.loaded && !resetSelection && (result.selection_revision !== state.selectionRevision ||
          result.connection?.revision !== state.connection.revision ||
          result.connection?.installation_id !== state.connection.installation_id || result.connection?.site_id !== state.connection.site_id)) {
        state.needsReload = true;
        throw new Error('The VP3 selection changed. Reload the catalog before importing.');
      }
      updateStatus(result);
      state.query = requestQuery;
      if (!state.loaded || resetSelection) {
        state.selected = new Set(result.recording_ids || []);
        state.savedSelection = new Set(result.recording_ids || []);
      }
      const combined = offset === 0 ? [] : state.items;
      state.items = Array.from(new Map([...combined, ...(result.items || [])].map(x => [x.recording_id, x])).values());
      state.selectionRevision = result.selection_revision;
      state.nextOffset = result.next_offset == null ? null : result.next_offset;
      state.loaded = true; state.needsReload = false; state.notice = '';
    } catch (error) {
      if (active(epoch)) {
        state.error = error.message || 'The VP3 catalog could not be loaded.';
        if (state.loaded) state.needsReload = true;
        if ([401, 403, 409].includes(error.status)) {
          try { const fresh = await api('vp3-music.php?action=status'); if (active(epoch)) updateStatus(fresh); } catch (_) {}
        }
      }
    } finally { if (active(epoch)) { state.busy = false; paint(); } }
  }
  async function connect(event) {
    event.preventDefault();
    const form = event.currentTarget;
    const data = new FormData(form);
    let verification;
    try { verification = JSON.parse(String(data.get('verification') || '')); }
    catch (_) { showFormError('Paste the complete site verification JSON supplied by VP3.'); return; }
    if (!verification || typeof verification !== 'object' || Array.isArray(verification)) {
      showFormError('The site verification response must be a JSON object.'); return;
    }
    const body = { action: 'connect', request_id: uuid(), expected_revision: state.connection.revision,
      provider_url: String(data.get('provider_url') || '').trim(), credential: String(data.get('credential') || '').trim(), verification };
    form.reset();
    await mutate(body, 'connect');
  }
  function showFormError(message) {
    state.error = message;
    const status = $('#vp3MusicStatus');
    if (status) { status.textContent = message; status.setAttribute('role', 'alert'); }
    $('#vp3ConnectForm [name="verification"]')?.focus();
  }
  async function disconnect() {
    if (!await confirm({ title: 'Disconnect this VP3 connection?',
      description: 'New VP3 playback from this installation will stop. Imported track identities remain. '+
        (state.connection.security ? 'Stoneward will also request revocation on VP3.' : 'Revoke the site in VP3 to stop existing provider grants.'),
      actionLabel: 'Disconnect', danger: true })) return;
    await mutate({ action: 'disconnect', request_id: uuid(), expected_revision: state.connection.revision }, 'disconnect');
  }
  async function discard() {
    if (!state.pending || !await confirm({ title: 'Discard the pending import?',
      description: 'This abandons the pending local publication. The VP3 selection may already have changed. Review a fresh selection afterward.',
      actionLabel: 'Discard pending import', danger: true })) return;
    await mutate({ action: 'discard', request_id: state.pending.request_id, expected_revision: state.connection.revision, confirmed: true }, 'discard');
  }
  async function mutate(body, success) {
    if (state.busy) return;
    const epoch = state.epoch;
    const frozen = JSON.parse(JSON.stringify(body));
    state.busy = true; state.error = ''; state.notice = ''; state.review = false;
    state.retry = { body: frozen, success }; paint();
    try {
      const result = await api('vp3-music.php', frozen);
      if (!active(epoch)) return;
      state.retry = null;
      updateStatus(result);
      state.showConnection = false;
      if (result.status === 'complete') state.notice = 'Import complete: ' + Number(result.imported_count || 0) + ' added, ' + Number(result.updated_count || 0) +
        ' refreshed, ' + Number(result.unavailable_count || 0) + ' unavailable. For linked originals, open Publish to VP3 and choose Use VP3 for streaming.';
      else if (result.status === 'discarded') state.notice = 'Pending local import discarded. The VP3 selection may already have changed. Check the connection and review its current selection.';
      else if (success === 'connect') state.notice = 'Connection saved. Verify this site in VP3, then check the connection here.';
      else if (success === 'disconnect') state.notice = result.remote_revoked === true ?
        'Disconnected. VP3 confirmed revocation. Imported track identities are preserved.' :
        'Disconnected locally. Check Sites & streaming in VP3 and revoke the registration there. Imported track identities are preserved.';
      else state.notice = 'The saved operation has been confirmed. Check the connection to review the current selection.';
      state.loaded = false; state.items = []; state.pending = null;
      try {
        const fresh = await api('vp3-music.php?action=status');
        if (active(epoch)) updateStatus(fresh);
      } catch (_) { /* Acknowledged write stays acknowledged; status can be reloaded. */ }
      if (result.status === 'complete') {
        outgoing = null;
        try { const catalog = await api('catalog.php'); if (active(epoch)) ctx.app.catalog = catalog.catalog || []; } catch (_) {}
      }
    } catch (error) {
      if (!active(epoch)) return;
      state.error = error.message || 'The response could not be confirmed. Retry the same request.';
      if (['catalog_conflict', 'connection_conflict', 'provider_conflict'].includes(error.payload?.code)) state.needsReload = true;
      if (error.payload?.pending) { state.pending = error.payload.pending; state.retry = null; }
      else if (error.payload?.protocol === 'stoneward_vp3_music_v1' && error.payload?.retryable === false) state.retry = null;
      else if (error.status && error.status < 500 && !error.payload?.retryable) state.retry = null;
    } finally {
      if (active(epoch)) { state.busy = false; paint(); }
      if (frozen.credential && (!active(epoch) || !state.retry)) frozen.credential = '';
    }
  }
  async function render(section) {
    if (outgoing?.progress && $('.vp3-progress')) return;
    const epoch = ++state.epoch;
    outgoing = null;
    state.publishing = section === 'publish' && !state.retry;
    state.busy = true; state.error = ''; state.notice = ''; state.review = false; state.showConnection = false;
    paint();
    try {
      const result = await api('vp3-music.php?action=status');
      if (!active(epoch)) return;
      updateStatus(result);
    } catch (error) { if (active(epoch)) state.error = error.message || 'Connection status could not be loaded.'; }
    finally { if (active(epoch)) { state.busy = false; paint(); } }
    if (active(epoch) && state.publishing && !state.error) await loadPublish();
  }
  function leave() {
    resetPreviews();
    // Close this view's batch before a later response can overlap another upload.
    if (outgoing?.progress) announceUpload(outgoing.progress,'end');
    state.epoch++; state.busy = false; state.review = false;
    outgoing = null;
    if (state.retry?.body?.credential) { state.retry.body.credential = ''; state.retry = null; }
  }
  window.SFVP3MusicAdmin = Object.freeze({ render, leave, openPublish:() => ctx.openView('vp3-music', 'publish') });
})();
