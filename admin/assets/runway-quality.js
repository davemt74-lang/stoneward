/* Access the private video catalog only inside Admin. Keep scripts, portraits
 * and voice data out of browser storage and the shareable DDD report. */
(() => {
  'use strict';
  function mount(root,hooks){
    const host=root.querySelector('#runwayQualityStudio');
    const $=key=>host.querySelector('#rq'+key);
    const node=(tag,copy,css='')=>{
      const el=document.createElement(tag);
      el.className=css;el.textContent=copy;
      return el;
    };
    const checks='<option value="pending">Unchecked</option><option value="pass">Pass</option><option value="fail">Fail</option>';
    host.innerHTML=`
      <section class="rq-bar">
        <div><h2>Video quality studio</h2><small>Compare takes, approve scenes and see how listeners respond.</small></div>
        <div class="rq-tools">
          <button id="rqStart" aria-haspopup="dialog">Avatar &amp; lip sync</button>
          <button id="rqCompare" aria-haspopup="dialog">Review videos</button>
          <button id="rqInsights" aria-haspopup="dialog">Audience</button>
        </div>
      </section>
      <dialog id="rqDialog" class="rd-popup" aria-labelledby="rqTitle">
        <div class="rd-popup-head">
          <div><div class="rd-kicker">Video production &nbsp; / &nbsp; DDD</div><h2 id="rqTitle">Video quality studio</h2></div>
          <button id="rqClose" aria-label="Close quality studio">Close &nbsp; ×</button>
        </div>
        <div class="rq-nav" role="group" aria-label="Studio view">
          <button data-rq="Review">Review &amp; compare</button>
          <button data-rq="Avatar">Avatar &amp; lip sync</button>
          <button data-rq="Scenes">Scene library</button>
          <button data-rq="Audience">Audience</button>
        </div>
        <div id="rqNote" role="status"></div>
        <button id="rqRetry" hidden>Retry loading</button>
        <section id="rqReview" hidden>
          <p id="rqEmpty" class="rc-empty">Save a completed video to your active catalog to review it here.</p>
          <div id="rqReviewBody" hidden>
            <div class="rq-spread">
              <div class="rc-tabs" role="group" aria-label="Preview framing">
                <button id="rqDesktop" aria-pressed="true">Desktop</button><button id="rqPhone" aria-pressed="false">Mobile</button>
              </div>
              <div class="rq-tools">
                <button id="rqSwap">Swap takes</button><button id="rqPlay">Play both · A audio</button>
              </div>
            </div>
            <div id="rqFrames" class="rq-columns">
              <div>
                <label>A · Reviewing<select id="rqA"></select></label>
                <div class="rq-frame" id="rqFrameA"></div><div class="rq-transport" id="rqControlsA"></div>
              </div>
              <div>
                <label>B · Comparison<select id="rqB"></select></label>
                <div class="rq-frame" id="rqFrameB"></div><div class="rq-transport" id="rqControlsB"></div>
              </div>
            </div>
            <div class="rq-panel">
              <div class="rq-spread"><h3>Review take A</h3><span class="rd-label" id="rqVerdict"></span></div>
              <div class="rq-checks">
                <label>Facial consistency<select id="rqFace">${checks}</select></label>
                <label>Lip sync<select id="rqSync">${checks}</select></label>
                <label>Scene label<input id="rqLabel" maxlength="64" type="text" placeholder="Mountain overlook" autocomplete="off"></label>
              </div>
              <small id="rqGuide"></small>
              <label class="rq-option" id="rqShareOption"><input id="rqShare" type="checkbox">Allow this silent visual in listener videos</label>
              <small id="rqSharing"></small>
              <div class="rq-spread rq-bottom">
                <div class="rq-tools"><button id="rqRemix">Regenerate scene</button><button id="rqTest">Test lip sync</button></div>
                <div class="rq-tools"><button id="rqReject">Reject</button><button id="rqApprove" class="rc-primary">Approve</button></div>
              </div>
            </div>
          </div>
        </section>
        <section id="rqAvatar" hidden>
          <div class="rq-columns">
            <form class="rq-panel" id="rqForm" autocomplete="off">
              <div class="rd-kicker">Production settings</div><h3>Artist performance</h3>
              <label>Runway avatar ID<input id="rqAvatarId" type="text" maxlength="36" placeholder="Custom avatar UUID" spellcheck="false" autocapitalize="off"></label>
              <small>Create a custom avatar in <a href="https://dev.runwayml.com/" target="_blank" rel="noopener noreferrer">Runway</a> using a sharp portrait with one face in clear view. Paste its ID here.</small>
              <label>Listener video<select id="rqMode">
                <option value="cinematic">Cinematic · voiceover</option>
                <option value="hybrid">Hybrid · scene then avatar</option>
                <option value="avatar">Avatar · speaking portrait</option>
              </select></label>
              <small id="rqModeInfo"></small>
              <small>Reuse existing in Video sourcing blocks new video purchases, including avatars.</small>
              <label>Pronunciation of your first name<input id="rqName" type="text" maxlength="32" placeholder="Use account name"></label>
              <small id="rqNameInfo"></small>
              <label class="rq-option"><input id="rqInteractions" type="checkbox">Offer interactive replies</label>
              <small>These settings apply to new messages. Automatic generation stays under Listener messages.</small>
              <button class="rc-primary rq-bottom" type="submit" id="rqSave">Save settings</button>
            </form>
            <div class="rq-panel">
              <div class="rd-kicker">Private render</div><h3>Test lip sync</h3>
              <p>Use a saved voice take to animate your Runway avatar. The result is a new speaking portrait in your catalog. Your source stays intact.</p>
              <label>Source video<select id="rqSource"></select></label>
              <div class="rq-voice" id="rqVoice" hidden>
                <p id="rqLine"></p>
                <audio controls preload="none" id="rqAudio" aria-label="Source narration"></audio>
              </div>
              <small id="rqReason"></small>
              <button id="rqGenerate" class="rc-primary rq-bottom" disabled>Generate test</button>
              <div id="rqJobs" aria-live="polite"></div>
            </div>
          </div>
        </section>
        <section id="rqScenes" hidden>
          <div class="rq-spread"><h3 id="rqCount">Scene library</h3><button id="rqAdd">Review a scene</button></div>
          <p>Only approved, silent visuals appear here. Each listener gets their own narration. Revoke a scene to stop future reuse.</p>
          <div id="rqLibrary"></div>
        </section>
        <section id="rqAudience" hidden>
          <div class="rq-spread"><h3>Listener activity</h3><button id="rqRefresh">Refresh activity</button></div>
          <div id="rqStats" class="rd-metrics"></div>
          <h3>Responses</h3>
          <div id="rqChoices"></div>
          <small id="rqFooter"></small>
        </section>
      </dialog>`;
    const dialog=$('Dialog'),views=['Review','Avatar','Scenes','Audience'];
    const selected=key=>data?.items.find(item=>item.id===$(key).value);
    const playable=url=>{
      try{
        const target=url&&new URL(url,document.baseURI);
        return target?.origin===location.origin?target.href:'';
      }catch{return '';}
    };
    const players={};
    let data,view,generation=0,busy=false,timer,startId='',errorDelay=0,revision=0;
    const thumbnails='IntersectionObserver' in window?new IntersectionObserver(entries=>{
      for(const {target,isIntersecting} of entries)if(isIntersecting&&target.isConnected){
        thumbnails.unobserve(target);
        target.src=target.dataset.preview;
      }
    },{root:dialog}):null;
    function notify(copy,error=false){
      $('Note').textContent=copy;
      $('Note').classList.toggle('is-error',error);
      if(copy)$('Note').scrollIntoView({block:'nearest'});
    }
    function stop(){
      thumbnails?.disconnect();
      $('Library').replaceChildren();
      for(const key of ['A','B']){
        players[key]?.destroy();delete players[key];
        $('Controls'+key).replaceChildren();
      }
      $('Audio').pause();$('Audio').removeAttribute('src');$('Audio').load();
      $('Line').textContent='';
    }
    function reset(){
      generation++;clearTimeout(timer);stop();
      data=null;busy=false;startId='';errorDelay=0;
      $('Form').reset();$('Label').value='';$('Share').checked=false;
      for(const key of ['A','B','Source','NameInfo','Stats','Choices','Jobs','Library','Note'])$(key).replaceChildren();
      for(const key of views)$(key).hidden=true;
      $('Retry').hidden=true;
    }
    function close(){
      if(dialog.open)dialog.close();
      reset();
    }
    function open(page,id=''){
      if(!root.open||dialog.open)return;
      reset();view=page;startId=id;
      dialog.showModal();dialog.scrollTop=0;
      request();
    }
    $('Close').onclick=close;
    dialog.oncancel=e=>{e.preventDefault();close();};
    $('Start').onclick=()=>open('Avatar');
    $('Compare').onclick=()=>open('Review');
    $('Insights').onclick=()=>open('Audience');
    $('Retry').onclick=$('Refresh').onclick=()=>request();
    host.querySelectorAll('[data-rq]').forEach(b=>b.onclick=()=>activate(b.dataset.rq));
    function list(key,items,id){
      const field=$(key);
      field.replaceChildren(...items.map(i=>new Option((i.kind==='avatar'?'Avatar · ':'')+i.title,i.id)));
      if(id&&items.some(i=>i.id===id))field.value=id;
    }
    function activate(page,id=''){
      view=page;stop();notify('');
      host.querySelectorAll('[data-rq]').forEach(b=>b.setAttribute('aria-pressed',String(page===b.dataset.rq)));
      for(const key of views)$(key).hidden=page!==key;
      if(page==='Review')compare(id||$('A').value);
      if(page==='Avatar')source(id||$('Source').value);
      if(page==='Scenes')library();
      if(page==='Audience')metrics();
      dialog.scrollTop=0;
    }
    function frame(key){
      const item=selected(key);
      if(!item||!playable(item.video)||item.audio&&!playable(item.audio))return;
      const film=$('Frame'+key),controls=$('Controls'+key);
      film.classList.toggle('rq-portrait',item.kind==='avatar');
      players[key]=window.SFRunwayVideo.player(film,controls,{...item,video:playable(item.video),
        audio:playable(item.audio),leadIn:playable(item.leadIn),analysisAudio:playable(item.analysisAudio),shots:(item.shots||[]).map(playable).filter(Boolean)});
      // The source poster often contains a different person or crop. Use the
      // generated first frame for the speaking portrait instead.
      if(item.kind!=='avatar'&&playable(item.poster))players[key].video.poster=playable(item.poster);
      controls.onpointerdown=controls.onkeydown=()=>players[key==='A'?'B':'A']?.stop();
    }
    function compare(id,other='',preserve=false){
      stop();
      const empty=!data.items.length;
      $('Empty').hidden=!empty;$('ReviewBody').hidden=empty;
      if(empty)return;
      list('A',data.items,id);
      const a=selected('A');
      list('B',data.items.filter(i=>i.id!==a.id),other||a.parent);
      const b=selected('B');
      $('B').parentElement.parentElement.hidden=!b;
      $('Frames').classList.toggle('rq-solo',!b);
      $('Swap').hidden=$('Play').hidden=!b;
      frame('A');frame('B');
      if(preserve)return;
      $('Face').value=a.face;$('Sync').value=a.sync;$('Label').value=a.sceneLabel||'';
      $('Share').checked=a.shared;$('ShareOption').hidden=!a.canShare;
      $('Sharing').textContent=a.canShare?'Approval shares only the silent picture when selected. The narration and script stay private.':'This clip stays private.';
      $('Verdict').textContent=a.review;
      $('Verdict').className='rd-label '+({approved:'is-ok',rejected:'is-error'}[a.review]||'is-info');
      $('Guide').textContent=a.kind==='avatar'?'Check eye contact, facial identity and mouth timing. Both checks must pass before approval.':
        'Check the face against your reference and look for flicker. Leave lip sync unchecked for voiceovers.';
      $('Remix').hidden=a.kind==='avatar';
      $('Test').hidden=a.kind==='avatar'&&!data.items.some(i=>i.id===a.parent);
      $('Test').textContent=a.kind==='avatar'?'Retest original voice':'Test lip sync';
      reviewLock();
    }
    $('A').onchange=()=>compare($('A').value,$('B').value);
    $('B').onchange=()=>compare($('A').value,$('B').value,true);
    $('Swap').onclick=()=>compare($('B').value,$('A').value);
    $('Play').onclick=()=>{players.A?.play(true);players.B?.play(false);};
    function crop(phone){
      $('Frames').classList.toggle('rq-mobile',phone);
      $('Desktop').setAttribute('aria-pressed',String(!phone));
      $('Phone').setAttribute('aria-pressed',String(phone));
    }
    $('Desktop').onclick=()=>crop(false);
    $('Phone').onclick=()=>crop(true);
    $('Remix').onclick=()=>{
      if(hooks.remix($('A').value))close();
      else notify('Check the original banner and Runway access, then refresh your catalog.',true);
    };
    $('Test').onclick=()=>{
      const a=selected('A');
      activate('Avatar',a.kind==='avatar'?a.parent:a.id);
    };
    $('Add').onclick=()=>activate('Review',data.items.find(i=>i.canShare&&!i.shared)?.id);
    function reviewLock(){
      const avatar=selected('A')?.kind==='avatar';
      const scores=[$('Face').value,$('Sync').value];
      $('Approve').disabled=busy||scores.includes('fail')||avatar&&scores.includes('pending');
      $('Reject').disabled=busy;
      $('Approve').textContent=$('Share').checked?'Approve & share':'Approve privately';
    }
    for(const key of ['Face','Sync','Share'])$(key).onchange=reviewLock;
    async function review(approve){
      const a=selected('A'),shared=approve&&a.canShare&&$('Share').checked;
      if(!a||busy)return;
      if(shared&&!$('Label').value.trim()){
        notify('Give this scene a label before sharing it.',true);
        $('Label').focus();return;
      }
      const body={action:'review',id:a.id,review:approve?'approved':'rejected',face:$('Face').value,
        sync:$('Sync').value,sceneLabel:$('Label').value.trim(),shared};
      if(shared&&!a.shared&&!await window.SFAdminConfirm.ask({
        title:'Share the silent scene?',description:'I have permission to reuse this footage in listener videos. I checked that the picture has no private details. The original voice and script stay private.',
        actionLabel:'Approve & share'}))return;
      if(dialog.open&&selected('A')?.id===a.id)request(body);
    }
    $('Approve').onclick=()=>review(true);
    $('Reject').onclick=()=>review(false);
    function changed(){
      const settings=data.settings;
      return $('AvatarId').value.trim()!==settings.avatarId||$('Mode').value!==settings.mode||
        $('Name').value.trim()!==settings.pronunciation||$('Interactions').checked!==settings.interactions;
    }
    function configure(){
      const s=data.settings;
      $('Mode').value=s.mode;$('AvatarId').value=s.avatarId;
      $('Name').value=s.pronunciation;$('Interactions').checked=s.interactions;
      $('NameInfo').textContent='Optional phonetic spelling'+(data.first?' for '+data.first:'')+'. Used when it fits the speech budget. Your display name stays the same.';
      options();
    }
    function options(){
      const mode=$('Mode').value;
      $('AvatarId').required=mode!=='cinematic';
      $('ModeInfo').textContent={
        cinematic:'Keep the current voiceover style. Matching approved scenes can save video credits.',
        hybrid:'Open on a matching scene, then cut to the speaking portrait. With no available scene, start directly on the avatar.',
        avatar:'Start on your speaking avatar. Each new render uses the voice take and a paid avatar video.'
      }[mode];
      $('Save').disabled=busy||!changed();
      eligible();
    }
    $('Form').oninput=$('Form').onchange=options;
    $('Form').onsubmit=async e=>{
      e.preventDefault();
      if(busy||!data||!changed())return;
      const body={action:'settings',mode:$('Mode').value,avatarId:$('AvatarId').value.trim(),pronunciation:$('Name').value.trim(),
        interactions:$('Interactions').checked,confirmed:true};
      const token=generation;
      const yes=await window.SFAdminConfirm.ask({title:'Save production settings?',
        description:(body.avatarId?'I have permission to use this Runway avatar. ':'')+
          'These changes apply to future messages. Saving costs no credits. '+(body.mode==='cinematic'?'The listener video will use cinematic voiceover.':
          'If automatic rendering is on, new listener messages can use paid avatar generation.'),
        actionLabel:'Save settings'});
      if(yes&&dialog.open&&generation===token)request(body);
    };
    const credits=n=>n.toLocaleString()+(n===1?' credit':' credits');
    const active=j=>!['ready','failed'].includes(j.state);
    function eligible(){
      const a=selected('Source');
      const reason=!a?'Save a video with a separate voice track to your active catalog to start.':
        a.reason||(!a.estimate?'This video has no usable voice take.':
        !data.settings.avatarId||changed()?'Save your avatar settings before generating a test.':
        data.jobs.some(j=>j.parent===a.id&&active(j))?'A test for this source is already in progress.':'');
      $('Generate').disabled=busy||!!reason;
      $('Generate').textContent='Generate test'+(a?.estimate?' · ≈ '+credits(a.estimate):'');
      $('Reason').textContent=reason||'Only the avatar render uses credits. Previewing the saved voice is free.';
    }
    function source(id){
      list('Source',data.items.filter(i=>i.kind!=='avatar').sort((a,b)=>!!b.estimate-!!a.estimate),id);
      const a=selected('Source'),audio=playable(a?.audio);
      $('Source').disabled=!a;
      $('Voice').hidden=!audio;
      $('Audio').pause();$('Audio').removeAttribute('src');
      if(audio)$('Audio').src=audio;
      $('Audio').load();
      $('Line').textContent=a?.line||'';
      eligible();
    }
    $('Source').onchange=()=>source($('Source').value);
    // Retain the same token when retrying a submission whose result was lost.
    // Reopening the studio never resubmits a render.
    let retry;
    $('Generate').onclick=async()=>{
      const a=selected('Source');
      if(!a||busy||$('Generate').disabled)return;
      if(hooks.unsaved()){notify('Save Runway changes in AI Providers before testing.',true);return;}
      const token=generation;
      const body={action:'avatar',id:a.id,estimate:a.estimate,avatarId:data.settings.avatarId,confirmed:true};
      $('Audio').pause();
      const yes=await window.SFAdminConfirm.ask({
        title:'Generate a lip sync test?',
        description:'Send the saved narration from “'+a.title+'” to Runway for about '+credits(body.estimate)+
          '. Your speaking avatar will be saved as a new private video. I have permission to use this voice and avatar.',
        actionLabel:'Generate test'});
      if(!yes||!dialog.open||generation!==token||busy)return;
      const key=JSON.stringify(body);
      if(retry?.key!==key)retry={key,token:Array.from(crypto.getRandomValues(new Uint8Array(16)),n=>n.toString(16).padStart(2,'0')).join('')};
      request({...body,token:retry.token});
    };
    function jobs(){
      const rows=[];
      for(const job of data.jobs){
        const row=node('div','','rq-job');
        row.append(node('strong',job.title),node('small',job.message||job.state));
        if(active(job)){
          const meter=document.createElement('progress');
          meter.max=100;if(job.progress)meter.value=job.progress;
          meter.setAttribute('aria-label','Avatar render progress');
          row.append(meter);
        }else if(job.state==='ready'){
          const saved=data.items.find(i=>i.kind==='avatar'&&i.parent===job.parent&&i.id===job.savedId);
          if(saved){
            const compare=node('button',data.items.some(i=>i.id===job.parent)?'Compare with source':'Review avatar');
            compare.onclick=()=>activate('Review',saved.id);
            row.append(compare);
          }
        }else row.classList.add('is-error');
        rows.push(row);
      }
      $('Jobs').replaceChildren(...rows);
    }
    function library(){
      thumbnails?.disconnect();
      const scenes=data.items.filter(i=>i.shared);
      $('Count').textContent='Approved scenes · '+scenes.length;
      const rows=scenes.map(a=>{
        const row=node('div','','rq-scene'),image=node('video','');
        image.muted=true;image.playsInline=true;image.preload='metadata';
        image.setAttribute('aria-hidden','true');
        if(playable(a.poster))image.poster=playable(a.poster);
        if(playable(a.video)){
          image.dataset.preview=playable(a.video)+'#t=0.1';
          image.onloadeddata=()=>image.removeAttribute('poster');
          if(thumbnails)thumbnails.observe(image);else image.src=image.dataset.preview;
        }
        const detail=node('div','');
        detail.append(node('strong',a.sceneLabel||a.title),node('small',a.title+' · '+a.seconds+'s'));
        const review=node('button','Review'),revoke=node('button','Revoke','rq-danger'),tools=node('div','','rq-tools');
        review.onclick=()=>activate('Review',a.id);
        revoke.onclick=()=>request({action:'review',id:a.id,face:a.face,sync:a.sync,review:a.review,sceneLabel:a.sceneLabel,shared:false});
        tools.append(review,revoke);
        row.append(image,detail,tools);
        return row;
      });
      $('Library').replaceChildren(...(rows.length?rows:[node('p','Review a cinematic take and choose to share its silent visual to add the first scene.','rc-empty')]));
    }
    function metrics(){
      const m=data.metrics,percent=n=>m.shown?Math.round(100*n/m.shown)+'%':'—';
      const boxes=[
        ['Shown',m.shown,'Listener videos'],
        ['Completed',m.completed,percent(m.completed)+' of views'],
        ['Skipped',m.skipped,percent(m.skipped)+' of views'],
        ['Answered',m.answered,percent(m.answered)+' of views'],
        ['Credits per reply',m.answered?(m.credits/m.answered).toFixed(1):'—',credits(m.credits)+' total'],
        ['Estimated savings',credits(m.saved),m.scenes+' approved scenes']
      ].map(([label,total,detail])=>{
        const box=node('div','','rd-metric');
        box.append(node('small',label),node('strong',total),node('span',detail));
        return box;
      });
      $('Stats').replaceChildren(...boxes);
      const rows=Object.entries(m.perChoice).map(([name,count])=>{
        const row=node('div','','rq-answer'),meter=document.createElement('progress');
        meter.max=Math.max(1,m.answered);meter.value=count;
        meter.setAttribute('aria-label',name);
        row.append(node('span',name.replace(/[_-]/g,' ')),meter,node('strong',count));
        return row;
      });
      $('Choices').replaceChildren(...(rows.length?rows:[node('p','No replies recorded yet.','rc-empty')]));
      $('Footer').textContent='Since this upgrade, across all listeners. Credits include speech on finished automatic renders. Savings compare against Gen-4 Turbo at the same duration. Scene count reflects your own library.';
    }
    function lock(){
      host.querySelectorAll('[data-rq]').forEach(b=>b.disabled=busy||!data);
      if(!data)return;
      for(const key of ['AvatarId','Mode','Name','Interactions','A','B','Label','Face','Sync','Share','Swap','Remix','Test','Refresh']){
        $(key).disabled=busy;
      }
      $('Source').disabled=busy||!selected('Source');
      options();reviewLock();
    }
    function schedule(){
      clearTimeout(timer);
      const job=data?.jobs.find(active);
      if(dialog.open&&!busy&&job)timer=setTimeout(()=>request({action:'poll',id:job.id}),errorDelay||5100);
    }
    async function request(body){
      if(!root.open||!dialog.open||busy)return;
      const action=body?.action,poll=action==='poll';
      const token=generation,requestId=++revision;
      clearTimeout(timer);
      if(!poll){
        busy=true;lock();$('Retry').hidden=true;
        notify(!action?'Loading studio…':action==='avatar'?'Submitting your test…':'Saving…');
      }
      try{
        const opts={cache:'no-store',credentials:'same-origin'};
        if(body){
          if(!hooks.csrf())throw new Error('Refresh DDD and check your Admin session.');
          opts.method='POST';opts.headers={'Content-Type':'application/json','X-CSRF-Token':hooks.csrf()};
          opts.body=JSON.stringify(body);
        }
        const response=await fetch('api/runway-quality.php',opts);
        const result=await response.json().catch(()=>null);
        if(token!==generation||!dialog.open||requestId!==revision)return;
        if(!response.ok||!result?.ok||!result.quality)throw new Error(result?.message||'Could not verify this change. Check DDD before retrying.');
        const first=!data;
        data=result.quality;errorDelay=0;
        jobs();
        if(first||action==='settings')configure();
        if(first)activate(view,startId);
        if(action==='avatar')retry=null;
        if(!poll){
          if(action==='review'){
            if(view==='Scenes')library();else compare(body.id,$('B').value);
          }
          if(view==='Audience')metrics();
          notify(({settings:'Production settings saved.',avatar:'Test submitted. Follow the progress below.',
            review:body?.shared?'Silent scene approved for reuse.':'Review saved.'})[action]||'');
        }
        if(poll){
          const job=data.jobs.find(j=>j.id===body.id);
          if(job&&!active(job)&&view==='Avatar')notify(job.state==='ready'?'Your test is ready to review.':job.message||'The test failed.',job.state==='failed');
        }
        if(!first&&(!poll||!data.jobs.some(j=>j.id===body.id&&active(j))))hooks.refresh();
      }catch(e){
        if(token!==generation||requestId!==revision)return;
        notify(e.message||'Studio unavailable. Refresh and check your Admin session.',true);
        errorDelay=16000;$('Retry').hidden=!!data;
      }finally{
        if(token===generation&&requestId===revision){
          if(!poll)busy=false;
          lock();schedule();
        }
      }
    }
    return {open,close};
  }
  window.SFRunwayQuality={mount};
})();
