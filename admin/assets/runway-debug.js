/* Safe diagnostics and budget checks stay separate from private video production data. */
(() => {
  'use strict';
  const version=document.currentScript?.dataset.build;
  let modal,opener,catalog,quality,settingsPanel,report,csrf,timer,live=true,generation=0,sequence=0,lastKey=0;
  let denied=false,reading=false,listenerRefresh=false,operation='',lastProbe=0,probeFailed=false,keyStamp=null,renderStamp='';
  const $=part=>modal.querySelector('#runwayDebug'+part);
  const titles={trigger:'Listener request',connection:'Connection',reference:'Reference image',analysis:'Image analysis',script:'Script',
    budget:'Budget',scene:'Scene image',portrait:'Portrait',casting:'Avatar setup',video:'Video',avatar:'Lip sync',voice:'Voice',poll:'Task status',download:'Download',delivery:'Delivery',
    storage:'Storage',studio:'Studio',settings:'Provider settings',writing:'Writing',review:'Review'};
  const time=value=>new Date(value*1000).toLocaleTimeString([], {hour:'2-digit',minute:'2-digit',second:'2-digit'});
  const credits=value=>value.toLocaleString(undefined,{maximumFractionDigits:8})+(value===1?' credit':' credits');
  const unsaved=()=>!!document.querySelector('#runwayKeyNotice:not([hidden])');
  const element=(tag,copy,cls='')=>{
    const el=document.createElement(tag);
    el.textContent=copy;
    el.className=cls;
    return el;
  };
  const replace=(part,nodes)=>$(part).replaceChildren(...nodes);
  function build(){
    modal=document.createElement('dialog');
    modal.id='runwayDebug';
    modal.setAttribute('aria-labelledby','runwayDebugTitle');
    modal.innerHTML=`<div class="rd-shell">
      <header class="rd-head">
        <div><div class="rd-kicker">Stonefellow Admin &nbsp; / &nbsp; DDD</div><h1 id="runwayDebugTitle">Video production</h1></div>
        <div class="rd-tools">
          <button type="button" data-vp3-health aria-haspopup="dialog">VP3 Connect</button>
          <button type="button" data-vp3-campaigns aria-haspopup="dialog">Campaign rehearsal</button>
          <button id="runwayDebugDirector" aria-haspopup="dialog">Smart Video Director</button>
          <button id="runwayDebugConnection" aria-haspopup="dialog">Connection</button>
          <button id="runwayDebugLive" aria-pressed="true">Live</button>
          <button id="runwayDebugRefresh">Refresh</button><button id="runwayDebugCopy">Copy report</button>
        </div>
        <button id="runwayDebugClose" aria-label="Close video production" title="Close (Esc)">Close &nbsp; ×</button>
      </header>
      <main class="rd-body">
        <div id="runwayQualityStudio"></div>
        <div class="rd-stamp"><span id="runwayDebugTime"></span><span id="runwayDebugNote" role="status"></span></div>
        <section id="runwayDebugListener" aria-label="Listener messages" hidden>
          <div id="runwayDebugListenerInfo"></div>
          <div id="runwayListenerControls" hidden></div>
        </section>
        <div id="runwayVoiceStudio"></div>
        <div class="rd-production">
          <section id="runwayDebugRecentSection" aria-label="Recent renders"></section>
          <aside aria-label="Render budget"><div id="runwayDebugHealth" class="rd-metrics"></div></aside>
        </div>
        <section class="rd-legacy" id="runwayDebugLegacy" hidden><div>
          <strong id="runwayDebugLegacyAmount"></strong>
          <span>Review <a href="https://dev.runway.com/" target="_blank" rel="noopener noreferrer">Runway request history</a> first. Only release a deleted request you verified was rejected.</span>
        </div><button id="runwayDebugReview">Review reservation</button></section>
        <section id="runwayDebugCatalogSection" aria-label="Private video catalog"></section>
        <section aria-labelledby="runwayDebugPlaybackTitle">
          <div class="rd-title"><h2 id="runwayDebugPlaybackTitle">Playback timeline</h2>
            <select id="runwayDebugPlaybackRender" aria-label="Listener render"></select></div>
          <div id="runwayDebugPlayback"></div>
        </section>
        <section><div class="rd-title"><h2>Render history</h2><span id="runwayDebugMode"></span></div>
          <div id="runwayDebugJobs"></div></section>
        <section><div class="rd-title"><h2>Activity</h2><select aria-label="Filter activity" id="runwayDebugFilter">
          <option value="all">All events</option><option value="issues">Errors and warnings</option><option value="error">Errors only</option>
        </select></div><div id="runwayDebugEvents"></div></section>
        <p class="rd-foot">Up to 120 events from the past 24 hours. Connection checks appear in Connection. Reports omit keys, videos, titles, names, prompts and voice scripts.</p>
        <textarea id="runwayDebugText" aria-label="Report for manual copying" readonly hidden></textarea>
      </main>
      <dialog id="runwayDebugConnectionDialog" class="rd-popup" aria-labelledby="runwayConnectionTitle">
        <div class="rd-popup-head"><div><div class="rd-kicker">Runway ML</div><h2 id="runwayConnectionTitle">Connection</h2></div>
          <button id="runwayDebugConnectionClose" aria-label="Close connection">Close &nbsp; ×</button></div>
        <section class="rd-last"><div id="runwayDebugLast"></div><div>
          <button id="runwayDebugCheck">Check connection</button><small>Refresh API balance · No render</small>
        </div></section>
        <div id="runwayDebugConnectionNote" role="status"></div>
        <div id="runwayDebugChecks" class="rd-metrics"></div>
        <div class="rd-title"><h2>Connection activity</h2></div><div id="runwayDebugProbes"></div>
      </dialog>
    </div>`;
    document.body.append(modal);
    window.SFVideoDirector?.mount(modal,$('Director'));
    settingsPanel=window.SFRunwayListener?.mount(modal,{csrf:()=>csrf,unsaved,refresh:()=>{
      // A background read started before this edit must not restore the previous setting.
      if(reading)listenerRefresh=true;else refresh();
    }});
    catalog=window.SFRunwayCatalog?.mount(modal,{csrf:()=>csrf,unsaved,refresh,review:id=>quality?.open('Review',id),compare:toModels});
    quality=window.SFRunwayQuality?.mount(modal,{csrf:()=>csrf,unsaved,toModels,
      refresh:()=>{catalog?.refresh();refresh();},
      remix:id=>catalog?.remix(id)
    });
    $('Close').onclick=close;
    modal.addEventListener('cancel',event=>{
      if(event.target===modal){event.preventDefault();close();}
    });
    $('Connection').onclick=()=>$('ConnectionDialog').showModal();
    $('ConnectionClose').onclick=()=>$('ConnectionDialog').close();
    document.addEventListener('runway-voices-changed',()=>{
      if(!modal.open)return;
      catalog?.refresh();
      refresh();
    });
    $('Live').onclick=()=>{
      live=!live;
      $('Live').setAttribute('aria-pressed',String(live));
      $('Live').textContent=live?'Live':'Paused';
      if(live)refresh(true);else clearTimeout(timer);
    };
    $('Refresh').onclick=()=>refresh(true);
    $('Filter').onchange=renderEvents;
    $('PlaybackRender').onchange=renderPlayback;
    $('Copy').onclick=async()=>{
      if(!report)return;
      const text=JSON.stringify(report,null,2);
      try{
        await navigator.clipboard.writeText(text);
        $('Note').textContent='Report copied.';
      }catch{
        if(!modal.open)return;
        const field=$('Text');
        field.hidden=false;field.value=text;field.focus();field.select();
        $('Note').textContent='Copy the selected report below.';
      }
    };
    $('Check').onclick=()=>request('check');
    $('Review').onclick=()=>request('release_legacy');
  }
  function metric(title,value,caption,problem){
    const box=element('div','',problem?'rd-metric is-warning':'rd-metric');
    box.append(element('small',title),element('strong',value),element('span',caption));
    return box;
  }
  function renderEvents(){
    if(!report)return;
    const filter=$('Filter').value;
    const connection=e=>e.stage==='connection'||e.stage==='settings';
    const matches=e=>filter==='all'||e.level==='error'||(filter==='issues'&&e.level==='warning');
    const eventRow=e=>{
      const row=element('div','','rd-event');
      const source=element('div',titles[e.stage]||e.stage,'rd-source');
      source.append(element('small',[e.scope,e.ref].filter(Boolean).join(' · ')));
      const code=element('div',e.http?'HTTP '+e.http:'','rd-code');
      if(e.ms!=null)code.append(element('small',e.ms.toLocaleString()+' ms'));
      row.append(element('time',time(e.time)),element('span',e.level,'rd-label is-'+e.level),source,code,element('span',e.message,'rd-msg'));
      return row;
    };
    const probes=report.events.filter(connection).slice(0,10).map(eventRow);
    replace('Probes',probes.length?probes:[element('p','No connection activity recorded yet.','rd-empty')]);
    const rows=report.events.filter(e=>!connection(e)&&matches(e)).map(eventRow);
    replace('Events',rows.length?rows:[element('p',filter==='all'?'No video activity recorded yet.':'No matching issues.','rd-empty')]);
  }
  function renderListener(){
    const listener=report.listener;
    $('Listener').hidden=!listener;
    settingsPanel?.update(report);
    if(!listener){replace('ListenerInfo',[]);return;}
    const {status,reason,admin,last}=listener;
    const statusClass=status==='on'?'ok':status==='blocked'?'error':'warning';
    const title=element('div','','rd-listener-title');
    title.append(element('strong','Listener messages'),element('span',status,'rd-label is-'+statusClass));
    const current=element('div','');
    current.append(title,element('div',reason));
    const missing=[];
    if(admin){
      if(!admin.history)missing.push('enable listening history');
      if(!admin.personalization)missing.push('enable personalization');
      if(!admin.firstName)missing.push('add a first name to your display name');
    }
    if(!admin||missing.length)current.append(element('div',admin?'Your Admin account · '+missing.join(' · '):
      'Your Admin account · Listening eligibility unavailable','is-warning'));
    const latest=element('div','');
    latest.append(element('strong','Last listener request'+(last?' · '+time(last.time):'')));
    if(last?.beforeSettings)latest.append(element('small','Before settings changed'));
    const empty=status==='on'?'No listener request in recent activity. Reload the music page and play a full song without seeking.':
      'No listener request in recent activity.';
    latest.append(element('div',last?.message||empty,last&&!last.beforeSettings?'is-'+last.level:''));
    replace('ListenerInfo',[current,latest]);
  }
  function renderPlayback(){
    const jobs=report.jobs.filter(job=>job.playback);
    const select=$('PlaybackRender');
    select.hidden=!jobs.length;
    const key=jobs.map(job=>job.ref).join(',');
    if(select.dataset.refs!==key){
      const previous=select.value;
      select.replaceChildren(new Option('Latest listener render',''),...jobs.map(j=>new Option(time(j.created)+' · '+j.ref,j.ref)));
      select.dataset.refs=key;
      if(jobs.some(j=>j.ref===previous))select.value=previous;
    }
    const job=jobs.find(j=>j.ref===select.value)||jobs[0];
    if(!job){
      replace('Playback',[element('p','Live listener videos from the past 24 hours appear here. Replays and admin tests are excluded.','rd-empty')]);
      return;
    }
    const {steps,nextPlay}=job.playback;
    const status=job.state==='ready'&&!job.available?'media unavailable':job.state;
    const tone=status==='ready'?'is-ok':['failed','media unavailable'].includes(status)?'is-error':'is-info';
    const summary=element('div','','rd-render-summary');
    const generation=steps.length?job.stages.filter(stage=>!stage.startsWith('Delivery ·')):job.stages;
    summary.append(element('strong',time(job.created)+' · '+job.ref),
      element('span','Render '+status+' · '+job.progress+'%','rd-label '+tone),
      element('small',generation.join('  /  '),'rl-detail rd-stages'));
    const list=element('ol','','rd-playback-steps');
    for(const step of steps){
      const error=['videoError','voiceError','stalled','failed'].includes(step.event);
      const warning=['waiting','interrupted','blocked','voiceBlocked'].includes(step.event);
      const item=element('li','',error?'is-error':warning?'is-warning':'');
      item.append(element('time','+'+(step.ms/1000).toFixed(2)+'s'),element('span',step.label));
      list.append(item);
    }
    const nodes=[summary];
    if(steps.length)nodes.push(list);
    else nodes.push(element('p',job.state==='ready'?'No playback reported.':'Playback requires a ready render.','rd-empty'));
    if(steps.length||nextPlay)nodes.push(element('small',nextPlay?'A subsequent song start was confirmed by listening history.':
      'No subsequent song start confirmed yet.',nextPlay?'rd-handoff is-ok':'rd-handoff'));
    replace('Playback',nodes);
  }
  function render(){
    const {checks:c,settings:s,jobs,events,balance:b}=report;
    $('Time').textContent='Updated '+time(report.time)+' · '+(report.build||'Runway ML');
    $('Copy').disabled=false;
    renderListener();
    const probe=events.find(e=>e.stage==='connection'&&['ok','error'].includes(e.level)||e.stage==='settings'&&e.level==='ok');
    const latest=probe?.stage==='connection'?probe:null;
    // A successful balance check resolves an earlier key error. Keep history in Activity.
    const settingsEvent=events.find(e=>e.stage==='settings'||e.stage==='connection'&&e.level==='ok');
    const lastError=events.find(e=>e.level==='error'&&(e===latest||e===settingsEvent));
    const remaining=s?s.budget-s.reserved:0;
    const missing=!c.enabled||!c.configured;
    const known=!missing&&Number.isFinite(b?.credits)&&b.checkedAt;
    const stale=b?.stale||probeFailed;
    const checking=operation==='balance'||operation==='check';
    if(!checking&&!probeFailed&&!unsaved())$('ConnectionNote').textContent=known?
      (stale?'Last known balance · ':'Available on Runway · ')+credits(b.credits)+' · '+time(b.checkedAt):'';
    const cost=s?.mode==='auto'?s.personalCost??s.cost:s?.cost;
    const low=known&&!stale&&s&&b.credits<cost;
    const fault=!c.index?'The job index could not be read. Check the Runway cache and restore it from backup if necessary.':
      !c.storage?'The Runway cache is not writable. Check the storage folder permissions.':
      !c.curl?'Enable the PHP cURL extension to contact Runway.':
      missing?'Save and enable your Runway developer key in AI Providers.':
      !c.banners?'Check your published banner files in Settings.':
      s&&s.today>=s.daily?'The daily render limit has been reached. It resets at midnight UTC.':
      s&&remaining<cost?'The remaining local credit budget is too low for a fresh video and voice.':
      low?'Your Runway API balance is below the estimate for a new video and voice.':'';
    const errorLabel=lastError?[titles[lastError.stage]||lastError.stage,lastError.http?'HTTP '+lastError.http:'',time(lastError.time)].filter(Boolean).join(' · '):'';
    const problem=fault||lastError?.message;
    const label=fault?'Configuration':lastError?'Last error · '+errorLabel:'Runway ML';
    $('Connection').dataset.health=problem?'error':latest?'ok':'unknown';
    $('Last').className=problem?'is-error':'';
    replace('Last',[element('small',label),element('strong',problem||(latest?.level==='ok'?'Saved key connected.':'No current issues detected.')),
      element('span',latest?'Last connection check at '+time(latest.time)+' · '+(latest.level==='ok'?'Succeeded':'Failed'):'Check the saved key to verify API access and see your credit balance.')]);
    const health=c.curl&&c.storage&&c.index;
    replace('Health',[
      metric('Runway API balance',known?credits(b.credits):checking?'Checking…':'Unavailable',
        known?(stale?'Last known · ':'Checked ')+new Date(b.checkedAt*1000).toLocaleString():
        missing?'Save and enable a developer key':checking?'Reading from Runway':'Check connection for a balance',!known||stale||low),
      metric('Stoneward budget',s?credits(Math.max(0,remaining))+' left':'Unavailable',
        s?s.reserved.toLocaleString()+' of '+s.budget.toLocaleString()+' reserved locally':'Local budget unavailable',!s||remaining<cost),
      metric('Daily renders',s?s.today+' / '+s.daily:'Unavailable','Resets at midnight UTC',!s||s.today>=s.daily)
    ]);
    replace('Checks',[
      metric('Runway API',missing?(c.configured?'Disabled':'No key'):latest?(latest.level==='ok'?'Connected':'Check failed'):'Unchecked',
        c.updated?'Settings saved '+new Date(c.updated).toLocaleString():'Developer project key',missing||latest?.level==='error'),
      metric('Banner analysis',c.banners==null?'Unavailable':c.analyzed+' / '+c.banners+' cached',c.chat.join(' · ')||'Local writing only',!c.chat.length),
      metric('Server',health?'Ready':'Check host','PHP cURL '+(c.curl?'on':'off')+' · Cache '+(c.storage&&c.index?'ready':'unavailable'),!health)
    ]);
    if(s?.released)$('Health').children[1].append(element('span',credits(s.released)+' released locally','rd-released'));
    $('Legacy').hidden=!s||!(s.legacyUnlinked>=s.cost);
    if(!$('Legacy').hidden)$('LegacyAmount').textContent=credits(s.legacyUnlinked)+' in older reservations without matching jobs';
    if(s)document.getElementById('runwayStudio')?.dispatchEvent(new CustomEvent('runway-budget',{detail:s}));
    $('Mode').textContent=s?({off:'Admin previews only',auto:'Personal messages',library:'Saved personal videos only'})[s.mode]+' · '+s.voice:'';
    const records=jobs.map(j=>{
      const row=element('div','','rd-job');
      const meter=element('progress','');meter.max=100;meter.value=j.progress;meter.setAttribute('aria-label','Render progress');
      const state=j.state==='ready'&&!j.available?'media unavailable':j.state;
      const status=element('span',state,'rd-label '+(state==='ready'?'is-ok':state==='failed'||state==='media unavailable'?'is-error':'is-info'));
      const detail=[j.scope,j.ref,j.writer,j.seconds?j.seconds+'s'+(j.loop?' loop':''):'',j.words?j.words+' words':'',
        j.reuse?'Saved shot':'',j.retry?j.retry+' retries':'',
        j.reserved?credits(j.reserved)+' reserved':'',j.released?credits(j.released)+' released':''].filter(Boolean).join(' · ');
      row.append(element('time',time(j.created)),status,element('strong',detail),element('span',titles[j.stage]||j.stage),meter,element('span',j.progress+'%'));
      if(j.stages?.length)row.append(element('span',j.stages.join('  /  '),'rl-detail rd-stages'));
      if(j.message)row.append(element('span',j.message,'rd-job-note'));
      return row;
    });
    replace('Jobs',records.length?records:[element('p','No drafts or renders yet. A private test will appear here when you create a draft.','rd-empty')]);
    renderPlayback();
    renderEvents();
  }
  function controls(){
    const c=report?.checks;
    const busy=reading||!!operation;
    $('Refresh').disabled=busy;
    $('Review').disabled=busy||!csrf;
    $('Check').disabled=busy||!csrf||!c?.enabled||!c.configured;
  }
  function schedule(){
    clearTimeout(timer);
    if(!denied&&live&&modal.open)timer=setTimeout(refresh,5000);
  }
  // A local refresh runs every five seconds. Balance reads are gated by the server's
  // freshness flag, the saved key, accepted tasks and the one-minute polling interval.
  function needsBalance(){
    // Keep the underlying dashboard local while either rehearsal is open.
    if(quality?.simulating()||document.getElementById('sdDialog')?.open)return false;
    const {checks:c,balance,jobs}=report;
    const stamp=[c.updated,c.enabled,c.configured].join('/');
    const opened=keyStamp!==stamp;
    if(opened||!balance?.stale)probeFailed=false;
    keyStamp=stamp;
    const active=jobs.some(j=>!['ready','failed','draft'].includes(j.state));
    const renders=jobs.filter(j=>!['draft','queued','sending'].includes(j.state)).map(j=>
      [j.ref,j.stage,['ready','failed'].includes(j.state)?j.state:'active'].join('/')).join('|');
    const changed=renders!==renderStamp;
    renderStamp=renders;
    return balance?.stale&&csrf&&c.enabled&&c.configured&&c.curl&&!unsaved()&&!probeFailed&&
      (opened||(live&&(changed||active&&Date.now()-lastProbe>=60000)));
  }
  async function refresh(manual=false){
    if(denied&&!manual)return;
    if(!modal.open||reading||operation)return;
    const token=generation;
    clearTimeout(timer);reading=true;controls();
    let auto=false;
    try{
      const res=await fetch('api/runway-debug.php',{cache:'no-store',credentials:'same-origin'});
      if(!modal.open||generation!==token)return;
      if([401,403,429].includes(res.status)){
        denied=true;live=false;listenerRefresh=false;csrf=null;
        $('Live').setAttribute('aria-pressed','false');$('Live').textContent='Paused';
        $('Time').textContent='Live updates paused (HTTP '+res.status+'). Check access before refreshing.';
        return;
      }
      const data=await res.json();
      if(!res.ok||!data.ok)throw new Error();
      if(!modal.open||generation!==token||listenerRefresh)return;
      denied=false;report=data.report;csrf=data.csrf;
      if(version)report.build='Stoneward v'+version;
      if(unsaved())$('Note').textContent='Save Runway changes first. This report uses the saved key.';
      else if(manual)$('Note').textContent='Report refreshed.';
      auto=needsBalance();
      render();
      catalog?.observe(report.jobs,manual);
    }catch{
      if(generation===token){
        $('Time').textContent='Update failed. Check your Admin session and reload.';
        csrf=null;
      }
    }finally{
      if(generation===token){
        reading=false;controls();
        if(listenerRefresh){listenerRefresh=false;refresh();}
        else if(auto)request('balance');else schedule();
      }
    }
  }
  async function request(action){
    if(!modal.open||!csrf||operation||reading)return;
    const release=action==='release_legacy';
    if(!release&&unsaved()){
      $('ConnectionNote').textContent='Save your Runway changes in AI Providers first.';return;
    }
    const token=generation;
    const body={action};
    clearTimeout(timer);operation=action;controls();
    try{
      if(release){
        const {legacyUnlinked,cost}=report.settings;
        if(!(legacyUnlinked>=cost))return;
        const confirmed=await window.SFAdminConfirm.ask({
          title:'Release '+credits(cost)+' from the local budget?',
          description:'Confirm that one deleted video request was rejected before Runway accepted it. Keep successful and uncertain requests counted. This updates Stoneward only. It cannot refund Runway credits.',
          actionLabel:'Confirm rejected request',danger:true
        });
        if(!confirmed||token!==generation)return;
        body.expected=legacyUnlinked;
        body.confirmed=true;
        $('Note').textContent='Updating the local budget…';
      }else{
        lastProbe=Date.now();
        $('ConnectionNote').textContent='Checking the Runway API balance…';
        render();
      }
      const res=await fetch('api/runway.php',{method:'POST',credentials:'same-origin',cache:'no-store',
        headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(body)});
      const data=await res.json();
      if(generation!==token)return;
      const ok=res.ok&&data.ok;
      if(!release)probeFailed=!ok;
      if(release)$('Note').textContent=ok?credits(report.settings.cost)+' released from the local budget.':data.message||'Request failed.';
      else $('ConnectionNote').textContent=ok?credits(data.balance)+' available on Runway.':data.message||'Check connection activity.';
    }catch{
      if(generation===token){
        if(!release)probeFailed=true;
        $(release?'Note':'ConnectionNote').textContent='Could not verify the result. Check your connection and refresh.';
      }
    }finally{
      if(generation===token){operation='';refresh();}
    }
  }
  function toModels(id){
    close();
    document.dispatchEvent(new CustomEvent('runway-open-test',{detail:{id}}));
  }
  document.addEventListener('runway-open-quality',({detail})=>{
    open(document.activeElement);
    quality?.open('Avatar',detail?.id||'',detail?.models);
  });
  function open(target){
    if(modal?.open)return;
    if(!modal)build();
    if(target?.closest('#adminProfileDropdown')){
      target=document.getElementById('adminProfileToggle');target.click();
    }
    opener=target;
    generation++;denied=false;reading=listenerRefresh=false;operation='';keyStamp=null;
    $('Time').textContent='Reading video activity…';
    $('Copy').disabled=$('Check').disabled=true;
    $('Filter').value='all';
    modal.showModal();
    document.documentElement.classList.add('rd-open');
    $('Close').focus({preventScroll:true});
    modal.scrollTop=0;
    window.SFRunwayVoices?.open();
    refresh();
  }
  function close(){
    generation++;clearTimeout(timer);
    window.SFRunwayVoices?.close();
    modal.querySelector('#sdDialog')?.close();
    settingsPanel?.close();
    $('Listener').hidden=true;
    quality?.close();
    catalog?.close();
    $('ConnectionDialog').close();
    report=csrf=null;
    $('Legacy').hidden=true;
    document.documentElement.classList.remove('rd-open');
    modal.close();
    delete $('Connection').dataset.health;
    delete $('PlaybackRender').dataset.refs;
    for(const id of ['ListenerInfo','Last','Health','Checks','Jobs','PlaybackRender','Playback','Events','Probes','Note','ConnectionNote','Time','Mode','LegacyAmount'])$(id).replaceChildren();
    $('Text').value='';$('Text').hidden=true;
    if(opener?.isConnected)opener.focus({preventScroll:true});
    document.dispatchEvent(new Event('runway-quality-closed'));
  }
  // DDD is available from every Admin view. Defer video tooling until invoked.
  async function launch(target){
    try{
      await window.SFAdminModules?.load('ai');
      open(target);
    }catch(error){
      window.STONEFELLOW_ADMIN_CONTEXT?.say('Video production unavailable. '+error.message);
    }
  }
  document.addEventListener('click',event=>{
    const target=event.target.closest('[data-runway-debug]');
    if(target)void launch(target);
  });
  document.addEventListener('keydown',event=>{
    if(modal?.open){
      if(event.key==='Escape'&&event.target.closest?.('dialog')===modal){event.preventDefault();event.stopPropagation();close();}
      return;
    }
    const target=event.target;
    if(event.isComposing||event.repeat||event.altKey||event.ctrlKey||event.metaKey||target.isContentEditable||
      target.closest?.('input,textarea,select,[role="textbox"],[role="searchbox"]')||event.key.toLowerCase()!=='d'){
      sequence=0;return;
    }
    const now=performance.now();
    sequence=now-lastKey<1500?sequence+1:1;
    lastKey=now;
    if(sequence===3){event.preventDefault();sequence=0;void launch(document.activeElement);}
  },true);
})();
