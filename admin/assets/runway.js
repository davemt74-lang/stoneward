(() => {
  'use strict';
  function mount(root,api,esc){
    if(!root)return;
    let studio,timer,player,closeTest,cycle=0;
    const request=body=>api('runway.php',body);
    const $=q=>root.querySelector(q);
    const options=(items,value)=>Object.entries(items).map(([id,name])=>
      `<option value="${esc(id)}"${value===id?' selected':''}>${esc(name)}</option>`).join('');
    const report=text=>{if($('#runwayNote'))$('#runwayNote').textContent=text;};
    const error=e=>report(e.message||'Could not load Runway settings.');
    const ask=options=>window.SFAdminConfirm.ask(options);
    const watcher=new MutationObserver(()=>{
      if(root.isConnected)return;
      clearTimeout(timer);player?.destroy();closeTest?.();cycle++;watcher.disconnect();
    });
    watcher.observe(root.parentElement,{childList:true});
    function draw(data){
      player?.destroy();closeTest?.();clearTimeout(timer);cycle++;
      studio=data;
      const s=data.settings;
      root.innerHTML=`<div class="panel-title"><div><h2>Hero video</h2>
        <p>Gen-4 Turbo · 5 seconds · AI voiceover</p></div>
        <button type="button" class="secondary" id="runwayCheck" ${data.enabled?'':'disabled'}>Check connection</button></div>
        <p id="runwayNote" role="status">${data.enabled?'Check your Runway API balance without starting a render.':'Save and enable the Runway ML key above to create clips.'}</p>
        <form id="runwaySettings">
          <div class="runway-fields">
            <label class="field">Streaming hero<select name="mode">${options({off:'Admin previews only',library:'Reuse saved clips only',auto:'Personal messages after songs'},s.mode)}</select></label>
            <label class="field">Voice<select name="voice">${options(Object.fromEntries(data.voices.map(v=>[v,v])),s.voice)}</select></label>
            <label class="field">New shots per scene before reuse<input type="number" name="variants" required min="1" max="100" value="${s.variants}"></label>
            <label class="field">Renders per day<input type="number" name="daily" required min="1" max="100" value="${s.daily}"></label>
            <label class="field">Total credit budget<input type="number" name="budget" required min="0" max="1000000" value="${s.budget}"></label>
          </div>
          <p class="hint">Each new shot and voice reserves about ${data.cost} credits. A fresh voice with a saved shot reserves one. ${data.visualCount} silent shots saved. <span id="runwayToday">${data.today}</span> of ${s.daily} renders used today (UTC). <span id="runwayReserved">${data.reserved}</span> of ${s.budget} credits reserved across all attempts, including previews and failures.</p>
          <p class="hint">At halfway, eligible signed-in listeners get a new script based on the song, their activity, locale and local time. The message appears only after they finish. Chat provider usage is billed separately. Without a chat provider, Stoneward composes the message locally. Runway receives the published image, motion prompt and a private voice line starting with the listener’s first name.</p>
          <div class="actions"><button class="primary">Save hero settings</button></div>
        </form>
        <section id="runwayPersonal" aria-labelledby="runwayPersonalTitle"></section>
        <div class="runway-create">
          <h3>Public sample</h3>
          <div class="runway-fields">
            <label class="field">Public sample banner<select id="runwaySource">${options(data.sources)}</select></label>
            <label class="field">Scene<select id="runwayScene">${options(data.scenes,'welcome')}</select></label>
          </div>
          <div class="actions"><button type="button" class="secondary" id="runwayCreate" ${data.enabled?'':'disabled'}>Preview 5-second clip</button></div>
          <div class="runway-preview"></div><div class="runway-status"></div>
        </div>
        <div class="runway-library"><h3>Saved clips and tasks</h3>
          ${data.jobs.length?data.jobs.map(j=>`<div class="runway-row"><div><strong>${esc(data.scenes[j.scene])} · ${esc(j.voice)}</strong>
            <p>${esc(data.sources[j.source]||'Unpublished banner')} · ${esc(j.state)}</p></div>
            <div class="actions"><button type="button" class="secondary" data-review="${j.id}" ${j.active&&data.enabled?'':'disabled'}>${j.state==='ready'?'Preview':j.state==='failed'?'Details':'Resume'}</button>
            <button type="button" class="danger" data-remove="${j.id}">Remove</button></div></div>`).join(''):'<p class="hint">No clips yet. Preview a scene above to save your first one.</p>'}
        </div>`;
      closeTest=mountPersonal(data);
      $('#runwayCheck').onclick=async e=>{
        const button=e.currentTarget;button.disabled=true;report('Checking Runway…');
        try{const r=await request({action:'check'});report('Connected · '+r.balance.toLocaleString()+' API credits available');}
        catch(err){error(err);}finally{button.disabled=false;}
      };
      $('#runwaySettings').onsubmit=async e=>{
        e.preventDefault();
        const form=new FormData(e.currentTarget);
        const mode=form.get('mode');
        if(mode==='auto'&&!await ask({title:'Enable automatic renders?',description:'Halfway through eligible songs, Stoneward may use your configured chat provider and Runway credits. The first name goes to Runway for private speech. Skipped songs may still cost credits.',actionLabel:'Enable automatic renders'}))return;
        try{
          const r=await request({action:'save',confirmed:true,mode,variants:Number(form.get('variants')),voice:form.get('voice'),daily:Number(form.get('daily')),budget:Number(form.get('budget'))});
          draw(r.studio);report('Hero settings saved.');
        }catch(err){error(err);}
      };
      $('#runwayCreate').onclick=async()=>{
        const source=$('#runwaySource').value,scene=$('#runwayScene').value;
        const saved=studio.jobs.find(j=>j.source===source&&j.scene===scene&&j.voice===s.voice&&j.active);
        if(saved){watch(saved);return;}
        if(!await ask({title:'Create a five-second clip?',description:`Runway will animate this public banner and generate a ${s.voice} voiceover. Estimated cost is ${studio.cost} credits. Matching saved clips are reused. The saved hero settings control public playback.`,actionLabel:'Generate clip'}))return;
        watch(null,{action:'start',confirmed:true,source,scene});
      };
      root.querySelectorAll('[data-review]').forEach(btn=>btn.onclick=()=>watch(studio.jobs.find(j=>j.id===btn.dataset.review)));
      root.querySelectorAll('[data-remove]').forEach(btn=>btn.onclick=async()=>{
        if(!await ask({title:'Remove this clip?',description:'This deletes the local copy and stops tracking the task. Runway may still charge for submitted work. Automatic mode may generate a replacement.',actionLabel:'Remove clip',danger:true}))return;
        try{draw((await request({action:'remove',id:btn.dataset.remove})).studio);}
        catch(err){error(err);}
      });
    }
    // Private tests and public samples have independent players and polling lifetimes.
    function mountPersonal(data){
      const panel=$('#runwayPersonal'),personal=data.personal;
      if(!personal)return;
      const {tracks,defaultTrack,hasHistory,first,reason}=personal;
      let job=personal.job,timeout,preview,revision=0;
      const live=token=>panel.isConnected&&token===revision;
      const close=()=>{revision++;clearTimeout(timeout);preview?.destroy();};
      panel.innerHTML=`
        <div class="runway-test-heading"><h3 id="runwayPersonalTitle">Personalized video test</h3>
          <span class="badge">Private${first?' · '+esc(first):''}</span></div>
        <p class="hint">${esc(reason||'Preview your end-of-song message without playing a song or changing your listening history.')}</p>
        <div id="runwayPersonalChoices">
          ${hasHistory?'':'<p class="hint">No recent plays are available. Choose a published song for this test.</p>'}
          <div class="runway-fields">
            <label class="field">${hasHistory?'From your listening history':'Published song'}<select id="runwayPersonalTrack">${options(tracks,job?.track||defaultTrack)}</select></label>
            <label class="field">Hero banner<select id="runwayPersonalSource">${options(data.sources,job?.source)}</select></label>
          </div>
          <div class="actions">
            <button class="secondary" type="button" id="runwayPersonalDraft">Test personalized video</button>
            <span class="hint">Draft only · No Runway credits. Chat provider charges may apply.</span>
          </div>
        </div>
        <div id="runwayPersonalReview" hidden>
          <strong id="runwayPersonalSong"></strong>
          <p class="hint" id="runwayPersonalContext"></p>
          <dl>
            <div><dt>Video prompt</dt><dd id="runwayPersonalPrompt"></dd></div>
            <div><dt>Voice script</dt><dd id="runwayPersonalLine"></dd></div>
          </dl>
        </div>
        <div class="runway-preview"></div>
        <div class="runway-status" id="runwayPersonalStatus" role="status"></div>
        <div class="actions">
          <button class="primary" type="button" id="runwayPersonalStart" hidden>Generate private video · ≈ ${data.cost} credits</button>
          <button class="secondary" type="button" id="runwayPersonalResume" hidden>Resume test</button>
          <button class="secondary" type="button" id="runwayPersonalRemove" hidden>Remove test</button>
        </div>`;
      const track=$('#runwayPersonalTrack'),source=$('#runwayPersonalSource');
      const draft=$('#runwayPersonalDraft'),start=$('#runwayPersonalStart'),remove=$('#runwayPersonalRemove');
      const status=$('#runwayPersonalStatus'),resume=$('#runwayPersonalResume');
      function checkDraft(){
        if(job?.state!=='draft')return;
        const changed=job.track!==track.value||job.source!==source.value||job.voice!==data.settings.voice;
        const limit=data.today>=data.settings.daily||data.reserved+data.cost>data.settings.budget;
        start.disabled=changed||limit||!data.enabled;
        status.textContent=changed?'Run the test again to use the new selection or saved voice.':
          !data.enabled?'Save and enable the Runway ML key above to render your draft.':
          limit?'The daily render limit or credit budget has been reached.':'Review the prompt and script before generating your five-second video.';
      }
      function present(){
        const editable=!job||job.state==='draft';
        $('#runwayPersonalChoices').hidden=!!reason||!editable;
        draft.disabled=!!reason||!track.value||!source.value;
        $('#runwayPersonalReview').hidden=remove.hidden=!job;
        start.hidden=!job||!editable;
        resume.hidden=true;
        if(!job){status.replaceChildren();return;}
        const writer={openai:'OpenAI',anthropic:'Anthropic',local:'Stoneward (local)'}[job.writer];
        $('#runwayPersonalSong').textContent=job.title+' · '+(data.sources[job.source]||'Unpublished banner');
        $('#runwayPersonalContext').textContent=[data.scenes[job.scene],job.voice+' voice',writer,...job.signals].join(' · ');
        $('#runwayPersonalPrompt').textContent=job.prompt;
        $('#runwayPersonalLine').textContent=job.line;
        if(editable){checkDraft();return;}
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
        resume.hidden=true;
        if(!polling){
          for(const element of [track,source,draft,start,remove])element.disabled=true;
          status.textContent=body.action==='personal_draft'?'Writing your prompt and voice script…':
            body.action==='personal_start'?'Starting your private video…':'Removing test…';
        }
        try{
          const result=await request(body);
          if(!live(token))return;
          if(result.studio){
            close();
            closeTest=mountPersonal(result.studio);
            return;
          }
          if(body.action==='personal_start'){
            $('#runwayToday').textContent=data.today=result.today;
            $('#runwayReserved').textContent=data.reserved=result.reserved;
          }
          job=result.job;
          present();
        }catch(err){
          if(!live(token))return;
          checkDraft();
          status.textContent=err.message||'Could not load your private test. Refresh to check its status.';
          resume.hidden=!polling&&!(body.action==='personal_remove'&&job.state!=='draft'&&job.state!=='failed');
          if(!resume.hidden)preview?.destroy();
        }finally{
          if(live(token)&&!polling)track.disabled=source.disabled=draft.disabled=remove.disabled=false;
        }
      }
      track.onchange=source.onchange=checkDraft;
      draft.onclick=()=>submit({action:'personal_draft',track:track.value,source:source.value});
      resume.onclick=()=>submit({action:'personal_poll',id:job.id});
      start.onclick=async()=>{
        const id=job.id;
        if(await ask({title:'Generate your private video?',description:`Runway will receive this banner, the exact video prompt and the voice script with your first name. This five-second test reserves about ${data.cost} credits and stays out of the public library.`,actionLabel:'Generate private video'})&&panel.isConnected)
          submit({action:'personal_start',id,confirmed:true});
      };
      remove.onclick=async()=>{
        const id=job.id;
        if(await ask({title:'Remove your private test?',description:'This deletes the draft and any saved test media. Runway may still charge for work already submitted.',actionLabel:'Remove test',danger:true})&&panel.isConnected)
          submit({action:'personal_remove',id});
      };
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
          report(studio.scenes[job.scene]+' · '+job.voice+' · Saved. Replay uses no credits.');
          return;
        }
        if(job?.state==='failed'){status.textContent=job.message||'Unable to finish this clip.';return;}
        window.SFRunwayVideo.progress(status,job);
        try{
          const result=await request(job?{action:'poll',id:job.id}:start);
          if(!live())return;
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
  window.SFRunwayStudio={mount};
})();
