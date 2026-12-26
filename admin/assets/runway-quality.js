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
    const {avatar,names,pictures,quote,stills}=window.SFRunwayCompare;
    const checks='<option value="pending">Unchecked</option><option value="pass">Pass</option><option value="fail">Fail</option>';
    host.innerHTML=`
      <section class="rq-bar">
        <div><h2>Video quality studio</h2><small>Compare takes, approve scenes and see how listeners respond.</small></div>
        <div class="rq-tools">
          <button id="rqCompareModels">Compare models</button>
          <button id="rqStart" aria-haspopup="dialog">Active models &amp; avatars</button>
          <button id="rqCompare" aria-haspopup="dialog">Review videos</button>
          <button id="rqInsights" aria-haspopup="dialog">Audience</button>
          <button id="rqSimulator" aria-haspopup="dialog">Interaction simulator</button>
        </div>
      </section>
      <dialog id="rqDialog" class="rd-popup" aria-labelledby="rqTitle">
        <div class="rd-popup-head">
          <div><div class="rd-kicker">Video production &nbsp; / &nbsp; DDD</div><h2 id="rqTitle">Video quality studio</h2></div>
          <button id="rqClose" aria-label="Close quality studio">Close &nbsp; ×</button>
        </div>
        <div class="rq-nav" role="group" aria-label="Studio view">
          <button data-rq="Review">Review takes</button>
          <button data-rq="Avatar">Active models &amp; avatars</button>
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
                <div class="rq-tools"><button id="rqFromReview">Compare models</button><button id="rqRemix">Regenerate scene</button><button id="rqTest">Test lip sync</button></div>
                <div class="rq-tools"><button id="rqReject">Reject</button><button id="rqApprove" class="rc-primary">Approve</button></div>
              </div>
            </div>
          </div>
        </section>
        <section id="rqAvatar" hidden>
          <div class="rq-columns">
            <form class="rq-panel" id="rqForm" autocomplete="off">
              <div class="rd-kicker">Production settings</div><h3>Artist performance</h3>
              <label>Listener video<select id="rqMode">
                <option value="cinematic">Cinematic · voiceover</option>
                <option value="auto">Auto · speak for personal moments</option>
                <option value="hybrid">Hybrid · scene then avatar</option>
                <option value="avatar">Avatar · speaking portrait</option>
              </select></label>
              <small id="rqModeInfo"></small>
              <fieldset id="rqActiveModels">
                <legend>Active voiceover models</legend>
                ${pictures.map(key=>`<label class="rq-option"><input value="${key}" type="checkbox">${names[key]}<small></small></label>`).join('')}
              </fieldset>
              <small id="rqRotation"></small>
              <label class="rq-option"><input type="checkbox" id="rqAutoScene">Generate matching scenes &amp; avatars</label>
              <small>Enable this for location changes across the four scenes. With it off, cinematic motion starts from the original banner. Stoneward can create and reuse an avatar ID. New reference images can cost additional credits.</small>
              <details id="rqManual">
                <summary>Use an existing avatar ID</summary>
                <label>Runway avatar ID<input id="rqAvatarId" type="text" maxlength="36" placeholder="Optional custom avatar UUID" spellcheck="false" autocapitalize="off"></label>
                <small>A saved ID overrides automatic portraits. Clear it to create an avatar from the banner.</small>
              </details>
              <small id="rqCostInfo"></small>
              <small>“Reuse existing” in Video sourcing blocks new footage and avatars for listeners.</small>
              <label>Pronunciation of your first name<input id="rqName" type="text" maxlength="32" placeholder="Use account name"></label>
              <small id="rqNameInfo"></small>
              <label class="rq-option"><input id="rqInteractions" type="checkbox">Offer interactive replies</label>
              <small>Let listeners answer or chat with the Agent using your configured AI provider. Song buttons stay available when replies are off.</small>
              <label class="rq-option"><input id="rqVideoReplies" type="checkbox">Generate a follow-up video</label>
              <small>After enough new detail, one extra video per conversation can introduce the next song. This can spend Runway credits within your daily and credit limits.</small>
              <label class="rq-option"><input id="rqAdaptive" type="checkbox">Space messages based on listener activity</label>
              <small>Give listeners a break after skips. Automatic generation stays under Listener messages.</small>
              <button class="rc-primary rq-bottom" type="submit" id="rqSave">Save settings</button>
            </form>
            <div class="rq-panel">
              <div class="rd-kicker">Private render</div><h3>Test lip sync</h3>
              <p>Pair a saved voice with the artist’s portrait. The new video goes to your private catalog.</p>
              <label>Source video<select id="rqSource"></select></label>
              <div id="rqAvatarStills"></div>
              <div class="rq-voice" id="rqVoice" hidden>
                <p id="rqLine"></p>
                <audio controls preload="none" id="rqAudio" aria-label="Source narration"></audio>
              </div>
              <small id="rqReason"></small>
              <button id="rqGenerate" class="rc-primary rq-bottom" disabled>Generate test</button>
              <button id="rqToModels">Compare with cinematic models</button>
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
          <section class="rq-panel rs-report">
            <h3>Engagement intelligence</h3>
            <small>Recent listener videos only. A reply, accepted song, artist story or timestamp jump counts as a meaningful interaction. Rehearsals stay separate.</small>
            <div id="rqIntelligence"></div>
          </section>
          <div id="rqOutcomesPanel" class="rq-panel">
            <div class="rq-spread">
              <h3>Outcomes by model and topic</h3>
              <select id="rqBreakdown" aria-label="Filter outcomes by model">
                <option value="">All models</option>
                ${Object.entries(names).map(([key,name])=>`<option value="${key}">${name}</option>`).join('')}
              </select>
            </div>
            <small>After five completed or skipped plays of a camera move or gesture, listener feedback can guide future automatic choices. Manual settings take priority.</small>
            <p id="rqNoOutcomes">Results appear after listeners see an automatic video for this model.</p>
            <table id="rqOutcomeTable" aria-label="Automatic video outcomes">
              <thead><tr><th scope="col">Video</th><th scope="col">Shown</th><th scope="col">Finished</th><th scope="col">Skipped</th><th scope="col">Replies</th></tr></thead>
              <tbody id="rqOutcomes"></tbody>
            </table>
            <button id="rqMoreRows" aria-expanded="false" aria-controls="rqOutcomes"></button>
            <details id="rqHistory">
              <summary id="rqHistoryTitle">Recent listener videos</summary>
              <small>Up to 40 recent automatic videos. Each entry has an anonymous reference. Admin previews are excluded.</small>
              <ol id="rqReceipts"></ol>
            </details>
          </div>
          <h3>Responses</h3>
          <div id="rqChoices"></div>
          <small id="rqFooter"></small>
        </section>
      </dialog>`;
    const dialog=$('Dialog'),views=['Review','Avatar','Scenes','Audience'];
    const simulator=window.SFRunwaySimulator.mount(root,$('Simulator'));
    const modelOptions=[...$('ActiveModels').querySelectorAll('input')];
    const selected=key=>data?.items.find(item=>item.id===$(key).value);
    const playable=url=>{
      try{
        const target=url&&new URL(url,document.baseURI);
        return target?.origin===location.origin?target.href:'';
      }catch{return '';}
    };
    const players={};
    let lastPoll='',stillKey='',presets;
    let data,view,generation=0,busy=false,timer,startId='',errorDelay=0,revision=0;
    const thumbnails='IntersectionObserver' in window?new IntersectionObserver(entries=>{
      for(const {target,isIntersecting} of entries)if(isIntersecting&&target.isConnected){
        thumbnails.unobserve(target);
        target.src=target.dataset.preview;
      }
    },{root:dialog}):null;
    function notify(copy,error=false,reveal=true){
      $('Note').textContent=copy;
      $('Note').classList.toggle('is-error',error);
      if(copy&&reveal)$('Note').scrollIntoView({block:'nearest'});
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
      $('AvatarStills').replaceChildren();stillKey='';
    }
    function reset(){
      generation++;clearTimeout(timer);stop();lastPoll='';
      data=null;busy=false;startId='';errorDelay=0;
      $('Form').reset();$('Label').value='';$('Share').checked=false;
      for(const key of ['A','B','Source','NameInfo','Stats','Choices','Jobs','Library','Note','Reason','CostInfo'])$(key).replaceChildren();
      presets=null;
      $('Manual').open=$('History').open=false;
      $('Breakdown').value='';
      $('MoreRows').setAttribute('aria-expanded','false');
      $('Intelligence').replaceChildren();
      $('Outcomes').replaceChildren();$('Receipts').replaceChildren();
      for(const key of views)$(key).hidden=true;
      $('Retry').hidden=true;
    }
    function close(){
      if(dialog.open)dialog.close();
      reset();
    }
    function open(page,id='',models){
      if(!root.open||dialog.open)return;
      reset();view=page;startId=id;presets=models;
      dialog.showModal();dialog.scrollTop=0;
      request();
    }
    $('Close').onclick=close;
    dialog.oncancel=e=>{e.preventDefault();close();};
    $('CompareModels').onclick=()=>hooks.toModels('');
    $('Start').onclick=()=>open('Avatar');
    $('Compare').onclick=()=>open('Review');
    $('Insights').onclick=()=>open('Audience');
    $('Retry').onclick=$('Refresh').onclick=()=>request();
    host.querySelectorAll('[data-rq]').forEach(b=>b.onclick=()=>activate(b.dataset.rq));
    function list(key,items,id){
      const field=$(key);
      field.replaceChildren(...items.map(i=>{
        const name=names[i.model]||(i.kind==='avatar'?'Avatar':'');
        return new Option(!name||i.title.startsWith(name+' · ')?i.title:name+' · '+i.title,i.id);
      }));
      if(id&&items.some(i=>i.id===id))field.value=id;
    }
    function activate(page,id='',other=''){
      view=page;stop();notify('');
      host.querySelectorAll('[data-rq]').forEach(b=>b.setAttribute('aria-pressed',String(page===b.dataset.rq)));
      for(const key of views)$(key).hidden=page!==key;
      if(page==='Review')compare(id||$('A').value,other);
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
      $('FromReview').hidden=$('Test').hidden;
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
    function original(){
      const a=selected('A');
      return a.kind==='avatar'?a.parent:a.id;
    }
    $('Test').onclick=()=>activate('Avatar',original());
    $('FromReview').onclick=()=>hooks.toModels(original());
    $('ToModels').onclick=()=>hooks.toModels($('Source').value);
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
    const credits=n=>n.toLocaleString()+(n===1?' credit':' credits');
    const active=j=>!['ready','failed'].includes(j.state);
    const savedModels=()=>data.settings.activeModels||[data.settings.pictureModel||pictures[0]];
    const selectedModels=()=>modelOptions.filter(input=>input.checked).map(input=>input.value);
    const sameModels=keys=>pictures.every(key=>keys.includes(key)===savedModels().includes(key));
    function changed(){
      const settings=data.settings;
      return $('AvatarId').value.trim()!==settings.avatarId||$('Mode').value!==settings.mode||
        !sameModels(selectedModels())||$('AutoScene').checked!==!!settings.autoScene||
        $('Name').value.trim()!==settings.pronunciation||$('Interactions').checked!==settings.interactions||
        $('VideoReplies').checked!==!!settings.videoReplies||$('Adaptive').checked!==(settings.adaptive!==false);
    }
    function configure(){
      const s=data.settings;
      $('Mode').value=s.mode;$('AvatarId').value=s.avatarId;
      for(const input of modelOptions){
        input.checked=savedModels().includes(input.value);
        const price=data.format?.quote?.[input.value];
        input.parentElement.querySelector('small').textContent=price?credits(price):'';
      }
      $('AutoScene').checked=!!s.autoScene;
      $('Manual').open=!!s.avatarId;
      $('Name').value=s.pronunciation;$('Interactions').checked=s.interactions;
      $('VideoReplies').checked=!!s.videoReplies;$('Adaptive').checked=s.adaptive!==false;
      $('NameInfo').textContent='Optional phonetic spelling'+(data.first?' for '+data.first:'')+'. Used when it fits the speech budget. Your display name stays the same.';
      options();
    }
    function options(){
      const mode=$('Mode').value,auto=$('AutoScene').checked;
      const cinematic=['cinematic','auto'].includes(mode);
      $('ActiveModels').disabled=busy||!cinematic;
      $('VideoReplies').disabled=busy||!$('Interactions').checked;
      if(!$('Interactions').checked)$('VideoReplies').checked=false;
      if(!cinematic)for(const input of modelOptions)input.checked=savedModels().includes(input.value);
      const models=selectedModels();
      $('Rotation').textContent=!cinematic?'These models are saved for voiceover modes.':
        !models.length?'Choose at least one voiceover model.':
        'Automatic messages use one model per new video, rotating among active models within budget. Prices cover footage at your current format.';
      $('Rotation').classList.toggle('is-warning',!models.length);
      $('ModeInfo').textContent={
        cinematic:'Keep narration over cinematic footage. No lip sync is needed.',
        auto:'Speak to camera for a question, a thank-you or a welcome back. Use voiceover for other moments.',
        hybrid:'Open on a matching scene, then cut to the speaking portrait. Without a scene, start directly on the avatar.',
        avatar:'Speak to camera for every new listener video.'
      }[mode];
      const missing=mode!=='cinematic'&&!auto&&!$('AvatarId').value.trim();
      $('CostInfo').textContent=missing?'Turn on matching scenes or provide an avatar ID for this mode.':
        auto?'New scenes and portraits use 2 credits each. Matching images are reused.':'Cinematic videos use your original banner.';
      if(!missing&&models.length&&data.format?.quote){
        const {quote:q,voiceCost}=data.format;
        const image=auto?q.scene:0;
        const scene=Math.max(...models.map(k=>q[k]))+image;
        const portrait=q[avatar]+(auto&&!$('AvatarId').value.trim()?image+q.portrait:0);
        const total=voiceCost+(mode==='cinematic'?scene:mode==='auto'?Math.max(scene,portrait):portrait);
        if(Number.isFinite(total))$('CostInfo').textContent+=' Up to '+credits(total)+' per new listener message with voice.';
      }
      $('CostInfo').classList.toggle('is-warning',missing);
      $('Save').disabled=busy||missing||!models.length||!changed();
      eligible();
    }
    $('AutoScene').addEventListener('change',()=>{
      $('Manual').open=!!$('AvatarId').value.trim();
    });
    $('Form').oninput=$('Form').onchange=options;
    $('Form').onsubmit=async e=>{
      e.preventDefault();
      if(busy||!data||$('Save').disabled||!changed())return;
      const activeModels=sameModels(selectedModels())?savedModels():selectedModels();
      const body={action:'settings',mode:$('Mode').value,avatarId:$('AvatarId').value.trim(),pronunciation:$('Name').value.trim(),
        activeModels,pictureModel:activeModels[0],autoScene:$('AutoScene').checked,interactions:$('Interactions').checked,
        videoReplies:$('VideoReplies').checked,confirmVideoReplies:$('VideoReplies').checked,adaptive:$('Adaptive').checked,confirmed:true};
      const token=generation;
      const yes=await window.SFAdminConfirm.ask({title:'Save production settings?',
        description:(body.avatarId||body.autoScene?'I have permission to use this artist’s likeness, banner and voice. ':'')+
          'Saving costs no credits. '+$('ModeInfo').textContent+
          ($('ActiveModels').disabled?'':' Voiceover models · '+activeModels.map(k=>names[k]).join(', ')+'.')+' '+$('CostInfo').textContent+
          ' When automatic messages are enabled, new renders can incur Runway charges.'+
          (body.videoReplies?' Each conversation can generate one additional paid video.':''),
        actionLabel:'Save settings'});
      if(yes&&dialog.open&&generation===token)request(body);
    };
    function blocked(item){
      if(!item)return 'Save a video with a separate voice track to your active catalog to start.';
      if(item.reason)return item.reason;
      if(!playable(item.audio))return 'Choose a video with a separate voice track.';
      if(changed())return 'Save your production settings before generating a test.';
      if(data.jobs.some(j=>j.parent===item.id&&active(j)))return 'A test for this source is already in progress.';
      return '';
    }
    function eligible(){
      const a=selected('Source'),s=data.settings;
      const priced=quote(a,[avatar],s);
      const estimate=s.avatarId?a?.estimate:a?.quote?.[avatar]?priced.total:0;
      const reason=blocked(a)||(!s.avatarId&&!s.autoScene?'Turn on matching scenes or enter an avatar ID and save settings.':
        !estimate?'This video has no usable voice take for a speaking portrait.':'');
      $('Generate').disabled=busy||!!reason;
      $('Generate').textContent='Generate test'+(estimate?' · ≈ '+credits(estimate):'');
      $('Reason').textContent=reason||priced.extras||(s.avatarId?'Use the saved avatar.':a?.autoReady?'Reuse the matching avatar.':'Create a matching avatar from your banner.');
    }
    function references(item){
      const area=$('AvatarStills');
      if(!item){area.replaceChildren();stillKey='';return;}
      stillKey=stills(area,item,data,stillKey);
    }
    function source(id){
      const items=data.items.filter(i=>i.kind!=='avatar').sort((a,b)=>!!b.estimate-!!a.estimate);
      list('Source',items,id);
      const a=selected('Source'),url=playable(a?.audio),audio=$('Audio');
      $('Source').disabled=!a;
      $('Voice').hidden=!url;
      audio.pause();audio.removeAttribute('src');
      if(url)audio.src=url;
      audio.load();
      $('Line').textContent=a?.line||'';
      references(a);eligible();
    }
    $('Source').onchange=()=>source($('Source').value);
    // An uncertain submission can be retried with its original idempotency token.
    let retry;
    $('Generate').onclick=async()=>{
      const a=selected('Source');
      if(!a||busy||$('Generate').disabled)return;
      if(hooks.unsaved()){notify('Save Runway changes in AI Providers before testing.',true);return;}
      const token=generation,models=[avatar],manual=data.settings.avatarId;
      const body=manual?{action:'avatar',id:a.id,estimate:a.estimate,avatarId:data.settings.avatarId,confirmed:true}:
        {action:'compare',id:a.id,models,estimate:quote(a,models,data.settings).total,confirmed:true};
      $('Audio').pause();
      const yes=await window.SFAdminConfirm.ask({
        title:'Generate a lip sync test?',
        description:models.map(k=>names[k]).join(' · ')+'. Estimated total for “'+a.title+'” is '+credits(body.estimate)+
          '. Runway receives the image references and direction for new scenes or footage, and the saved narration for lip sync. '+
          'I have permission to use this banner, likeness and voice. Results go to my private catalog.',
        actionLabel:'Generate test'});
      if(!yes||!dialog.open||generation!==token||busy)return;
      const key=JSON.stringify(body);
      if(retry?.key!==key)retry={key,token:Array.from(crypto.getRandomValues(new Uint8Array(16)),n=>n.toString(16).padStart(2,'0')).join('')};
      request({...body,token:retry.token});
    };
    function jobs(){
      const stages={scene:'Creating scene',portrait:'Creating portrait',casting:'Registering avatar',
        video:'Rendering scene',avatar:'Syncing voice',download:'Saving take'};
      const saved=j=>data.items.find(i=>i.id===j.savedId&&i.parent===j.parent);
      const rows=data.jobs.filter(job=>!job.model||job.model===avatar).map(job=>{
        const row=node('div','','rq-job');
        const label=names[job.model]||job.title;
        const heading=(data.items.find(i=>i.id===job.parent)?.title||label);
        row.append(node('strong',heading),node('small',job.message||
          (active(job)?[stages[job.stage]||job.state,job.progress&&job.progress+'%'].filter(Boolean).join(' · '):job.state)));
        if(active(job)){
          const meter=document.createElement('progress');
          meter.max=100;if(job.progress)meter.value=job.progress;
          meter.setAttribute('aria-label','Render progress');
          row.append(meter);
        }else if(job.state==='ready'){
          const result=saved(job);
          if(result){
            const compare=node('button',data.items.some(i=>i.id===job.parent)?'Compare with source':'Review take');
            compare.onclick=()=>activate('Review',result.id,job.parent);
            row.append(compare);
          }
        }else row.classList.add('is-error');
        return row;
      });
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
    // Only anonymous counts and recent delivery receipts can reach this view.
    function outcomes(){
      const {rows=[],history=[]}=data.outcomes||{};
      const model=$('Breakdown').value;
      const matches=item=>!model||item.model===model;
      const groups=rows.filter(matches),events=history.filter(matches);
      const labels=new Map([...root.querySelectorAll('#runwayListenerTopic option')].map(o=>[o.value,o.textContent]));
      function identity(item,tag){
        const label=node(tag,names[item.model]||'Other');
        label.append(node('small',labels.get(item.topic)||item.topic?.replace(/_/g,' ')||'Other'));
        return label;
      }
      const expanded=$('MoreRows').getAttribute('aria-expanded')==='true';
      const visible=expanded?groups:groups.slice(0,5);
      $('Outcomes').replaceChildren(...visible.map(item=>{
        const title=identity(item,'th'),row=node('tr','');
        title.scope='row';
        row.append(title,node('td',item.shown.toLocaleString()));
        for(const key of ['completed','skipped','answered']){
          const cell=node('td',item[key].toLocaleString());
          cell.append(node('small',item.shown?Math.round(100*item[key]/item.shown)+'%':'—'));
          row.append(cell);
        }
        return row;
      }));
      $('Breakdown').disabled=!rows.length;
      $('OutcomeTable').hidden=!groups.length;
      $('NoOutcomes').hidden=!!groups.length;
      $('MoreRows').hidden=groups.length<=5;
      $('MoreRows').textContent=expanded?'Show top five':'Show all '+groups.length+' groups';
      $('History').hidden=!events.length;
      $('HistoryTitle').textContent='Recent listener videos · '+events.length;
      $('Receipts').replaceChildren(...events.map(item=>{
        const row=node('li','','rq-receipt');
        const time=node('time',new Date(item.time*1000).toLocaleString(undefined,{
          month:'short',day:'numeric',hour:'numeric',minute:'2-digit'
        }));
        time.append(node('small',item.ref));
        const status=node('span',item.outcome,'rd-label '+({completed:'is-ok',skipped:'is-warning'}[item.outcome]||'is-info'));
        row.append(time,identity(item,'div'),status);
        if(item.answered)row.append(node('small','Replied','is-ok'));
        return row;
      }));
    }
    $('Breakdown').onchange=()=>{
      $('MoreRows').setAttribute('aria-expanded','false');
      outcomes();
    };
    $('MoreRows').onclick=()=>{
      $('MoreRows').setAttribute('aria-expanded',String($('MoreRows').getAttribute('aria-expanded')!=='true'));
      outcomes();
    };
    function metrics(){
      outcomes();
      window.SFRunwayStory.report($('Intelligence'),data.intelligence);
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
      $('Footer').textContent='Across all listeners. Credits include speech on finished automatic renders. Savings use the selected cinematic model at the same duration. Scene count reflects your library.';
    }
    function lock(){
      host.querySelectorAll('[data-rq]').forEach(b=>b.disabled=busy||!data);
      if(!data)return;
      for(const key of ['AvatarId','Mode','AutoScene','ToModels','FromReview','Name','Interactions','Adaptive','A','B','Label','Face','Sync','Share','Swap','Remix','Test','Refresh']){
        $(key).disabled=busy;
      }
      $('Source').disabled=busy||!selected('Source');
      options();reviewLock();
    }
    function schedule(){
      clearTimeout(timer);
      const pending=data?.jobs.filter(active)||[];
      if(!dialog.open||busy||!pending.length)return;
      // Round robin through a batch so a slow render cannot block a ready take.
      const next=pending[(pending.findIndex(j=>j.id===lastPoll)+1)%pending.length];
      timer=setTimeout(()=>{
        lastPoll=next.id;
        request({action:'poll',id:next.id});
      },errorDelay||Math.max(1300,5100/pending.length));
    }
    async function request(body){
      if(!root.open||!dialog.open||busy)return;
      const action=body?.action,poll=action==='poll';
      const token=generation,requestId=++revision;
      clearTimeout(timer);
      if(!poll){
        busy=true;lock();$('Retry').hidden=true;
        notify(!action?'Loading studio…':['avatar','compare'].includes(action)?'Submitting your test…':'Saving…');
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
        if(action==='settings')document.dispatchEvent(new Event('runway-models-updated'));
        if(first){
          activate(view,startId);
          if(presets?.length&&['cinematic','auto'].includes(data.settings.mode)){
            for(const input of modelOptions)input.checked=presets.includes(input.value);
            options();
          }
        }else if(view==='Avatar')references(selected('Source'));
        if(['avatar','compare'].includes(action))retry=null;
        if(!poll){
          if(action==='review'){
            if(view==='Scenes')library();else compare(body.id,$('B').value);
          }
          if(view==='Audience')metrics();
          notify(({settings:'Production settings saved.',compare:'Test submitted. Follow each take below.',avatar:'Test submitted. Follow the progress below.',
            review:body?.shared?'Silent scene approved for reuse.':'Review saved.'})[action]||'',false,!['compare','avatar'].includes(action));
          if(first&&presets?.length)notify('Review and save your model selections to use them for future voiceovers.');
          if(['compare','avatar'].includes(action))$('Jobs').firstElementChild?.scrollIntoView({block:'nearest'});
        }
        if(poll){
          const job=data.jobs.find(j=>j.id===body.id);
          if(job&&!active(job)&&view==='Avatar')notify(job.state==='ready'?
            (names[job.model]||'Your test')+' is ready to review.':job.message||'The test failed.',job.state==='failed',false);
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
    return {open,close(){simulator.close();close();},simulating:()=>simulator.open};
  }
  window.SFRunwayQuality={mount};
})();
