(() => {
  'use strict';
  let testPanel;
  function mount(root,api,esc){
    if(!root)return;
    let studio,timer,player,closeTest,refreshTest,cycle=0,checking=false;
    const request=body=>api('runway.php',body);
    const $=q=>root.querySelector(q);
    const options=(items,value)=>Object.entries(items).map(([id,name])=>
      `<option value="${esc(id)}"${value===id?' selected':''}>${esc(name)}</option>`).join('');
    const voiceName=v=>studio?.voiceLabels?.[v]||(v.startsWith('custom:')?'Custom voice':v);
    const voiceOptions=data=>options(data.voiceLabels||Object.fromEntries(data.voices.map(v=>[v,v])),data.settings.voice);
    function voicesChanged({detail}){
      if(!studio||!detail?.voiceLabels||!root.isConnected)return;
      const menu=$('#runwaySettings [name="voice"]');
      const selected=menu.value,previous=studio.settings.voice;
      studio.voiceLabels=detail.voiceLabels;
      studio.settings.voice=detail.selected;
      menu.innerHTML=voiceOptions(studio);
      if(previous===detail.selected&&detail.voiceLabels[selected])menu.value=selected;
      if(!detail.selected)menu.selectedIndex=-1;
      refreshTest?.();
    }
    document.addEventListener('runway-voices-changed',voicesChanged);
    const formatName=s=>({short:'5 seconds',long:'10 seconds',loop:'5-second loop',fifteen:'15 seconds',twenty:'20 seconds',thirty:'30 seconds',dynamic:'Dynamic'})[s.format]||'5 seconds';
    const costSummary=data=>data.reuseOnly?formatName(data.settings)+' · Reuse only · Up to '+data.voiceCost+' credits for a voice on an existing matching scene.':
      ['hybrid','avatar'].includes(data.productionMode)?formatName(data.settings)+' · Up to '+data.personalCost+' credits for a speaking avatar and voice.':
      formatName(data.settings)+' · Up to '+data.personalCost+' credits for a new message or '+data.voiceCost+' for speech on a saved shot. '+data.visualCount+' matching silent shots saved.';
    function listenerChanged({detail:data}){
      if(!studio||!data?.settings||!root.isConnected)return;
      studio.settings.mode=data.settings.mode;
      studio.settings.format=data.settings.format;
      $('#runwaySettings [name="mode"]').value=data.settings.mode;
      $('#runwayCostSummary').textContent=costSummary(data);
      studio.personalCost=data.personalCost;
      syncBudget(data);
    }
    function personalChanged({detail:data}){
      if(!studio||!data?.personal||!root.isConnected)return;
      syncBudget(data);
      closeTest?.();
      closeTest=mountPersonal(data);
    }
    let modelQuote;
    function refreshModelQuote(){
      const current=studio;
      if(!current||!root.isConnected)return;
      modelQuote=request().then(({studio:latest})=>{
        if(current!==studio||!root.isConnected)return;
        studio.personalCost=latest.personalCost;
        $('#runwayCostSummary').textContent=costSummary(latest);
        syncBudget(latest);
        return true;
      }).catch(()=>{
        report('Refresh Runway settings to verify your new model prices.');
        return false;
      });
    }
    document.addEventListener('runway-models-updated',refreshModelQuote);
    document.addEventListener('runway-listener-changed',listenerChanged);
    document.addEventListener('runway-personal-changed',personalChanged);
    const report=text=>{if($('#runwayNote'))$('#runwayNote').textContent=text;};
    const error=e=>report(e.message||'Could not load Runway settings.');
    const ask=options=>window.SFAdminConfirm.ask(options);
    // Update limits without rebuilding the form, interrupting a preview or losing an unsaved selection.
    function syncBudget(totals){
      if(!studio||!Number.isInteger(totals?.today)||!Number.isInteger(totals.reserved))return;
      if(studio.today===totals.today&&studio.reserved===totals.reserved)return;
      $('#runwayToday').textContent=studio.today=totals.today;
      $('#runwayReserved').textContent=studio.reserved=totals.reserved;
      refreshTest?.();
    }
    root.addEventListener('runway-budget',event=>syncBudget(event.detail));
    // Checks and renders always use the saved provider. Never send an edited field with either request.
    const key=root.parentElement.querySelector('[data-ai-key="runway"]');
    const enabled=root.parentElement.querySelector('[data-ai-enabled="runway"]');
    const unsaved=()=>!!key?.value||!!enabled&&enabled.checked!==enabled.defaultChecked;
    function refreshKey(){
      if(!studio)return;
      const changed=unsaved();
      $('#runwayKeyNotice').hidden=!changed;
      $('#runwayCheck').disabled=changed||!studio.enabled||checking;
      $('#runwayCreate').disabled=changed||!studio.enabled;
      refreshTest?.();
    }
    key?.addEventListener('input',refreshKey);
    enabled?.addEventListener('change',refreshKey);
    const watcher=new MutationObserver(()=>{
      if(root.isConnected)return;
      document.removeEventListener('runway-voices-changed',voicesChanged);
      document.removeEventListener('runway-models-updated',refreshModelQuote);
      document.removeEventListener('runway-listener-changed',listenerChanged);
      document.removeEventListener('runway-personal-changed',personalChanged);
      key?.removeEventListener('input',refreshKey);
      enabled?.removeEventListener('change',refreshKey);
      clearTimeout(timer);player?.destroy();closeTest?.();cycle++;watcher.disconnect();
    });
    watcher.observe(root.closest('#adminCanvas')||root.parentElement,{childList:true,subtree:true});
    function draw(data){
      player?.destroy();closeTest?.();clearTimeout(timer);cycle++;
      studio=data;modelQuote=null;
      const s=data.settings;
      root.innerHTML=`<section id="runwayConfiguration"><div class="panel-title"><div><h2>Hero video</h2>
        <p>Runway · Cinematic videos and speaking avatars</p></div>
        <div class="actions">
          <button type="button" class="secondary" id="runwayCheck" ${data.enabled?'':'disabled'}>Check connection</button>
          <button type="button" class="secondary" data-runway-debug>Video production · DDD</button>
        </div></div>
        <p id="runwayNote" role="status">${data.enabled?'Check your Runway API balance without starting a render.':'Save and enable the Runway ML key above to create clips.'}</p>
        <p class="hint">Use a project key from the <a href="https://dev.runway.com/" target="_blank" rel="noopener noreferrer">Runway developer portal</a>. Check connection uses the saved key.</p>
        <p id="runwayKeyNotice" role="status" hidden>Choose Save Runway ML above to apply your changes before checking the connection or generating a video.</p>
        <form id="runwaySettings">
          <div class="runway-fields">
            <label class="field">Streaming hero<select name="mode">${options({off:'Admin previews only',library:'Saved personal videos only',auto:'Personal messages after songs'},s.mode)}</select></label>
            <label class="field">Voice<select name="voice" required>${voiceOptions(data)}</select></label>
            <label class="field">New shots per scene before reuse<input type="number" name="variants" required min="1" max="100" value="${s.variants}"></label>
            <label class="field">Renders per day<input type="number" name="daily" required min="1" max="100" value="${s.daily}"></label>
            <label class="field">Total credit budget<input type="number" name="budget" required min="0" max="1000000" value="${s.budget}"></label>
          </div>
          <p class="hint"><span id="runwayCostSummary">${esc(costSummary(data))}</span> Choose a format in Video production. <span id="runwayToday">${data.today}</span> of ${s.daily} renders used today (UTC). Stoneward has reserved <span id="runwayReserved">${data.reserved}</span> of ${s.budget} local credits. Confirmed rejections release the unused amount. Open Video production for your Runway API balance and saved videos.</p>
          <p class="hint">Opening the stage only shows videos saved for the signed-in account. Existing videos remain available even when generation is off. At halfway, eligible signed-in listeners get a new script based on the song, their activity, locale and local time. The message appears only after they finish. Chat provider usage is billed separately. Without a chat provider, Stoneward composes the message locally. Runway receives the published image, motion prompt and a private voice line starting with the listener’s first name.</p>
          <div class="actions"><button class="primary">Save hero settings</button></div>
        </form></section>
        <section id="runwayPersonal" aria-labelledby="runwayPersonalTitle"></section>
        <section id="runwaySamples"><div class="runway-create">
          <h3>Studio sample</h3>
          <div class="runway-fields">
            <label class="field">Studio sample banner<select id="runwaySource">${options(data.sources)}</select></label>
            <label class="field">Scene<select id="runwayScene">${options(data.scenes,'welcome')}</select></label>
          </div>
          <div class="actions"><button type="button" class="secondary" id="runwayCreate" ${data.enabled?'':'disabled'}>Preview 5-second clip</button></div>
          <div class="runway-preview"></div><div class="runway-status"></div>
        </div>
        <div class="runway-library"><h3>Saved clips and tasks</h3>
          ${data.jobs.length?data.jobs.map(j=>`<div class="runway-row"><div><strong>${esc(data.scenes[j.scene])} · ${esc(voiceName(j.voice))}</strong>
            <p>${esc(data.sources[j.source]||'Unpublished banner')} · ${esc(j.state)}</p></div>
            <div class="actions"><button type="button" class="secondary" data-review="${j.id}" ${j.active&&data.enabled?'':'disabled'}>${j.state==='ready'?'Preview':j.state==='failed'?'Details':'Resume'}</button>
            <button type="button" class="danger" data-remove="${j.id}">Remove</button></div></div>`).join(''):'<p class="hint">No clips yet. Preview a scene above to save your first one.</p>'}
        </div></section>`;
      closeTest=mountPersonal(data);
      refreshKey();
      $('#runwayCheck').onclick=async()=>{
        if(unsaved())return refreshKey();
        checking=true;$('#runwayCheck').disabled=true;report('Checking Runway…');
        try{const r=await request({action:'check'});report('Connected · '+r.balance.toLocaleString()+' API credits available');}
        catch(err){error(err);}finally{checking=false;$('#runwayCheck').disabled=unsaved()||!studio.enabled;}
      };
      $('#runwaySettings').onsubmit=async e=>{
        e.preventDefault();
        const form=new FormData(e.currentTarget);
        const mode=form.get('mode');
        if(form.get('voice')?.startsWith('custom:')&&form.get('voice')!==s.voice&&
           !await ask({title:'Use your custom voice?',description:'This changes the default for new samples and personalized renders, including automatic listener messages when enabled.',actionLabel:'Use voice'}))return;
        if(mode==='auto'&&modelQuote&&!await modelQuote){
          refreshModelQuote();
          if(!await modelQuote)return;
        }
        if(mode==='auto'&&!await ask({title:'Enable automatic renders?',description:'Halfway through eligible songs, Stoneward may use your configured chat provider and up to '+studio.personalCost+' Runway credits per message. The first name goes to Runway for private speech. Skipped songs may still cost credits.',actionLabel:'Enable automatic renders'}))return;
        try{
          const r=await request({action:'save',confirmed:true,mode,variants:Number(form.get('variants')),voice:form.get('voice'),daily:Number(form.get('daily')),budget:Number(form.get('budget'))});
          draw(r.studio);report('Hero settings saved.');
        }catch(err){error(err);}
      };
      $('#runwayCreate').onclick=async()=>{
        if(unsaved())return refreshKey();
        const source=$('#runwaySource').value,scene=$('#runwayScene').value;
        const saved=studio.jobs.find(j=>j.source===source&&j.scene===scene&&j.voice===s.voice&&j.active);
        if(saved){watch(saved);return;}
        if(!await ask({title:'Create a five-second clip?',description:`Runway will animate the selected banner and generate a ${voiceName(s.voice)} voiceover. Estimated cost is ${studio.cost} credits. Matching saved clips are reused. This sample stays in Admin unless saved to your private catalog.`,actionLabel:'Generate clip'}))return;
        watch(null,{action:'start',confirmed:true,source,scene});
      };
      root.querySelectorAll('[data-review]').forEach(btn=>btn.onclick=()=>watch(studio.jobs.find(j=>j.id===btn.dataset.review)));
      root.querySelectorAll('[data-remove]').forEach(btn=>btn.onclick=async()=>{
        if(!await ask({title:'Remove this clip?',description:'This deletes the local copy and stops tracking the task. Runway may still charge for submitted work. Automatic mode may generate a replacement.',actionLabel:'Remove clip',danger:true}))return;
        try{draw((await request({action:'remove',id:btn.dataset.remove})).studio);}
        catch(err){error(err);}
      });
      $('#runwaySamples').addEventListener('ai-panel-hidden',()=>player?.stop());
      window.SFProviderTabs?.sync(root);
    }
    // Private tests and studio samples have independent players and polling lifetimes.
    function mountPersonal(data){
      const panel=$('#runwayPersonal'),personal=data.personal;
      if(!personal)return;
      const {tracks,defaultTrack,hasHistory,first,reason}=personal;
      let job=personal.job,timeout,preview,revision=0,busy=false,referenceUrl,loaded=false,unverified=false;
      let models;
      const pause=()=>{preview?.stop();models?.pause();};
      panel.addEventListener('ai-panel-hidden',pause);
      const live=token=>panel.isConnected&&token===revision;
      const close=()=>{
        revision++;clearTimeout(timeout);preview?.destroy();refreshTest=null;
        panel.removeEventListener('ai-panel-hidden',pause);
        if(testPanel===models)testPanel=null;
        models?.close();
      };
      panel.innerHTML=`
        <div class="runway-test-heading"><h3 id="runwayPersonalTitle">Personalized video test</h3>
          <span class="badge">Private${first?' · '+esc(first):''}</span></div>
        <div id="rqSourcePicker"></div>
        <div id="runwayFresh">
        <p class="hint">${esc(reason||'Preview your end-of-song message without playing a song or changing your listening history.')}</p>
        <label class="rl-details-toggle"><input type="checkbox" id="runwayPersonalDetails">Show production details</label>
        <div id="runwayPersonalChoices">
          ${hasHistory?'':'<p class="hint">No recent plays are available. Choose a published song for this test.</p>'}
          <div class="runway-fields">
            <label class="field">${hasHistory?'From your listening history':'Published song'}<select id="runwayPersonalTrack">${options(tracks,job?.track||defaultTrack)}</select></label>
            <label class="field">Hero banner<select id="runwayPersonalSource">${options(data.sources,job?.source)}</select></label>
          </div>
        </div>
        <figure id="runwayPersonalReference">
          <div class="runway-reference-frame">
            <span class="hint" id="runwayPersonalImageStatus" role="status"></span>
            <img id="runwayPersonalImage" alt="" hidden>
          </div>
          <figcaption>
            <div class="runway-reference-heading">
              <span>Reference image</span>
              <a id="runwayPersonalFull" target="_blank" rel="noopener noreferrer" hidden>Open full size ↗</a>
            </div>
            <strong id="runwayPersonalImageName"></strong>
            <div id="runwayPersonalAnalysis"></div>
            <p id="runwayPersonalDescription"></p>
          </figcaption>
        </figure>
        <div id="runwayPersonalDraftActions" class="actions">
          <button class="secondary" type="button" id="runwayPersonalDraft">Test personalized video</button>
          <span class="hint">The writer can compare published lyrics from this song and up to three recent listens. Your AI provider may charge for banner analysis and writing. Reviewing takes uses no Runway credits.</span>
        </div>
        <div id="runwayPersonalReview" hidden>
          <strong id="runwayPersonalSong"></strong>
          <p class="hint" id="runwayPersonalContext"></p>
          <dl>
            <div class="rl-detail"><dt>Video prompt</dt><dd id="runwayPersonalPrompt"></dd></div>
            <div><dt class="runway-script-head">Voice script
              <select id="runwayPersonalTake" aria-label="Voice script take" aria-controls="runwayPersonalLine" hidden></select>
            </dt><dd id="runwayPersonalLine" aria-live="polite"></dd></div>
            <div hidden><dt>Song buttons</dt><dd id="runwayPersonalButtons"></dd></div>
            <div class="rl-detail runway-stages"><dt>Production stages</dt><dd id="runwayPersonalStages"></dd></div>
            <div class="runway-song-connection" hidden><dt>Song connection</dt><dd id="runwayPersonalConnection"></dd></div>
          </dl>
        </div>
        <div class="runway-preview"></div>
        <div class="runway-status" id="runwayPersonalStatus" role="status"></div>
        </div>
        <div id="rqModels"></div>
        <div class="actions" id="runwayTestActions">
          <button class="primary" type="button" id="runwayPersonalStart" hidden>Generate private video</button>
          <button class="secondary" type="button" id="runwayPersonalResume" hidden>Resume test</button>
          <button class="secondary" type="button" id="runwayPersonalRemove" hidden>Remove test</button>
        </div>`;
      window.SFRunwayListener?.bindDetails($('#runwayPersonalDetails'));
      const track=$('#runwayPersonalTrack'),source=$('#runwayPersonalSource');
      const draft=$('#runwayPersonalDraft'),start=$('#runwayPersonalStart'),remove=$('#runwayPersonalRemove');
      const status=$('#runwayPersonalStatus'),resume=$('#runwayPersonalResume');
      const take=$('#runwayPersonalTake');
      const connection=$('#runwayPersonalConnection');
      const full=$('#runwayPersonalFull'),imageStatus=$('#runwayPersonalImageStatus');
      const providers={openai:'OpenAI',anthropic:'Anthropic'};
      const sameSource=()=>job?.source===source.value&&job.reference?.url===data.references?.[source.value]?.url;
      function showReference(){
        const selected=job&&job.state!=='draft'?job.source:source.value;
        const current=data.references?.[selected];
        const reviewed=job?.state==='draft'&&!sameSource()?null:job?.reference;
        const ref=reviewed||current;
        const name=data.sources[selected]||'Unpublished banner';
        const url=ref?.url&&ref.url===current?.url?ref.url:'';
        const provider=providers[ref?.provider];
        $('#runwayPersonalImageName').textContent=name;
        $('#runwayPersonalAnalysis').textContent=provider&&ref.description?'Image analysis · '+provider:
          reviewed?'No AI image analysis':'Image analysis';
        $('#runwayPersonalDescription').textContent=ref?.description||(reviewed?
          'This draft uses song details and listening activity without a visual description.':
          'When available, a vision model identifies details in this banner before the prompt is written.');
        if(url===referenceUrl)return;
        referenceUrl=url;
        // Replace the node so a late response from a different banner cannot enable this draft.
        const image=new Image();
        image.id='runwayPersonalImage';
        image.alt='Reference banner for video generation · '+name;
        image.hidden=full.hidden=true;
        $('#runwayPersonalImage').replaceWith(image);
        full.removeAttribute('href');
        loaded=false;
        imageStatus.hidden=false;
        imageStatus.textContent=url?'Loading reference image…':'Banner unavailable. Choose another banner or refresh this page.';
        if(!url)return;
        image.onload=()=>{
          if(!image.isConnected)return;
          loaded=true;
          imageStatus.hidden=true;
          image.hidden=full.hidden=false;
          full.setAttribute('href',url);
          checkDraft();
        };
        image.onerror=()=>{
          if(!image.isConnected)return;
          imageStatus.textContent='Could not load the reference image. Refresh or choose another banner.';
          checkDraft();
        };
        image.setAttribute('src',url);
      }
      function checkDraft(){
        draft.disabled=busy||!!reason||!track.value||!source.value||!loaded;
        models?.update();
        if(job?.state!=='draft'||busy)return;
        if(job.takes?.length&&job.takes[job.take??0]!==job.line)unverified=true;
        const changed=job.track!==track.value||!sameSource()||job.voice!==studio.settings.voice;
        const limit=job.cost>0&&(studio.today>=data.settings.daily||studio.reserved+job.cost>data.settings.budget);
        start.textContent=job.cost?'Generate private video · ≈ '+job.cost+' credits':'Assemble private video · No credits';
        $('#runwayPersonalReview').hidden=changed;
        start.disabled=job.canRender===false||unverified||changed||!loaded||unsaved()||limit||!data.enabled;
        status.textContent=job.reason|| (changed?'Run the test again to use the new selection or saved voice.':
          unverified?'Reload or choose another take to verify the saved voice script.':
          !loaded?'Check the reference image before generating a video.':
          unsaved()?'Choose Save Runway ML above before generating a video.':
          !data.enabled?'Save and enable the Runway ML key above to render your draft.':
          limit?'The daily render limit or credit budget has been reached.':'Review your draft before generating the video.');
      }
      function present(){
        models?.refresh();
        const editable=!job||job.state==='draft';
        $('#runwayPersonalChoices').hidden=$('#runwayPersonalDraftActions').hidden=!!reason||!editable;
        $('#runwayPersonalReview').hidden=remove.hidden=!job;
        start.hidden=!job||!editable;
        resume.hidden=true;
        showReference();
        checkDraft();
        if(!job){status.replaceChildren();return;}
        const writer=providers[job.writer]||'Stoneward (local)';
        $('#runwayPersonalSong').textContent=job.title+' · '+(data.sources[job.source]||'Unpublished banner');
        $('#runwayPersonalContext').textContent=[data.scenes[job.scene],formatName(job),job.line.trim().split(/\s+/u).length+' words',voiceName(job.voice)+' voice',writer,...job.signals].join(' · ');
        $('#runwayPersonalPrompt').textContent=job.prompt;
        $('#runwayPersonalStages').textContent=(job.stages||[job.stage]).join('\n');
        $('#runwayPersonalLine').textContent=job.line;
        const buttons=$('#runwayPersonalButtons');
        buttons.textContent=(job.actions||[]).map(a=>a.label+' → '+a.title).join('   ·   ');
        buttons.parentElement.hidden=!buttons.textContent;
        connection.textContent=editable&&typeof job.connection==='string'?job.connection.trim():'';
        connection.parentElement.hidden=!connection.textContent;
        const choices=editable&&Array.isArray(job.takes)?job.takes:[];
        take.hidden=choices.length<2;
        take.replaceChildren();
        if(!take.hidden){
          choices.forEach((_,i)=>take.add(new Option('Take '+(i+1)+' of '+choices.length,String(i))));
          take.value=String(job.take??0);
        }
        if(editable)return;
        if(job.state==='failed'){status.textContent=job.message||'The private render stopped.';return;}
        if(!data.enabled){status.textContent='Enable Runway ML to resume this test.';return;}
        if(job.state==='ready'){
          preview=window.SFRunwayVideo.player(panel.querySelector('.runway-preview'),status,job);
          return;
        }
        window.SFRunwayVideo.progress(status,job);
        timeout=setTimeout(()=>submit({action:'personal_poll',id:job.id}),job.state==='queued'?150:5200);
      }
      async function submit(body){
        clearTimeout(timeout);
        const token=++revision;
        const polling=body.action==='personal_poll';
        const restoreFocus=body.action==='personal_take'&&document.activeElement===take;
        resume.hidden=true;
        if(!polling){
          busy=true;
          for(const element of [track,source,draft,start,remove,take])element.disabled=true;
          models?.update();
          status.textContent=body.action==='personal_draft'?'Reviewing the banner and writing your prompt and voice script…':
            body.action==='personal_take'?'Saving the voice script…':
            body.action==='personal_start'?'Checking your Runway key and balance before rendering…':'Removing test…';
        }
        try{
          const result=await request(body);
          if(!live(token))return;
          if(body.action==='personal_take'){
            const saved=result.job;
            if(saved?.id!==job.id||saved.state!=='draft'||saved.take!==body.take||
              saved.line!==job.takes[body.take]||saved.takes?.[body.take]!==saved.line)
              throw new Error('The voice script changed.');
          }
          if(result.studio){
            syncBudget(result.studio);
            close();
            closeTest=mountPersonal(result.studio);
            return;
          }
          syncBudget(result);
          job=result.job;
          unverified=false;
          if(sameSource()&&job.reference?.description)data.references[job.source]=job.reference;
          busy=false;
          present();
        }catch(err){
          if(!live(token))return;
          busy=false;
          if(body.action==='personal_take'||err.payload?.stale)unverified=true;
          checkDraft();
          status.textContent=err.message||'Could not load your private test. Refresh to check its status.';
          if(unverified&&!err.payload?.stale)status.textContent+=' Reload to verify the saved script.';
          resume.hidden=!polling&&!(body.action==='personal_remove'&&job.state!=='draft'&&job.state!=='failed');
          if(!resume.hidden)preview?.destroy();
        }finally{
          if(live(token)&&!polling){
            track.disabled=source.disabled=remove.disabled=take.disabled=false;
            if(restoreFocus&&document.activeElement===document.body&&!take.hidden)take.focus({preventScroll:true});
          }
        }
      }
      refreshTest=track.onchange=checkDraft;
      source.onchange=()=>{showReference();checkDraft();};
      take.onchange=()=>{
        if(busy||take.hidden||job?.state!=='draft')return;
        const index=take.selectedIndex;
        // Keep the visible choice paired with the last verified script until the server accepts it.
        take.value=String(job.take??0);
        if(index>=0&&index<job.takes.length&&index!==job.take)
          submit({action:'personal_take',id:job.id,take:index,...(job.revision?{revision:job.revision}:{})});
      };
      draft.onclick=()=>submit({action:'personal_draft',track:track.value,source:source.value});
      resume.onclick=()=>submit({action:'personal_poll',id:job.id});
      start.onclick=async()=>{
        if(unsaved())return refreshKey();
        if(busy||start.disabled||job?.state!=='draft')return;
        const reviewed=job;
        const confirmed=await ask({title:'Generate your private video?',description:(job.reused?'Use saved footage. ':'Runway receives the banner and prompt. ')+(job.previewAudio?'Use your preview audio. ':'')+
          `${formatName(job)} · About ${job.cost} credits. ${voiceName(job.voice)} will say “${job.line}”`,actionLabel:'Generate private video'});
        if(confirmed&&panel.isConnected&&job===reviewed&&!busy&&!start.disabled&&!unsaved())
          submit({action:'personal_start',id:reviewed.id,take:reviewed.take??0,confirmed:true,...(reviewed.revision?{revision:reviewed.revision}:{})});
      };
      remove.onclick=async()=>{
        const id=job.id;
        if(await ask({title:'Remove your private test?',description:'This deletes the draft and any saved test media. Runway may still charge for work already submitted.',actionLabel:'Remove test',danger:true})&&panel.isConnected)
          submit({action:'personal_remove',id});
      };
      testPanel=models=window.SFRunwayCompare?.mount(panel,api,{
        job:()=>job,
        disabled:()=>busy||unsaved()||!studio.enabled,
        verified:()=>!unverified&&loaded&&job?.track===track.value&&sameSource()&&job.voice===studio.settings.voice,
        pause:()=>preview?.stop(),
        syncBudget
      });
      present();
      return close;
    }
    async function watch(job,start){
      const token=++cycle;
      clearTimeout(timer);player?.destroy();
      const live=()=>token===cycle&&root.isConnected;
      const status=$('.runway-create .runway-status');
      async function advance(){
        if(!live())return;
        if(job?.state==='ready'){
          $('#runwayScene').value=job.scene;
          $('#runwaySource').value=job.source;
          player=window.SFRunwayVideo.player($('.runway-create .runway-preview'),status,job);
          report(studio.scenes[job.scene]+' · '+voiceName(job.voice)+' · Saved. Replay uses no credits.');
          return;
        }
        if(job?.state==='failed'){status.textContent=job.message||'Unable to finish this clip.';return;}
        window.SFRunwayVideo.progress(status,job);
        try{
          const result=await request(job?{action:'poll',id:job.id}:start);
          if(!live())return;
          syncBudget(result);
          job=result.job;
          if(['ready','failed'].includes(job.state)){
            const data=await request();
            if(!live())return;
            draw(data.studio);watch(job);return;
          }
          window.SFRunwayVideo.progress(status,job);
          timer=setTimeout(advance,job.state==='queued'?150:5200);
        }catch(err){
          if(live())status.textContent=err.message||'Check the task list before retrying.';
        }
      }
      await advance();
    }
    request().then(r=>{if(root.isConnected)draw(r.studio);}).catch(e=>{root.textContent=e.message;});
  }
  window.SFRunwayStudio={mount,openTest:id=>testPanel?.open(id)};
})();
