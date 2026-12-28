/* The private catalog never enters the diagnostics report or persistent browser storage. */
(() => {
  'use strict';
  function mount(root,hooks){
    const byId=id=>root.querySelector('#runway'+id);
    const $=name=>byId('Catalog'+name);
    const recentSection=byId('DebugRecentSection'),librarySection=byId('DebugCatalogSection');
    recentSection.innerHTML=`
      <div class="rc-heading"><h2>Recent renders</h2>
        <label class="rc-auto"><input type="checkbox" id="runwayCatalogAuto" disabled aria-describedby="runwayCatalogAutoHint">Auto-save</label></div>
      <p id="runwayCatalogAutoHint" class="rc-muted">Auto-save keeps new completed videos in your private catalog.</p>
      <div id="runwayCatalogNotice" role="status"></div>
      <div id="runwayDebugRecent"></div>
      <button id="runwayCatalogMore" type="button" hidden>More renders</button>`;
    librarySection.innerHTML=`
      <div class="rc-heading"><div><div class="rd-kicker" id="runwayCatalogScope">Only you</div><h2>Video catalog</h2></div>
        <div class="rc-library-tools">
          <input type="search" id="runwayCatalogSearch" aria-label="Search video titles" placeholder="Search titles" autocomplete="off" hidden>
          <div class="rc-tabs" role="group" aria-label="Catalog view">
            <button type="button" id="runwayCatalogActive" aria-pressed="true">Active</button>
            <button type="button" id="runwayCatalogArchived" aria-pressed="false">Archived</button>
          </div>
        </div>
      </div>
      <p id="runwayCatalogStageHint" class="rc-muted" hidden>Test a song ending with a saved video and voice. No Runway credits are used.</p>
      <div id="runwayCatalogMessage" role="status"></div>
      <div id="runwayDebugCatalog"></div>
      <button id="runwayCatalogNext" type="button" hidden>More videos</button>
      <dialog id="runwayCatalogStage" aria-label="Test song ending">
        <div id="runwayCatalogStageLoading">
          <span id="runwayCatalogStageStatus" role="status">Opening preview…</span>
          <button type="button" id="runwayCatalogStageClose" aria-label="Close song ending test">Close &nbsp; ×</button>
        </div>
      </dialog>
      <dialog class="rd-popup" id="runwayCatalogPlayer" aria-labelledby="runwayCatalogPlayerTitle">
        <div class="rd-popup-head"><h2 id="runwayCatalogPlayerTitle"></h2>
          <button id="runwayCatalogPlayerClose" aria-label="Close preview">Close &nbsp; ×</button></div>
        <div id="runwayCatalogFrame"></div><div id="runwayCatalogControls"></div>
      </dialog>
      <dialog class="rd-popup" id="runwayCatalogEditor" aria-labelledby="runwayCatalogHeading">
        <form id="runwayCatalogForm" autocomplete="off">
          <div class="rd-popup-head"><div><div class="rd-kicker">Private catalog</div><h2 id="runwayCatalogHeading"></h2></div>
          <button type="button" id="runwayCatalogCancel">Cancel</button></div>
          <label>Video title<input id="runwayCatalogTitle" maxlength="90" required></label>
          <div id="runwayCatalogRemixFields">
            <div class="rc-source"><img id="runwayCatalogPoster" alt="Original reference banner"><p class="rc-muted">
              Create a new version with the same banner and timing. The original stays in your catalog.</p></div>
            <label>Regenerate<select id="runwayCatalogRegenerate">
              <option value="both">Video and voice</option>
              <option value="voice">Voice only</option>
              <option value="video">Video only</option>
            </select></label>
            <small id="runwayCatalogPreserve"></small>
            <div id="runwayCatalogIdeas">
              <label for="runwayCatalogIdea">Scene idea · optional</label>
              <div class="rq-ideas">
                <select id="runwayCatalogIdea" aria-describedby="runwayCatalogIdeaHint"><option value="">Choose a direction</option></select>
                <button type="button" id="runwayCatalogApply" disabled>Apply idea</button>
                <button type="button" id="runwayCatalogUndo" hidden>Undo</button>
              </div>
              <small id="runwayCatalogIdeaHint">Choose an idea that fits the banner. Apply replaces the editable motion prompt. Rendering requires confirmation.</small>
            </div>
            <label>Video motion prompt<textarea id="runwayCatalogPrompt" rows="4" minlength="10" maxlength="900" required></textarea></label>
            <label>Voice<select id="runwayCatalogVoice" required></select></label>
            <label>Voice script<textarea id="runwayCatalogLine" rows="3" minlength="4" required></textarea></label>
            <div class="rc-legend"><span>Include the name if you want it spoken.</span><span id="runwayCatalogCount"></span></div>
          </div>
          <p id="runwayCatalogError" role="alert"></p>
          <button type="submit" id="runwayCatalogSubmit" class="rc-primary"></button>
        </form>
      </dialog>`;
    const recent=byId('DebugRecent'),library=byId('DebugCatalog');
    const editor=$('Editor'),player=$('Player'),stage=$('Stage');
    let stageFrame,stageId,stageTimeout;
    let studio,playback,edit,signature,generation=0,revision=0,busy=false,reading=false,polling=false,timer,lastRead;
    let archived=false,showAll=false,limit=8;
    const nextPoll=new Map();
    let accessPaused=false;
    const current=token=>root.open&&generation===token;
    const el=(tag,text,css='')=>{
      const node=document.createElement(tag);
      node.textContent=text;
      node.className=css;
      return node;
    };
    const hiddenMessage=(box,message,error=false)=>{
      box.textContent=message;
      box.classList.toggle('is-error',error);
    };
    const title=item=>item.title||'Untitled render';
    const voiceName=id=>studio.voiceLabels?.[id]||(id?.startsWith('custom:')?'Custom voice':id);
    const stamp=ts=>new Date(1000*ts).toLocaleString([],{month:'short',day:'numeric',hour:'numeric',minute:'2-digit'});
    const active=item=>!['ready','failed','draft'].includes(item.state);
    const model=item=>item.model||studio.model;
    const media=url=>{
      if(!url)return '';
      const target=new URL(url,document.baseURI);
      return target.origin===location.origin?target.href:'';
    };
    const button=(action,label,css='')=>{
      const btn=el('button',label,css);
      btn.type='button';btn.dataset.rc=action;
      return btn;
    };
    // Scene ideas only edit the prompt. A shared scene requires a real render and separate approval.
    const ideas={
      'Mountain overlook':'A cool breeze lifts the artist’s hair as they turn toward the ridge. Pull back slowly to reveal the mountain overlook and cloud shadows moving across the valley.',
      'Recording studio':'The artist leans toward the studio microphone, listens, then nods once. Glide sideways past the warm glow of the recording console.',
      'Backstage':'The artist looks toward the stage entrance, then smiles back at the camera. Track closer as a narrow band of backstage light crosses one shoulder.',
      'Acoustic by a window':'The artist looks down toward an acoustic guitar, then raises their eyes to the window. Drift closer as a soft curtain moves in the daylight.',
      'Empty venue':'The artist turns to face the empty seats. Ease the camera back across the edge of the stage as a single spotlight brightens.',
      'Rural road':'The artist walks a few measured steps along the rural road. Track alongside them as roadside grass bends in the wind.',
      'Writing at night':'The artist looks down at an open notebook, pauses in thought, then looks up. Ease forward as a warm desk lamp catches their face against the night.',
      'Campfire':'The artist glances toward a campfire and gives a small smile. Move in slowly as flickering amber light plays across their face and sparks drift upward.'
    };
    for(const name of Object.keys(ideas))$('Idea').add(new Option(name,name));
    $('Idea').onchange=()=>{$('Apply').disabled=busy||!$('Idea').value;};
    $('Apply').onclick=()=>{
      const idea=ideas[$('Idea').value];
      if(!edit||!idea||$('Prompt').disabled)return;
      edit.beforeIdea=$('Prompt').value;
      $('Prompt').value='Start on the exact reference frame. Keep the same artist, facial features, clothing and surroundings in one continuous shot. '+idea;
      $('Undo').hidden=false;
      $('Prompt').focus();
    };
    $('Undo').onclick=()=>{
      if(edit?.beforeIdea===undefined||$('Prompt').disabled)return;
      $('Prompt').value=edit.beforeIdea;
      delete edit.beforeIdea;
      $('Undo').hidden=true;
      $('Prompt').focus();
    };
    function lock(){
      $('Auto').disabled=!studio||busy;
      $('Form').querySelectorAll('input,textarea,button,select').forEach(e=>e.disabled=busy);
      if(!busy&&edit){
        const remix=edit.action==='remix',mode=$('Regenerate').value;
        $('Regenerate').disabled=!remix||!edit.separate;
        $('Line').disabled=$('Voice').disabled=!remix||mode==='video';
        $('Prompt').disabled=!remix||mode==='voice';
        $('Ideas').hidden=$('Idea').disabled=$('Prompt').disabled;
        $('Apply').disabled=$('Prompt').disabled||!$('Idea').value;
        $('Undo').hidden=edit.beforeIdea===undefined;
      }
      root.querySelectorAll('[data-rc]:not([data-rc="preview"])').forEach(btn=>{
        btn.disabled=busy||btn.dataset.unavailable==='true';
      });
    }
    function frame(item,canPlay){
      const shot=canPlay?button('preview','','rc-shot'):el('div','','rc-shot');
      const poster=media(item.poster);
      if(poster){
        const img=new Image();
        img.alt='';img.loading='lazy';img.src=poster;
        img.onerror=()=>img.remove();
        shot.append(img);
      }
      if(canPlay){
        shot.setAttribute('aria-label','Preview '+title(item));
        shot.append(el('span','','rc-play'),el('span',item.kind==='avatar'?'Lip sync':item.loop?item.seconds+'s loop':item.seconds===10?'0:10':'0:05','rc-duration'));
      }else{
        shot.append(el('span',active(item)?item.progress+'%':item.state==='draft'?'Draft':'Unavailable','rc-progress'));
      }
      return shot;
    }
    function renderCard(item,stored){
      const card=el('article','','rc-card');
      card.dataset.id=item.id;
      const playable=stored||item.state==='ready'&&item.available;
      const info=el('div','','rc-info');
      const kind=item.kind==='avatar'?'Avatar':item.listenerArchive?'Listener archive':stored?(item.parent?'Remix':'Original'):({Test:'Private test',Sample:'Sample',Remix:'Remix'})[item.scope];
      info.append(el('div',[kind,stamp(item.created)].filter(Boolean).join(' · '),'rc-kicker'),
        el('h3',title(item)),el('p',[model(item),voiceName(item.voice)].filter(Boolean).join(' · '),'rc-muted'));
      const performance=item.performance;
      if(performance||item.regenerate){
        const summary=window.SFRunwayListener?.performanceText(performance);
        const revision=({voice:'Voice only',video:'Video only',both:'Full remix'})[item.regenerate];
        const details=[revision,summary,performance?.movement,performance?.expression].filter(Boolean);
        if(details.length)info.append(el('p',details.join(' · '),'rc-muted rl-detail'));
      }
      if(item.stages?.length)info.append(el('small',item.stages.join('  /  '),'rl-detail'));
      const actions=el('div','','rc-actions');
      if(item.listenerArchive){
        actions.append(el('span','Removed from My videos · Read only','rc-muted'));
      }else if(stored){
        if(item.archived)actions.append(button('restore','Restore'));
        else{
          const test=button('stage-test','Test song ending','rc-primary');
          test.setAttribute('aria-describedby','runwayCatalogStageHint');
          test.setAttribute('aria-haspopup','dialog');
          const remix=button('remix',item.kind==='avatar'?'Cinematic remix':'Remix');
          if(!item.canRemix||!studio.enabled){
            remix.dataset.unavailable='true';
            const why=item.canRemix?'Enable Runway to remix.':'The original banner is unavailable.';
            info.append(el('small',why));
          }
          actions.append(test);
          if(window.SFRunwayQuality){
            const review=button('review','Review');
            review.setAttribute('aria-haspopup','dialog');
            actions.append(review);
            if(item.kind!=='avatar'&&item.audio){
              const compare=button('compare','Compare models');
              actions.append(compare);
            }
          }
          actions.append(remix,button('rename','Rename'),button('archive','Archive'));
        }
        actions.append(button('delete','Delete','rc-delete'));
      }else if(playable){
        if(item.savedId)actions.append(el('span','Saved to catalog','rc-saved'));
        else actions.append(button('save','Save to catalog','rc-primary'));
      }else if(active(item)){
        window.SFRunwayVideo.progress(actions,item);
      }else{
        actions.append(el('span',item.state==='draft'?'Awaiting confirmation':item.message||'Media unavailable.',
          item.state==='draft'?'rc-muted':'is-error'));
      }
      info.append(actions);
      card.append(frame(item,playable&&!!media(item.video)),info);
      return card;
    }
    function showLibrary(){
      if(!studio)return;
      const query=$('Search').value.trim().toLowerCase();
      const matches=studio.catalog.filter(item=>!!item.archived===archived&&title(item).toLowerCase().includes(query));
      $('Active').setAttribute('aria-pressed',String(!archived));
      $('Scope').textContent=archived?'Admin archive':'Only you';
      $('Archived').setAttribute('aria-pressed',String(archived));
      const count=studio.catalog.filter(item=>item.archived).length;
      $('Archived').textContent='Archived · '+count;
      $('Active').textContent='Active · '+(studio.catalog.length-count);
      $('Search').hidden=!studio.catalog.length;
      $('StageHint').hidden=archived||!matches.length;
      const empty=query?'No videos match this title.':archived?'No archived videos.':'Use Save to catalog on a completed render to keep a private copy here.';
      library.replaceChildren(...(matches.length?matches.slice(0,limit).map(item=>renderCard(item,true)):[el('p',empty,'rc-empty')]));
      $('Next').hidden=matches.length<=limit;
      lock();
    }
    function showRenders(){
      if(!studio)return;
      const renders=studio.renders;
      const cards=renders.slice(0,showAll?renders.length:3).map(item=>renderCard(item,false));
      recent.replaceChildren(...(cards.length?cards:[el('p','Create a test or sample under AI Providers → Runway ML → Hero video. New renders will appear here.','rc-empty')]));
      $('More').hidden=renders.length<=3;
      $('More').textContent=showAll?'Show latest three':'Show all '+renders.length+' renders';
      lock();
    }
    function update(data,openLibrary=false){
      const changed=key=>!studio||JSON.stringify(studio[key])!==JSON.stringify(data[key]);
      const newVoices=changed('voices')||changed('voiceLabels');
      const cards=newVoices||changed('model')||changed('enabled');
      const newRenders=cards||changed('renders'),newLibrary=cards||changed('catalog');
      studio=data;
      $('Auto').checked=studio.autoSave;
      // A progress tick must not interrupt editing or replace focused catalog controls.
      if(newRenders)showRenders();
      if(openLibrary){
        archived=false;limit=8;$('Search').value='';
      }
      if(newLibrary||openLibrary)showLibrary();
      if(newVoices&&editor.open&&edit?.action==='remix')voices($('Voice').value);
      schedule();
    }
    async function endpoint(body){
      const opts={credentials:'same-origin',cache:'no-store'};
      if(body){
        if(!hooks.csrf())throw new Error('Refresh the production dashboard and check your Admin session.');
        opts.method='POST';opts.headers={'Content-Type':'application/json','X-CSRF-Token':hooks.csrf()};
        opts.body=JSON.stringify(body);
      }
      const token=generation;
      const res=await fetch('api/runway-catalog.php',opts);
      if([401,403,429].includes(res.status)){
        if(current(token)){accessPaused=true;clearTimeout(timer);}
        throw new Error('Updates paused (HTTP '+res.status+'). Check access before refreshing.');
      }
      const data=await res.json().catch(()=>null);
      if(!res.ok||!data?.ok||!data.studio)throw new Error(data?.message||'Could not verify the result. Refresh and check your Admin session.');
      return data;
    }
    async function refresh(){
      if(!root.open||busy)return;
      const request=++revision,token=generation;
      reading=true;
      if(!studio){
        recent.textContent='Loading recent renders…';
        library.replaceChildren();
      }
      try{
        const data=await endpoint();
        if(!current(token)||request!==revision)return;
        lastRead=Date.now();update(data.studio);
      }catch{
        if(current(token)&&request===revision){
          if(!studio)recent.replaceChildren();
          hiddenMessage($('Notice'),'Could not update the catalog. Refresh and check your Admin session.',true);
        }
      }finally{
        if(current(token)&&request===revision)reading=false;
      }
    }
    function observe(jobs,manual){
      if(accessPaused&&!manual)return;
      if(manual)accessPaused=false;
      const stamp=jobs.map(j=>[j.ref,j.state,j.stage,j.progress,j.available].join('/')).join('|');
      if(!busy&&!reading&&!polling&&(manual||stamp!==signature||Date.now()-lastRead>60000)){
        signature=stamp;refresh();
      }
    }
    // Only the confirmed remix pipeline is advanced here. No personal listener requests.
    function schedule(){
      clearTimeout(timer);
      if(accessPaused||!root.open||!studio?.enabled||polling||busy)return;
      const now=Date.now();
      let first,soon=Infinity;
      for(const item of studio.renders){
        if(item.scope!=='Remix'||!active(item))continue;
        if(!nextPoll.has(item.id))nextPoll.set(item.id,now+(item.state==='queued'?150:5050));
        const due=nextPoll.get(item.id);
        if(due<soon){first=item;soon=due;}
      }
      if(first)timer=setTimeout(()=>poll(first),Math.max(0,soon-now));
    }
    async function poll({id,state,stage}){
      if(accessPaused||!root.open||busy||polling)return;
      const token=generation,request=++revision;
      reading=false;polling=true;
      nextPoll.set(id,Date.now()+5200);
      try{
        const data=await endpoint({action:'poll',id});
        if(!current(token)||request!==revision)return;
        const item=data.job||data.studio.renders.find(r=>r.id===id);
        // Start a newly queued voice stage promptly, without repeatedly polling a stuck queue.
        if(item?.state==='queued'&&(item.stage!==stage||state!=='queued'))nextPoll.set(id,Date.now()+150);
        if(!item||!active(item))nextPoll.delete(id);
        update(data.studio);
        hooks.refresh();
      }catch(err){
        if(current(token)&&request===revision){
          nextPoll.set(id,Date.now()+15000);
          hiddenMessage($('Notice'),err.message||'Could not retrieve this render. Checking again shortly.',true);
        }
      }finally{
        if(current(token)){polling=false;schedule();}
      }
    }
    // The frame resolves the saved clip on the server. Neither its script nor its media URLs cross the message channel.
    function stageMessage(event){
      if(!stage.open||!stageFrame||event.origin!==location.origin||event.source!==stageFrame.contentWindow)return;
      if(event.data?.type==='stoneward-stage-close')closeStage();
      if(event.data?.type==='stoneward-stage-ready'){
        clearTimeout(stageTimeout);
        $('StageLoading').hidden=true;
        if(document.activeElement!==stageFrame)stageFrame.focus({preventScroll:true});
      }
    }
    function openStage(item){
      if(stage.open||item.archived)return;
      stageId=item.id;
      $('StageStatus').textContent='Opening preview…';
      $('StageLoading').hidden=false;
      stageFrame=document.createElement('iframe');
      stageFrame.id='runwayCatalogStageFrame';
      stageFrame.title='Song ending preview';
      stageFrame.allow='autoplay';
      stageFrame.referrerPolicy='no-referrer';
      stageFrame.src='runway-stage-test.php?id='+encodeURIComponent(item.id);
      window.addEventListener('message',stageMessage);
      stage.showModal();
      stage.append(stageFrame);
      // An HTTP error or sign-in redirect can also fire iframe.load. Keep the exit available until the child confirms readiness.
      stageTimeout=setTimeout(()=>{$('StageStatus').textContent='Preview not ready. Close and try again.';},12000);
    }
    function closeStage(restore=true){
      if(!stageFrame)return;
      clearTimeout(stageTimeout);
      window.removeEventListener('message',stageMessage);
      stageFrame.remove();
      stageFrame=null;
      stage.close();
      // Live catalog updates may have replaced the original button.
      if(restore&&root.open){
        const card=Array.from(library.children).find(node=>node.dataset.id===stageId);
        (card?.querySelector('[data-rc="stage-test"]')||$('Active')).focus({preventScroll:true});
      }
      stageId=null;
    }
    stage.addEventListener('cancel',event=>{event.preventDefault();closeStage();});
    stage.addEventListener('close',()=>{if(!stage.open)closeStage();});
    $('StageClose').onclick=()=>closeStage();
    function preview(item){
      if(!media(item.video)||item.audio&&!media(item.audio))return;
      $('PlayerTitle').textContent=title(item);
      playback=window.SFRunwayVideo.player($('Frame'),$('Controls'),{
        video:media(item.video),audio:media(item.audio),line:item.line||'',kind:item.kind,leadIn:media(item.leadIn),analysisAudio:media(item.analysisAudio),
        format:item.format,seconds:item.seconds,loop:item.loop,shots:(item.shots||[]).map(media).filter(Boolean)
      });
      if(item.kind!=='avatar'&&media(item.poster))playback.video.poster=media(item.poster);
      player.showModal();
    }
    function clearPlayer(){
      playback?.destroy();playback=null;
      $('Controls').replaceChildren();$('PlayerTitle').textContent='';
    }
    player.addEventListener('close',clearPlayer);
    $('PlayerClose').onclick=()=>player.close();
    function voices(current){
      const options=studio.voices.map(id=>new Option(voiceName(id),id));
      if(!studio.voices.includes(current)){
        const missing=new Option('Select a voice','');missing.disabled=true;
        options.unshift(missing);
      }
      $('Voice').replaceChildren(...options);
      $('Voice').value=studio.voices.includes(current)?current:'';
    }
    function openEditor(action,item){
      const remix=action==='remix';
      if(remix&&(!item.canRemix||!studio.enabled))return;
      edit={action,id:item.id,source:item,separate:item.separate??!!item.audio};
      $('Heading').textContent=remix?'Remix video':'Rename video';
      $('Title').value=remix?item.title.slice(0,82)+' · Remix':item.title;
      $('RemixFields').hidden=!remix;
      $('Error').textContent='';
      if(remix){
        $('Poster').src=media(item.poster);
        $('Line').value=item.line;
        $('Prompt').value=item.kind==='avatar'?studio.catalog.find(i=>i.id===item.parent)?.prompt||'':item.prompt;
        voices(item.voice);
        edit.spec=studio.formats.find(f=>f.id===item.format);
        $('Regenerate').value='both';
        updatePrice();
      }else $('Submit').textContent='Save title';
      lock();editor.showModal();
      $('Title').focus();$('Title').select();
    }
    function clearEditor(){
      edit=null;
      $('Line').setCustomValidity('');
      $('Form').reset();$('Voice').replaceChildren();$('Poster').removeAttribute('src');$('Error').textContent='';
    }
    function updatePrice(){
      const count=Array.from($('Line').value.trim()).length;
      const spec=edit.spec;
      const mode=$('Regenerate').value;
      edit.cost=(mode==='voice'?0:edit.source.seconds*5)+(mode==='video'?0:Math.max(1,Math.ceil(count/50)));
      $('Preserve').textContent=edit.source.kind==='avatar'?
        'Create a new Gen-4 Turbo scene and voiceover. For a new speaking portrait, use Active models & avatars.':
        !edit.separate?'This clip has embedded audio. Video and voice will render together.':
        mode==='video'?'Keep the recorded speech. Only the new motion prompt goes to Runway.':
        mode==='voice'?'Keep the existing footage. Only the new voice script goes to Runway.':
        'Create new footage and narration.';
      $('Count').textContent=count+' / '+spec.maxCharacters;
      $('Line').setCustomValidity(count>spec.maxCharacters?'Use up to '+spec.maxCharacters+' characters.':'');
      $('Submit').textContent='Generate remix · ≈ '+edit.cost+' credits';
    }
    $('Line').oninput=updatePrice;
    $('Regenerate').onchange=()=>{
      // A preserved track must show the original text. Retain work if the admin toggles back.
      const mode=$('Regenerate').value;
      for(const [key,copy] of Object.entries({Prompt:'voice',Voice:'video',Line:'video'})){
        const field=$(key);
        if(mode===copy&&!field.disabled){
          edit[key]=field.value;
          field.value=edit.source[key.toLowerCase()];
        }else if(mode!==copy&&field.disabled&&edit[key]!=null)field.value=edit[key];
      }
      lock();
      updatePrice();
    };
    $('Cancel').onclick=()=>editor.close();
    editor.addEventListener('cancel',event=>{if(busy)event.preventDefault();});
    editor.addEventListener('close',clearEditor);
    $('Form').onsubmit=async event=>{
      event.preventDefault();
      if(!edit||busy)return;
      const target=edit;
      const body={action:edit.action,id:edit.id,title:$('Title').value.trim()};
      const error=$('Error');
      if(!body.title){error.textContent='Enter a video title.';return;}
      if(body.action==='remix'){
        if(hooks.unsaved()){error.textContent='Save your Runway changes in AI Providers first.';return;}
        body.regenerate=$('Regenerate').value;
        body.voice=body.regenerate==='video'?target.source.voice:$('Voice').value;
        body.prompt=body.regenerate==='voice'?target.source.prompt:$('Prompt').value.trim();
        body.line=body.regenerate==='video'?target.source.line:$('Line').value.trim();
        if(!body.voice||Array.from(body.prompt).length<10||Array.from(body.line).length<4){
          error.textContent='Choose a voice and enter at least 10 characters for motion and 4 for speech.';return;
        }
        const confirmed=await window.SFAdminConfirm.ask({
          title:'Create a private remix?',
          description:(body.regenerate==='voice'?'Keep this video and generate new speech':
            'Generate a '+target.source.seconds+'-second '+(target.spec.loop?'loop':'video')+(body.regenerate==='video'?' and keep the original speech':' and voice'))+
            ' for about '+target.cost+' Runway credits. The new version will be saved separately.'+
            (body.regenerate==='video'?'':' '+voiceName(body.voice)+' will say “'+body.line+'”'),
          actionLabel:'Generate remix'
        });
        if(!confirmed||edit!==target||!editor.open||busy)return;
        // Repeat attempts with identical fields reuse the same token after an uncertain submission.
        const request=JSON.stringify(body);
        if(target.request!==request){
          target.request=request;
          target.token=Array.from(crypto.getRandomValues(new Uint8Array(16)),n=>n.toString(16).padStart(2,'0')).join('');
        }
        body.token=target.token;body.confirmed=true;
      }
      await change(body,error);
    };
    async function change(body,box){
      if(busy||!root.open)return;
      const token=generation,request=++revision;
      busy=true;reading=false;lock();clearTimeout(timer);
      hiddenMessage(box,body.action==='remix'?'Submitting the new version…':'Saving…');
      try{
        const data=await endpoint(body);
        if(!current(token)||request!==revision)return;
        update(data.studio,body.action==='save'||body.action==='remix');
        if(editor.open)editor.close();
        const copy={save:'Saved to your private catalog.',autosave:body.enabled?'Auto-save is on.':'Auto-save is off.',
          rename:'Title saved.',archive:'Video archived.',restore:'Video restored.',delete:'Video deleted from your catalog.',
          remix:'Follow your remix in Recent renders.'};
        hiddenMessage(['rename','archive','restore','delete'].includes(body.action)?$('Message'):$('Notice'),copy[body.action]);
        if(body.action==='remix'){
          if(data.job?.state==='failed')hiddenMessage($('Notice'),'Remix failed. See Recent renders for details.',true);
          recentSection.scrollIntoView({block:'start'});
          hooks.refresh();
        }
      }catch(err){
        if(current(token)){
          $('Auto').checked=studio.autoSave;
          hiddenMessage(box,err.message||'Could not verify the result. Refresh before retrying.',true);
        }
      }finally{
        if(current(token)){busy=false;lock();schedule();}
      }
    }
    async function clicked(event){
      const btn=event.target.closest('[data-rc]');
      if(!btn||!studio||busy||btn.disabled)return;
      const action=btn.dataset.rc;
      const id=btn.closest('.rc-card').dataset.id;
      const item=(event.currentTarget===recent?studio.renders:studio.catalog).find(i=>i.id===id);
      if(!item)return;
      if(action==='preview'){preview(item);return;}
      if(action==='review'){hooks.review(item.id);return;}
      if(action==='compare'){hooks.compare(item.id);return;}
      if(action==='stage-test'&&event.currentTarget===library){openStage(item);return;}
      if(action==='save'){await change({action,id},$('Notice'));return;}
      if(['rename','remix'].includes(action)){openEditor(action,item);return;}
      const messages={
        delete:['Delete','This permanently deletes this catalog copy and its private media. Recent renders and other versions stay available.'],
        archive:['Archive','Remove this video from Active and My videos. You can restore it later.'],
        restore:['Restore','Move this video back into your active catalog and My videos.']
      };
      const [verb,description]=messages[action]||[];
      if(!verb)return;
      const token=generation;
      const confirmed=await window.SFAdminConfirm.ask({title:verb+' “'+title(item)+'”?',description,
        actionLabel:verb+' video',danger:action==='delete'});
      if(confirmed&&current(token))await change({action,id,confirmed:true},$('Message'));
    }
    library.onclick=recent.onclick=clicked;
    $('Auto').onchange=()=>change({action:'autosave',enabled:$('Auto').checked},$('Notice'));
    $('Active').onclick=()=>{archived=false;limit=8;showLibrary();};
    $('Archived').onclick=()=>{archived=true;limit=8;showLibrary();};
    $('Search').oninput=()=>{limit=8;showLibrary();};
    $('Next').onclick=()=>{limit+=8;showLibrary();};
    $('More').onclick=()=>{showAll=!showAll;showRenders();};
    function close(){
      generation++;revision++;accessPaused=false;clearTimeout(timer);nextPoll.clear();
      reading=polling=busy=showAll=archived=false;
      studio=signature=lastRead=null;limit=8;
      closeStage(false);
      $('StageHint').hidden=true;
      if(player.open)player.close();
      if(editor.open)editor.close();
      clearPlayer();clearEditor();
      $('Search').value='';$('Auto').checked=false;$('Auto').disabled=true;
      $('Search').hidden=$('Next').hidden=$('More').hidden=true;
      for(const name of ['Active','Archived']){
        $(name).textContent=name;$(name).setAttribute('aria-pressed',String(name==='Active'));
      }
      for(const box of [recent,library,$('Message'),$('Notice')])box.replaceChildren();
    }
    function remix(id){
      const item=studio?.catalog.find(i=>i.id===id&&!i.archived);
      if(!item?.canRemix||!studio.enabled||busy)return false;
      openEditor('remix',item);
      if(edit.separate){
        $('Regenerate').value='video';
        $('Regenerate').onchange();
      }
      return true;
    }
    return {observe,refresh,close,remix};
  }
  window.SFRunwayCatalog={mount};
})();
