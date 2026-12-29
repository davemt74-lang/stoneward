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
  const methods = {
    standard:'Standard',
    https:'Enhanced · HTTPS',
    dns:'Enhanced · DNS',
    managed:'Enhanced · VP3 managed'
  };
  const methodHelp = {
    standard:'Stoneward contacts VP3 directly. Publishing needs separate approval. Verified site attribution, public artist details, campaigns and edition pilots require Enhanced security.',
    https:'VP3 checks a public file on this site now and at renewal. Choose DNS if your host challenges automated HTTPS requests.',
    dns:'Add one TXT record to your domain before approval. Keep it in place so VP3 can verify the domain at renewal.',
    managed:'VP3 checks the domain against your managed hosting registration now and at renewal.'
  };
  function securityControls(panel, c, managed) {
    const button = panel.querySelector('[data-vpc="login"]');
    if (!button || !c) return;
    // Legacy connections already required independent verification. Never silently downgrade them.
    const verified = c.configured && c.security !== 'standard';
    const available = Object.keys(methods).filter(key =>
      (key !== 'standard' || !verified) && (key !== 'managed' || managed));
    const current = available.includes(c.security) ? c.security : available[0];
    const group = document.createElement('section');
    group.className = 'vpc-security';
    group.setAttribute('aria-label','Connection security');
    group.innerHTML = '<div class="vpc-options"><label>Security<select data-security>'+
      available.map(k => '<option value="'+k+'">'+methods[k]+'</option>').join('')+'</select></label>'+
      '<label>Access period<select data-ttl>'+[30,60,90].map(d => '<option value="'+d+'">'+d+' days</option>').join('')+'</select></label></div>'+
      '<p aria-live="polite"></p><small></small>';
    const mode = group.querySelector('[data-security]');
    const ttl = group.querySelector('[data-ttl]');
    mode.value = current;
    ttl.value = String([30,60,90].includes(c.ttl_days) ? c.ttl_days : 90);
    function update() {
      ttl.disabled = mode.value === 'standard';
      if (ttl.disabled) ttl.value = '90';
      group.querySelector('p').textContent = methodHelp[mode.value];
      group.querySelector('small').textContent = c.configured ?
        'Choose Reconnect and approve on VP3 to apply changes. A new domain requires new approval.' :
        'VP3 renews access automatically. Changing the domain requires new approval.';
    }
    mode.onchange = update;
    update();
    const target = panel.querySelector('.vpc-menu') || button.closest('footer') || panel.querySelector('.vpc-start');
    target.before(group);
    return () => ({security:mode.value, ttl_days:Number(ttl.value)});
  }
  const hex = value => typeof value === 'string' && /^[a-f0-9]{64}$/.test(value);
  function reviewMarkup(pair) {
    const dns = pair.security === 'dns';
    if (!hex(pair.pair_id) || pair.code !== pair.pair_id.slice(0,8).toUpperCase() ||
        !Number.isSafeInteger(pair.expires_at) || pair.expires_at*1000 <= Date.now() ||
        !Object.hasOwn(methods,pair.security) || ![30,60,90].includes(pair.ttl_days) ||
        !/^https:\/\/[a-z0-9.-]{1,253}$/.test(pair.origin) ||
        (dns && (pair.dns_name !== '_vp3-connect.'+pair.origin.slice(8) ||
            !/^vp3-connect=[a-f0-9]{64}$/.test(pair.dns_value)))) {
      throw new Error('The sign-in details are incomplete or expired. Start again.');
    }
    return '<small>Match this code and site on VP3</small><strong>'+esc(pair.code)+'</strong><div>'+esc(pair.origin)+'</div>'+
      '<small>'+methods[pair.security]+' · '+pair.ttl_days+' days</small>'+
      (dns ? '<div class="vpc-dns"><b>DNS record · TXT</b><small>Name</small><code>'+esc(pair.dns_name)+'</code>'+
        '<small>Value</small><code>'+esc(pair.dns_value)+'</code>'+
        '<small>Keep this record for automatic renewal. If DNS takes longer, start again after it updates.</small></div>' : '')+
      '<small>Approval expires '+esc(when(pair.expires_at*1000))+'</small>';
  }
  function proofFailure(reason, security) {
    const domain = '/api/vp3-connect-domain.php';
    if (security === 'dns') return 'VP3 could not verify the DNS record. Check its name and value, then retry after DNS updates.';
    if (security === 'managed') return 'VP3 could not confirm this managed site. Check its hosting registration.';
    switch (reason) {
      case 'challenge': return 'A browser challenge stopped domain verification. Choose Enhanced · DNS to verify without a public HTTPS check.';
      case 'blocked': return 'The host declined the verification request. Check the security log for GET '+domain+'.';
      case 'redirect': return 'The verification address redirected. Check that the Public base URL in Customer Lifecycle uses the final HTTPS hostname, including www if required.';
      case 'missing': return 'No active verification was found. Check that '+domain+' is installed and start a fresh connection.';
      case 'dns': return 'VP3 could not confirm a public address for Stoneward. Check the Public base URL in Customer Lifecycle and the domain’s DNS records.';
      case 'tls': return 'VP3 could not establish a trusted HTTPS connection. Check the certificate for the exact Stoneward hostname.';
      case 'timeout': return 'The verification request timed out. Retry after checking that Stoneward responds promptly over HTTPS.';
      case 'transport': return 'VP3 could not reach Stoneward. Check outbound HTTPS on VP3 and access to '+domain+' on Stoneward.';
      case 'response': return 'Stoneward returned an unexpected verification response. Check the PHP logs and caching for '+domain+'.';
      case 'mismatch': return 'The verification did not match this request. Close any older sign-in windows and start one new connection.';
      case 'busy': return 'The verification service is temporarily busy. Wait a moment and try again.';
      default: return 'VP3 could not verify the artist site. Check the public HTTPS address.';
    }
  }
  // All polling paths, including focus/visibility changes and restored approval
  // pages, must respect the same retry window. Never repeat a pairing write.
  let nextApprovalCheck=0;
  function approvalDelay(error) {
    const seconds=Number(error.retryAfter||error.payload?.provider?.retry_after) || (error.status===429?60:0);
    if (seconds>0) nextApprovalCheck=Math.max(nextApprovalCheck,Date.now()+seconds*1000);
  }
  function waitingForServer(status) {
    const wait=Math.ceil((nextApprovalCheck-Date.now())/1000);
    if (!(wait>0)) return false;
    status.textContent='Wait '+wait+' seconds before checking VP3 again.';
    return true;
  }
  function login(panel, connection, options) {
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
    let paused=false, retryAt=0;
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
    async function poll(manual=false) {
      if (!active() || !launched || busy || !pair || (!manual && (paused||Date.now()<retryAt))) return;
      if (waitingForServer(status)) return;
      if (manual) { paused=false; failures=0; }
      retryAt=0;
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
            proof_failed:proofFailure(result.proof_reason,pair.security),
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
        approvalDelay(error);
        const denied=error.denied||[401,403,406,429].includes(error.status)||
          [401,403,406,429].includes(error.payload?.provider?.status)||error.payload?.provider?.content_type==='text/html';
        status.textContent = error.message||'VP3 did not return an approval status.';
        if (!denied && (error.payload?.retryable || !error.status || error.status>=500) && ++failures<=3) {
          const wait=Math.max(4000*failures,nextApprovalCheck-Date.now());
          if (Date.now()+wait<pair.expires_at*1000) {
            retryAt=Date.now()+wait;
            schedule(wait);
            return;
          }
        }
        paused=true;
        status.textContent+=' Automatic checks paused. Choose Check now to resume.';
      } finally { busy = false; }
    }
    const focus = () => { if (launched && !document.hidden) void poll(); };
    async function start() {
      if (busy || !active() || waitingForServer(status)) return;
      paused=false; retryAt=0; failures=0;
      busy = true;
      dismissPopup();
      // DNS admins need the record before they review the connection.
      popup = options.security === 'dns' ? null : signInWindow();
      pair = null;
      title.textContent = 'Connecting to VP3';
      status.textContent = 'Opening secure sign-in…';
      footer.replaceChildren(cancel);
      try {
        pair = await post(connection,'pair_start',options);
        if (!active()) { cancelRequest(); dismissPopup(); return; }
        const url = new URL(pair.approval_url);
        const site = url.searchParams.get('site') || '';
        if (url.origin !== 'https://vp3.me' || url.pathname !== '/music-site-connect.php' ||
            url.username || url.password || url.hash || !/^[a-z0-9.-]{1,253}$/.test(site) ||
            'https://' + site !== pair.origin ||
            !/^[a-f0-9]{64}$/.test(url.searchParams.get('request') || '') ||
            pair.security !== options.security || pair.ttl_days !== options.ttl_days ||
            url.searchParams.get('v') !== '2' || [...url.searchParams.keys()].sort().join() !== 'request,site,v')
          throw new Error('VP3 returned an unexpected sign-in address.');
        title.textContent = 'Approve the connection';
        code.innerHTML = reviewMarkup(pair);
        footer.insertAdjacentHTML('afterbegin',link(url.href,'https://vp3.me','Open VP3',true)+'<button type="button" class="secondary">Check now</button>');
        const open = footer.querySelector('a');
        open.onclick = () => {
          launched = true;
          status.textContent = 'Waiting for approval on VP3…';
          schedule(1800);
        };
        footer.querySelector('button').onclick = () => { launched = true; void poll(true); };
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
          if (options.security === 'dns') {
            title.textContent='Verify your domain';
            status.textContent='Add this TXT record, then choose Open VP3 to approve. You can also use this tab.';
          } else {
            status.textContent='The sign-in window didn’t open. Choose Open VP3 or Use this tab.';
          }
          status.textContent+=' If you use this tab, come back to Settings → VP3 Connect to finish.';
          const same=document.createElement('button');
          same.type='button'; same.className='secondary'; same.textContent='Use this tab';
          same.onclick=()=>{
            try{
              // Admin navigation can leave the URL pointing at a different view.
              history.replaceState(null,'',location.pathname+'?view=settings#vp3-return');
              location.assign(open.href);
            }catch{status.textContent='Open VP3 in another window to finish signing in.';}
          };
          footer.append(same);
        }
      } catch (error) {
        approvalDelay(error);
        if (hex(pair?.pair_id)) cancelRequest();
        pair = null;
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
    const repairs=Number(data.hosting?.pending||0)+Number(data.hosting?.needs_verification||0);
    const external = (field, label) => link(data[field], c.provider_url, label);
    const metrics = [
      ['Songs connected',s.linked,'of '+s.selected+' selected for this site'],
      ['Published to VP3',s.published,'from this site'],
      ['Stream starts',s.starts,'on this site'],
      ['Minutes played',Math.floor(s.played_ms/60000),'accepted by VP3']
    ];
    return '<div class="vpc-header">'+mark+'<div><div class="eyebrow">Workspace '+esc(data.workspace_id)+'</div><h2>'+esc(data.workspace_name || data.label || c.origin)+'</h2></div>'+
      '<span class="vpc-state">Connected</span></div>'+
      (Object.hasOwn(methods,c.security)
        ? '<p>Current security · '+methods[c.security]+' · '+Number(c.ttl_days)+' days · '+(c.security==='standard'?'Domain unverified':'Domain verified')+'</p>'+
          (c.renewal_pending ? '<p class="vc-warning">Renewal pending. Refresh to retry before access expires.</p>' :
            '<small>Stoneward renews access during scheduled checks or when you open this dashboard in the final seven days.</small>')
        : '<p>Legacy connection · Reconnect to enable automatic renewal with domain verification.</p>')+
      '<div class="vpc-metrics">'+metrics.map(([name,n,desc])=>'<div>'+esc(name)+'<strong>'+Number(n).toLocaleString()+'</strong><small>'+esc(desc)+'</small></div>').join('')+'</div>'+
      (repairs?'<p class="vc-warning">'+repairs+' songs need hosting verification. Open Streaming host to review the existing VP3 copies.</p>':'')+
      (data.hosting?.unavailable?'<p class="vc-warning">'+Number(data.hosting.unavailable)+' hosted songs are unavailable. Check the site selection and recording links.</p>':'')+
      '<div class="vpc-facts"><div>Streaming<strong>'+(s.linked ? (s.ready === undefined || s.ready === s.linked ? 'Ready for playback' : s.ready+' of '+s.linked+' ready') : 'No linked songs')+'</strong></div>'+
      '<div>Publishing<strong>'+(data.enabled?'Allowed':'Off')+'</strong></div><div>Last playback<strong>'+ (s.last_playback_ms?when(s.last_playback_ms):'No streams yet')+
      '</strong></div><div>Access expires<strong>'+when(data.expires_ms)+'</strong></div></div>'+
      '<div class="vpc-menu"><div><h3>Songs</h3><button type="button" class="primary" data-vpc="import">Import songs</button>'+
      '<button type="button" class="secondary" data-vpc="publish" '+(data.enabled||repairs?'':'disabled')+'>'+(repairs?'Streaming host':'Publish songs')+'</button>'+external('catalog_url','VP3 catalog')+'</div>'+
      '<div><h3>Reporting</h3>'+external('analytics_url','Listening analytics')+external('earnings_url','Earnings')+external('ads_url','Ad partners')+'</div>'+
      '<div><h3>Connection</h3>'+external('site_url','Manage permissions')+'<button class="secondary" type="button" data-vpc="login">Reconnect</button>'+
      '<button class="danger" type="button" data-vpc="disconnect">Disconnect</button></div></div>'+
      (data.enabled?'':'<p>Use Manage permissions on VP3 to allow publishing for this site.</p>')+
      '<footer><small>Checked '+when(c.last_checked_at)+' · '+esc(c.origin)+'</small><button type="button" class="secondary" data-vpc="refresh">Refresh</button></footer>';
  }
  // A restored tab can confirm approval with the admin server. No sign-in URL or
  // access token is stored in the browser, or sent back by an unverified redirect.
  function pendingApproval(panel, c, pair) {
    panel.innerHTML = '<h2>Finish connecting to VP3</h2><p role="status">Checking your approval…</p>'+
      '<div class="vpc-code">'+reviewMarkup(pair)+'</div><footer>'+
      '<button class="primary" type="button">Check approval</button>'+
      '<button class="secondary" type="button">Cancel request</button></footer>';
    const [check,cancel] = panel.querySelectorAll('footer button');
    const status = panel.querySelector('[role=status]');
    async function request(action) {
      if (action==='pair_poll' && waitingForServer(status)) return;
      check.disabled = cancel.disabled = true;
      try {
        const result = await post(c,action,{pair_id:pair.pair_id});
        if (!check.isConnected) return;
        if (action === 'pair_cancel' || (result.waiting === false && result.connection?.configured)) {
          await mount(panel);
          return;
        }
        if (['failed','cancelled','proof_failed'].includes(result.phase)) {
          status.textContent = (result.phase === 'proof_failed' ? proofFailure(result.proof_reason,pair.security) :
            'The request did not complete.')+' Cancel this request before starting again.';
        } else {
          status.textContent = 'Approve in the VP3 window, then check again. If you closed that window, cancel this request and start again.';
        }
      } catch (error) {
        if (error.payload?.code === 'expired') {
          // Avoid repeating an automatic poll if the provider expires a request
          // just before Stoneward's local deadline.
          status.textContent = 'This approval expired. Refresh to start a new request.';
          check.textContent = 'Refresh';
          check.onclick = () => mount(panel);
        } else { approvalDelay(error); status.textContent = error.message; }
      } finally {
        check.disabled = cancel.disabled = false;
      }
    }
    check.onclick = () => request('pair_poll');
    cancel.onclick = () => request('pair_cancel');
    void request('pair_poll');
  }
  // Local settings load only when opened. Background delivery belongs to cron.
  function siteReports(panel) {
    const groups = [
      ['health','Installation','Build, database, storage, errors and worker health'],
      ['music','Music','Published and hosted counts, playback starts, failures, stalls and startup time'],
      ['audience','Audience','Accounts, signups, verification, trials, paid activations, cancellations and resumptions'],
      ['store','Store','Verified purchases, invoices, refunds, sales amounts, shipping and stock counts'],
      ['vinyl','Vinyl','Requests by release, paid units, production stages, blocked lines and public album titles']
    ];
    const box=document.createElement('details');
    box.className='vpc-security';
    box.innerHTML='<summary>Site reports</summary><div></div>';
    panel.append(box);
    const body=box.querySelector('div');
    const stamp=value=>value ? esc(when(value*1000)) : '—';
    let busy=false;
    async function refresh(input) {
      if(busy)return;
      busy=true;
      body.innerHTML='<p role="status">'+(input?'Updating site reports…':'Reading local settings…')+'</p>';
      try {
        const state=await api('vp3-operations.php',input);
        if(!box.isConnected)return;
        const guidance={
          disabled:'Reporting is off. Select the information you want to share with the VP3 workspace owner.',
          pending:'Waiting for the workspace owner to approve in VP3 Chat → Connected Sites. You can then sync now or wait for the worker.',
          active:'The workspace owner can set a daily or weekly schedule and turn on activity cards in VP3.',
          revoked:'VP3 revoked access. Send a new request to restart reporting.',
          disabling:'Local reporting has stopped. VP3 has yet to confirm. Revoke access in VP3 Chat → Connected Sites if the connection is offline.'
        };
        const workspace=Number(state.workspace);
        const warnings={
          upgrade_required:'Update VP3, then sync again. Your existing approval is retained.',
          schema_unavailable:'Run Database Upgrade on VP3, then sync again.',
          connection_conflict:'The site or workspace changed. Refresh the connection and request approval again.',
          stale_operations:'A newer report already exists. Check for another worker or a restored backup before syncing.',
          event_conflict:'An event differs from its saved receipt. Review the source event before syncing.',
          provider_http_403:'Hosting refused a report. Check your provider’s request log, then sync again.',
          provider_rate_limited:'VP3 limited the reporting rate. Waiting before retrying.',
          connection_required:'Refresh your production VP3 connection before sharing.',
          origin_changed:'Set the Public Base URL in Customer Lifecycle to your site’s HTTPS address.',
          storage_unavailable:'Check database access and writable storage on Stoneward.',
          connection_unavailable:'Check VP3 approval and reconnect if your credential expired.'
        };
        const warning=state.issue ? (warnings[state.issue]||'Check Connection health and confirm both sites are up to date.') : '';
        const retry=state.paused?' Automatic sync paused.':state.issue?' Next attempt after '+stamp(state.next)+'.':'';
        const trace=state.http?.utc?' · '+esc(state.http.utc)+' UTC'+(state.http.ray_id?' · Ray '+esc(state.http.ray_id):''):'';
        const hasSync=state.enabled||state.access==='disabling';
        const active=state.access==='active';
        const queue=Object.entries(state.pending_by_scope||{}).map(([scope,count])=>scope+' '+count).join(' · ');
        const chosen=state.requested_scopes||state.scopes;
        const approved=state.approved_at||state.since;
        const workerOverdue=active&&approved&&Date.now()/1000-(state.last_worker_sent||approved)>2700;
        const awaiting=active&&approved&&!state.last_sent&&Date.now()/1000-approved>2100;
        body.innerHTML='<h3>Site reports'+(workspace?' · VP3 workspace #'+workspace:'')+'</h3>'+
          '<p role="status">'+guidance[state.access]+'</p>'+
          (warning?'<p class="vc-warning" role="alert">'+warning+retry+' ('+esc(state.issue)+')'+trace+'</p>':'')+
          (active?'<p>Currently sharing · '+esc(state.scopes.join(', ')||'No datasets')+'</p>':'')+
          (active&&state.requested_scopes?'<p role="status">Approval pending · '+esc(chosen.join(', '))+'. Only currently approved selections are shared.</p>':'')+
          (active&&state.change_result==='declined'?'<p class="vc-warning">The workspace owner declined the requested change. Removed datasets remain off.</p>':'')+
          (state.enabled&&state.origin_ready===false?'<p class="vc-warning">Automatic reports need a matching HTTPS Public Base URL in Customer Lifecycle.</p>':'')+
          (awaiting?'<p class="vc-warning">No first report has reached VP3 after 35 minutes. Check the connection and scheduled worker.</p>':'')+
          (workerOverdue?'<p class="vc-warning">No successful automatic report in 45 minutes. Check the cron schedule. Manual sync does not confirm cron is running.</p>':'')+
          (hasSync?'<div class="vc-grid"><div>Last worker attempt<strong>'+stamp(state.last_worker)+'</strong></div>'+
            '<div>Last automatic report<strong>'+stamp(state.last_worker_sent)+'</strong></div>'+
            '<div>First complete report<strong>'+stamp(state.first_verified)+'</strong></div>'+
            '<div>Last manual report<strong>'+stamp(state.last_manual_sent)+'</strong></div>'+
            '<div>Last manual attempt<strong>'+stamp(state.last_manual)+'</strong></div>'+
            '<div>Last report sent<strong>'+stamp(state.last_sent)+'</strong></div>'+
            '<div>Queued events<strong>'+esc(String(state.pending??'Unknown'))+'</strong>'+esc(queue)+'</div>'+
            '<div>Next eligible sync<strong>'+(state.paused?'Paused':stamp(state.next))+'</strong></div></div>':'')+
          (state.enabled&&state.incomplete?.length?'<p class="vc-warning">Incomplete sources · '+esc(state.incomplete.join(', '))+'. Check storage and database access. Large catalogs may need another run.</p>':'')+
          '<div class="vc-preview">'+groups.map(([id,title,desc])=>'<label><input type="checkbox" value="'+id+'" '+
            (state.enabled&&chosen.includes(id)?'checked':'')+'><span><b>'+title+'</b><small>'+desc+'</small></span></label>').join('')+'</div>'+
          '<label data-report-threshold>Open requests per release to flag in VP3 (0 turns this off) '+
            '<input type="number" min="0" max="1000000" step="1" value="'+Number(state.vinyl_threshold||0)+'"></label>'+
          '<p>Read-only reports include totals and new activity from the time of your request. Events use private references. Names, emails, addresses, payment credentials and audio stay on Stoneward.</p>'+
          '<p>For automatic updates, set the Public Base URL in Customer Lifecycle and run <code>php cron-vp3-catalog.php</code> at an interval your host supports (for example, every 15 minutes). This also works with manual catalog sync.</p>'+
          '<footer><button type="button" class="primary" data-report="configure">'+(active?'Save report settings':'Request approval')+'</button>'+
          (workspace?link('https://vp3.me/chat.php','https://vp3.me','Open VP3 Chat'):'')+
          (hasSync?'<button type="button" class="secondary" data-report="sync">Sync now</button>':'')+
          '<button type="button" class="secondary" data-report="refresh">Refresh status</button>'+
          (state.enabled?'<button type="button" class="danger" data-report="disable">Stop sharing</button>':'')+'</footer>';
        const configure=body.querySelector('[data-report="configure"]');
        const selected=()=>Array.from(body.querySelectorAll('input:checked'),el=>el.value);
        const threshold=body.querySelector('[data-report-threshold] input');
        body.onchange=()=>{
          threshold.parentElement.hidden=!selected().includes('vinyl');
          configure.disabled=!selected().length||!workspace||state.access==='pending'||
            (!threshold.parentElement.hidden&&!threshold.validity.valid);
        };
        threshold.oninput=body.onchange;
        body.onchange();
        body.onclick=event=>{
          const action=event.target.closest('button')?.dataset.report;
          if(!action||busy)return;
          if(action==='refresh')return refresh();
          const request={action,expected_version:state.version,expected_revision:state.revision};
          if(action==='configure'){
            if(!confirm('Request read-only sharing with VP3 workspace #'+workspace+'? '+
              (active?'Removing a dataset stops its sharing immediately and clears its pending events. Other approved queues continue. New datasets need owner approval.':
                'The workspace owner must approve before receiving any reports.')))return;
            Object.assign(request,{scopes:selected(),confirmed:true});
            if(selected().includes('vinyl'))request.vinyl_threshold=Number(threshold.value);
          }else if(action==='disable'&&!confirm('Stop sharing and clear pending report events? Your site records and music stay intact.'))return;
          refresh(request);
        };
      } catch(error) {
        body.innerHTML='<p role="alert">'+esc(error.message)+'</p><button class="secondary" type="button">Refresh status</button>';
        body.onclick=event=>{if(event.target.closest('button'))refresh();};
      } finally {busy=false;}
    }
    box.ontoggle=()=>{if(box.open&&!body.childElementCount)refresh();};
  }
  async function mount(panel) {
    let c, managed = false;
    panel.onclick = null;
    panel.innerHTML = '<p role="status">Checking VP3…</p>';
    try {
      const status = await api('vp3-music.php?action=status');
      c = status.connection;
      if (!panel.isConnected) return;
      managed = status.managed_available===true;
      if (!status.pending && status.pending_pair?.expires_at*1000 > Date.now()) {
        pendingApproval(panel,c,status.pending_pair);
        return;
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
      else panel.innerHTML = '<div class="vpc-start">'+mark+'<div><h2>Connect to VP3</h2><p>Bring your catalog, streaming and listening reports together.</p></div></div><footer>'+
        '<button type="button" class="primary" data-vpc="login">Log in with VP3</button></footer>';
    } catch (error) {
      panel.innerHTML = '<h2>VP3 connection unavailable</h2><p role="alert">'+esc(error.message)+'</p>'+
        '<footer><button class="secondary" type="button" data-vpc="refresh">Refresh</button>'+
        (c?.configured ? '<button class="primary" type="button" data-vpc="login">Reconnect</button><button class="secondary" type="button" data-vpc="import">VP3 Music</button><button class="danger" type="button" data-vpc="disconnect">Disconnect</button>':'')+'</footer>';
    }
    const readSecurity = securityControls(panel,c,managed);
    const tools=document.createElement('div');
    tools.className='vc-tools';
    tools.innerHTML='<button type="button" class="secondary" data-vp3-health aria-haspopup="dialog">Connection health</button>'+
      (c?.security === 'standard' ? '' : '<button type="button" class="secondary" data-vp3-campaigns aria-haspopup="dialog">Campaign rehearsal</button>')+
      '<a class="secondary" href="../vp3-edition.html" target="_blank" rel="noopener noreferrer">Offline edition studio ↗</a>';
    panel.append(tools);
    if(c?.configured)siteReports(panel);
    panel.onclick = async event => {
      const button = event.target.closest('[data-vpc]');
      if (!button || button.disabled) return;
      switch (button.dataset.vpc) {
        case 'login': return login(panel,c,readSecurity());
        case 'refresh': return mount(panel);
        case 'publish': return window.SFVP3MusicAdmin.openPublish();
        case 'import': return ctx.openView('vp3-music');
        case 'disconnect':
          if (!confirm('Disconnect this site? VP3 streams here will stop. Published songs stay on VP3. '+
              (c.security ? 'Stoneward will also request revocation on VP3.' : 'Revoke access in VP3 Sites to invalidate the credential.'))) return;
          button.disabled = true;
          try {
            const result = await post(c,'disconnect',{ request_id:crypto.randomUUID() });
            await mount(panel);
            const notice = document.createElement('p');
            notice.setAttribute('role','status');
            notice.textContent = result.remote_revoked === true
              ? 'Disconnected. VP3 confirmed revocation.'
              : 'Disconnected locally. Check Sites & streaming in VP3 and revoke the registration there.';
            panel.prepend(notice);
          } catch (error) {
            button.disabled = false;
            if (error.payload?.code === 'import_pending') await mount(panel);
            ctx.say(error.message);
          }
      }
    };
  }
  window.addEventListener('pageshow',event => {
    if (event.persisted && location.hash==='#vp3-return') location.reload();
  });
  if(location.hash==='#vp3-return'){
    // Settings can now load this module after the document's load event.
    let attempt=0;
    const resume=()=>{
      if(document.querySelector('[data-settings-tab="vp3"]')){
        history.replaceState(null,'',location.pathname+location.search);
        window.SFSettingsTabs.open('vp3');
      }else if(++attempt<100)setTimeout(resume,100);
    };
    if(document.readyState==='complete')resume();
    else window.addEventListener('load',resume,{once:true});
  }
  window.SFVP3Connect = { mount, async open() {
    if (ctx.app.view !== 'settings') await ctx.openView('settings');
    await window.SFSettingsTabs.open('vp3');
  }};
})();
