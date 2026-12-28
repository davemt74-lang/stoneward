(() => {
  'use strict';
  const ctx=window.STONEFELLOW_ADMIN_CONTEXT;
  if(!ctx)return;
  const {api,esc}=ctx;
  const cents=n=>new Intl.NumberFormat('en-US',{style:'currency',currency:'USD'}).format(n/100);
  const post=(action,fields={})=>api('vp3-campaigns.php',{action,...fields});
  function open(){
    const d=document.createElement('dialog');
    d.className='vpc vpc-dialog';
    d.setAttribute('aria-labelledby','campaign-title');
    d.style.width='min(720px,calc(100vw - 28px))';
    d.innerHTML=`<header><span class="eyebrow">VP3 Connect / DDD</span><button type="button" aria-label="Close">×</button></header>
      <h2 id="campaign-title">Campaign rehearsal</h2><p>Try a fictional $1.20 allocation. No Runway calls, payments or real vouchers.</p>
      <form><label>Scenario <select name="scene">
        <option value="ready">Film watched through handoff</option><option value="skip">Skipped film</option>
        <option value="replay">Replay and redeem twice</option><option value="paused">Paused sponsor</option>
        <option value="exhausted">Budget exhausted</option><option value="rejected">Submission rejected</option>
        <option value="partial">Script written, film rejected</option><option value="review">Acceptance unknown</option>
        <option value="late">Late delivery</option></select></label>
      <footer><button class="primary">Run rehearsal</button><label><input type="checkbox" name="compare"> Compare with VP3</label></footer>
      </form><div role="status" style="margin:1.3rem 0"></div>
      <details><summary style="cursor:pointer">Production allocations and receipts</summary>
        <p>Production requires a separately funded VP3 allocation. Provider billing continues on your own account. Pausing blocks new work and leaves pending receipts intact.</p>
        <div data-controls></div><p data-operation role="status"></p>
        <footer><button type="button" class="secondary" data-action="list">Refresh</button>
          <button type="button" class="secondary" data-action="reconcile">Reconcile pending receipts</button></footer>
        <div data-receipts></div>
      </details>`;
    d.querySelector('header button').onclick=()=>d.close();
    d.addEventListener('close',()=>d.remove(),{once:true});
    document.body.append(d);
    d.showModal();
    const form=d.querySelector('form'),result=d.querySelector('[role=status]');
    form.onsubmit=async event=>{
      event.preventDefault();
      const button=form.querySelector('button');
      button.disabled=true;result.textContent='Calculating…';
      try{
        const data=await post('rehearse',{case:form.elements.scene.value,compare:form.elements.compare.checked});
        const r=data.result,s=data.statement;
        result.innerHTML=`<h3>Simulation · ${esc(r.state)} ${data.matched?'· VP3 matched':''}</h3>
          <p>${cents(r.held)} held · ${cents(r.charged)} charged · ${cents(r.released)} released</p>
          <p>${r.credits} provider credits · ${r.tokens} tokens · ${r.vouchers} vouchers · ${r.redeemed} redeemed</p>
          <details><summary>Fictional music statement</summary><p>A $10.01 entry and a −$0.50 correction each arrived twice.
          After removing duplicates and applying the 65% artist split, ${cents(s.artist)} is attributed to the artist and ${cents(s.disputed)} remains disputed.
          Live earnings are unconfigured. ${cents(s.posted)} posted.</p></details>`;
      }catch(e){result.textContent=e.message;}finally{button.disabled=false;}
    };
    const details=d.querySelector('details'),controls=d.querySelector('[data-controls]'),status=d.querySelector('[data-operation]');
    const receipts=d.querySelector('[data-receipts]');
    let items=[],busy=false;
    async function run(action){
      if(busy)return;
      const selected=controls.querySelector('select');
      const item=items[selected?.selectedIndex];
      let fields={};
      if(item&&!['list','reconcile'].includes(action)){
        const grant=action==='pause'?item.grant:controls.querySelector('input').value.trim();
        fields={partner:item.id,revision:item.revision,grant};
        if(action==='link'){
          if(!confirm('Authorize new eligible '+item.brand+' renders against this production allocation?'))return;
          fields.confirmed=true;
        }
      }
      busy=true;status.textContent='Checking…';
      try{
        const data=await post(action,fields);
        if(action==='status'){
          const f=data.funding;
          status.textContent=(f.active?'Active':'Paused or expired')+' · '+cents(f.remaining)+' remaining · '+cents(f.held)+' held · '+cents(f.charged)+' settled · '+cents(f.quote)+' quote · '+cents(f.price)+' per ready film';
          return;
        }
        status.textContent=action==='reconcile'?'Review the latest receipts below.':'';
        items=data.partners;
        controls.innerHTML=items.length?`<label>Partnership <select>${items.map(p=>'<option>'+esc(p.brand)+' · '+esc(p.state)+'</option>').join('')}</select></label>
          <p data-identifiers></p><label>Approved grant ID <input autocomplete="off" maxlength="32"></label>
          <footer><button class="secondary" data-action="status">Check funds</button>
          <button class="primary" data-action="link">Link allocation</button><button class="secondary" data-action="pause">Pause link</button></footer>`:'<p>Create a partnership first.</p>';
        const choice=controls.querySelector('select');
        if(choice){
          choice.onchange=()=>{
            const p=items[choice.selectedIndex];
            controls.querySelector('input').value=p.grant;
            controls.querySelector('[data-identifiers]').textContent='Partner '+p.id+' · Creative '+p.revision;
            controls.querySelector('[data-action=pause]').disabled=!p.grant;
            controls.querySelector('[data-action=link]').disabled=!p.active;
            status.textContent='';
          };
          choice.selectedIndex=Math.max(0,items.findIndex(p=>p.id===item?.id));choice.onchange();
          controls.querySelector('input').oninput=()=>{status.textContent='';};
        }
        receipts.innerHTML='<h3>Latest receipts</h3>'+data.receipts.map(r=>
          '<p>'+esc(r.ref)+' · '+esc(r.state)+' · '+cents(r.quote_cents)+' quote · '+cents(r.charged_cents)+' charged · '+Number(r.vendor_credits)+' credits · '+Number(r.tokens)+' tokens</p>').join('');
      }catch(e){status.textContent=e.message;}finally{busy=false;}
    }
    details.ontoggle=()=>{if(details.open&&!controls.firstChild)run('list');};
    details.onclick=e=>{if(e.target.dataset.action)run(e.target.dataset.action);};
  }
  document.addEventListener('click',event=>{if(event.target.closest('[data-vp3-campaigns]'))open();});
})();
