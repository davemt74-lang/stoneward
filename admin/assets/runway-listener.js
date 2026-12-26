/* Keep private studio data out of the diagnostic report and live refreshes out of draft edits. */
(() => {
  'use strict';
  function mount(root,hooks){
    const $=name=>root.querySelector('#runwayListener'+name);
    const host=$('Controls');
    host.innerHTML=`
      <div class="rl-settings">
        <label for="runwayListenerFormat">Message format</label>
        <select id="runwayListenerFormat" aria-describedby="runwayListenerTerms"></select>
        <label class="rl-switch"><input type="checkbox" role="switch" id="runwayListenerEnabled">Personal messages after songs</label>
        <button id="runwayListenerSave" disabled>Save settings</button>
        <button id="runwayListenerTest" class="rc-primary" aria-haspopup="dialog">Test privately</button>
      </div>
      <div class="rl-meta"><span id="runwayListenerTerms"></span><span id="runwayListenerNote" role="status"></span></div>`;
    const dialog=document.createElement('dialog');
    dialog.id='runwayListenerDialog';dialog.className='rd-popup';
    dialog.setAttribute('aria-labelledby','runwayListenerHeading');
    root.append(dialog);
    const format=$('Format'),enabled=$('Enabled'),save=$('Save'),test=$('Test'),note=$('Note');
    const description=f=>f.seconds+' sec'+(f.loop?' loop':'')+' · '+f.minWords+'–'+f.maxWords+' words';
    const ask=options=>window.SFAdminConfirm.ask(options);
    let settings,formats=[],saving=false,version=0,session;
    const selected=()=>formats.find(f=>f.id===format.value);
    const dirty=()=>!!settings&&(format.value!==settings.format||enabled.checked!==settings.enabled);
    function controls(){
      const f=selected();
      const available=settings?.available&&!hooks.unsaved();
      save.disabled=saving||!f||!dirty()||enabled.checked&&!available;
      test.disabled=saving||!f||!available;
      enabled.disabled=saving||!available&&!enabled.checked;
      format.disabled=saving;
      $('Terms').textContent=!available?'Enable and save your Runway key in AI Providers to start rendering.':
        f?'Up to '+f.cost+' credits per new render · '+f.voiceCost+' for voice on a reused shot':'';
    }
    function update(report){
      const options=report.listener?.formats;
      host.hidden=!report.settings||!options?.length;
      if(host.hidden||saving)return;
      const editing=dirty();
      const old=format.value;
      if(JSON.stringify(formats)!==JSON.stringify(options)){
        formats=options;
        format.replaceChildren(...formats.map(f=>new Option(description(f),f.id)));
        if(editing)format.value=old;
      }
      settings={format:report.settings.format,enabled:report.listener.enabled,available:report.checks.enabled&&report.checks.configured};
      if(!editing){
        format.value=settings.format;
        enabled.checked=settings.enabled;
      }
      controls();
    }
    format.onchange=enabled.onchange=()=>{
      controls();
      note.textContent=dirty()?(test.disabled?'Unsaved changes.':'Unsaved changes. Test a format without saving it.') :'';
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
      if(next.enabled&&(hooks.unsaved()||!settings.available)){note.textContent='Enable and save your Runway key first.';return;}
      saving=true;controls();
      try{
        if(next.enabled){
          const ok=await ask({title:settings.enabled?'Change automatic messages?':'Enable automatic messages?',
            description:description(f)+'. A new render reserves up to '+f.cost+' Runway credits. Halfway through an eligible song, writing and rendering can incur charges even if a listener skips. Runway receives the listener’s first name for speech.',
            actionLabel:settings.enabled?'Change format':'Enable messages'});
          if(!ok||token!==version)return;
        }
        note.textContent='Saving…';
        const result=await request({action:'listener_settings',...next,confirmed:true});
        document.dispatchEvent(new CustomEvent('runway-listener-changed',{detail:result.studio}));
        if(token!==version)return;
        settings={...settings,...next};
        note.textContent=next.enabled?'Saved. The new setting applies at the next eligible halfway point.':'Saved. Automatic messages are off.';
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
      const preset=selected();
      dialog.innerHTML=`
        <div class="rd-popup-head"><div><div class="rd-kicker">Only you · Private test</div>
          <h2 id="runwayListenerHeading">Test a listener message</h2></div>
          <button id="runwayListenerClose" aria-label="Close private test">Close &nbsp; ×</button></div>
        <div id="runwayListenerFormatInfo"></div>
        <div id="runwayListenerFields" hidden>
          <div class="rl-grid">
            <label><span id="runwayListenerTrackLabel"></span><select id="runwayListenerTrack"></select></label>
            <label>Reference banner<select id="runwayListenerSource"></select></label>
          </div>
          <div class="rl-reference">
            <img id="runwayListenerImage" alt="Reference banner" hidden>
            <div><div id="runwayListenerAnalysis"></div>
              <small>Writing and image analysis may incur AI charges. Drafting uses no Runway credits and leaves automatic messages unchanged.</small>
              <button id="runwayListenerDraft">Create draft</button>
            </div>
          </div>
        </div>
        <div id="runwayListenerReview" hidden>
          <div id="runwayListenerMeta"></div>
          <div class="rl-heading"><strong>Voice script</strong><select aria-label="Private voice script take" id="runwayListenerTake" hidden></select></div>
          <div id="runwayListenerLine"></div>
          <small id="runwayListenerConnection"></small>
          <strong>Video prompt</strong><div id="runwayListenerPrompt"></div>
        </div>
        <div id="runwayListenerFrame"></div>
        <div id="runwayListenerPlayer"></div>
        <div id="runwayListenerStatus" role="status">Loading your listening history…</div>
        <div class="rl-actions"><button id="runwayListenerRemove" hidden>Remove test</button>
          <button id="runwayListenerRetry" hidden>Reload test</button>
          <button id="runwayListenerStart" class="rc-primary" hidden>Generate private video</button></div>`;
      const track=$('Track'),source=$('Source'),draft=$('Draft'),start=$('Start'),remove=$('Remove'),take=$('Take');
      const status=$('Status'),retry=$('Retry');
      const current=()=>ctx.studio?.references?.[source.value];
      const verified=()=>ctx.loaded&&ctx.job?.track===track.value&&ctx.job?.source===source.value&&
        ctx.job.reference?.url===current()?.url&&ctx.job.voice===ctx.studio.settings.voice;
      const jobFormat=()=>formats.find(f=>f.id===(ctx.job?.format||'short'));
      const estimate=()=>ctx.job?.cost??jobFormat()?.cost;
      const voice=job=>ctx.studio.voiceLabels?.[job.voice]||'Custom voice';
      const choose=(menu,labels,key)=>{
        menu.replaceChildren(...Object.entries(labels).map(([id,name])=>new Option(name,id)));
        if(labels[key])menu.value=key;
      };
      $('Close').onclick=()=>dialog.close();
      const selectedTerms=description(preset)+' · Up to '+preset.cost+' credits if you confirm a render';
      const limited=()=>ctx.studio.today>=ctx.studio.settings.daily||ctx.studio.reserved+estimate()>ctx.studio.settings.budget;
      $('FormatInfo').textContent=selectedTerms;
      function lock(){
        const job=ctx.job;
        const editable=!job||job.state==='draft';
        track.disabled=source.disabled=take.disabled=remove.disabled=retry.disabled=!!ctx.busy;
        draft.disabled=ctx.busy||!ctx.loaded||!track.value||!source.value||!editable;
        start.disabled=ctx.busy||!editable||!verified()||ctx.unverified||!ctx.studio?.enabled||
          !Number.isFinite(estimate())||limited()||hooks.unsaved();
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
        const same=verified()&&jobFormat()?.id===preset.id;
        start.hidden=!same;
        status.textContent=!same?'Create a new draft to use the selected format, song, banner and voice.':
          ctx.unverified?'Reload to verify your test before rendering.':
          !ctx.studio.enabled?'Enable your Runway key in AI Providers to render.':
          limited()?'The daily render limit or local budget has been reached.':'Review the script and prompt before rendering.';
      }
      function present(){
        const {job,studio}=ctx;
        const editable=!job||job.state==='draft';
        $('FormatInfo').textContent=editable?selectedTerms:'You have a private test. Remove it before drafting another message.';
        $('Fields').hidden=!editable||!!studio.personal.reason;
        $('Review').hidden=remove.hidden=!job;
        start.hidden=true;
        retry.hidden=true;
        status.textContent=studio.personal.reason||'';
        if(!job)return;
        const f=jobFormat();
        const words=job.line?.trim().split(/\s+/u).length;
        $('Meta').textContent=[job.title,f&&f.seconds+'s'+(f.loop?' loop':''),words&&words+' words',voice(job),job.writer].filter(Boolean).join(' · ');
        $('Prompt').textContent=job.prompt;
        $('Line').textContent=job.line;
        $('Connection').textContent=job.connection||'';
        take.hidden=!editable||!(job.takes?.length>1);
        if(!take.hidden){
          take.replaceChildren(...job.takes.map((_,i)=>new Option('Take '+(i+1),String(i))));
          take.value=String(job.take??0);
        }
        if(editable){
          draft.textContent='Replace draft';
          start.textContent='Generate private video · up to '+estimate()+' credits';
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
        ctx.busy=true;lock();
        if(body?.action!=='personal_poll'){
          status.textContent=!body?'Loading your listening history…':body.action==='personal_draft'?'Writing your private message…':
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
            if(!personal.reason&&(!ctx.job||ctx.job.state==='draft'))reference();
          }else{
            const job=result.job;
            if(!job?.id||body.id&&job.id!==body.id||
              body.action==='personal_take'&&(job.take!==body.take||job.line!==ctx.job.takes[body.take]))throw new Error('The draft changed. Reload before rendering.');
            ctx.job=job;
            if(job.reference?.description&&job.reference.url===current()?.url)$('Analysis').textContent=job.reference.description;
          }
          if(ctx.job?.state==='draft'&&ctx.job.takes?.length&&ctx.job.takes[ctx.job.take??0]!==ctx.job.line)
            throw new Error('The saved take changed. Reload before rendering.');
          ctx.unverified=false;
          present();
          if(body?.action==='personal_draft')$('Review').scrollIntoView({block:'nearest'});
          if(body&&body.action!=='personal_take'&&body.action!=='personal_draft')hooks.refresh();
        }catch(e){
          if(!live())return;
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
      draft.onclick=()=>run({action:'personal_draft',track:track.value,source:source.value,format:preset.id});
      take.onchange=()=>{
        const choice=Number(take.value);
        take.value=String(ctx.job.take??0);
        if(choice!==ctx.job.take)run({action:'personal_take',id:ctx.job.id,take:choice});
      };
      retry.onclick=()=>run();
      start.onclick=async()=>{
        const job=ctx.job;
        if(start.disabled||start.hidden||!job)return;
        const ok=await ask({title:'Generate your private video?',description:description(jobFormat())+' with '+voice(job)+'. Runway receives the banner and prompt. This reserves up to '+estimate()+' credits. The voice will say “'+job.line+'”',actionLabel:'Generate private video'});
        if(ok&&live()&&ctx.job===job&&!start.disabled&&!start.hidden)
          run({action:'personal_start',confirmed:true,id:job.id,take:job.take??0});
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
  window.SFRunwayListener={mount};
})();
