/* Aggregate production results. Replays and rehearsals do not add plays. */
(() => {
  'use strict';
  const ctx=window.STONEFELLOW_ADMIN_CONTEXT;
  if(!ctx)return;
  const {api,esc}=ctx;
  const number=n=>Number(n||0).toLocaleString();
  const name=p=>[p.brand,p.product||p.reward].filter(Boolean).join(' · ');
  const counters=[
    ['brief','Partner briefs'],['image','Product scenes'],['video','Videos accepted'],
    ['ready','Completed'],['failed','Failed'],['shown','Videos played'],
    ['recipients','Unique listeners'],['issued','Vouchers issued'],['redeemed','Redeemed']
  ];
  const stats=(items,values)=>'<dl class="pi-stats">'+items.map(([key,label])=>
    '<div><dt>'+label+'</dt><dd data-metric="'+key+'">'+number(values[key])+'</dd></div>').join('')+'</dl>';
  function offers(partners,counts){
    return '<h3>Performance by partnership</h3><p>Open a partnership for photo and logo usage, budget and individual render costs.</p>'+
      '<div class="pi-offers">'+partners.map(p=>{
        const v=counts[p.id]||{};
        return '<button type="button" data-report="'+esc(p.id)+'"><b>'+esc(name(p))+'</b><span>'+
          number(v.brief)+' briefs · '+number(v.image)+' scenes · '+number(v.ready)+' completed · '+
          number(v.shown)+' played</span><i aria-hidden="true">›</i></button>';
      }).join('')+'</div>';
  }
  function productUsage(partner,values){
    const counts=values.photos||{};
    const labels=[['image','Scenes'],['video','Accepted'],['ready','Completed'],['shown','Played']];
    const shots=new Map();
    partner.photos.concat(partner.logo||'').forEach((url,i)=>{
      const key=/^api\/partner-image\.php\?id=([a-f0-9]{32})$/.exec(url)?.[1];
      if(key)shots.set(key,{url,label:url===partner.logo?'Logo':'Photo '+(i+1)});
    });
    let previous=0;
    for(const key of Object.keys(counts)){
      if(!shots.has(key))shots.set(key,{url:'',label:'Previous image '+(++previous)});
    }
    if(!shots.size)return '';
    const rows=Array.from(shots,([id,{url,label}])=>'<div>'+
      (url?'<img alt="" loading="lazy" src="../'+esc(url)+'">':'<span></span>')+
      '<b>'+label+'</b>'+
      stats(labels,counts[id]||{})+'</div>');
    return '<h3>Photo and logo usage</h3><p>Each image counts once per render that used it as a reference. A scene can use multiple images.</p>'+
      '<div class="pi-photos">'+rows.join('')+'</div>';
  }
  function budgetDetails(report){
    if(!report)return '';
    const parts=[
      ['budget','Budget'],['spent','Charged'],['held','Held'],['remaining','Remaining'],
      ['runway','Runway credits'],['input','Input tokens'],['output','Output tokens'],['tokens','Token cost']
    ];
    const metrics=parts.slice(4).concat(parts.slice(1,3));
    const rows=report.renders.map(row=>{
      const cells=metrics.map(([k,label])=>'<td data-label="'+label+'">'+number(row[k])+'</td>').join('');
      return '<tr><th scope="row"><b>'+esc(row.ref)+'</b><br>'+esc(new Date(row.created*1000).toLocaleString())+
        '</th><td data-label="State">'+esc(row.state)+(row.estimated?'<br>Estimated':'')+'</td>'+cells+'</tr>';
    });
    return '<h3>Campaign budget · all time</h3>'+
      '<p>Campaign credits include one per Runway credit and one per 1,000 input and output script tokens. These internal costs can differ from provider invoices.</p>'+
      '<div class="pi-budget">'+stats(parts,report)+'</div>'+
      (rows.length?'<details class="pi-ledger"><summary>Render costs · '+number(rows.length)+' recent</summary>'+
      '<div tabindex="0" role="region" aria-label="Campaign render costs"><table><thead><tr>'+
      ['Render / local time','State',...metrics.map(([,label])=>label)].map(label=>'<th scope="col">'+label+'</th>').join('')+
      '</tr></thead><tbody>'+rows.join('')+'</tbody></table></div></details>':'<p>No campaign charges or holds yet.</p>');
  }
  function mount(host,partners){
    if(!host||!partners.length)return;
    host.innerHTML='<section class="panel pi-panel" aria-labelledby="pi-heading">'+
      '<div class="pi-header"><h2 id="pi-heading">Video performance &amp; costs</h2>'+
      '<label class="field">Partnership<select data-partner-filter><option value="">All partnerships</option>'+
      partners.map(p=>'<option value="'+esc(p.id)+'">'+esc(name(p))+'</option>').join('')+
      '</select></label><label class="field">Activity<select data-period>'+
      '<option value="0">All time</option><option value="7">Last 7 days</option><option value="30">Last 30 days</option></select></label>'+
      '<button type="button" class="secondary" data-refresh>Refresh</button></div>'+
      '<p role="status"></p><div data-usage></div></section>';
    const select=host.querySelector('[data-partner-filter]'),period=host.querySelector('[data-period]');
    const status=host.querySelector('[role=status]'),output=host.querySelector('[data-usage]');
    if(partners.length===1)select.value=partners[0].id;
    let latest=0;
    async function load(){
      const request=++latest,partner=partners.find(p=>p.id===select.value);
      output.replaceChildren();
      status.textContent='Loading video performance…';
      try{
        const data=await api('partner-insights.php?days='+period.value+'&partner='+encodeURIComponent(select.value));
        if(!host.isConnected||request!==latest)return;
        const values=partner?(data.partners[partner.id]||{}):data.totals;
        status.textContent='Live renders started and vouchers issued in this period (UTC). Plays count once per video. Tests are excluded.';
        output.innerHTML=stats(counters,values)+(partner?
          productUsage(partner,values)+budgetDetails(data.budget):offers(partners,data.partners));
        output.querySelectorAll('[data-report]').forEach(button=>button.onclick=()=>{
          select.value=button.dataset.report;
          select.focus({preventScroll:true});
          host.scrollIntoView({block:'start'});
          load();
        });
      }catch(e){
        if(request===latest)status.textContent='Performance data unavailable. Refresh to try again.';
      }
    }
    select.onchange=period.onchange=host.querySelector('[data-refresh]').onclick=load;
    load();
  }
  window.SFPartnerInsights={mount};
})();
