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
    showConnection: false, error: '', notice: '', epoch: 0, publishing: false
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
  function trackCard(item) {
    const id = String(item.recording_id || '');
    const selected = state.selected.has(id);
    const cover = safeHref(item.artwork?.url, true);
    const unavailable = !isReady(item);
    return '<label class="vp3-track ' + (unavailable ? 'is-unavailable' : '') + '">' +
      '<input type="checkbox" data-vp3-recording="' + esc(id) + '" ' + (selected ? 'checked ' : '') +
      (unavailable && !selected ? 'disabled ' : '') + 'aria-label="' + esc(title(item)) + '">' +
      (cover ? '<img src="' + esc(cover) + '" alt="" loading="lazy" referrerpolicy="no-referrer">' : '<span class="vp3-art-placeholder" aria-hidden="true">♫</span>') +
      '<span class="vp3-track-text"><strong>' + esc(title(item)) + '</strong>' +
      '<span>' + esc([artist(item), album(item)].filter(Boolean).join(' · ')) + '</span>' +
      (item.metadata?.isrc ? '<small>ISRC ' + esc(item.metadata.isrc) + '</small>' : '') +
      (unavailable ? '<small class="vp3-unavailable">' + (item.availability_reason === 'audio_requires_repair' ? 'Repair the audio file in VP3 before importing.' : 'Unavailable for streaming. Remove it from this selection.') + '</small>' : '') +
      '</span></label>';
  }
  function catalogPanel() {
    if (!state.connection.configured || state.showConnection) return '';
    if (!state.loaded) return '<section class="panel"><h2>Select your music</h2><p>Check the connection to browse your published public songs.</p></section>';
    const unknown = selectedIds().filter(id => !state.items.some(x => x.recording_id === id));
    const groups = new Map();
    for (const item of state.items) {
      const key = item.album_id == null ? '__singles' : String(item.album_id);
      if (!groups.has(key)) groups.set(key, { title: album(item), items: [] });
      groups.get(key).items.push(item);
    }
    const canSelectAlbums = state.nextOffset === null && !state.query;
    let groupsHtml = '';
    for (const [key, group] of groups) {
      const candidates = group.items.filter(isReady);
      groupsHtml += '<section class="vp3-album"><div class="vp3-album-heading"><h3>' + esc(group.title) + '</h3>' +
        (candidates.length && canSelectAlbums ? '<button class="secondary" type="button" data-vp3-album="' + esc(key) + '">Select album</button>' : '') +
        '</div><div class="vp3-track-list">' + group.items.map(trackCard).join('') + '</div></section>';
    }
    return '<section class="panel vp3-catalog"><div class="panel-title"><div><h2>Choose music for this site</h2>' +
      '<p>Import published public songs as VP3-hosted streams. Local catalog edits stay in Stoneward.</p></div>' +
      '<button class="secondary" id="vp3Reload" type="button">Reload catalog</button></div>' +
      '<form id="vp3SearchForm" class="vp3-search"><label class="field">Search song titles<input name="search" type="search" maxlength="100" value="' + esc(state.query) +
      '" placeholder="Find a song"></label><button class="secondary" type="submit">Search</button></form>' +
      '<div class="vp3-selection-summary"><strong id="vp3SelectionCount">' + state.selected.size + ' selected</strong>' +
      '<span>Up to 500 songs per site</span><button class="secondary" id="vp3ClearSelection" type="button">Clear selection</button></div>' +
      (groupsHtml || '<p class="empty">No matching public songs. Publish songs in VP3 or try another search.</p>') +
      (state.nextOffset !== null ? '<div class="actions"><button class="secondary" id="vp3LoadMore" type="button">Load more songs</button></div>' : '') +
      (unknown.length ? '<details class="vp3-other-selected"><summary>' + unknown.length + ' selected recording' + (unknown.length === 1 ? '' : 's') +
      ' outside this view</summary><p>These remain selected unless you remove them. Load more songs or clear the search to find available titles.</p>' +
      '<ul>' + unknown.map(id => '<li><span>' + esc(id) + '</span><button type="button" class="secondary" data-vp3-remove="' + esc(id) + '">Remove</button></li>').join('') + '</ul></details>' : '') +
      '<div class="vp3-import-footer"><p>Audio stays in VP3. Streaming imports do not enable paid downloads or manufacturing.</p>' +
      '<button class="primary" id="vp3Review" type="button" ' + (state.pending || state.retry || state.needsReload ? 'disabled ' : '') + '>Review selection</button></div></section>' +
      (state.review ? reviewPanel() : '');
  }
  function reviewPanel() {
    const ids = selectedIds();
    const removed = Array.from(state.savedSelection).filter(id => !state.selected.has(id)).length;
    return '<section class="panel vp3-review" aria-labelledby="vp3ReviewTitle"><h2 id="vp3ReviewTitle" tabindex="-1">Review this import</h2>' +
      '<p><strong>' + ids.length + ' song' + (ids.length === 1 ? '' : 's') + '</strong> will be selected for this artist site. ' +
      (removed ? '<strong>' + removed + '</strong> previously selected recording' + (removed === 1 ? '' : 's') + ' will be removed from the site’s VP3 selection. ' : '') +
      'Previously imported tracks keep their Stoneward identities and local editorial changes.</p>' +
      '<p>Saving a changed selection stops existing provider playback sessions for this site. New playback uses the saved selection.</p>' +
      '<div class="actions"><button class="primary" id="vp3Import" type="button">Import selected songs</button>' +
      '<button class="secondary" id="vp3CancelReview" type="button">Keep choosing</button></div></section>';
  }
  function destination(url, label) {
    const href = safeHref(url, true);
    return href ? '<a href="' + esc(href) + '" target="_blank" rel="noopener noreferrer">' + label + ' ↗</a>' : '';
  }
  const songCount = count => count + (count === 1 ? ' song' : ' songs');
  const needsFullCopyCheck = track => !track.published && track.requires_full_confirmation === true;
  function publishInventory(tracks, excluded) {
    const ready = tracks.filter(t => !t.published).length;
    const published = tracks.filter(t => t.published?.status === 'published').length;
    const check = tracks.length - ready - published;
    const total = tracks.length + excluded.length;
    const summary = ['<strong>' + songCount(total) + ' checked</strong>', ready + ' eligible to publish',
      published + ' published on VP3', check ? check + ' to review in VP3' : '',
      excluded.length ? excluded.length + ' excluded' : ''].filter(Boolean).join(' · ');
    const help = !total ? 'No eligible songs returned. Check your Stoneward catalog and refresh songs here.' :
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
    return '<section id="vp3PublishPane" class="panel vp3-outbound"><h2 id="vp3PublishHeading" tabindex="-1">Publishing songs</h2>' +
      '<div class="vp3-progress"><div class="vp3-transfer-now" role="status" aria-live="polite" aria-atomic="true"></div>' +
      '<div class="vp3-transfer-route" aria-hidden="true">Stoneward<i></i>VP3</div>' +
      '<progress aria-label="Songs confirmed by VP3" max="' + total + '" value="0"></progress>' +
      '<small>Keep this page open while Stoneward sends each recording.</small></div>' +
      '<ol class="vp3-transfer-queue">' + tracks.map(track => '<li><strong>' + esc(track.title) +
        '</strong><span>Waiting</span></li>').join('') + '</ol></section>';
  }
  function announceUpload(progress, phase) {
    window.dispatchEvent(new CustomEvent('sf:vp3-publish-batch', {
      detail:{phase,total:progress.total,done:progress.done}
    }));
  }
  // VP3 acknowledges whole songs. Only advance the meter after a server receipt.
  function showUpload({done, total}, track) {
    $('.vp3-transfer-now').innerHTML = '<svg aria-hidden="true" viewBox="0 0 40 40" fill="none" stroke="currentColor" ' +
      'stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 26v4a4 4 0 004 4h20a4 4 0 004-4v-4"/>' +
      '<path class="vp3-transfer-arrow" d="M20 26V8m-8 8 8-8 8 8"/></svg>' +
      '<div><small>Uploading song ' + (done + 1) + ' of ' + total + '</small><strong>' + esc(track.title) + '</strong>' +
      '<span>' + done + ' of ' + total + ' confirmed on VP3</span></div>';
    $('.vp3-progress progress').value = done;
    const queue = $('.vp3-transfer-queue');
    const row = queue.children[done];
    if (done) {
      const previous = queue.children[done-1];
      previous.className = 'vp3-confirmed';
      previous.lastElementChild.textContent = 'Confirmed';
    }
    row.className = 'vp3-sending';
    row.lastElementChild.textContent = 'Uploading';
    queue.scrollTop = row.offsetTop;
  }
  function publishSong(track) {
    const details = [track.artist, track.release, track.isrc && 'ISRC ' + track.isrc].filter(Boolean);
    const seconds = Math.round(Number(track.duration));
    const audio = [String(track.extension || '').toUpperCase(), (Number(track.size) / 1048576).toFixed(1) + ' MB'];
    if (seconds > 0) audio.push(Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0'));
    const status = track.published?.status;
    const input = '<input type="checkbox" data-vp3-song="' + esc(track.track_id) + '" aria-label="' +
      esc(track.title) + '"' + (outgoing.ids.has(track.track_id) ? ' checked' : '') + '>';
    const creditLabels = { genres:'Genres', words_by:'Words', music_by:'Music', performing_artist:'Performer', publisher:'Publisher',
      label:'Label', language:'Language', composition_copyright:'Composition', master_copyright:'Master',
      explicit:'Explicit content', release_date:'Release date' };
    const credits = !outgoing.review ? '' : Object.entries(creditLabels).map(([key, label]) => {
      const value = key === 'genres' ? track.genres?.join(', ') : track.metadata?.[key];
      return value == null || value === '' ? '' : '<div><dt>' + label + '</dt><dd>' + esc(value) + '</dd></div>';
    }).join('');
    const result = status === 'published' ? 'Published · VP3 #' + track.published.catalog_track_id :
      status === 'changed' ? 'Changed since publication · Review in VP3' : 'Unavailable · Review in VP3';
    const tag = status || outgoing.review ? 'div' : 'label';
    return '<' + tag + ' class="vp3-outgoing">' + (tag === 'label' ? input : '') +
      '<div class="vp3-track-text"><strong>' + esc(track.title) + '</strong><span>' + esc(details.join(' · ')) +
      '</span><small>' + esc(audio.join(' · ')) + '</small></div>' +
      (needsFullCopyCheck(track) ? '<span class="vp3-publication vp3-check-copy">Confirm full recording</span>' : '') +
      (status ? '<span class="vp3-publication ' + (status === 'published' ? 'published' : '') + '">' + esc(result) + '</span>' : '') +
      (outgoing.review && credits ? '<dl class="vp3-credits">' + credits + '</dl>' : '') + '</' + tag + '>';
  }
  const validTime = value => Number.isSafeInteger(value) && value > 0 && Number.isFinite(new Date(value).getTime());
  function hostingPanel(rows) {
    if (!rows?.length) return '';
    const verified=rows.filter(row=>row.hosted).length;
    const unavailable=rows.filter(row=>!row.available).length;
    const available=rows.filter(row=>!row.hosted&&row.available);
    return '<section class="vp3-hosting" aria-labelledby="vp3HostTitle"><h3 id="vp3HostTitle">Streaming host</h3>'+
      '<p>'+verified+' of '+rows.length+' linked songs use VP3 exclusively. '+
      (unavailable?unavailable+' unavailable. Check the connection. ':'')+
      (available.length?'Choose songs to verify and switch. ':'')+'Stoneward keeps your originals and sales settings.</p>'+
      (available.length?'<div class="vp3-host-actions"><button type="button" class="secondary" id="vp3HostAll">Select all eligible</button>'+
      '<button type="button" class="primary" id="vp3HostSwitch" disabled>Use VP3 for streaming</button></div>':'')+
      '<p role="status" id="vp3HostReport">'+esc(outgoing.hostReport||'')+'</p>'+
      '<div class="vp3-host-list" tabindex="0" role="group" aria-labelledby="vp3HostTitle">'+
      rows.map((row,i)=>'<label class="vp3-host-row"><input type="checkbox" data-host-row="'+i+'" '+
        (row.hosted||!row.available?'disabled ':'')+(row.hosted?'checked':'')+'><span>'+esc(row.title)+'</span><small>'+
        esc(row.error||(!row.available?'Unavailable · check connection':row.hosted?'VP3 only'+
          (validTime(row.verified_ms)?' · verified '+new Date(row.verified_ms).toLocaleString():''):'Linked · ready to verify'))+'</small></label>').join('')+'</div></section>';
  }

  function bindHosting() {
    const submit=$('#vp3HostSwitch'), all=$('#vp3HostAll');
    if (!submit||!all) return;
    const choices=Array.from(canvas.querySelectorAll('[data-host-row]:not([disabled])'));
    const selected=()=>choices.filter(box=>box.checked);
    const update=()=>{
      const n=selected().length;
      submit.disabled=!n; submit.textContent='Use VP3 for streaming'+(n?' ('+n+')':'');
      all.textContent=n===choices.length?'Clear selection':'Select all eligible';
    };
    choices.forEach(box=>{
      box.onchange=update;
      box.checked=!!outgoing.retryHosting?.has(box.dataset.hostRow);
    });
    outgoing.retryHosting=null;
    update();
    all.onclick=()=>{const value=selected().length!==choices.length;choices.forEach(box=>box.checked=value);update();};
    submit.onclick=async()=>{
      const epoch=state.epoch, batch=outgoing, picked=selected();
      if(state.busy||!picked.length||!await confirm({title:'Stream '+songCount(picked.length)+' only from VP3?',
        description:'Each song switches after verification. If VP3 becomes unavailable, streaming stops for that song. Stoneward keeps the files and never falls back to them.',
        actionLabel:'Verify and switch'})||!active(epoch)||batch!==outgoing||state.busy)return;
      state.busy=true;
      batch.retryHosting=new Set();
      const controls=canvas.querySelectorAll('.vp3-music button,.vp3-music input,#vp3BackCatalog');
      controls.forEach(el=>{el.disabled=true;});
      let done=0, pending=0;
      const report=$('#vp3HostReport');
      try{
        for(const [n,box] of picked.entries()){
          if(!active(epoch)||batch!==outgoing)return;
          const row=batch.data.hosting[Number(box.dataset.hostRow)];
          const status=box.closest('label').querySelector('small');
          report.textContent='Checking '+(n+1)+' of '+picked.length+' · '+row.title;
          status.textContent='Verifying audio and guest preview…';status.classList.add('checking');
          const list=box.closest('.vp3-host-list'), label=box.closest('label');
          if(label.offsetTop<list.scrollTop||label.offsetTop+label.offsetHeight>list.scrollTop+list.clientHeight)
            list.scrollTop=label.offsetTop;
          if(!n)report.scrollIntoView({block:'nearest'});
          try{
            const reply=await api('vp3-music.php',{action:'activate_hosting',confirmed:true,expected_revision:state.connection.revision,
              track_id:row.track_id,recording_id:row.recording_id});
            if(!active(epoch)||batch!==outgoing)return;
            if(reply.hosted!==true||reply.recording_id!==row.recording_id||!validTime(reply.verified_ms))
              throw new Error('Refresh to confirm hosting.');
            done++;if(reply.activity_pending)pending++;
            row.hosted=true;row.error='';row.verified_ms=reply.verified_ms;
            batch.data.tracks=batch.data.tracks.filter(t=>t.track_id!==row.track_id);
            batch.ids.delete(row.track_id);batch.recent.delete(row.recording_id);
            state.needsReload=true;status.textContent='Streaming from VP3';
          }catch(error){
            batch.retryHosting.add(box.dataset.hostRow);
            row.error=error.message||'Check the connection and retry.';status.textContent=row.error;
          }
          finally{status.classList.remove('checking');}
        }
        if(done && active(epoch)){
          try{const catalog=await api('catalog.php');if(active(epoch))ctx.app.catalog=catalog.catalog||[];}catch(_){}
        }
      }finally{
        if(active(epoch)&&batch===outgoing){
          batch.hostReport=done+' of '+picked.length+' switched to VP3.'+(done<picked.length?' Review the remaining songs and retry.':'')+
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
    const { ids, review, progress, report } = outgoing;
    if (progress) return uploadPanel(progress);
    const songs = review ? data.tracks.filter(track => !track.published && ids.has(track.track_id)) : data.tracks;
    const excluded = review ? [] : data.excluded || [];
    const result = review ? '' : (report ? '<p role="status" class="vp3-transfer-result ' + (report.stopped ? 'stopped' : 'complete') +
      '"><strong>' + (report.stopped ? 'Upload stopped' : 'Upload complete') + '</strong> · ' + esc(report.message) + '</p>' : '') +
      (outgoing.recent.size ? '<div class="vp3-playback-next"><p>To use the ' + songCount(outgoing.recent.size) +
        ' confirmed on VP3 for site playback, choose <strong>Review for site playback</strong>, then <strong>Import selected songs</strong>. ' +
        'For exclusive VP3 hosting, return here and choose <strong>Use VP3 for streaming</strong>. Stoneward keeps your original recordings, song IDs and store settings.</p>' +
        '<button type="button" id="vp3UsePublished" class="primary">Review for site playback</button></div>' : '');
    const links = '<div class="vp3-destinations">' + destination(data.catalog_url, 'VP3 catalog') +
      destination(data.analytics_url, 'Listening analytics') + destination(data.earnings_url, 'Earnings') +
      destination(data.ads_url, 'Ad partnerships') + settings + '</div>';
    const back = '<button class="secondary" type="button" id="vp3PublishBack">Keep choosing</button>';
    const summary = review ? '<p>Publish ' + songCount(songs.length) + ' with full audio and credits publicly to <strong>' + esc(providerBase()) +
      '</strong> in ' + workspace + '. Stoneward keeps its original recordings, playback and store settings.</p>' :
      '<p>Publish to ' + workspace + ' for public streaming. Stoneward keeps your originals.</p>';
    const pick = '<label class="field">Find songs<input type="search" id="vp3PublishSearch" placeholder="Title, artist, release or ISRC" value="' + esc(outgoing.query) + '"></label>' +
      (songs.some(t => !t.published) ? '<div class="vp3-selection-summary"><div aria-live="polite"><strong id="vp3PublishCount">' + ids.size + ' selected</strong>' +
        '<span id="vp3PublishHidden"></span></div><button type="button" id="vp3PublishAll" class="secondary">Select all</button>' +
        '<button type="button" id="vp3PublishClear" class="secondary">Clear selection</button>' +
        '<button type="button" id="vp3PublishReview" class="primary">Review selection</button></div>' : '');
    const authorize = '<div class="vp3-authorize">' +
      (songs.some(needsFullCopyCheck) ? '<label><input type="checkbox" id="vp3PublishFullCopy">' +
        '<span>I checked that every recording marked “Confirm full recording” includes the complete song.</span></label>' : '') +
      '<label><input type="checkbox" id="vp3PublishRights">' +
      '<span>I have permission to publish the selected recordings and credits publicly on VP3.</span></label>' +
      '<p>Ad partnerships and royalty payments require separate arrangements.</p>' +
      '<button class="primary" id="vp3PublishConfirm" type="button" disabled>Publish ' + songCount(songs.length) + '</button></div>';
    return '<section id="vp3PublishPane" class="panel vp3-outbound"><div class="panel-title"><h2 tabindex="-1" id="vp3PublishHeading">' +
      (review ? 'Review songs' : 'Stoneward songs') + '</h2>' + (review ? back : refresh) + '</div>' + result + summary +
      (review ? '' : links + hostingPanel(data.hosting)) +
      (review || (!songs.length && !excluded.length && data.hosting?.length) ? '' : publishInventory(songs,excluded)) +
      (!review && (songs.length || excluded.length) ? '<div class="vp3-outgoing-tools">' + pick + '</div>' : '') +
      '<div class="vp3-outgoing-list">' + songs.map(publishSong).join('') + '</div>' +
      excludedSongs(excluded) + '<p id="vp3PublishNoMatch" role="status" hidden>No songs match your search.</p>' +
      (review ? authorize : '') + '</section>';
  }
  function publishFocus() {
    const heading = $('#vp3PublishHeading');
    heading?.focus({ preventScroll:true });
    $('.vp3-modes')?.scrollIntoView({block:'start'});
  }
  async function loadPublish() {
    if (!state.publishing || state.busy || state.pending || state.retry || state.connection.state !== 'ready') return;
    const epoch = state.epoch;
    const previous = outgoing?.recent;
    state.busy = true; state.error = ''; state.notice = ''; outgoing = null; paint();
    try {
      const data = await api('vp3-music.php', { action:'publish_catalog', expected_revision:state.connection.revision });
      if (!active(epoch)) return;
      if (!Array.isArray(data.tracks) || !Array.isArray(data.excluded ?? []) || typeof data.enabled !== 'boolean')
        throw new Error('Check the VP3 publishing service.');
      // Keep only this session's acknowledgements that VP3 still reports as published.
      const recent = new Map();
      if (previous) data.tracks.forEach(track => {
        if (track.published?.status === 'published' && previous.has(track.published.recording_id))
          recent.set(track.published.recording_id, track.title);
      });
      outgoing = { data, ids:new Set(), recent, review:false, report:'', progress:null, query:'' };
    } catch (error) {
      if (active(epoch)) state.error = error.message || 'Could not load songs for publishing.';
    } finally {
      if (active(epoch)) { state.busy = false; paint(); }
    }
  }
  async function publishSelected() {
    if (state.busy || !outgoing?.review || !outgoing.data.enabled || !$('#vp3PublishRights')?.checked) return;
    const epoch = state.epoch;
    const {data, ids} = outgoing;
    const tracks = data.tracks.filter(t => !t.published && ids.has(t.track_id));
    if (!tracks.length || (tracks.some(needsFullCopyCheck) && !$('#vp3PublishFullCopy')?.checked)) return;
    const progress = outgoing.progress = {done:0, total:tracks.length, tracks};
    state.busy = true; state.error = ''; outgoing.report = '';
    // One request per recording. Acknowledged songs drop out of every retry.
    try {
      announceUpload(progress,'start');
      paint();
      publishFocus();
      for (const track of tracks) {
        showUpload(progress, track);
        const reply = await api('vp3-music.php', { action:'publish', expected_revision:state.connection.revision,
          track_id:track.track_id, revision:track.revision, confirmed:true,
          ...(needsFullCopyCheck(track) ? {full_copy_confirmed:true} : {}) });
        if (reply.published?.status !== 'published') throw new Error('Refresh songs to check the publication in VP3.');
        progress.done++;
        if (!active(epoch)) return;
        track.published = reply.published;
        outgoing.recent.set(track.published.recording_id, track.title);
        if (state.loaded) { state.needsReload = true; state.review = false; }
        ids.delete(track.track_id);
      }
    } catch (error) {
      if (active(epoch)) state.error = tracks[progress.done].title + ' · ' + (error.message || 'Check the VP3 result before retrying.');
    } finally {
      if (active(epoch)) {
        announceUpload(progress,'end');
        state.busy = false; outgoing.progress = null; outgoing.review = false; outgoing.query = '';
        outgoing.report = {stopped:progress.done < progress.total,
          message:progress.done + ' of ' + progress.total + ' confirmed on VP3.' +
            (ids.size ? ' Review the remaining selection to retry, or refresh for current status.' : '')};
        paint(); publishFocus();
      }
    }
  }
  function bindPublish(bind) {
    bindHosting();
    bind('#vp3PublishRefresh', loadPublish);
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
      if (!outgoing.ids.size) return;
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
    const visible = input => !input.closest('.vp3-outgoing').hidden;
    function updateSelection() {
      if (!inputs.length) return;
      const selected = outgoing.ids.size;
      const matches = inputs.filter(visible);
      const hidden = selected - matches.filter(input => input.checked).length;
      $('#vp3PublishCount').textContent = selected + ' selected';
      $('#vp3PublishHidden').textContent = hidden ? hidden + ' outside search' : '';
      $('#vp3PublishAll').textContent = search.value.trim() ? 'Select all matching' : 'Select all';
      $('#vp3PublishAll').disabled = matches.every(input => input.checked);
      $('#vp3PublishClear').disabled = $('#vp3PublishReview').disabled = !selected;
    }
    function filterSongs() {
      outgoing.query = search.value;
      const query = search.value.trim().toLowerCase();
      rows.forEach(row => { row.hidden = !row.textContent.toLowerCase().includes(query); });
      $('#vp3PublishNoMatch').hidden = rows.some(row => !row.hidden);
      if (excluded) excluded.hidden = !excluded.querySelector('li:not([hidden])');
      updateSelection();
    }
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
    bindPublish(bind);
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
        state.review = false; $('#vp3SelectionCount').textContent = state.selected.size + ' selected';
        canvas.querySelector('.vp3-review')?.remove();
      };
    });
    canvas.querySelectorAll('[data-vp3-remove]').forEach(button => {
      button.onclick = () => { state.selected.delete(button.dataset.vp3Remove); state.review = false; paint(); };
    });
    canvas.querySelectorAll('[data-vp3-album]').forEach(button => {
      button.onclick = () => {
        const items = state.items.filter(x => (x.album_id == null ? '__singles' : String(x.album_id)) === button.dataset.vp3Album && isReady(x));
        const next = new Set([...state.selected, ...items.map(x => x.recording_id)]);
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
    // Close this view's batch before a later response can overlap another upload.
    if (outgoing?.progress) announceUpload(outgoing.progress,'end');
    state.epoch++; state.busy = false; state.review = false;
    outgoing = null;
    if (state.retry?.body?.credential) { state.retry.body.credential = ''; state.retry = null; }
  }
  window.SFVP3MusicAdmin = Object.freeze({ render, leave, openPublish:() => ctx.openView('vp3-music', 'publish') });
})();
