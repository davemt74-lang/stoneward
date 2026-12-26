/* Admin-only, read-only diagnostics. Only the explicit connection button contacts Runway. */
(() => {
  'use strict';
  const version=document.currentScript?.dataset.build;
  let modal,opener,report,csrf,timer,live=true,generation=0,sequence=0,lastKey=0;
  const $=part=>modal.querySelector('#runwayDebug'+part);
  const titles={connection:'Connection',reference:'Reference image',analysis:'Image analysis',script:'Script',
    budget:'Budget',video:'Video',voice:'Voice',poll:'Task status',download:'Download',delivery:'Delivery',
    storage:'Storage',studio:'Studio',settings:'Provider settings',writing:'Writing',review:'Review'};
  const time=value=>new Date(value*1000).toLocaleTimeString([], {hour:'2-digit',minute:'2-digit',second:'2-digit'});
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
    modal.innerHTML='<div class="rd-shell">'+
      '<header class="rd-head"><div><div class="rd-kicker">Stonefellow Admin &nbsp; / &nbsp; DDD</div><h1 id="runwayDebugTitle">Video diagnostics</h1></div>'+
      '<div class="rd-tools"><button id="runwayDebugLive" aria-pressed="true">Live</button><button id="runwayDebugRefresh">Refresh</button>'+
      '<button id="runwayDebugCopy">Copy report</button></div><button id="runwayDebugClose" aria-label="Close video diagnostics" title="Close (Esc)">Close &nbsp; ×</button></header>'+
      '<main class="rd-body"><div class="rd-stamp"><span id="runwayDebugTime"></span><span id="runwayDebugNote" role="status"></span></div>'+
      '<section class="rd-last"><div id="runwayDebugLast"></div><div><button id="runwayDebugCheck">Check connection</button><small>Saved key · No render</small></div></section>'+
      '<div id="runwayDebugHealth" class="rd-metrics"></div>'+
      '<section><div class="rd-title"><h2>Recent renders</h2><span id="runwayDebugMode"></span></div><div id="runwayDebugJobs"></div></section>'+
      '<section><div class="rd-title"><h2>Activity</h2><select aria-label="Filter activity" id="runwayDebugFilter"><option value="all">All events</option><option value="issues">Errors and warnings</option><option value="error">Errors only</option></select></div>'+
      '<div id="runwayDebugEvents"></div></section><p class="rd-foot">Up to 120 events from the past 24 hours. Times use your device clock. Reports omit keys, images, account names, prompts and voice scripts.</p>'+
      '<textarea id="runwayDebugText" aria-label="Report for manual copying" readonly hidden></textarea></main></div>';
    document.body.append(modal);
    $('Close').onclick=close;
    modal.addEventListener('cancel',event=>{event.preventDefault();close();});
    $('Live').onclick=()=>{
      live=!live;
      $('Live').setAttribute('aria-pressed',String(live));
      $('Live').textContent=live?'Live':'Paused';
      if(live)refresh();else clearTimeout(timer);
    };
    $('Refresh').onclick=()=>refresh(true);
    $('Filter').onchange=renderEvents;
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
    $('Check').onclick=check;
  }
  function metric(title,value,caption,problem){
    const box=element('div','',problem?'rd-metric is-warning':'rd-metric');
    box.append(element('small',title),element('strong',value),element('span',caption));
    return box;
  }
  function renderEvents(){
    if(!report)return;
    const filter=$('Filter').value;
    const rows=report.events.filter(e=>filter==='all'||e.level==='error'||(filter==='issues'&&e.level==='warning')).map(e=>{
      const row=element('div','','rd-event');
      const source=element('div',titles[e.stage]||e.stage,'rd-source');
      source.append(element('small',[e.scope,e.ref].filter(Boolean).join(' · ')));
      const code=element('div',e.http?'HTTP '+e.http:'','rd-code');
      if(e.ms!=null)code.append(element('small',e.ms.toLocaleString()+' ms'));
      row.append(element('time',time(e.time)),element('span',e.level,'rd-label is-'+e.level),source,code,element('span',e.message,'rd-msg'));
      return row;
    });
    replace('Events',rows.length?rows:[element('p',filter==='all'?'No video activity recorded yet.':'No matching issues.','rd-empty')]);
  }
  function render(){
    const {checks:c,settings:s,jobs,events}=report;
    $('Time').textContent='Updated '+time(report.time)+' · '+(report.build||'Runway ML');
    $('Copy').disabled=false;
    $('Check').disabled=!c.enabled||!c.configured||!csrf||checking;
    const probe=events.find(e=>e.stage==='connection'&&['ok','error'].includes(e.level)||e.stage==='settings'&&e.level==='ok');
    const latest=probe?.stage==='connection'?probe:null;
    const lastError=events.find(e=>e.level==='error');
    const failed=jobs.find(j=>j.state==='failed');
    const balance=s?s.budget-s.reserved:0;
    const missing=!c.enabled||!c.configured;
    const fault=!c.index?'The job index could not be read. Check the Runway cache and restore it from backup if necessary.':
      !c.storage?'The Runway cache is not writable. Check the storage folder permissions.':
      !c.curl?'Enable the PHP cURL extension to contact Runway.':
      missing?'Save and enable your Runway developer key in AI Providers.':
      !c.banners?'Check your published banner files in Settings.':
      s&&s.today>=s.daily?'The daily render limit has been reached. It resets at midnight UTC.':
      s&&balance<s.cost?'The remaining local credit budget is too low for a fresh video and voice.':'';
    const errorLabel=lastError?[titles[lastError.stage]||lastError.stage,lastError.http?'HTTP '+lastError.http:'',time(lastError.time)].filter(Boolean).join(' · '):'';
    const problem=fault||lastError?.message||failed?.message;
    const label=fault?'Configuration':lastError?'Last error · '+errorLabel:failed?'Last failed render':'Runway ML';
    $('Last').className=problem?'is-error':'';
    replace('Last',[element('small',label),element('strong',problem||'No recent errors recorded.'),
      element('span',latest?'Last connection check at '+time(latest.time)+' · '+(latest.level==='ok'?'Succeeded':'Failed'):'Check the saved key to verify API access and see your credit balance.')]);
    const health=c.curl&&c.storage&&c.index;
    replace('Health',[
      metric('Runway API',missing?(c.configured?'Disabled':'No key'):latest?(latest.level==='ok'?'Connected':'Check failed'):'Unchecked',
        c.updated?'Settings saved '+new Date(c.updated).toLocaleString():'Developer project key',missing||latest?.level==='error'),
      metric('Banner analysis',c.banners==null?'Unavailable':c.analyzed+' / '+c.banners+' cached',c.chat.join(' · ')||'Local writing only',!c.chat.length),
      metric('Daily renders',s?s.today+' / '+s.daily:'Unavailable',s?s.reserved.toLocaleString()+' of '+s.budget.toLocaleString()+' credits reserved':'Budget unavailable',!s||s.today>=s.daily||balance<s.cost),
      metric('Server',health?'Ready':'Check host','PHP cURL '+(c.curl?'on':'off')+' · Cache '+(c.storage&&c.index?'ready':'unavailable'),!health)
    ]);
    $('Mode').textContent=s?({off:'Admin previews only',auto:'Personal messages',library:'Reuse saved clips'})[s.mode]+' · '+s.voice:'';
    const records=jobs.map(j=>{
      const row=element('div','','rd-job');
      const meter=element('progress','');meter.max=100;meter.value=j.progress;meter.setAttribute('aria-label','Render progress');
      const state=j.state==='ready'&&!j.available?'media unavailable':j.state;
      const status=element('span',state,'rd-label '+(state==='ready'?'is-ok':state==='failed'||state==='media unavailable'?'is-error':'is-info'));
      const detail=[j.scope,j.ref,j.writer,j.reuse?'Saved shot':'',j.retry?j.retry+' retries':''].filter(Boolean).join(' · ');
      row.append(element('time',time(j.created)),status,element('strong',detail),element('span',titles[j.stage]||j.stage),meter,element('span',j.progress+'%'));
      if(j.message)row.append(element('span',j.message,'rd-job-note'));
      return row;
    });
    replace('Jobs',records.length?records:[element('p','No drafts or renders yet. A private test will appear here when you create a draft.','rd-empty')]);
    renderEvents();
  }
  let checking=false,reading=false;
  async function refresh(manual=false){
    if(!modal.open||reading)return;
    const token=generation;
    clearTimeout(timer);reading=true;$('Refresh').disabled=true;
    try{
      const res=await fetch('api/runway-debug.php',{cache:'no-store',credentials:'same-origin'});
      const data=await res.json();
      if(!res.ok||!data.ok)throw new Error();
      if(!modal.open||generation!==token)return;
      report=data.report;csrf=data.csrf;
      if(version)report.build='Stoneward v'+version;
      if(manual)$('Note').textContent='Report refreshed.';
      render();
    }catch{
      if(generation===token){
        $('Time').textContent='Update failed. Check your Admin session and reload.';
        $('Check').disabled=true;
      }
    }finally{
      if(generation===token){
        reading=false;$('Refresh').disabled=false;
        if(live&&modal.open)timer=setTimeout(refresh,5000);
      }
    }
  }
  async function check(){
    if(!csrf||checking)return;
    if(document.querySelector('#runwayKeyNotice:not([hidden])')){
      $('Note').textContent='Save your Runway changes in AI Providers first.';return;
    }
    const token=generation;
    checking=true;$('Check').disabled=true;
    $('Note').textContent='Checking saved key…';
    try{
      const res=await fetch('api/runway.php',{method:'POST',credentials:'same-origin',cache:'no-store',
        headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({action:'check'})});
      const data=await res.json();
      if(generation===token)$('Note').textContent=res.ok&&data.ok?'Connected · '+data.balance.toLocaleString()+' API credits available':data.message||'Connection failed. See recent errors.';
    }catch{
      if(generation===token)$('Note').textContent='Could not reach the site. Check your connection and Admin session.';
    }finally{
      if(generation===token){checking=false;$('Check').disabled=false;refresh();}
    }
  }
  function open(target){
    if(modal?.open)return;
    if(!modal)build();
    if(target?.closest('#adminProfileDropdown')){
      target=document.getElementById('adminProfileToggle');target.click();
    }
    opener=target;
    generation++;reading=checking=false;
    $('Time').textContent='Reading video activity…';
    $('Copy').disabled=$('Check').disabled=true;
    $('Filter').value='all';
    modal.showModal();
    document.documentElement.classList.add('rd-open');
    $('Close').focus({preventScroll:true});
    modal.scrollTop=0;
    refresh();
  }
  function close(){
    generation++;clearTimeout(timer);
    report=csrf=null;
    document.documentElement.classList.remove('rd-open');
    modal.close();
    for(const id of ['Last','Health','Jobs','Events','Note','Time'])$(id).replaceChildren();
    $('Text').value='';$('Text').hidden=true;
    if(opener?.isConnected)opener.focus({preventScroll:true});
  }
  document.addEventListener('click',event=>{
    const target=event.target.closest('[data-runway-debug]');
    if(target)open(target);
  });
  document.addEventListener('keydown',event=>{
    if(modal?.open){
      if(event.key==='Escape'){event.preventDefault();event.stopPropagation();close();}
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
    if(sequence===3){event.preventDefault();sequence=0;open(document.activeElement);}
  },true);
})();
