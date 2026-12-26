/* The director uses local scoring only. Review settings have a separate explicit save. */
(()=>{
  'use strict';
  let open;
  function mount(host,launch){
    const d=document.createElement('dialog');
    d.id='sdDialog';d.className='rd-popup';d.setAttribute('aria-labelledby','sdTitle');
    d.innerHTML=`
      <header class="rd-popup-head">
        <div><div class="rd-kicker">Video production &nbsp; / &nbsp; DDD</div><h2 id="sdTitle">Smart Video Director</h2></div>
        <button id="sdClose" aria-label="Close director">Close ×</button>
      </header>
      <nav aria-label="Director views"><button data-page="Rehearse">Rehearse</button><button data-page="Timing">Timing</button><button data-page="Review">Live review</button></nav>
      <p id="sdStatus" role="status"></p>
      <section id="sdRehearse">
        <div class="sd-note"><strong>0 credits</strong> Fictional listeners · No provider calls, live history or vouchers
          <button id="sdReset">Reset stories</button></div>
        <div class="sd-selects">
          <label>Listener<select id="sdPersona"><option value="dawn">Alex · acoustic, lyrics</option><option value="echo">Sam · electric, chorus</option><option value="tide">Jo · stories, vocals</option></select></label>
          <label>Song<select id="sdSong"></select></label>
          <label>Listening time<select id="sdTime"><option value="morning">Morning</option><option value="afternoon">Afternoon</option><option value="evening">Evening</option><option value="night">Night</option></select></label>
          <label>Video model<select id="sdModel"></select></label>
        </div>
        <div class="sd-options"><label><input type="checkbox" id="sdListener" checked> Include listener</label>
          <label><input type="checkbox" id="sdFavorite"> Favorite song</label>
          <label>Extra stills <select id="sdRetries"><option>0</option><option selected>1</option><option>2</option></select></label></div>
        <div class="sd-work">
          <div>
            <div class="sd-frame"><img id="sdImage" alt="Reference for visual review"><span id="sdCaption">Reference only</span></div>
            <div class="sd-sources"><select id="sdSource" aria-label="Review image"></select>
              <label class="sd-import">Local still<input type="file" id="sdFile" accept="image/jpeg,image/png,image/webp"></label></div>
            <small>Review a banner, a saved studio still or a file from this device. Local files stay here.</small>
            <h3>Inspect the opening still</h3>
            <small>Mark any problems to rehearse a failed check. No image is generated or analyzed here.</small>
            <div id="sdIssues" class="sd-options"></div>
            <p id="sdGrade"></p>
            <div class="sd-options"><button id="sdApprove" class="sd-primary">Approve rehearsal</button>
              <button id="sdReject">Reject</button><button id="sdRetry" hidden>Retry still</button></div>
          </div>
          <div>
            <div class="rd-kicker" id="sdChapter"></div><h3 id="sdScene"></h3>
            <p id="sdReason"></p>
            <div id="sdPartner"></div>
            <blockquote id="sdVoice"></blockquote>
            <p id="sdQuestion"></p><div id="sdChoices" class="sd-options"></div>
            <p id="sdResult" role="status"></p>
            <details><summary>Image and motion prompts</summary><h4>01 · Opening image</h4><p id="sdStill"></p><h4>02 · Animate the approved image</h4><p id="sdMotion"></p></details>
            <details open><summary>Estimated production cost</summary><div id="sdCosts" class="sd-stats"></div>
              <label>Example writing and review tokens<input id="sdTokens" type="number" min="0" max="1000000" value="0"></label>
              <small id="sdEstimate"></small></details>
          </div>
        </div>
        <div id="sdStory"></div>
      </section>
      <section id="sdTiming" hidden>
        <h3>When to start production</h3>
        <div class="sd-selects"><label>Song length in seconds<input type="number" id="sdDuration" min="1" max="86400" value="180"></label>
          <label>Example render seconds<input type="number" id="sdExample" min="0" max="900" value="0"></label></div>
        <small>Use zero for observed times. Rehearsing these values won’t change live playback.</small>
        <div id="sdWhen" class="sd-stats"></div><div id="sdBar"><span></span></div>
        <p id="sdWhy"></p><h3>Recent live productions</h3><div id="sdRuns"></div>
      </section>
      <section id="sdReview" hidden>
        <h3>Before animating a generated still</h3>
        <p>These settings affect future live cinematic renders. Existing clips, direct banner animations and avatar videos skip this review.</p>
        <p id="sdProviders"></p><label class="sd-options"><input type="checkbox" id="sdGate"> Enable visual review before video submission</label>
        <p>Checks artist and product consistency, anatomy and framing. Listener photos need separate review consent in Account. Without it, private scenes receive technical checks only.</p>
        <label>Maximum additional stills<select id="sdLimit"><option value="0">None · Stop if rejected</option><option value="1">1 retry · up to 2 extra credits</option><option value="2">2 retries · up to 4 extra credits</option></select></label>
        <small>Each retry adds 2 Runway credits plus vision tokens. Incomplete reviews stop the video. Saving this setting doesn’t submit a job.</small>
        <button id="sdSave" class="sd-primary">Save live review settings</button>
        <h3>Recent checks</h3><div id="sdLog"></div>
      </section>`;
    host.append(d);
    const $=key=>d.querySelector('#sd'+key);
    const node=(tag,value)=>{const x=document.createElement(tag);x.textContent=value;return x;};
    const fmt=n=>Number(n).toLocaleString(undefined,{maximumFractionDigits:3});
    const clock=n=>Math.floor(n/60)+':'+String(Math.floor(n%60)).padStart(2,'0');
    const labels={artist:'Artist',anatomy:'Hands & anatomy',framing:'Framing',listener:'Listener',product:'Product'};
    const status=message=>{$('Status').textContent=message;};
    const select=(el,items,key)=>el.replaceChildren(...items.map(item=>new Option(item[key],item.id)));
    const rows=(target,list,empty)=>$(target).replaceChildren(...(list.length?list.map(text=>node('p',text)):[node('small',empty)]));
    const stats=(target,pairs)=>$(target).replaceChildren(...pairs.map(([label,value])=>{
      const cell=document.createElement('div');cell.append(node('small',label),node('strong',value));return cell;
    }));
    let data,config,session=0,sequence=0,paths={},preview,url,attempt=1,prior=[],approved=false,rejected=false;
    const path=()=>paths[$('Persona').value]??=[];
    const errors=()=>Array.from($('Issues').querySelectorAll(':checked'),n=>n.value);
    async function api(name,body){
      const res=await fetch('api/runway-'+name+'.php',{cache:'no-store',credentials:'same-origin',...(body?{
        method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':data.csrf},body:JSON.stringify(body)}:{})});
      const result=await res.json();
      if(!res.ok||!result.ok)throw Error(result.message||'Unable to load this view.');
      return result;
    }
    function page(name){
      d.querySelectorAll('nav button').forEach(b=>{
        const active=b.dataset.page===name;$(b.dataset.page).hidden=!active;b.setAttribute('aria-pressed',String(active));
      });
      status('');d.scrollTop=0;
    }
    function clearFile(){
      if(url)URL.revokeObjectURL(url);
      url=null;$('File').value='';
    }
    function source(){
      clearFile();
      $('Image').src=$('Source').value;
      $('Caption').textContent=$('Source').value.includes('quality-image')?'Saved studio still':'Banner reference';
    }
    function review(result){
      config=result;
      $('Gate').checked=config.frameCheck.enabled;$('Limit').value=String(config.frameCheck.retries);
      $('Providers').textContent=config.providers.length?'Review providers · '+config.providers.join(', '):'Set up OpenAI or Anthropic in AI Providers to enable checks.';
      rows('Log',config.reviews.map(r=>[r.ref,new Date(r.created*1000).toLocaleString(),r.provider,'Attempt '+r.attempt,r.result,...r.issues].join(' · ')),'No live stills have been checked yet.');
    }
    function grading(){
      const g=preview.grade;
      $('Approve').disabled=approved||rejected||g.result!=='approved';
      $('Reject').disabled=approved||rejected;
      $('Retry').disabled=false;
      $('Retry').hidden=!(rejected||g.result==='retry')||attempt>Number($('Retries').value)||approved;
      $('Grade').textContent='Still '+attempt+' · '+(approved?'Approved for this rehearsal':rejected?'Rejected by director':
        g.result==='approved'?'Ready for your decision':(g.result==='retry'?'Revise':'Stop')+' · '+g.issues.map(k=>labels[k]).join(', '));
      $('Choices').querySelectorAll('button').forEach(b=>b.disabled=!approved||path().length>=24);
    }
    function choice(id,label){
      const btn=node('button',label);btn.dataset.choice=id;
      btn.onclick=()=>{
        if(!approved||path().length>=24)return;
        path().push({...step(),choice:id});
        $('Result').textContent=(id==='open'?'Mock gift opened. ':'')+label+' · '+(path().length===24?'Reset to replay.':'Next scene ready.');
        $('Song').value=preview.next;
        $('Favorite').checked=false;
        duration();resetShot();void draw();
      };
      return btn;
    }
    function paint(p){
      preview=p;
      $('Scene').textContent=p.ending.title;
      $('Chapter').textContent='Chapter '+p.notes.chapter+' · '+p.light;
      $('Reason').textContent=[p.notes.creative_goal,'Recurring detail · '+p.notes.recurring_detail,
        p.notes.previous_decision?'Last choice · '+p.notes.previous_decision:'',p.why.join(' / ')].filter(Boolean).join('  ·  ');
      $('Voice').textContent='“'+p.voice+'”';
      $('Still').textContent=p.image;$('Motion').textContent=p.motion;
      $('Partner').replaceChildren();
      if(p.partner){
        const o=p.partner;
        const img=new Image();img.src='../'+o.photo;img.alt=o.product;
        const info=document.createElement('div');info.append(node('b',o.brand+' · '+o.product),node('p',o.reward),
          node('small',[o.mission,...o.decision.why,fmt(o.available)+' credits available'].filter(Boolean).join(' · ')));
        $('Partner').append(img,info);
      }else $('Partner').append(node('small','No eligible offer. The listener gets a music scene.'));
      $('Question').textContent=p.ending.question;
      $('Choices').replaceChildren(...p.ending.choices.map(c=>choice(c.id,c.label)),choice('song','Play song'));
      const q=p.quote;
      stats('Costs',[['Stills',q.image],['Video',q.video],['Voice',q.voice],['Tokens',fmt(q.tokens)]]);
      $('Estimate').textContent=fmt(q.image+q.video+q.voice+q.tokens)+' campaign credits for this take · '+q.maximum+' maximum Runway credits including retries. '+
        (data.active.includes($('Model').value)?'':'This model is not active. ')+(['auto','cinematic'].includes(data.mode)?'':'Live routing is set to avatars.');
      const f=p.forecast;
      stats('When',[['Start',clock(f.start)],['Minimum listen',clock(f.minimum)],['Render',f.estimate?f.estimate+'s':'Learning'],['Buffer left',f.slack===null?'—':Math.round(f.slack)+'s']]);
      $('Bar').firstChild.style.width=100*f.start/f.duration+'%';
      $('Why').textContent=$('Model').selectedOptions[0].text+' · '+(f.adaptive?($('Example').value>0?'Example time':'80th percentile of '+f.count+' recent renders')+
        ' plus a 20s margin. '+(f.slack<0?'Likely late. The queue continues and a play option appears when ready.':'The player still verifies listening time.'):
        'Halfway start until three live renders are available. Tracks under one minute always use halfway.');
      $('Story').replaceChildren(node('h3','Story so far'),...p.timeline.map((item,i)=>node('p',[i+1,item.name,item.place,item.brand,item.choice].filter(Boolean).join(' · '))));
      if(!p.timeline.length)$('Story').append(node('small','Approve the rehearsal and choose an ending to carry a chapter forward.'));
      const checked=errors();
      $('Issues').replaceChildren(...p.axes.map(key=>{
        const label=document.createElement('label'),input=document.createElement('input');
        input.type='checkbox';input.value=key;input.checked=checked.includes(key);label.append(input,' '+labels[key]);return label;
      }));
      grading();
    }
    function step(){return {track:$('Song').value,daypart:$('Time').value,favorite:$('Favorite').checked};}
    function duration(){$('Duration').value=data.songs.find(s=>s.id===$('Song').value)?.duration||180;}
    function resetShot(){
      approved=false;rejected=false;attempt=1;prior=[];$('Issues').replaceChildren();
    }
    async function draw(){
      if(!data||!d.open)return;
      const ticket=++sequence;
      $('Approve').disabled=$('Reject').disabled=$('Retry').disabled=true;
      $('Choices').querySelectorAll('button').forEach(b=>b.disabled=true);
      try{
        const body={...step(),history:path(),persona:$('Persona').value,model:$('Model').value,
          duration:Number($('Duration').value),example:Number($('Example').value),listener:$('Listener').checked,
          issues:errors(),priorIssues:prior,attempt,retries:Number($('Retries').value),tokens:Number($('Tokens').value)};
        const r=await api('director',body);
        if(ticket===sequence&&d.open){paint(r.preview);status('');}
      }catch(e){if(ticket===sequence)status(e.message);}
    }
    function invalidate(){approved=rejected=false;void draw();}
    $('Issues').onchange=invalidate;
    $('Retry').onclick=()=>{attempt++;prior=errors();$('Issues').replaceChildren();invalidate();};
    $('Reject').onclick=()=>{rejected=true;grading();};
    $('Approve').onclick=()=>{approved=true;grading();$('Question').scrollIntoView({block:'nearest'});};
    $('Source').onchange=()=>{source();invalidate();};
    $('File').onchange=()=>{
      const f=$('File').files[0];if(!f)return;
      if(!['image/jpeg','image/webp','image/png'].includes(f.type)||f.size>10000000){status('Choose a JPEG, PNG or WebP up to 10 MB.');return;}
      clearFile();url=URL.createObjectURL(f);$('Image').src=url;$('Caption').textContent='Local still';invalidate();
    };
    $('Image').onerror=()=>{if(d.open)$('Caption').textContent='Image unavailable · choose another still';};
    for(const k of ['Song','Persona','Time','Model','Listener','Favorite','Retries']){
      $(k).onchange=()=>{if(k==='Song')duration();$('Result').textContent='';resetShot();void draw();};
    }
    for(const k of ['Duration','Example','Tokens'])$(k).onchange=()=>{void draw();};
    $('Reset').onclick=()=>{paths={};$('Result').textContent='';resetShot();void draw();};
    $('Save').onclick=async()=>{
      const generation=session;
      $('Save').disabled=true;
      try{
        const r=await api('frame-check',{enabled:$('Gate').checked,retries:Number($('Limit').value)});
        if(generation===session){review(r);status('Live review settings saved.');}
      }catch(e){if(generation===session)status(e.message);}
      finally{$('Save').disabled=false;}
    };
    $('Close').onclick=()=>d.close();
    d.onclose=()=>{++sequence;++session;clearFile();paths={};data=preview=config=null;$('Image').removeAttribute('src');};
    d.querySelectorAll('nav button').forEach(b=>b.onclick=()=>page(b.dataset.page));
    open=async song=>{
      if(d.open)return;
      d.showModal();const generation=++session;
      page('Rehearse');status('Loading rehearsal…');
      d.querySelectorAll('section').forEach(s=>s.hidden=true);
      try{
        const [options,settings]=await Promise.all([api('director'),api('frame-check')]);
        if(generation!==session||!d.open)return;
        data=options;select($('Song'),data.songs,'title');
        if(song&&data.songs.some(item=>item.id===song))$('Song').value=song;
        select($('Model'),data.models,'title');$('Model').value=data.model;
        $('Source').replaceChildren(...data.images.map(i=>new Option(i.name,i.url)));
        $('Result').textContent='';$('Tokens').value='0';$('Example').value='0';
        source();resetShot();duration();review(settings);page('Rehearse');
        const records=data.timings;
        rows('Runs',records.slice(0,16).map(t=>[
          t.ref,t.model,t.estimate?'Expected '+t.estimate+'s':'Learning',t.seconds+'s actual',
          t.onTime===null?'Song end unconfirmed':t.onTime?'On time':'Late',
          'Longest step · '+t.bottleneck+' '+fmt(t.elapsed[t.bottleneck])+'s'
        ].join('  /  ')),'No completed live runs yet. Try an example render time above.');
        await draw();
      }catch(e){if(generation===session)status(e.message);}
    };
    launch.onclick=()=>open();
  }
  window.SFVideoDirector={mount,open:song=>open?.(song)};
})();
