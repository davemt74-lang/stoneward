/* Keep private studio data out of diagnostic reports and live refreshes out of draft edits. */
(() => {
  'use strict';
  const fields={
    topic:'Engagement topic',tone:'Emotional tone',intensity:'Movement intensity',
    camera:'Camera direction',sourcing:'Video sourcing',variety:'Performance variety'
  };
  const intervals=['Intelligent','1 song','2 songs','3 songs','4 songs','5 songs'];
  const billing='Runway bills your connected account. Sponsored costs count against the campaign budget.';
  const label=(choices,key,value)=>choices?.[key]?.[value]||String(value||'').replace(/[_-]/g,' ');
  function performanceText(p,choices){
    if(!p||p.variant==='custom')return '';
    return ['topic','tone','intensity','camera'].map(key=>label(choices,key,p[key])).filter(Boolean).join(' · ');
  }
  // Share a display preference across the Admin test panels. Never store prompts or account data.
  const detailsKey='sf-runway-production-details';
  let visible=false;
  try{visible=localStorage.getItem(detailsKey)==='1';}catch{}
  function bindDetails(input){
    const apply=()=>{
      for(const panel of document.querySelectorAll('#runwayDebug,#runwayPersonal'))panel.dataset.details=visible?'on':'off';
      for(const field of document.querySelectorAll('[data-runway-details]'))field.checked=visible;
    };
    input.dataset.runwayDetails='';
    input.onchange=()=>{
      visible=input.checked;
      apply();
      try{localStorage.setItem(detailsKey,visible?'1':'0');}catch{}
    };
    apply();
  }
  function mount(root,hooks){
    const $=name=>root.querySelector('#runwayListener'+name);
    const host=$('Controls');
    host.innerHTML=`
      <div class="rl-settings">
        <label for="runwayListenerFormat">Message format</label>
        <select id="runwayListenerFormat" aria-describedby="runwayListenerTerms"></select>
        <label for="runwayListenerInterval">Generate video interval</label>
        <select id="runwayListenerInterval" aria-describedby="runwayListenerIntervalHint"></select>
        <small id="runwayListenerIntervalHint"></small>
        <label class="rl-switch rl-sponsor-switch">
          <input type="checkbox" role="switch" id="runwayListenerSponsoredOnly" aria-describedby="runwayListenerSponsorHint runwayListenerBilling" checked>Sponsored videos only
        </label>
        <div class="rl-sponsor-help">
          <small id="runwayListenerSponsorHint"></small>
          <small id="runwayListenerBilling"></small>
        </div>
        <div class="rl-message-actions">
          <label class="rl-switch"><input type="checkbox" role="switch" id="runwayListenerEnabled">Personal messages after songs</label>
          <button id="runwayListenerSave" disabled>Save settings</button>
          <button id="runwayListenerTest" class="rc-primary" aria-haspopup="dialog">Test privately</button>
        </div>
      </div>
      <div class="rl-meta"><span id="runwayListenerTerms"></span><span id="runwayListenerNote" role="status"></span></div>
      <div class="rl-direction" id="runwayListenerDirection"></div>
      <div class="rl-meta rl-preferences">
        <span id="runwayListenerMemory">Performance memory favors different movements for each listener.</span>
        <label class="rl-details-toggle"><input type="checkbox" id="runwayListenerDetails">Show production details</label>
      </div>`;
    const menus={};
    for(const [key,title] of Object.entries(fields)){
      const field=document.createElement('label');
      field.textContent=title;
      const menu=menus[key]=document.createElement('select');
      menu.id='runwayListener'+key[0].toUpperCase()+key.slice(1);
      field.append(menu);
      $('Direction').append(field);
    }
    bindDetails($('Details'));
    const dialog=document.createElement('dialog');
    dialog.id='runwayListenerDialog';dialog.className='rd-popup';
    dialog.setAttribute('aria-labelledby','runwayListenerHeading');
    root.append(dialog);
    const format=$('Format'),interval=$('Interval'),enabled=$('Enabled'),save=$('Save'),test=$('Test'),note=$('Note');
    const sponsoredOnly=$('SponsoredOnly');
    const sponsorRule=()=>sponsoredOnly.checked?'Skip automatic renders unless a matching partner has enough budget.':
      'Allow artist-only videos from the normal budget when no funded partner matches.';
    $('Billing').textContent=billing;
    interval.replaceChildren(...intervals.map((text,i)=>new Option(text,i?String(i):'intelligent')));
    const duration=f=>f.targetSeconds===0?'Dynamic':f.id==='loop'?f.seconds+' sec loop':(f.targetSeconds||f.seconds)+' sec';
    const description=f=>duration(f)+' · '+f.minWords+'–'+f.maxWords+' words';
    const ask=question=>window.SFAdminConfirm.ask(question);
    let settings,formats=[],options={},saving=false,version=0,session;
    const selected=()=>formats.find(f=>f.id===format.value);
    const direction=()=>Object.fromEntries(Object.entries(menus).map(([key,menu])=>[key,menu.value]));
    const changed=()=>Object.keys(menus).some(k=>menus[k].value!==(settings.direction?.[k]||''));
    const intervalChanged=()=>!!settings&&interval.value!==settings.interval;
    const sponsorChanged=()=>!!settings&&sponsoredOnly.checked!==settings.sponsoredOnly;
    const messageChanged=()=>!!settings&&(format.value!==settings.format||enabled.checked!==settings.enabled||changed());
    const dirty=()=>messageChanged()||intervalChanged()||sponsorChanged();
    const maximum=f=>f.maxCost||f.portraitCost||f.cost;
    const sourcing=(d,f)=>d.sourcing==='reuse'
      ?'Only a matching saved shot · Up to '+f.voiceCost+' credits for voice'
      :'Up to '+maximum(f)+' credits per new render'+(d.sourcing==='new'?'':' · '+f.voiceCost+' for voice on a reused shot');
    function controls(){
      const f=selected(),dir=direction();
      const available=settings?.available&&!hooks.unsaved();
      save.disabled=saving||!f||!dirty()||enabled.checked&&!available;
      test.disabled=saving||!f||!available;
      enabled.disabled=saving||!available&&!enabled.checked;
      sponsoredOnly.disabled=interval.disabled=format.disabled=saving;
      const n=Number(interval.value);
      $('IntervalHint').textContent=n?'Generation starts during songs '+n+', '+(n*2)+', '+(n*3)+' and so on. Skips don’t count.':
        'Adapts to each listener’s responses and recent skips.';
      $('SponsorHint').textContent=sponsorRule();
      for(const menu of Object.values(menus))menu.disabled=saving;
      $('Terms').textContent=!available?'Enable and save your Runway key in AI Providers to start rendering.':f?sourcing(dir,f):'';
      $('Memory').textContent=dir.sourcing==='reuse'?'Without a compatible shot, Stoneward skips the render.':
        'Performance memory favors different movements for each listener.';
    }
    function update(report){
      const presets=report.listener?.formats;
      host.hidden=!report.settings||!presets?.length;
      if(host.hidden||saving)return;
      const editing=messageChanged(),editingInterval=intervalChanged(),editingSponsor=sponsorChanged();
      if(JSON.stringify(formats)!==JSON.stringify(presets)){
        const old=format.value;
        formats=presets;
        format.replaceChildren(...formats.map(f=>new Option(description(f)+(f.id==='fifteen'?' · Recommended':''),f.id)));
        if(editing)format.value=old;
      }
      const next=report.listener.options||{};
      if(JSON.stringify(next)!==JSON.stringify(options)){
        options=next;
        for(const [key,menu] of Object.entries(menus)){
          const old=menu.value;
          menu.replaceChildren(...Object.entries(options[key]||{}).map(([id,label])=>new Option(label,id)));
          if(editing&&options[key]?.[old])menu.value=old;
        }
      }
      $('Direction').hidden=!options.topic;
      settings={format:report.settings.format,enabled:report.listener.enabled,direction:report.listener.direction,
        interval:report.listener.interval??'intelligent',sponsoredOnly:report.listener.sponsoredOnly!==false,
        available:report.checks.enabled&&report.checks.configured};
      if(!editingInterval)interval.value=settings.interval;
      if(!editingSponsor)sponsoredOnly.checked=settings.sponsoredOnly;
      if(!editing){
        format.value=settings.format;
        enabled.checked=settings.enabled;
        for(const [key,menu] of Object.entries(menus))menu.value=settings.direction?.[key]||'';
      }
      controls();
    }
    for(const field of [format,interval,sponsoredOnly,enabled,...Object.values(menus)])field.onchange=()=>{
      controls();
      note.textContent=dirty()?(test.disabled||!messageChanged()?'Unsaved changes.':'Unsaved changes. Test privately before saving.') :'';
    };
    async function request(body){
      const opts={credentials:'same-origin',cache:'no-store'};
      if(body){
        if(!hooks.csrf())throw new Error('Reopen DDD to refresh your Admin session.');
        opts.method='POST';opts.headers={'Content-Type':'application/json','X-CSRF-Token':hooks.csrf()};
        opts.body=JSON.stringify(body);
      }
      const res=await fetch('api/runway.php',opts);
      const data=await res.json();
      if(!res.ok||!data.ok)throw new Error(data.message||'Could not update listener messages.');
      return data;
    }
    save.onclick=async()=>{
      if(save.disabled)return;
      const token=version,f=selected();
      const next={format:f.id,enabled:enabled.checked};
      if(intervalChanged())next.interval=interval.value;
      if(sponsorChanged())next.sponsoredOnly=sponsoredOnly.checked;
      if(changed())next.direction=direction();
      if(next.enabled&&(hooks.unsaved()||!settings.available)){note.textContent='Enable and save your Runway key first.';return;}
      saving=true;controls();
      try{
        if(next.enabled){
          const ok=await ask({title:settings.enabled?'Change automatic messages?':'Enable automatic messages?',
            description:description(f)+' · Video interval · '+interval.selectedOptions[0].text+'. '+sponsorRule()+' '+
              (menus.sourcing.value==='reuse'?'Saved shots only. Voice can reserve up to '+f.voiceCost:'A new render reserves up to '+maximum(f))+
              ' Runway credits. '+billing+' Charges may apply even if a listener skips. Runway receives the listener’s first name for speech.',
            actionLabel:settings.enabled?'Save settings':'Enable messages'});
          if(!ok||token!==version)return;
        }
        note.textContent='Saving…';
        const result=await request({action:'listener_settings',...next,confirmed:true});
        document.dispatchEvent(new CustomEvent('runway-listener-changed',{detail:result.studio}));
        if(token!==version)return;
        settings={...settings,...next};
        note.textContent=next.enabled?'Saved. Settings apply to eligible listens.':'Saved. Automatic messages are off.';
        hooks.refresh();
      }catch(e){
        if(token===version)note.textContent=e.message||'Refresh to verify the saved settings.';
      }finally{
        if(token===version){saving=false;controls();}
      }
    };
    function clear(){
      if(!session)return;
      clearTimeout(session.timer);
      session.player?.destroy();
      $('Audio')?.pause();
      session=null;
      dialog.replaceChildren();
    }
    function syncTest(){
      hooks.refresh();
      request().then(({studio})=>{
        if(!session)document.dispatchEvent(new CustomEvent('runway-personal-changed',{detail:studio}));
      }).catch(()=>{note.textContent='Refresh the private test to check its saved state.';});
    }
    dialog.onclose=()=>{
      if(dialog.open)return;
      const changed=session?.changed;
      clear();
      if(changed)syncTest();
    };
    function close(){
      version++;dialog.close();clear();settings=null;saving=false;
      note.textContent='';host.hidden=true;
    }
    test.onclick=()=>{
      if(test.disabled||dialog.open)return;
      if(hooks.unsaved()){note.textContent='Save your Runway key before testing.';return;}
      clear();
      const ctx=session={};
      const live=()=>session===ctx&&dialog.open;
      const preset=selected(),dir=direction(),overrides=changed()?{direction:dir}:{};
      dialog.innerHTML=`
        <div class="rd-popup-head"><div><div class="rd-kicker">Only you · Private test</div>
          <h2 id="runwayListenerHeading">Test a listener message</h2></div>
          <button id="runwayListenerClose" aria-label="Close private test">Close &nbsp; ×</button></div>
        <div id="runwayListenerFormatInfo"></div>
        <div class="rl-meta">
          <span id="runwayListenerSelection"></span>
          <label class="rl-details-toggle"><input type="checkbox" id="runwayListenerShowDetails">Show production details</label>
        </div>
        <div id="runwayListenerFields" hidden>
          <div class="rl-grid">
            <label><span id="runwayListenerTrackLabel"></span><select id="runwayListenerTrack"></select></label>
            <label>Reference banner<select id="runwayListenerSource"></select></label>
          </div>
          <div class="rl-reference">
            <img id="runwayListenerImage" alt="Reference banner" hidden>
            <div><div id="runwayListenerAnalysis" class="rl-detail"></div>
              <small>Writing and image analysis may incur AI charges. Drafting uses no Runway credits and leaves automatic messages unchanged.</small>
              <button id="runwayListenerDraft">Create draft</button>
            </div>
          </div>
        </div>
        <div id="runwayListenerReview" hidden>
          <div id="runwayListenerMeta"></div>
          <div class="rl-heading"><strong>Voice script</strong><select aria-label="Private voice script take" id="runwayListenerTake" hidden></select></div>
          <div id="runwayListenerLine"></div>
          <small id="runwayListenerButtons"></small>
          <small id="runwayListenerConnection"></small>
          <div class="rl-detail" id="runwayListenerBreakdown">
            <strong>Production stages</strong><ol id="runwayListenerStages"></ol>
            <strong>Performance</strong><div id="runwayListenerPerformance"></div>
            <strong>Video prompt</strong><div id="runwayListenerPrompt"></div>
          </div>
          <div id="runwayListenerEditTools" class="rl-heading" hidden>
            <button id="runwayListenerEdit">Edit script and prompt</button>
            <button id="runwayListenerPreview">Preview voice</button>
          </div>
          <form id="runwayListenerEditor" autocomplete="off" hidden>
            <label>Voice script<textarea id="runwayListenerScriptInput" rows="4" required></textarea></label>
            <small id="runwayListenerCount"></small>
            <label>Video prompt<textarea id="runwayListenerPromptInput" rows="5" required></textarea></label>
            <small id="runwayListenerPromptCount"></small>
            <div class="rl-actions"><button type="button" id="runwayListenerCancelEdit">Cancel</button>
              <button type="submit" id="runwayListenerApply" class="rc-primary">Save edits</button></div>
          </form>
          <audio id="runwayListenerAudio" controls preload="none" aria-label="Private voice preview" hidden></audio>
        </div>
        <div id="runwayListenerFrame"></div>
        <div id="runwayListenerPlayer"></div>
        <div id="runwayListenerStatus" role="status">Loading your listening history…</div>
        <div class="rl-actions"><button id="runwayListenerRemove" hidden>Remove test</button>
          <button id="runwayListenerRetry" hidden>Reload test</button>
          <button id="runwayListenerStart" class="rc-primary" hidden>Generate private video</button></div>`;
      bindDetails($('ShowDetails'));
      $('Selection').textContent=Object.entries(dir).filter(([,v])=>v&&v!=='auto').map(([k,v])=>label(options,k,v)+(k==='variety'?' variety':k==='intensity'?' movement':'')).join(' · ');
      const track=$('Track'),source=$('Source'),draft=$('Draft'),start=$('Start'),remove=$('Remove'),take=$('Take');
      const status=$('Status'),retry=$('Retry'),editor=$('Editor'),preview=$('Preview'),audio=$('Audio');
      const scriptField=$('ScriptInput'),promptField=$('PromptInput');
      const current=()=>ctx.studio?.references?.[source.value];
      const verified=()=>ctx.loaded&&ctx.job?.track===track.value&&ctx.job?.source===source.value&&
        ctx.job.reference?.url===current()?.url&&ctx.job.voice===ctx.studio.settings.voice;
      const jobFormat=()=>formats.find(f=>f.id===(ctx.job?.format||'short'));
      const matching=()=>verified()&&jobFormat()?.id===preset.id&&
        (!ctx.job.direction||Object.keys(menus).every(k=>dir[k]===ctx.job.direction[k]));
      const estimate=()=>ctx.job?.cost??jobFormat()?.cost;
      const creditLabel=n=>n+(n===1?' credit':' credits');
      const voice=job=>ctx.studio.voiceLabels?.[job.voice]||'Custom voice';
      const choose=(menu,labels,key)=>{
        menu.replaceChildren(...Object.entries(labels).map(([id,name])=>new Option(name,id)));
        if(labels[key])menu.value=key;
      };
      $('Close').onclick=()=>dialog.close();
      const selectedTerms=description(preset)+' · '+sourcing(dir,preset);
      const limited=cost=>cost>0&&(ctx.studio.today>=ctx.studio.settings.daily||ctx.studio.reserved+cost>ctx.studio.settings.budget);
      $('FormatInfo').textContent=selectedTerms;
      function lock(){
        const job=ctx.job;
        const editable=!job||job.state==='draft';
        const blocked=!!ctx.busy||!editor.hidden;
        track.disabled=source.disabled=take.disabled=remove.disabled=retry.disabled=blocked;
        draft.disabled=blocked||!ctx.loaded||!track.value||!source.value||!editable;
        $('Edit').disabled=blocked||!matching()||ctx.unverified;
        for(const el of editor.elements)el.disabled=!!ctx.busy;
        const noPaid=blocked||!editable||!matching()||ctx.unverified||!ctx.studio?.enabled||hooks.unsaved();
        start.disabled=noPaid||job?.canRender===false||!Number.isFinite(estimate())||limited(estimate());
        preview.disabled=noPaid||!!job?.previewAudio||!Number.isFinite(job?.voiceCost)||limited(job.voiceCost);
      }
      function reference(){
        const ref=current();
        ctx.loaded=false;
        const image=new Image();
        image.id='runwayListenerImage';image.alt='Reference banner';image.hidden=true;
        $('Image').replaceWith(image);
        $('Analysis').textContent=ref?.description||'';
        if(!ref?.url){status.textContent='Choose a published reference banner.';lock();return;}
        image.onload=()=>{
          if(!image.isConnected)return;
          image.hidden=false;ctx.loaded=true;
          if(ctx.job?.state==='draft'&&!ctx.busy)draftStatus();
          lock();
        };
        image.onerror=()=>{
          if(!image.isConnected)return;
          status.textContent='Could not load this banner. Choose another image.';lock();
        };
        image.src=ref.url;lock();
      }
      function draftStatus(){
        const same=matching();
        start.hidden=!same;
        status.textContent=!same?'Create a new draft to use the selected settings, song, banner and voice.':
          ctx.unverified?'Reload to verify your test before rendering.':
          !ctx.studio.enabled?'Enable your Runway key in AI Providers to render.':
          ctx.job.reason||(limited(estimate())?'The daily render limit or local budget has been reached.':
          ctx.job.previewAudio?'Voice ready. Play the audio to review it before you render.':'Review your draft before rendering.');
      }
      function breakdown(job){
        const p=job.performance||{};
        const plan=[performanceText(p,options),p.movement,p.expression,job.reused?'Saved footage':''].filter(Boolean);
        $('Performance').textContent=plan.join(' · ')||'Original direction';
        $('Stages').replaceChildren(...(job.stages||[job.stage]).map(step=>{
          const li=document.createElement('li');
          li.textContent=step;
          return li;
        }));
        $('Prompt').textContent=job.prompt;
      }
      function present(){
        const {job,studio}=ctx;
        const editable=!job||job.state==='draft';
        $('FormatInfo').textContent=editable?selectedTerms:job.previewing?'Creating a voice preview…':
          'You have a private test. Remove it before drafting another message.';
        $('Fields').hidden=!editable||!!studio.personal.reason;
        $('Review').hidden=remove.hidden=!job;
        $('EditTools').hidden=!editable;
        start.hidden=retry.hidden=true;
        status.textContent=studio.personal.reason||'';
        audio.pause();audio.hidden=true;audio.removeAttribute('src');
        if(!job)return;
        const f=jobFormat();
        const words=job.line?.trim().split(/\s+/u).length;
        const length=job.estimatedSeconds&&f?.loop?'~'+job.estimatedSeconds+'s speech':'';
        $('Meta').textContent=[job.title,f&&(job.seconds||f.seconds)+'s'+(f.loop?' loop':''),words&&words+' words',length,voice(job),job.writer].filter(Boolean).join(' · ');
        $('Line').textContent=job.line;
        $('Buttons').textContent=(job.actions||[]).map(a=>a.label+' → '+a.title).join('   ·   ');
        $('Buttons').hidden=!job.actions?.length;
        $('Connection').textContent=job.connection||'';
        breakdown(job);
        take.hidden=!editable||!(job.takes?.length>1);
        if(!take.hidden){
          take.replaceChildren(...job.takes.map((_,i)=>new Option('Take '+(i+1),String(i))));
          take.value=String(job.take??0);
        }
        if(editable){
          draft.textContent='Regenerate script';
          if(job.previewAudio){
            const url=new URL(job.previewAudio,document.baseURI);
            if(url.origin===location.origin){audio.src=url.href;audio.hidden=false;}
          }
          preview.hidden=!!job.previewAudio;
          preview.textContent='Preview voice · '+creditLabel(job.voiceCost);
          start.textContent=estimate()?'Generate private video · up to '+creditLabel(estimate()):'Assemble private video · No credits';
          draftStatus();return;
        }
        if(job.state==='failed'){status.textContent=job.message||'Test failed. Remove this test before starting another.';return;}
        if(!studio.enabled){status.textContent='Enable Runway to resume your test.';return;}
        if(job.state==='ready'){
          ctx.player=window.SFRunwayVideo.player($('Frame'),$('Player'),job);
          return;
        }
        window.SFRunwayVideo.progress(status,job);
        ctx.timer=setTimeout(()=>run({action:'personal_poll',id:job.id}),job.state==='queued'?150:5200);
      }
      async function run(body){
        if(!live()||ctx.busy)return;
        clearTimeout(ctx.timer);
        ctx.busy=true;audio.pause();lock();
        if(body?.action!=='personal_poll'){
          status.textContent=!body?'Loading your listening history…':body.action==='personal_draft'?'Writing your private message…':
            body.action==='personal_edit'?'Saving edits…':body.action==='personal_voice'?'Creating your voice preview…':
            body.action==='personal_take'?'Saving this take…':body.action==='personal_start'?'Checking your balance and starting the render…':'Removing test…';
        }
        try{
          const result=await request(body);
          if(!live()){if(body&&!session)syncTest();return;}
          if(body)ctx.changed=true;
          if(result.studio){
            ctx.studio=result.studio;
            const {personal,sources}=ctx.studio;
            ctx.job=personal.job;
            ctx.player?.destroy();ctx.player=null;$('Player').replaceChildren();
            $('TrackLabel').textContent=personal.hasHistory?'Recent song':'Published song';
            choose(track,personal.tracks,ctx.job?.track||personal.defaultTrack);
            choose(source,sources,ctx.job?.source);
            draft.textContent='Create draft';
            if(!personal.reason&&(!ctx.job||ctx.job.state==='draft'||ctx.job.previewing))reference();
          }else{
            const job=result.job;
            if(!job?.id||body.id&&job.id!==body.id||
              body.action==='personal_take'&&(job.take!==body.take||job.line!==ctx.job.takes[body.take]))throw new Error('The draft changed. Reload before rendering.');
            ctx.job=job;
            if(job.reference?.description&&job.reference.url===current()?.url)$('Analysis').textContent=job.reference.description;
          }
          if(ctx.job?.state==='draft'&&ctx.job.takes?.length&&ctx.job.takes[ctx.job.take??0]!==ctx.job.line)
            throw new Error('The saved take changed. Reload before rendering.');
          if(body?.action==='personal_edit'||!body)editor.hidden=true;
          if(result.today!==undefined)Object.assign(ctx.studio,{today:result.today,reserved:result.reserved});
          ctx.unverified=false;
          present();
          if(body?.action==='personal_draft')$('Review').scrollIntoView({block:'start'});
          if(ctx.job?.previewAudio&&body?.action==='personal_poll')audio.scrollIntoView({block:'nearest'});
          if(body&&body.action!=='personal_take'&&body.action!=='personal_draft')hooks.refresh();
        }catch(e){
          if(!live())return;
          if(body?.action==='personal_edit'){
            // Keep the attempted edits available for correction. A reload discards them.
            status.textContent=e.message||'Unable to save this edit. Check the script and try again.';
            ctx.unverified=true;
            retry.hidden=false;
            return;
          }
          ctx.unverified=true;
          retry.hidden=false;
          status.textContent=e.message||'Reload to verify this test before another attempt.';
        }finally{
          if(live()){ctx.busy=false;lock();}
        }
      }
      track.onchange=source.onchange=()=>{
        if(ctx.job)draftStatus();
        reference();
      };
      draft.onclick=()=>run({action:'personal_draft',track:track.value,source:source.value,format:preset.id,...overrides});
      take.onchange=()=>{
        const choice=Number(take.value);
        take.value=String(ctx.job.take??0);
        if(choice!==ctx.job.take)run({action:'personal_take',id:ctx.job.id,take:choice,...(ctx.job.revision?{revision:ctx.job.revision}:{})});
      };
      retry.onclick=()=>run();
      const namePrefix=()=>ctx.studio.personal.first+', ';
      function validate(){
        const text=scriptField.value.trim();
        const count=Array.from(text).length,max=jobFormat().maxCharacters;
        const promptLength=Array.from(promptField.value.trim()).length;
        const error=!text.startsWith(namePrefix())?'Keep “'+namePrefix().trim()+'” at the beginning.':
          count>max?'Shorten the script to '+max+' characters.':'';
        $('Count').textContent=[count+' / '+max+' characters',error].filter(Boolean).join(' · ');
        $('PromptCount').textContent=promptField.readOnly?'Select Generate new to change this motion prompt.':
          promptLength+' / 900 characters · 10 minimum';
        scriptField.setCustomValidity(error);
        promptField.setCustomValidity(promptLength<10||promptLength>900?'Use 10 to 900 characters.':'');
      }
      scriptField.oninput=promptField.oninput=validate;
      $('Edit').onclick=()=>{
        scriptField.value=ctx.job.line;promptField.value=ctx.job.prompt;
        promptField.readOnly=ctx.job.direction?.sourcing==='reuse';
        editor.hidden=false;
        $('EditTools').hidden=true;
        audio.pause();validate();lock();scriptField.focus();
      };
      $('CancelEdit').onclick=()=>{
        editor.hidden=true;$('EditTools').hidden=false;lock();
        (ctx.unverified?retry:$('Edit')).focus();
      };
      editor.onsubmit=event=>{
        event.preventDefault();
        run({action:'personal_edit',id:ctx.job.id,revision:ctx.job.revision||0,
          line:scriptField.value.trim(),prompt:promptField.value.trim()});
      };
      preview.onclick=async()=>{
        const job=ctx.job;
        if(preview.disabled||!job)return;
        const ok=await ask({title:'Generate only the voice?',description:voice(job)+' will say “'+job.line+'” This uses up to '+job.voiceCost+' Runway '+(job.voiceCost===1?'credit':'credits')+'. No video is generated.',
          actionLabel:'Generate voice'});
        if(ok&&live()&&ctx.job===job&&!preview.disabled)
          run({action:'personal_voice',confirmed:true,id:job.id,take:job.take??0,revision:job.revision||0});
      };
      start.onclick=async()=>{
        const job=ctx.job;
        if(start.disabled||start.hidden||!job)return;
        const ok=await ask({title:'Generate your private video?',description:description(jobFormat())+' with '+voice(job)+'. '+(job.reused?'Use saved footage. ':'Runway receives the banner and prompt. ')+(job.previewAudio?'Use your preview audio. ':'')+(estimate()?'This reserves up to '+creditLabel(estimate())+'. ':'No new credits. ')+'The voice will say “'+job.line+'”',actionLabel:'Generate private video'});
        if(ok&&live()&&ctx.job===job&&!start.disabled&&!start.hidden)
          run({action:'personal_start',confirmed:true,id:job.id,take:job.take??0,...(job.revision?{revision:job.revision}:{})});
      };
      remove.onclick=async()=>{
        const job=ctx.job;
        const ok=await ask({title:'Remove your private test?',description:'Delete this draft and its temporary media. Submitted work can still cost credits. Saved catalog copies remain.',actionLabel:'Remove test',danger:true});
        if(ok&&live()&&ctx.job?.id===job.id)run({action:'personal_remove',id:job.id});
      };
      dialog.showModal();
      run();
    };
    return {update,close};
  }
  window.SFRunwayListener={mount,performanceText,bindDetails};
})();
