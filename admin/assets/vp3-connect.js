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
  // Open synchronously while the Login click is still a browser gesture.
  // Detach the opener before navigating to the fixed VP3 approval page.
  function signInWindow() {
    let child;
    try {
      child = window.open('about:blank','_blank','popup=yes,width=540,height=760,resizable=yes,scrollbars=yes');
      if (!child) return null;
      child.opener = null;
      if (child.opener) throw new Error('Cannot isolate VP3 sign-in.');
      const page = child.document;
      page.title = 'Connecting to VP3';
      const policy = page.createElement('meta');
      policy.name = 'referrer';
      policy.content = 'no-referrer';
      page.head.append(policy);
      page.body.style.cssText = 'margin:0;min-height:100vh;background:#091323;color:#eef6ff;display:grid;place-content:center;font:16px system-ui;text-align:center';
      page.body.innerHTML = '<strong style="color:#89d5ff;font-size:28px">VP3</strong><p>Opening secure sign-in…</p>';
      return child;
    } catch {
      child?.close();
      return null;
    }
  }
  function proofFailure(reason) {
    switch (reason) {
      case 'challenge': return 'A browser challenge stopped VP3 from verifying Stoneward. Ask your host to review GET /api/vp3-music-pair.php.';
      case 'blocked': return 'The host declined the verification request. Check the security log for GET /api/vp3-music-pair.php.';
      case 'redirect': return 'The verification address redirected. Check that the Public base URL in Customer Lifecycle uses the final HTTPS hostname, including www if required.';
      case 'missing': return 'No active verification was found. Check that /api/vp3-music-pair.php is installed at the public site root and start a fresh connection.';
      case 'dns': return 'VP3 could not confirm a public address for Stoneward. Check the Public base URL in Customer Lifecycle and the domain’s DNS records.';
      case 'tls': return 'VP3 could not establish a trusted HTTPS connection. Check the certificate for the exact Stoneward hostname.';
      case 'timeout': return 'The verification request timed out. Retry after checking that Stoneward responds promptly over HTTPS.';
      case 'transport': return 'VP3 could not reach Stoneward. Check outbound HTTPS on VP3 and access to /api/vp3-music-pair.php on Stoneward.';
      case 'response': return 'Stoneward returned an unexpected verification response. Check the PHP logs and caching for /api/vp3-music-pair.php.';
      case 'mismatch': return 'The verification did not match this request. Close any older sign-in windows and start one new connection.';
      case 'busy': return 'The verification service is temporarily busy. Wait a moment and try again.';
      default: return 'VP3 could not verify the artist site. Check the public HTTPS address.';
    }
  }
  function login(panel, connection) {
    if (panel.querySelector('dialog[open]')) return;
    const dialog = document.createElement('dialog');
    dialog.className = 'vpc vpc-dialog';
    dialog.setAttribute('aria-labelledby','vpc-title');
    dialog.innerHTML = '<header>'+mark+'<span class="eyebrow">VP3 Connect</span><button type="button" aria-label="Close">×</button></header>'+
      '<h2 id="vpc-title">Connecting to VP3</h2><p role="status" aria-live="polite">Opening secure sign-in…</p>'+
      '<div class="vpc-code"></div><footer><button class="secondary" type="button">Cancel</button></footer>';
    panel.append(dialog);
    const title = dialog.querySelector('h2');
    const status = dialog.querySelector('[role=status]');
    const code = dialog.querySelector('.vpc-code');
    const footer = dialog.querySelector('footer');
    const cancel = footer.querySelector('button');
    let pair, popup, timer, busy = false, finished = false, launched = false, failures = 0;
    const active = () => dialog.open && dialog.isConnected && !finished;
    const cancelRequest = () => {
      if (!finished && pair) post(connection,'pair_cancel',{pair_id:pair.pair_id}).catch(()=>{});
    };
    const close = () => dialog.close();
    const dismissPopup = () => {
      // A detached VP3 window is no longer ours to close. A forced close can log
      // its full sign-in URL in the browser. Close only our own blank launch page.
      try { if (popup && !popup.closed && popup.location.href === 'about:blank') popup.close(); } catch {}
      popup = null;
    };
    const restart = (message, keepPopup = false) => {
      launched = false;
      clearTimeout(timer);
      if (!keepPopup) dismissPopup();
      title.textContent = 'VP3 couldn’t connect';
      status.textContent = message;
      // With opener detached, some browsers only allow the user to close the VP3 window.
      if (keepPopup && popup && !popup.closed) status.textContent += ' Review the VP3 window and close it before trying again.';
      code.replaceChildren();
      const retry = document.createElement('button');
      retry.type = 'button';
      retry.className = 'primary';
      retry.textContent = 'Try again';
      retry.onclick = start;
      footer.replaceChildren(retry,cancel);
      retry.focus();
    };
    const schedule = delay => {
      clearTimeout(timer);
      timer = setTimeout(poll, delay);
    };
    async function poll() {
      if (!active() || !launched || busy || !pair) return;
      clearTimeout(timer);
      if (pair.expires_at*1000 <= Date.now()) {
        restart('The sign-in window expired. Start a new request.');
        return;
      }
      busy = true;
      try {
        const result = await post(connection,'pair_poll',{pair_id:pair.pair_id});
        if (!active()) return;
        if (result.connection?.configured && result.waiting === false) {
          finished = true;
          close();
          await mount(panel);
        } else if (result.waiting === true) {
          failures = 0;
          const message={
            arrived:'VP3 received the request. Waiting for sign-in…',
            signin:'Sign in to VP3 in the other window. This page will update automatically.',
            review:'Waiting for approval on VP3.',
            approved:'VP3 approved the site. Confirming access…',
            unconfirmed:'VP3 has not confirmed the sign-in window. If it shows a hosting error, check VP3 Connect in DDD.',
            proof_failed:proofFailure(result.proof_reason),
            cancelled:'Approval was cancelled on VP3.',
            failed:'VP3 could not finish approval. Review the error in the other window.'
          }[result.phase];
          if(['cancelled','proof_failed','failed'].includes(result.phase)){
            // Invalidate the failed pairing, but leave VP3's explanation open until retry or dismissal.
            cancelRequest();
            pair = null;
            restart(message, result.phase !== 'cancelled');
            return;
          }
          status.textContent=message||'Waiting for approval in the VP3 window. This page will update automatically.';
          schedule(3500);
        } else throw new Error('VP3 did not confirm the connection. Check again.');
      } catch (error) {
        if (!active()) return;
        if (error.payload?.code === 'expired') { restart(error.message); return; }
        status.textContent = error.message;
        if ((error.payload?.retryable || !error.status) && ++failures <= 3) schedule(4000*failures);
      } finally { busy = false; }
    }
    const focus = () => { if (launched && !document.hidden) void poll(); };
    async function start() {
      if (busy || !active()) return;
      busy = true;
      dismissPopup();
      popup = signInWindow();
      pair = null;
      title.textContent = 'Connecting to VP3';
      status.textContent = 'Opening secure sign-in…';
      footer.replaceChildren(cancel);
      try {
        pair = await post(connection,'pair_start');
        if (!active()) { cancelRequest(); dismissPopup(); return; }
        const url = new URL(pair.approval_url);
        const site = url.searchParams.get('site') || '';
        if (url.origin !== 'https://vp3.me' || url.pathname !== '/music-site-connect.php' ||
            url.username || url.password || url.hash || !/^[a-z0-9.-]{1,253}$/.test(site) ||
            'https://' + site !== pair.origin ||
            !/^[a-f0-9]{64}$/.test(url.searchParams.get('request') || '') ||
            [...url.searchParams.keys()].sort().join() !== 'request,site')
          throw new Error('VP3 returned an unexpected sign-in address.');
        title.textContent = 'Approve the connection';
        code.innerHTML = '<small>Verification code</small><strong>'+esc(pair.code)+'</strong><small>'+esc(pair.origin)+'</small>';
        footer.insertAdjacentHTML('afterbegin',link(url.href,'https://vp3.me','Open VP3',true)+'<button type="button" class="secondary">Check now</button>');
        const open = footer.querySelector('a');
        open.onclick = () => {
          launched = true;
          status.textContent = 'Waiting for approval on VP3…';
          schedule(1800);
        };
        footer.querySelector('button').onclick = () => { launched = true; void poll(); };
        if (popup && !popup.closed) {
          url.searchParams.set('popup','1');
          try {
            popup.location.replace(url.href);
            launched = true;
            title.textContent = 'VP3 Connect';
            status.textContent = 'VP3 opened in a separate window. Approve the connection there and this page will update automatically.';
            open.firstChild.textContent = 'Reopen VP3 ';
            schedule(1800);
          } catch { dismissPopup(); }
        }
        if(!launched){
          status.textContent='The sign-in window didn’t open. Choose Open VP3 or Use this tab.';
          const same=document.createElement('button');
          same.type='button'; same.className='secondary'; same.textContent='Use this tab';
          same.onclick=()=>{
            try{
              sessionStorage.setItem('vp3-return',JSON.stringify({id:pair.pair_id,revision:connection.revision,expires:pair.expires_at}));
              location.assign(open.href);
            }catch{status.textContent='Open VP3 in another window to finish signing in.';}
          };
          footer.append(same);
        }
      } catch (error) {
        if (active()) restart(error.message);
        else dismissPopup();
      } finally { busy = false; }
    }
    dialog.querySelector('header button').onclick = cancel.onclick = close;
    dialog.addEventListener('close', () => {
      window.removeEventListener('focus',focus);
      document.removeEventListener('visibilitychange',focus);
      clearTimeout(timer);
      dismissPopup();
      cancelRequest();
      dialog.remove();
      if (busy && pair && !finished && panel.isConnected) void mount(panel);
    }, {once:true});
    dialog.showModal();
    window.addEventListener('focus',focus);
    document.addEventListener('visibilitychange',focus);
    void start();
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
    return '<div class="vpc-header">'+mark+'<div><div class="eyebrow">Workspace '+esc(data.workspace_id)+'</div><h2>'+esc(data.workspace_name || data.label || c.origin)+'</h2></div>'+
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
      const status = await api('vp3-music.php?action=status');
      c = status.connection;
      if (!panel.isConnected) return;
      let returning;
      try{
        returning=JSON.parse(sessionStorage.getItem('vp3-return')||'null');
        sessionStorage.removeItem('vp3-return');
      }catch{}
      if(!status.pending && returning && returning.revision===c.revision && returning.expires*1000>Date.now()){
        const confirmed=await post(c,'pair_poll',{pair_id:returning.id});
        if(confirmed.connection)c=confirmed.connection;
      }
      if(status.pending){
        const recoverable = c.configured && status.pending.can_resume !== false;
        panel.innerHTML = '<h2>Saved VP3 import</h2><p role="status">'+
          (recoverable ? 'Resume or discard the saved import before changing the connection.' :
            'The previous connection changed. Review and discard its unfinished import before connecting again.')+
          ' Discarding here does not undo any selection already saved on VP3.</p>'+
          '<footer><button class="primary" type="button" data-vpc="import">Review saved import</button>'+
          '<button class="secondary" type="button" data-vpc="refresh">Refresh</button></footer>';
      }
      else if(c.configured){
        const data=await post(c,'dashboard');
        if(!panel.isConnected)return;
        c=data.connection||c;
        panel.innerHTML=dashboard(data);
        window.SFVP3Tools?.mount(panel,c,data.enabled);
      }
      else panel.innerHTML = '<div class="vpc-start">'+mark+'<div><h2>Connect to VP3</h2><p>Bring your catalog, streaming and listening reports together.</p></div>'+
        '<button type="button" class="primary" data-vpc="login">Log in with VP3</button></div>';
    } catch (error) {
      panel.innerHTML = '<h2>VP3 connection unavailable</h2><p role="alert">'+esc(error.message)+'</p>'+
        '<footer><button class="secondary" type="button" data-vpc="refresh">Refresh</button>'+
        (c?.configured ? '<button class="primary" type="button" data-vpc="login">Reconnect</button><button class="secondary" type="button" data-vpc="import">VP3 Music</button><button class="danger" type="button" data-vpc="disconnect">Disconnect</button>':'')+'</footer>';
    }
    const tools=document.createElement('div');
    tools.className='vc-tools';
    tools.innerHTML='<button type="button" class="secondary" data-vp3-health aria-haspopup="dialog">Connection health</button>'+
      '<button type="button" class="secondary" data-vp3-campaigns aria-haspopup="dialog">Campaign rehearsal</button>'+
      '<a class="secondary" href="../vp3-edition.html" target="_blank" rel="noopener noreferrer">Offline edition studio ↗</a>';
    panel.append(tools);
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
          } catch (error) {
            button.disabled = false;
            if (error.payload?.code === 'import_pending') await mount(panel);
            ctx.say(error.message);
          }
      }
    };
  }
  if(location.hash==='#vp3-return'){
    window.addEventListener('load',()=>{
      let attempt=0;
      const resume=()=>{
        if(document.querySelector('[data-settings-tab="vp3"]')){
          history.replaceState(null,'',location.pathname+location.search);
          window.SFSettingsTabs.open('vp3');
        }else if(++attempt<100)setTimeout(resume,100);
      };
      resume();
    },{once:true});
  }
  window.SFVP3Connect = { mount, async open() {
    if (ctx.app.view !== 'settings') await ctx.openView('settings');
    await window.SFSettingsTabs.open('vp3');
  }};
})();
