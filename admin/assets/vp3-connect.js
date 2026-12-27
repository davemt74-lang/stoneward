(() => {
  'use strict';
  const ctx = window.STONEFELLOW_ADMIN_CONTEXT;
  if (!ctx) return;
  const { api, esc } = ctx;
  const mark = '<span class="vpc-mark" aria-label="VP3"><i aria-hidden="true"><b></b><b></b><b></b><b></b></i>VP3</span>';
  const when = value => value ? new Date(value).toLocaleString() : '—';
  const post = (connection, action, fields = {}) =>
    api('vp3-music.php', { action, expected_revision:connection.revision, ...fields });
  function link(url, base, title, primary = false) {
    try {
      const u = new URL(url);
      if (u.protocol !== 'https:' || u.origin !== new URL(base).origin || u.username || u.password) return '';
      return '<a class="'+(primary?'primary':'secondary')+'" target="_blank" rel="noopener noreferrer" href="'+esc(u.href)+'">'+title+' <span aria-hidden="true">↗</span></a>';
    } catch { return ''; }
  }
  function login(panel, connection) {
    const dialog = document.createElement('dialog');
    dialog.className = 'vpc vpc-dialog';
    dialog.setAttribute('aria-labelledby','vpc-title');
    dialog.innerHTML = '<header>'+mark+'<span class="eyebrow">API connection</span><button type="button" aria-label="Close">×</button></header>'+
      '<h2 id="vpc-title">Connect your music workspace</h2>'+
      '<p>Sign in at <strong>vp3.me</strong> and choose the workspace for this site. Your password stays with VP3.</p>'+
      '<ul><li>Link selected recordings and report playback.</li><li>Allow publishing only if you want to send songs to VP3.</li></ul>'+
      (connection.configured?'<p>Approval replaces the current connection.</p>':'')+
      '<div class="vpc-code"></div><p role="status">Preparing a secure sign-in…</p>'+
      '<footer><button class="secondary" type="button">Cancel</button></footer>';
    panel.append(dialog);
    const status = dialog.querySelector('[role=status]');
    const footer = dialog.querySelector('footer');
    const close = () => dialog.close();
    let pair, timer, busy = false, started = false, done = false;
    const cancel = () => {
      if (!done && pair) post(connection,'pair_cancel',{ pair_id:pair.pair_id }).catch(()=>{});
    };
    const poll = async () => {
      if (!dialog.open || !dialog.isConnected || busy || !pair || done) return;
      clearTimeout(timer);
      started = true;
      if (pair.expires_at*1000 <= Date.now()) {
        status.textContent = 'Sign-in expired. Close this window and start again.';
        footer.querySelector('a')?.remove();
        return;
      }
      busy = true;
      try {
        const data = await post(connection,'pair_poll',{ pair_id:pair.pair_id });
        if (!dialog.open || !dialog.isConnected) return;
        if (data.waiting === true) {
          status.textContent = 'Waiting for approval on VP3…';
          timer = setTimeout(poll, 4000);
        } else if (data.connection?.configured) {
          done = true;
          close();
          await mount(panel);
        } else throw new Error('Check your connection and try again.');
      } catch (error) {
        status.textContent = error.message;
      } finally { busy = false; }
    };
    const focus = () => { if (started) void poll(); };
    dialog.querySelectorAll('button').forEach(b => b.onclick = close);
    dialog.addEventListener('close', () => {
      window.removeEventListener('focus',focus);
      clearTimeout(timer);
      cancel();
      dialog.remove();
      if (busy && !done && panel.isConnected) void mount(panel);
    }, { once:true });
    dialog.showModal();
    post(connection,'pair_start').then(data => {
      pair = data;
      if (!dialog.open || !dialog.isConnected) { cancel(); return; }
      const href = new URL(pair.approval_url);
      if (href.pathname !== '/music-site-connect.php' || href.origin !== 'https://vp3.me' || href.username || href.password)
        throw new Error('Unexpected VP3 sign-in address.');
      dialog.querySelector('.vpc-code').innerHTML = '<small>Match this code on VP3</small><strong>'+esc(pair.code)+'</strong><small>'+esc(pair.origin)+'</small>';
      status.textContent = 'Return here after approval. This code expires in 10 minutes.';
      footer.insertAdjacentHTML('afterbegin',link(href.href,'https://vp3.me','Continue to VP3',true)+'<button type="button" class="secondary">Check now</button>');
      footer.querySelector('a').onclick = () => {
        started = true;
        clearTimeout(timer);
        timer = setTimeout(poll, 2500);
      };
      footer.querySelector('button').onclick = poll;
      window.addEventListener('focus',focus);
    }).catch(error => { status.textContent = error.message; });
  }
  function dashboard(data) {
    const { connection:c, stats:s } = data;
    const external = (field, label) => link(data[field], c.provider_url, label);
    const metrics = [
      ['Songs connected',s.linked,'of '+s.selected+' selected for this site'],
      ['Published to VP3',s.published,'from this site'],
      ['Stream starts',s.starts,'on this site'],
      ['Minutes played',Math.floor(s.played_ms/60000),'accepted by VP3']
    ];
    return '<div class="vpc-header">'+mark+'<div><div class="eyebrow">Workspace '+esc(data.workspace_id)+'</div><h2>'+esc(data.label || c.origin)+'</h2></div>'+
      '<span class="vpc-state">Connected</span></div>'+
      '<div class="vpc-metrics">'+metrics.map(([name,n,desc])=>'<div>'+esc(name)+'<strong>'+Number(n).toLocaleString()+'</strong><small>'+esc(desc)+'</small></div>').join('')+'</div>'+
      '<div class="vpc-facts"><div>Streaming<strong>'+(s.linked ? (s.ready === undefined || s.ready === s.linked ? 'Ready for playback' : s.ready+' of '+s.linked+' ready') : 'No linked songs')+'</strong></div>'+
      '<div>Publishing<strong>'+(data.enabled?'Allowed':'Off')+'</strong></div><div>Last playback<strong>'+ (s.last_playback_ms?when(s.last_playback_ms):'No streams yet')+
      '</strong></div><div>Access expires<strong>'+when(data.expires_ms)+'</strong></div></div>'+
      '<div class="vpc-menu"><div><h3>Songs</h3><button type="button" class="primary" data-vpc="import">Import songs</button>'+
      '<button type="button" class="secondary" data-vpc="publish" '+(data.enabled?'':'disabled')+'>Publish songs</button>'+external('catalog_url','VP3 catalog')+'</div>'+
      '<div><h3>Reporting</h3>'+external('analytics_url','Listening analytics')+external('earnings_url','Earnings')+external('ads_url','Ad partners')+'</div>'+
      '<div><h3>Connection</h3>'+external('site_url','Manage permissions')+'<button class="secondary" type="button" data-vpc="login">Reconnect</button>'+
      '<button class="danger" type="button" data-vpc="disconnect">Disconnect</button></div></div>'+
      (data.enabled?'':'<p>Use Manage permissions on VP3 to allow publishing for this site.</p>')+
      '<footer><small>Checked '+when(c.last_checked_at)+' · '+esc(c.origin)+'</small><button type="button" class="secondary" data-vpc="refresh">Refresh</button></footer>';
  }
  async function mount(panel) {
    let c;
    panel.innerHTML = '<p role="status">Checking VP3…</p>';
    try {
      c = (await api('vp3-music.php?action=status')).connection;
      if (!panel.isConnected) return;
      if (c.configured) panel.innerHTML = dashboard(await post(c,'dashboard'));
      else panel.innerHTML = '<div class="vpc-start">'+mark+'<div><h2>Connect to VP3</h2><p>Bring your catalog, streaming and listening reports together.</p></div>'+
        '<button type="button" class="primary" data-vpc="login">Log in with VP3</button></div>';
    } catch (error) {
      panel.innerHTML = '<h2>VP3 connection unavailable</h2><p role="alert">'+esc(error.message)+'</p>'+
        '<footer><button class="secondary" type="button" data-vpc="refresh">Refresh</button>'+
        (c?.configured ? '<button class="primary" type="button" data-vpc="login">Reconnect</button><button class="secondary" type="button" data-vpc="import">VP3 Music</button><button class="danger" type="button" data-vpc="disconnect">Disconnect</button>':'')+'</footer>';
    }
    panel.onclick = async event => {
      const button = event.target.closest('[data-vpc]');
      if (!button || button.disabled) return;
      switch (button.dataset.vpc) {
        case 'login': return login(panel,c);
        case 'refresh': return mount(panel);
        case 'publish': return window.SFVP3MusicAdmin.openPublish();
        case 'import': return ctx.openView('vp3-music');
        case 'disconnect':
          if (!confirm('Disconnect this site? VP3 streams here will stop. Published songs stay on VP3. Revoke access in VP3 Sites to invalidate the credential.')) return;
          button.disabled = true;
          try {
            await post(c,'disconnect',{ request_id:crypto.randomUUID() });
            await mount(panel);
          } catch (error) { button.disabled = false; ctx.say(error.message); }
      }
    };
  }
  window.SFVP3Connect = { mount, async open() {
    if (ctx.app.view !== 'settings') await ctx.openView('settings');
    await window.SFSettingsTabs.open('vp3');
  }};
})();
