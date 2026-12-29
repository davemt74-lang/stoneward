(() => {
  'use strict';
  const ctx=window.STONEFELLOW_ADMIN_CONTEXT;
  if(!ctx)return;
  const {api,esc}=ctx;
  const safe=x=>esc(String(x??'—'));
  const time=t=>t?new Date(t).toLocaleString():'No activity';
  const names={pair_start:'Requested sign-in',pair_poll:'Approval check',pair_cancel:'Closed login',
    dashboard:'Workspace',connect:'Site access',publish:'Publication',import:'Import',
    sync_run:'Catalog sync',disconnect:'Disconnected',recovery_policy:'Playback policy',
    artist_preview:'Artist preview',artist_submit:'Artist submission',artist_withdraw:'Artist withdrawal',edition_pilot:'Edition rehearsal'};
  const phases={unconfirmed:'Arrival unconfirmed',arrived:'Reached VP3',signin:'Sign-in needed',review:'Waiting for approval',
    approved:'Approved · confirming access',proof_failed:'Site proof failed',connected:'Credential saved',ok:'Complete'};
  function health(){
    const d=document.createElement('dialog');
    d.className='vpc vpc-dialog vc-health'; d.setAttribute('aria-label','VP3 connection health');
    d.innerHTML='<header><div><div class="eyebrow">VP3 Connect &nbsp; / &nbsp; DDD</div><h2>Connection health</h2></div><button type="button" aria-label="Close">×</button></header>'+
      '<div role="status"></div><div data-report></div>'+
      '<footer><button type="button" class="primary">Run checks</button><button type="button" class="secondary" disabled>Copy report</button></footer>';
    const [close,check,copy]=d.querySelectorAll('button');
    const status=d.querySelector('[role=status]'),body=d.querySelector('[data-report]');
    close.onclick=()=>d.close();d.addEventListener('close',()=>d.remove(),{once:true});
    document.body.append(d);d.showModal();
    check.onclick=async()=>{
      check.disabled=copy.disabled=true;
      status.textContent='Checking both services without changing the catalog…';body.replaceChildren();
      try{
        const r=await api('vp3-music.php',{action:'connect_health'});
        if(!d.open)return;
        const issues=[];
        if(r.problem)issues.push(r.remedy);
        else if(!r.compatible)issues.push('Install the matching VP3 Connect update for hostname sign-in.');
        else if(!r.schema||!r.tools)issues.push('Update VP3 and run Database Upgrade to enable the new tools.');
        else if(r.outbound_available===false)issues.push('Update VP3 and run Database Upgrade to use outbound connections.');
        if(r.renewal_pending)issues.push('Check renewal in Settings → VP3 Connect before access expires.');
        if(!r.catalog)issues.push('The local catalog cannot be read. Sign-in diagnostics are still available.');
        if(r.import_pending)issues.push('Finish or discard the pending import before reconnecting.');
        if(r.remote_revocation)issues.push('Disconnected locally. Check revocation in VP3 Sites & streaming.');
        const listener={configured:'Files and address ready',missing_files:'Files missing',wrong_host:'Address mismatch',missing_address:'Set site address'};
        if(r.listener_setup==='missing_files')issues.push('Install the complete Stoneward update to add personal listening.');
        if(r.listener_setup==='missing_address')issues.push('Set your public HTTPS base URL in Customer Accounts or finish connecting the artist site.');
        if(r.listener_setup==='wrong_host')issues.push('Open this site at its configured public HTTPS address.');
        const facts=[['Stoneward','v'+r.build],['VP3 Connect',r.provider||'Unconfirmed'],['API and schema',r.compatible&&r.schema&&r.tools?'Ready':'Check setup'],
          ['Connection access',r.access==='verified'?'Confirmed':r.access],['Publishing',r.publishing==null?'Unknown':r.publishing?'Allowed':'Off'],
          ['Media availability',r.ready==null?'Unknown':r.ready+' of '+r.selected+' selected'],
          ['Listener setup',listener[r.listener_setup]||'Unchecked'],['Last stream',time(r.last_stream_ms)],['Check time',r.duration_ms+' ms']];
        if(r.hosting) {
          facts.push(['VP3-only streaming',r.hosting.current+' current · '+r.hosting.pending+' pending'],
            ['Hosting review',r.hosting.needs_verification+' need re-verification · '+r.hosting.unavailable+' unavailable']);
          if(r.hosting.pending||r.hosting.needs_verification)
            issues.push('Open VP3 Music → Publish to VP3 → Streaming host to review the existing VP3 copies.');
        }
        if(r.outbound_available!==undefined)facts.push(['Outbound setup',r.outbound_available?'Ready':'Update required']);
        const security={standard:'Standard · domain unverified',https:'Enhanced · HTTPS',dns:'Enhanced · DNS',managed:'Enhanced · VP3 managed'};
        if(Object.hasOwn(security,r.security))facts.push(['Security',security[r.security]],['Access period',r.ttl_days+' days'],
          ['Access expires',time(r.expires_ms)],['Renewal',r.renewal_pending?'Pending':'Automatic']);
        status.textContent='Checked '+time(r.checked)+' · Read only';
        body.innerHTML='<div class="vc-grid">'+facts.map(([k,v])=>'<div><small>'+safe(k)+'</small><strong>'+safe(v)+'</strong></div>').join('')+'</div>'+
          issues.map(s=>'<p class="vc-warning">'+safe(s)+'</p>').join('')+'<p>Listener setup checks local files and the site address. Each listener grants access separately in Account → VP3 Connections. Use Test connection in VP3 Chat to test access from VP3.</p><h3>Recent checks</h3>'+
          (r.events.length?r.events.map(x=>'<div class="vc-row"><span>'+safe(names[x.step]||x.step)+'<small>'+safe(time(x.time))+'</small></span><strong>'+safe(phases[x.result]||x.result.replaceAll('_',' '))+'</strong><small>'+safe(x.ms)+' ms · '+safe(x.ref)+'</small></div>').join(''):'<p>No recent requests. Start in Settings → VP3 Connect.</p>');
        copy.disabled=false;
        copy.onclick=async()=>{
          try{await navigator.clipboard.writeText(JSON.stringify(r,null,2));status.textContent='Report copied without credentials or sign-in links.';}
          catch{status.textContent='Select the report below.';const raw=document.createElement('textarea');raw.readOnly=true;raw.value=JSON.stringify(r,null,2);body.prepend(raw);raw.select();}
        };
      }catch(e){status.textContent=e.message;}finally{check.disabled=false;}
    };
    check.click();
  }
  document.addEventListener('click',e=>{if(e.target.closest('[data-vp3-health]'))health()});
  const labels={bio:'Artist biography',photo:'Artist portrait',releases:'Public releases',shows:'Upcoming shows',merch:'Available merchandise',knowledge:'Approved agent notes'};
  function artist(panel,send,allowed){
    panel.innerHTML='<h3>Artist details</h3><p>Choose what to send for the artist to approve in VP3. Account names and listener information stay separate.</p>'+
      '<div class="vc-preview"></div><p role="status"></p><div class="vc-tools"><button type="button" class="primary" disabled>Send for review</button><button type="button" class="secondary" disabled>Withdraw all</button><button type="button" class="secondary">Refresh preview</button></div>';
    const [submit,withdraw,refresh]=panel.querySelectorAll('button');
    const status=panel.querySelector('[role=status]'),preview=panel.querySelector('.vc-preview');
    let info;
    const keys=()=>Array.from(preview.querySelectorAll('input:checked'),x=>x.value);
    const enable=()=>{submit.disabled=!info||!allowed||!keys().length;withdraw.disabled=!info?.remote?.active;refresh.disabled=false;};
    preview.onchange=enable;
    async function act(action){
      submit.disabled=withdraw.disabled=refresh.disabled=true;preview.inert=true;
      status.textContent='Checking public details…';
      try{
        const data=await send({action,...(action==='artist_preview'?{}:{version:info.remote.version,review:info.review,fields:action==='artist_submit'?keys():[]})});
        info=data;
        preview.innerHTML=Object.entries(labels).map(([key,name])=>{
          const value=data.available[key],prior=data.remote.snapshot[key];
          return '<label><input type="checkbox" value="'+key+'" '+(!value||!allowed?'disabled':prior===value?'checked':'')+'><span><b>'+name+'</b><small>'+safe(value||'No eligible public content')+'</small>'+
            (prior&&prior!==value?'<small class="vc-warning">Previous submission · '+safe(prior)+'</small>':'')+'</span></label>';
        }).join('');
        status.textContent=(data.remote.active?(data.remote.approved?'Approved on VP3':'Waiting for the artist in VP3 → Sites & streaming'):'Sharing is off')+' · Revision '+data.remote.version+(!allowed?' · Enable publishing to submit.':'');
        enable();
      }catch(e){status.textContent=e.message;refresh.disabled=false;}finally{preview.inert=false;}
    }
    refresh.onclick=()=>act('artist_preview');
    submit.onclick=()=>{if(confirm('Confirm that you can share these fields. This replaces the previous submission and requires a new approval.'))act('artist_submit');};
    withdraw.onclick=()=>{if(confirm('Remove the shared fields from VP3 and its public agent?'))act('artist_withdraw');};
    refresh.click();
  }
  function edition(panel,send,allowed){
    panel.innerHTML='<h3>Offline editions</h3><p>Create a private .vp3 file and separate key. Only the file fingerprint goes to VP3 during a test. No order or charge is created.</p>'+
      '<div class="vc-tools"><a class="primary" href="../vp3-edition.html" target="_blank" rel="noopener noreferrer">Open studio ↗</a><label>Test file <input type="file" accept=".vp3"></label><button type="button" class="secondary" disabled>Rehearse delivery</button></div><p role="status"></p>';
    const file=panel.querySelector('input'),button=panel.querySelector('button'),status=panel.querySelector('[role=status]');
    if(!allowed){status.textContent='Enable publishing to rehearse delivery. The local studio is available now.';file.disabled=true;return;}
    let id;
    file.onchange=()=>{button.disabled=!file.files.length;status.textContent='';id=crypto.randomUUID();};
    button.onclick=async()=>{
      const f=file.files[0];
      button.disabled=file.disabled=true;
      try{
        if(!f||f.size<60||f.size>64*1024*1024||await f.slice(0,5).text()!=='VP3P\x01')throw Error('Choose a valid pilot edition up to 64 MiB.');
        const digest=Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',await f.arrayBuffer())),v=>v.toString(16).padStart(2,'0')).join('');
        const r=await send({action:'edition_pilot',request_id:id,edition:digest});
        status.textContent='Simulation complete · Unit '+r.unit+' · Receipt '+r.receipt+' · No payment';
      }catch(e){status.textContent=e.message;}finally{button.disabled=file.disabled=false;}
    };
  }
  function mount(panel,c,allowed){
    const send=payload=>api('vp3-music.php',{...payload,expected_revision:c.revision});
    const holder=document.createElement('section');holder.className='vc-workspace';
    const nav=document.createElement('div');nav.className='vc-switch';nav.setAttribute('role','group');nav.setAttribute('aria-label','Workspace tools');
    holder.append(nav);panel.append(holder);
    const views=[
      ['Song status',node=>window.SFVP3CatalogSync.mount(node,c)],
      ['Listening',node=>window.SFVP3Listening.mount(node,send)],
      ...(c.security==='standard'?[]:[
        ['Artist details',node=>artist(node,send,allowed)],
        ['Editions',node=>edition(node,send,allowed)]
      ])
    ];
    for(const [title,render] of views){
      const b=document.createElement('button'),node=document.createElement('div');
      b.type='button';b.textContent=title;b.setAttribute('aria-pressed','false');
      node.hidden=true;node.className='vc-pane';nav.append(b);holder.append(node);
      b.onclick=()=>{
        for(const pane of holder.querySelectorAll(':scope > .vc-pane'))pane.hidden=pane!==node;
        for(const item of nav.children)item.setAttribute('aria-pressed',String(item===b));
        if(!node.childElementCount)render(node);
      };
    }
  }
  window.SFVP3Tools={mount,health};
})();
