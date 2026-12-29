(() => {
  'use strict';
  const panels = {live:'Live listeners', retention:'Song retention', releases:'Release comparisons', conversions:'Listening to purchase'};
  const metrics = {reach:'Reach', replays:'Replays', skips:'Song skips', forward:'Forward seeks', rewinds:'Rewind targets', exits:'Likely exits', previews:'Preview limits'};
  const n = value => Number(value).toLocaleString();
  const clock = value => Math.floor(value/60)+':'+String(Math.floor(value%60)).padStart(2,'0');
  const stat = (label,value,hint='') => `<div><span>${label}</span><strong>${value}</strong>${hint?`<small>${hint}</small>`:''}</div>`;
  const empty = text => `<p class="ma-empty">${text}</p>`;
  const bar = percent => `<span class="ma-bar"><i style="width:${Math.min(100,percent)}%"></i></span>`;
  const choices = (data,chosen,attr) => Object.entries(data).map(([id,label])=>
    `<button type="button" data-${attr}="${id}" aria-pressed="${String(chosen)===id}">${label}</button>`).join('');
  const table = (title,headers,rows) => `<table aria-label="${title}"><thead><tr>${headers.map(h=>`<th scope="col">${h}</th>`).join('')}</tr></thead>
    <tbody>${rows.map(row=>`<tr>${row.map((cell,i)=>i?`<td data-label="${headers[i]}">${cell}</td>`:`<th scope="row">${cell}</th>`).join('')}</tr>`).join('')}</tbody></table>`;

  function live(r,esc){
    const sum = field => r.parties.reduce((a,p)=>a+p[field],0);
    const list = items => Object.entries(items).map(([k,v])=>`${esc(k)} · ${n(v)}`).join(' &nbsp; ');
    const ranking = items => Object.entries(items).map(([label,value])=>
      `<div class="ma-rank"><span>${esc(label)}</span>${bar(100*value/r.listeners)}<b>${n(value)}</b></div>`).join('');
    return `<div class="ma-stats">
      ${stat('Site listeners',n(r.listeners),'Last 30 seconds')}
      ${stat('Listening parties',n(r.parties.length),'Active hosts')}
      ${stat('Remote players',n(sum('remote')),'Playing party audio')}
      ${stat('Approved phones',n(sum('phones')),'Paired with active hosts')}</div>
      <div class="ma-split"><div><h3>Playing now</h3>
        ${r.songs.length?table('Playing now',['Song','Country','Listeners'],r.songs.map(s=>[
          `<button type="button" class="ma-link" data-song="${esc(s.id)}">${esc(s.title)}</button><small>${list(s.sources)}${s.previews?' · '+n(s.previews)+' preview':''}</small>`,
          list(s.countries),n(s.listeners)])):empty('Songs appear here when the site player reports playback.')}</div>
        <div><h3>Listening locations</h3>${ranking(r.places)||empty('No active locations.') }
          <p>Profile country only. Guests appear under Unknown.</p></div></div>
      <h3>Listening parties</h3>
      ${r.parties.length?table('Live parties',['Party','Venue','Song','Remote players','Approved phones'],r.parties.map(p=>
        [esc(p.title),esc(p.venue||'Online'),esc(p.track),n(p.remote),n(p.phones)])):empty('No venue or online party is playing right now.')}
      <p>Site activity counts signed-in accounts and guest visits separately. A guest visit can cover multiple plays. Anonymous plays without a visit key count individually. Party hosts, remote players and paired phones can overlap. Venue attendance is unknown.</p>`;
  }

  function retention(r,esc,state){
    const t=r.totals;
    return `<div class="ma-controls"><label>Song<select data-control="track" aria-label="Song">
       ${r.songs.map(s=>`<option value="${esc(s.id)}" ${r.id===s.id?'selected':''}>${esc(s.title)} · ${n(s.plays)}</option>`).join('')}</select></label>
       <label>Heatmap<select data-control="metric">${Object.entries(metrics).map(([key,label])=>
         `<option value="${key}" ${key===state.metric?'selected':''}>${label}</option>`).join('')}</select></label></div>
       ${t.plays?`<div class="ma-stats">${stat('Plays',n(t.plays),n(t.heard)+' with measured time')}
         ${stat('Song skips',n(t.skips),n(t.forward)+' forward seeks')}
         ${stat('Plays with replays',n(t.replays),n(t.rewinds)+' rewinds')}
         ${stat('Likely exits',n(t.exits),n(t.previews)+' preview limits')}</div>
       <div class="ma-heat" data-chart></div>
       <p>Reach counts plays with measured audio in a segment. Replays require hearing part of it twice. Forward seeks mark the departure second and rewinds mark the destination. A likely exit is the last reported position after 30 minutes of inactivity without a finish, skip or preview cutoff.</p>
       <p>${n(t.estimated)} plays use estimated intervals from older reports. Seek endpoints are available from version 1.3.361 onward. Positions reflect player reports and can lag playback.</p>`:
       empty('No measured plays for this song in the selected period. Choose another song or date range.')}`;
  }
  function heatmap(chart,r,state){
    const key=state.metric, bins=r.bins;
    const max=key==='reach'?r.totals.plays:Math.max(1,...bins.map(b=>b[key]));
    const label=b=>`${clock(b.start)}–${clock(b.end)} · ${metrics[key]} ${n(b[key])}`;
    if(!bins[state.bin])state.bin=bins.findIndex(b=>b[key]===Math.max(...bins.map(x=>x[key])));
    const last=bins.length-1;
    chart.innerHTML=`<div class="ma-title"><h3>${metrics[key]} by song position</h3><small>0 <i></i> ${n(max)}</small></div>
      <div class="ma-grid" role="group" aria-label="Select a time segment">${bins.map((b,i)=>
        `<button type="button" data-bin="${i}" title="${label(b)}" aria-label="${label(b)}"
          style="--heat:${b[key]?(.2+.8*b[key]/max):0}"></button>`).join('')}</div>
      <div class="ma-title"><small>0:00</small><small>${n(bins[0].end)}s segments</small><small>${clock(bins[last].end)}</small></div>
      <input class="ma-scrub" type="range" min="0" max="${last}" value="${state.bin}" aria-label="Inspect song segment">
      <div class="ma-detail"><button type="button" data-step="-1" aria-label="Previous segment">‹</button>
      <strong data-range></strong><button type="button" data-step="1" aria-label="Next segment">›</button></div>
      <div data-observations aria-live="polite"></div>`;
    segment(chart,r,state);
  }
  function segment(chart,r,state){
    const i=state.bin,b=r.bins[i],last=r.bins.length-1;
    const slider=chart.querySelector('.ma-scrub');
    slider.value=i;
    slider.setAttribute('aria-valuetext',clock(b.start)+' to '+clock(b.end));
    chart.querySelectorAll('[data-bin]').forEach((el,j)=>{
      el.setAttribute('aria-pressed',j===i);
      el.tabIndex=-1;
    });
    chart.querySelector('[data-step="-1"]').disabled=i===0;
    chart.querySelector('[data-step="1"]').disabled=i===last;
    chart.querySelector('[data-range]').textContent=`${clock(b.start)} – ${clock(b.end)}`;
    const facts=Object.entries(metrics).map(([key,label])=>`<span>${label} <b>${n(b[key])}${key==='reach'?' ('+Math.round(100*b.reach/r.totals.plays)+'%)':''}</b></span>`);
    const points=Object.entries(r.moments).filter(([at])=>+at>=b.start&&(+at<b.end||i===last)).map(([at,events])=>
      `<div><b>${clock(+at)}</b> ${Object.entries(events).map(([k,count])=>metrics[k]+' · '+n(count)).join(' &nbsp; ')}</div>`);
    chart.querySelector('[data-observations]').innerHTML=`<div class="ma-facts">${facts.join('')}</div>
      <div class="ma-times">${points.join('')||'No skips, seeks, replays or exits in this segment.'}</div>`;
  }
  function releases(r,esc,state){
    const days=state.span, metric=state.compare;
    const rows=r.albums.filter(a=>!state.type||a.type===state.type).map(a=>({...a,...a.windows[days]}))
      .sort((a,b)=>b[metric]-a[metric]||a.title.localeCompare(b.title));
    const max=Math.max(1,...rows.map(a=>a[metric]));
    const types=[...new Set(r.albums.map(a=>a.type))].sort();
    return `<div class="ma-controls"><div class="ma-choices" aria-label="Release window">${choices({7:'7 days',30:'30 days',90:'90 days'},days,'span')}</div>
      <label>Format<select data-control="type"><option value="">All releases</option>${types.map(t=>`<option ${t===state.type?'selected':''} value="${esc(t)}">${esc(t.toUpperCase())}</option>`).join('')}</select></label>
      <label>Rank by<select data-control="compare">${Object.entries({starts:'Starts',seconds:'Time heard',finishes:'Finishes',skips:'Skips'}).map(([k,v])=>`<option value="${k}" ${k===metric?'selected':''}>${v}</option>`).join('')}</select></label></div>
      <p>First ${days} days from each release date at midnight UTC. Bars compare the selected metric. Partial windows include today so far.</p>
      ${rows.length?table('Release performance',['Release','Window','Starts','Heard','Finishes','Skips','Previews','Admin tests'],rows.map(a=>[
        `${esc(a.title)}<small>${esc(a.type.toUpperCase())} · ${esc(a.date)}</small>${bar(100*a[metric]/max)}`,
        a.complete?'Full':`<span class="ma-partial">Day ${n(a.days)} of ${n(days)}</span>`,n(a.starts),clock(Math.round(a.seconds)),n(a.finishes),n(a.skips),n(a.preview_starts||0),n(a.test_starts||0)
      ])):empty('No published releases with a past or current release date.')}
      <p>Heard time is measured in minutes and seconds. ${n(rows.reduce((s,a)=>s+a.legacy,0))} older starts lack measured time. ${n(r.excluded)} undated or upcoming releases and ${n(r.ambiguous)} starts with ambiguous release membership were excluded.</p>`;
  }
  function conversions(r,esc){
    const money=amounts=>Object.entries(amounts).map(([currency,amt])=>new Intl.NumberFormat(undefined,{style:'currency',currency}).format(amt/100)).join(' · ')||'—';
    const summary=(key,label)=>stat(label,n(r.matched[key]),n(r.totals[key]-r.matched[key])+' unmatched');
    return `<div class="ma-stats">${summary('registrations','Registrations')+summary('subscriptions','Paid subscriptions')+summary('purchases','Paid orders')}
      ${stat('Linked payments',money(r.amounts),'After order refunds')}</div>
      <h3>Last song before conversion</h3>
      ${r.rows.length?table('Matched outcomes',['Song','Registrations','Subscriptions','Orders','Payments'],r.rows.map(s=>[
        `<button type="button" class="ma-link" data-song="${esc(s.id)}">${esc(s.title)}</button>`,n(s.registrations),n(s.subscriptions),n(s.purchases),money(s.amounts)
      ])):empty('No outcomes matched a qualifying listen in this period.')}
      <p>Each outcome goes to the last song with at least 10 measured seconds in one play. Guest signups and orders require the same browser session within 30 minutes. Account purchases use the previous seven days, including a matched signup listen. These links show sequence and cannot prove cause.</p>
      <p>Only the first confirmed live subscription payment and confirmed live store orders count. Renewals, test orders and full refunds are excluded. ${n(r.quality.excludedInvoices)} first invoices lacked qualifying live evidence. ${r.quality.partial?'Some order files could not be checked. Totals are partial.':''}</p>`;
  }
  function mount({api,app,esc},root,days){
    const state=app.musicReport??={panel:'live',track:'',metric:'reach',bin:-1,span:30,type:'',compare:'starts'};
    let ticket=0,timer,data;
    root.innerHTML=`<div class="ma-tabs" role="group" aria-label="Music reports">${choices(panels,state.panel,'panel')}</div>
      <div class="ma-title"><h2></h2><div><small data-stamp></small> <button type="button" data-refresh>Refresh</button></div></div>
      <div class="ma-body"></div>`;
    const body=root.querySelector('.ma-body'),stamp=root.querySelector('[data-stamp]');
    function draw(){
      const r=data.report;
      body.innerHTML=({live,retention,releases,conversions})[data.panel](r,esc,state);
      if(body.querySelector('[data-chart]'))heatmap(body.querySelector('[data-chart]'),r,state);
    }
    async function load(background=false){
      clearTimeout(timer);
      if(!root.isConnected)return;
      const panel=state.panel,serial=++ticket;
      root.querySelectorAll('[data-panel]').forEach(b=>b.setAttribute('aria-pressed',b.dataset.panel===panel));
      root.querySelector('h2').textContent=panels[panel];
      if(!background){data=null;body.innerHTML=empty('Loading report…');stamp.textContent='';}
      try{
        const query=new URLSearchParams({panel,days});
        if(panel==='retention'&&state.track)query.set('track',state.track);
        const result=await api('music-analytics.php?'+query);
        if(!root.isConnected||ticket!==serial)return;
        data=result;
        if(panel==='retention')state.track=data.report.id;
        stamp.textContent=panel==='live'?'Every 10s · '+new Date(data.asOf).toLocaleTimeString():panel==='releases'?'From release date':`Last ${days} days`;
        const focused=background&&body.contains(document.activeElement)?document.activeElement.dataset.song:null;
        draw();
        if(focused)Array.from(body.querySelectorAll('[data-song]')).find(b=>b.dataset.song===focused)?.focus({preventScroll:true});
      }catch(error){
        if(!root.isConnected||ticket!==serial)return;
        if(panel==='retention')state.track='';
        data=null;
        stamp.textContent='Unavailable';
        body.innerHTML=empty('Report unavailable. Select Refresh to try again.');
      }
      if(panel==='live'&&data)timer=setTimeout(()=>load(true),10000);
    }
    root.addEventListener('click',event=>{
      const button=event.target.closest('button');
      if(!button||button.disabled)return;
      const d=button.dataset;
      if(d.panel){state.panel=d.panel;load();}
      else if('refresh' in d)load();
      else if(d.song){state.panel='retention';state.track=d.song;state.bin=-1;load();}
      else if(d.span){state.span=+d.span;draw();body.querySelector('[data-span][aria-pressed=true]').focus({preventScroll:true});}
      else if(d.step||d.bin){
        state.bin=d.step?state.bin+Number(d.step):Number(d.bin);
        segment(body.querySelector('[data-chart]'),data.report,state);
      }
    });
    root.addEventListener('input',event=>{
      if(!event.target.matches('.ma-scrub'))return;
      state.bin=Number(event.target.value);
      segment(body.querySelector('[data-chart]'),data.report,state);
    });
    root.addEventListener('change',event=>{
      const key=event.target.dataset.control;
      if(!['metric','track','compare','type'].includes(key))return;
      state[key]=event.target.value;
      if(key==='track'){state.bin=-1;load();}
      else if(key==='metric'){state.bin=-1;heatmap(body.querySelector('[data-chart]'),data.report,state);}
      else {draw();body.querySelector('[data-control='+key+']').focus({preventScroll:true});}
    });
    load();
  }
  window.SFMusicAnalytics={mount};
})();
