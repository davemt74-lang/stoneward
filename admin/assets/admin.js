(() => {
  'use strict';
  const $=(s,r=document)=>r.querySelector(s), $$=(s,r=document)=>Array.from(r.querySelectorAll(s));
  const esc=v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const money=c=>new Intl.NumberFormat('en-US',{style:'currency',currency:'USD'}).format((Number(c)||0)/100);
  const time=s=>{s=Math.max(0,Math.round(Number(s)||0));return Math.floor(s/60)+':'+String(s%60).padStart(2,'0')};
  const slug=s=>String(s||'').toLowerCase().replace(/[^a-z0-9]+/g,'-').replace(/^-|-$/g,'').slice(0,80)||'track';
  const app={csrf:null,templates:[],catalog:[],releases:[],shows:[],crm:{summary:{},contacts:[],community_posts:[],agent_engagements:[]},knowledge:{folders:[],files:[]},knowledgeFolder:'',users:[],packages:[],ai:{providers:{},routing:{}},site:{splash_enabled:false,splash_revision:'1',artist_homepage_enabled:false,fan_community_enabled:false},lifecycle:{email:{},billing:{},outbox:[],webhooks:[],billing_audit:[]},analytics:null,operations:null,dashboard:null,view:'dashboard',scanGroups:[],scanEntries:[],folderName:'',scanTemplate:null,scanRelease:'Unreleased',catalogFilter:'',catalogTrashView:false,catalogNotice:'',missingOnly:false,releaseDraftTracks:[]};
  const canvas=$('#adminCanvas'), viewTitle=$('#viewTitle'), adminApp=$('#adminApp'), folderInput=$('#folderInput');
  const signedInId = adminApp.dataset?.adminId;
  let authPending = null, accessLost = false;
  const reads = new Map();
  let navigation=0;
  // The private Builder owns its canvas. Only bind the common Admin controls
  // here, leaving the normal SPA, voice and feature modules on the Admin route.
  if(adminApp.dataset?.privateBuilder==='1'){
    bindPrivateBuilderShell();
    return;
  }
  // Public and Admin share one owner voice-output preference. Preserve an
  // existing Admin choice only when the shared preference has never been set.
  const sharedVoicePreference=localStorage.getItem('stonefellow.voice.replies.v1');
  const legacyAdminVoicePreference=localStorage.getItem('stonefellow.admin.voice.replies.v1');
  let adminSpeechEnabled=(sharedVoicePreference??legacyAdminVoicePreference)!=='off';
  if(sharedVoicePreference===null&&legacyAdminVoicePreference!==null)localStorage.setItem('stonefellow.voice.replies.v1',legacyAdminVoicePreference);
  let adminSpeechActive=false,adminSpeechResolve=null,adminSpeechPending=false,adminSpeechSequence=0,adminSpeechText='',adminSpeechProbePaused=false;
  let adminConversationMonitor=null,adminConversationResume=null,adminConversationEnabled=false;
  const adminSpeechGuard=window.StonefellowBargeIn?.createSpeechGuard({cooldownMs:1100});
  const adminMusic=window.StonefellowAdminMusic?.create({
    audio:$('#adminAgentMusicAudio'),tracks:()=>app.catalog,ensureTracks:()=>readData('catalog'),baseUrl:window.location.href,
    onState(state){
      const bar=$('#adminAgentMusicBar'),title=$('#adminAgentMusicTitle'),toggle=$('#adminAgentMusicToggle'),volume=$('#adminAgentMusicVolume');
      if(bar)bar.hidden=!state.has_track;
      if(title)title.textContent=state.has_track?(state.playing?'♫ ':'Ⅱ ')+state.title:'No song loaded';
      if(toggle){toggle.textContent=state.playing?'Ⅱ':'▶';toggle.setAttribute('aria-label',state.playing?'Pause Stonefellow music':'Play Stonefellow music')}
      if(volume)volume.value=String(state.volume_percent);
    }
  });
  const syncAdminMusicDucking=()=>adminMusic?.duck(adminSpeechPending,adminConversationEnabled,adminSpeechProbePaused);
  const musicToggle=$('#adminAgentMusicToggle'),musicPrev=$('#adminAgentMusicPrevious'),musicNext=$('#adminAgentMusicNext'),musicVolume=$('#adminAgentMusicVolume');
  if(musicToggle)musicToggle.onclick=()=>{void (adminMusic?.state().playing?adminMusic.pause():adminMusic?.resume())};
  if(musicPrev)musicPrev.onclick=()=>{void adminMusic?.step(-1)};
  if(musicNext)musicNext.onclick=()=>{void adminMusic?.step(1)};
  if(musicVolume)musicVolume.oninput=()=>adminMusic?.setVolume(Number(musicVolume.value));
  function syncAdminSpeechStop(){const button=$('#adminAgentSpeechStop');if(button)button.hidden=!adminSpeechPending;}
  function updateAdminVoiceControl(){const button=$('#adminChatPopupVoice');if(!button)return;button.textContent=adminSpeechEnabled?'Voice on':'Voice off';button.setAttribute('aria-pressed',String(adminSpeechEnabled));button.title='On-device speech only · private Admin replies are not sent to an additional voice provider';}
  function cancelAdminSpeechOutput(){
    const synthesis=window.speechSynthesis;
    try{synthesis?.cancel()}catch(_){}
    try{if(synthesis?.paused)synthesis.resume?.()}catch(_){}
  }
  function stopAdminSpeech(resumeConversation=true){
    adminSpeechProbePaused=false;
    adminSpeechSequence++;
    adminConversationMonitor?.stop();
    adminSpeechText='';
    if(adminSpeechResolve){const finish=adminSpeechResolve;adminSpeechResolve=null;finish(false)}
    cancelAdminSpeechOutput();
    adminSpeechPending=false;
    if(typeof adminSpeechGuard!=='undefined')adminSpeechGuard?.finish();
    if(typeof syncAdminMusicDucking==='function')syncAdminMusicDucking();
    syncAdminSpeechStop();
    if(adminSpeechActive){adminSpeechActive=false;agent('idle')}
    if(resumeConversation)adminConversationResume?.();
  }
  function holdAdminSpeechForBarge(){
    if(!adminConversationEnabled||!adminSpeechPending)return;
    adminSpeechProbePaused=false;
    // Cancel output now but retain recognition until the participant finishes.
    adminSpeechSequence++;
    if(adminSpeechResolve){const finish=adminSpeechResolve;adminSpeechResolve=null;finish(false)}
    cancelAdminSpeechOutput();
    adminSpeechActive=false;
    if(typeof syncAdminMusicDucking==='function')syncAdminMusicDucking();
    agent('listening','I heard you. Keep speaking.');
    const status=$('#adminAgentComposerStatus');if(status)status.textContent='Listening to interruption…';
  }
  function handleAdminVoiceActivityProbe(stage){
    const synthesis=window.speechSynthesis;
    if(stage==='paused')return adminSpeechProbePaused&&synthesis?.paused===true;
    if(stage==='probe'){
      if(!adminConversationEnabled||!adminSpeechPending||!synthesis?.speaking||typeof synthesis.pause!=='function')return false;
      synthesis.pause();adminSpeechProbePaused=true;if(typeof syncAdminMusicDucking==='function')syncAdminMusicDucking();return true;
    }
    if(stage==='resume'){
      if(adminSpeechProbePaused&&adminSpeechPending)synthesis?.resume?.();
      adminSpeechProbePaused=false;if(typeof syncAdminMusicDucking==='function')syncAdminMusicDucking();return true;
    }
    if(stage==='confirm'){holdAdminSpeechForBarge();return true}
    return false;
  }
  function setAdminSpeechEnabled(enabled,persist=true){
    if(adminSpeechEnabled===enabled)return;
    adminSpeechEnabled=enabled;
    if(persist)localStorage.setItem('stonefellow.voice.replies.v1',enabled?'on':'off');
    if(!enabled)stopAdminSpeech();
    updateAdminVoiceControl();
  }
  function toggleAdminSpeech(){setAdminSpeechEnabled(!adminSpeechEnabled)}
  window.addEventListener?.('storage',event=>{
    if(event.key==='stonefellow.voice.replies.v1')setAdminSpeechEnabled(event.newValue!=='off',false);
  });
  async function speakAdminReply(raw){
    if(!adminSpeechEnabled){adminConversationResume?.();return}
    const requested=++adminSpeechSequence;
    adminSpeechPending=true;
    if(typeof syncAdminMusicDucking==='function')syncAdminMusicDucking();
    syncAdminSpeechStop();
    const unavailable=()=>{if(requested===adminSpeechSequence){adminSpeechPending=false;if(typeof syncAdminMusicDucking==='function')syncAdminMusicDucking();syncAdminSpeechStop();adminConversationResume?.()}};
    const synthesis=window.speechSynthesis,Utterance=window.SpeechSynthesisUtterance;
    if(!synthesis||!Utterance){$('#adminAgentComposerStatus').textContent='Spoken replies need browser speech support. Chat still works.';unavailable();return}
    let voices=synthesis.getVoices().filter(voice=>voice.localService===true);
    if(!voices.length){await new Promise(resolve=>{const timer=setTimeout(done,900);function done(){clearTimeout(timer);synthesis.removeEventListener?.('voiceschanged',done);resolve()}synthesis.addEventListener?.('voiceschanged',done)});voices=synthesis.getVoices().filter(voice=>voice.localService===true)}
    if(!adminSpeechEnabled||requested!==adminSpeechSequence){unavailable();return}
    const voice=voices.find(item=>/^en[-_]/i.test(item.lang))||voices[0];
    if(!voice){$('#adminAgentComposerStatus').textContent='No on-device voice installed. Admin chat remains text-only; private replies were not sent to a speech provider.';unavailable();return}
    const text=String(raw||'').replace(/```[\s\S]*?```/g,' ').replace(/\[[^\]]+\]\([^)]*\)/g,' ').replace(/[#*_`>]+/g,' ').trim();
    if(!text){unavailable();return}
    const parts=globalThis.StonefellowSpeechSegments?.split?.(text,180)||[text];
    stopAdminSpeech(false);
    const playingSequence=adminSpeechSequence;
    adminSpeechText=text;
    if(typeof adminSpeechGuard!=='undefined')adminSpeechGuard?.begin(text);
    adminSpeechPending=true;
    if(typeof syncAdminMusicDucking==='function')syncAdminMusicDucking();
    syncAdminSpeechStop();
    if(adminConversationEnabled)void adminConversationMonitor?.start();
    return new Promise(resolve=>{
      let done=false,index=0,retries=0;
      const finish=ok=>{if(done)return;done=true;if(adminSpeechResolve===finish)adminSpeechResolve=null;if(playingSequence===adminSpeechSequence){adminSpeechActive=false;adminSpeechPending=false;if(typeof adminSpeechGuard!=='undefined')adminSpeechGuard?.finish();if(typeof syncAdminMusicDucking==='function')syncAdminMusicDucking();syncAdminSpeechStop();adminSpeechText='';adminConversationMonitor?.stop();agent('idle');if(ok===false){const status=$('#adminAgentComposerStatus');if(status)status.textContent='Spoken reply ended early. The full response is still available in chat.'}adminConversationResume?.()}resolve(ok)};
      adminSpeechResolve=finish;
      const retry=()=>{
        if(retries++>=1){finish(false);return}
        const resume=()=>{
          if(done)return;
          if(playingSequence!==adminSpeechSequence||!adminSpeechEnabled){finish(false);return}
          if(adminSpeechProbePaused){setTimeout(resume,80);return}
          cancelAdminSpeechOutput();next();
        };
        setTimeout(resume,150);
      };
      const next=()=>{
        if(done)return;
        if(!adminSpeechEnabled||playingSequence!==adminSpeechSequence){finish(false);return}
        if(index>=parts.length){finish(true);return}
        const utterance=new Utterance(parts[index]);utterance.voice=voice;utterance.lang=voice.lang||'en-US';utterance.rate=1;
        let settled=false,started=false;
        utterance.onstart=()=>{started=true;if(!done&&playingSequence===adminSpeechSequence){adminSpeechActive=true;if(typeof adminSpeechGuard!=='undefined')adminSpeechGuard?.audible();agent('speaking',text)}};
        utterance.onend=()=>{
          if(settled||done)return;settled=true;
          if(playingSequence!==adminSpeechSequence){finish(false);return}
          if(!started||adminSpeechProbePaused){retry();return}
          index++;retries=0;next();
        };
        utterance.onerror=event=>{
          if(settled||done)return;settled=true;
          if(playingSequence!==adminSpeechSequence){finish(false);return}
          if(adminSpeechProbePaused||['interrupted','canceled','audio-busy'].includes(event?.error)){retry();return}
          finish(false);
        };
        try{synthesis.speak(utterance)}catch(_){retry()}
      };
      next();
    });
  }

  function loseAccess() {
    accessLost = true;
    app.user = null;
    app.csrf = null;
    window.SFVP3MusicAdmin?.leave?.();
    location.replace('login.php');
  }
  function retrySeconds(value) {
    if (!value) return 0;
    if (/^\d+$/.test(value)) return Number(value);
    const date = Date.parse(value);
    return Number.isFinite(date) ? Math.max(0, Math.ceil((date - Date.now()) / 1000)) : 0;
  }
  function requestError(url, opts, response, payload, attempt) {
    const status = response?.status || 0;
    const header = key => response?.headers?.get(key) || '';
    const retryAfter = retrySeconds(header('Retry-After'));
    const rayId = /^[0-9a-f]{10,32}(?:-[A-Za-z]{3})?$/i.test(header('cf-ray')) ? header('cf-ray') : '';
    const rawType = header('content-type').split(';')[0].trim().toLowerCase();
    const contentType = /^[\w.+-]+\/[\w.+-]+$/.test(rawType) ? rawType : '';
    const details = payload?.message || (Array.isArray(payload?.errors) && payload.errors.join(' ')) || payload?.error;
    const reason = typeof details === 'string' && !/[<>]/.test(details) ? details.slice(0, 480) :
      !response ? 'Connection interrupted. Check the result before trying again.' :
      !payload ? 'Admin received an unexpected '+(contentType === 'text/html' ? 'HTML ' : '')+'response.' : 'Request failed.';
    const message = [reason, status ? 'HTTP '+status+'.' : '', retryAfter ? 'Try again in '+retryAfter+' seconds.' : '',
      rayId ? 'Ray ID '+rayId : ''].filter(Boolean).join(' ');
    const requestId = /^[a-zA-Z0-9_-]{8,80}$/.test(header('x-request-id')) ? header('x-request-id') : '';
    const diagnostic = {at:new Date().toISOString(), path:new URL(url,document.baseURI).pathname,
      operation:opts.operation || '', requestId,
      method:opts.method || 'GET', status, contentType, retryAfter, rayId, attempt};
    // Deliberately omit query strings, request bodies, headers and server responses.
    console.warn('Stoneward Admin request', diagnostic);
    return Object.assign(new Error(message), diagnostic, {payload,
      denied:contentType==='text/html' || [401,403,429].includes(status)});
  }
  async function jsonFetch(url, opts={}, attempt=1) {
    let response, data = null;
    try {
      response = opts.transport ? await opts.transport(url,opts) :
        await fetch(url, {...opts, credentials:'same-origin'});
      const type = response.headers.get('content-type') || '';
      if (/^application\/(?:[\w.+-]+\+)?json(?:;|$)/i.test(type)) data = await response.json();
    } catch (_) { /* Preserve the original response code even if its body is malformed. */ }
    if (!response?.ok || !data || typeof data !== 'object' || data.ok === false) {
      throw requestError(url, opts, response, data, attempt);
    }
    return data;
  }
  async function refreshAdminAuth() {
    if (authPending) return authPending;
    authPending = (async () => {
      const result = await jsonFetch('api/auth.php', {cache:'no-store'});
      if (result.authenticated!==false && (!result.csrf || !result.user?.id))
        throw new Error('Admin session check was incomplete. Please retry.');
      if (!result.authenticated || result.user?.role !== 'admin' ||
          !signedInId || String(result.user.id) !== signedInId || accessLost) {
        loseAccess();
        throw new Error('Administrator session changed. Sign in again.');
      }
      app.user = result.user;
      app.csrf = result.csrf;
      return result;
    })();
    try { return await authPending; } finally { authPending = null; }
  }
  async function request(path, body, multipart=false, transport) {
    const write = body !== undefined;
    const route = navigation;
    const opts = {cache:'no-store'};
    if (accessLost) throw new Error('Sign in to Admin again.');
    if (write) {
      if (!app.csrf) await refreshAdminAuth();
      opts.method = 'POST';
      const action = multipart ? body.get('action') : body?.action;
      if (typeof action==='string' && /^[a-z][a-z0-9_]{0,47}$/.test(action)) opts.operation = action;
      if (typeof transport==='function') opts.transport = transport;
      opts.headers = {'X-CSRF-Token':app.csrf};
      // Snapshot the exact target and fields before sending. Never replay a modified form.
      if (multipart) {
        opts.body = new FormData();
        for (const [name,value] of body.entries()) opts.body.append(name,value);
      } else {
        opts.headers['Content-Type'] = 'application/json';
        opts.body = JSON.stringify(body);
      }
    }
    for (let attempt=1; ; attempt++) {
      try {
        const result = await jsonFetch('api/'+path, opts, attempt);
        if (accessLost) throw new Error('Administrator session changed.');
        if (write) invalidateAfterWrite(path, body);
        return result;
      } catch (error) {
        if (error.payload?.error==='authentication_required' || error.payload?.error==='admin_required') loseAccess();
        if (!write || attempt !== 1 || error.status!==403 || error.payload?.error!=='csrf_failed' ||
            error.retryAfter || route !== navigation || accessLost) throw error;
        await refreshAdminAuth();
        if (route !== navigation || accessLost) throw error;
        opts.headers['X-CSRF-Token'] = app.csrf;
      }
    }
  }
  async function api(path,body){
    const result=await request(path,body);
    if(body!==undefined&&/^(?:media-catalog|scan-private|releases|shows|products|catalog|agent-actions|agent-song-catalog)\.php$/.test(path))
      queueMicrotask(()=>window.SFAdminAgentCanvas?.refreshProofCards?.());
    return result;
  }
  async function uploadApi(path,formData,transport){return request(path,formData,true,transport)}
  function agent(mode,text){const orb=$('#adminOrb'), status=$('#agentStatus'), msg=$('#agentMessage');orb.className='admin-orb'+(mode==='listening'?' listening':'');status.textContent=(mode||'idle').toUpperCase();if(text)msg.textContent=text;const float=$('#adminFloatingAgent');if(float){float.dataset.mode=mode||'idle';float.setAttribute('aria-pressed',mode==='listening'?'true':'false');const caption=$('#adminFloatingAgentState');if(caption)caption.textContent=mode==='listening'?'LISTENING':mode==='thinking'?'THINKING':mode==='speaking'?'SPEAKING':'READY';}}
  function say(text){agent('idle',text)}

  // Publish progress belongs to this Admin view only. Never send it to a chat thread.
  function bindVp3PublishAnnouncements(){
    let batchSize=0,timer=null,speechSequence=null,uploadText='';
    const idle=()=>app.view==='vp3-music'&&!adminConversationEnabled&&!adminSpeechPending&&!adminSpeechActive
      &&$('#adminChatPopup')?.hidden!==false&&$('#adminChatForm')?.getAttribute('aria-busy')!=='true'
      &&!$('#adminChatInput')?.value?.trim();
    const reset=()=>{
      clearTimeout(timer);timer=null;batchSize=0;
      // A newer private reply owns the speech channel even if our old timer fires.
      if(adminSpeechPending&&speechSequence===adminSpeechSequence)stopAdminSpeech(false);
      speechSequence=null;
      if(uploadText&&$('#agentMessage')?.textContent===uploadText&&!adminSpeechPending&&!adminConversationEnabled
        &&['IDLE','UPLOADING'].includes($('#agentStatus')?.textContent)){
        agent('idle','Check VP3 Music for the latest upload status.');
      }
      uploadText='';
    };
    window.addEventListener?.('sf:vp3-publish-batch',event=>{
      if(event.target!==window||!(event instanceof CustomEvent)||app.view!=='vp3-music')return;
      const data=event.detail;
      if(!data||typeof data!=='object'||Array.isArray(data)||Object.keys(data).length!==3||
        !['phase','total','done'].every(key=>Object.hasOwn(data,key)))return;
      const {phase,total,done}=data;
      if(!Number.isSafeInteger(total)||total<1||!Number.isSafeInteger(done)||done<0||done>total)return;
      if(phase==='start'){
        if(done!==0||batchSize!==0)return;
      }else if(phase!=='end'||batchSize!==total)return;
      const replacing=adminSpeechPending&&speechSequence===adminSpeechSequence;
      reset();
      if(phase==='start')batchSize=total;
      if(!idle())return;
      const songs=total===1?'1 song':total+' songs';
      const text=phase==='start'?'Uploading '+songs+' to VP3.':
        done===total?'VP3 confirmed publication of '+songs+'.':
        'VP3 confirmed '+done+' of '+songs+'. Review the remaining uploads.';
      if(phase==='start'){
        uploadText=text;
        agent('uploading',text);
      }else say(text);
      if(!adminSpeechEnabled)return;
      const previous=adminSpeechSequence;
      let retries=replacing?5:0;
      const speak=()=>{
        if(!idle()||document.hidden||!adminSpeechEnabled||previous!==adminSpeechSequence||$('#agentMessage')?.textContent!==text)return;
        const synth=window.speechSynthesis;
        // Some browsers finish cancelling the start utterance on the following event loop turns.
        if((synth?.speaking||synth?.pending)&&retries>0){retries--;timer=setTimeout(speak,80);return;}
        if(!window.SpeechSynthesisUtterance||synth?.speaking||synth?.pending||synth?.paused||
          !synth?.getVoices?.().some(voice=>voice.localService===true))return;
        const spoken=speakAdminReply(text);
        const current=speechSequence=adminSpeechSequence;
        if(phase==='start')void spoken.then(()=>{
          if(current===adminSpeechSequence&&current===speechSequence&&idle()&&$('#agentMessage')?.textContent===uploadText)
            agent('uploading',uploadText);
        });
      };
      // An instant batch updates the strip twice but speaks only the confirmed outcome.
      if(phase==='start')timer=setTimeout(speak,250);
      else speak();
    });
    window.addEventListener?.('pagehide',reset);
    return reset;
  }
  const stopVp3Announcements=bindVp3PublishAnnouncements();

  async function startApp(){
    if(document.readyState==='loading')await new Promise(resolve=>document.addEventListener('DOMContentLoaded',resolve,{once:true}));
    if(canvas)canvas.innerHTML='<section class="panel" role="status"><h2>Loading Admin workspace…</h2><p>Loading Stonefellow tools and data.</p></section>';
    try{
      bindShell();
      await refreshAdminAuth();
      const directStripe=new URLSearchParams(window.location.search).has('stripe');
      const directCommerce=new URLSearchParams(window.location.search).get('commerce')==='ops';
      const deep=new URLSearchParams(window.location.search),directView=deep.get('view');
      const target=directStripe?'payments':directCommerce?'commerce-ops':
        (directView&&Object.prototype.hasOwnProperty.call(titles,directView)?directView:'dashboard');
      await openView(target,undefined,deep);
      if(target==='brain'&&deep.get('tool')==='activity')$('#adminNotificationsButton').click();
      if(target==='ai'&&deep.get('tool')==='runway')$('#adminProfileDropdown [data-runway-debug]').click();
      void refreshAdminNotificationCount();
      if(directStripe||directCommerce)history.replaceState(null,'',window.location.pathname);
    }catch(e){
      if(canvas){
        canvas.innerHTML='<section class="panel" role="alert"><h2>Admin workspace could not start</h2><p>'+esc(e?.message||'Unexpected startup error')+'</p><button id="retryAdminLoad" type="button" class="secondary">Retry loading</button></section>';
        $('#retryAdminLoad').onclick=()=>{void startApp()};
      }
      console.error('Stonefellow Admin startup error',e);
    }
  }
  let shellBound=false;
  async function refreshAdminNotificationCount(){
    try{
      const r=await api('activity-proof.php'),items=r.events||[],badge=$('#adminNotificationsCount');
      if(!badge)return;
      let seen='';try{seen=localStorage.getItem('stonefellow.admin.activity.seen')||''}catch(_){/* storage optional */}
      const count=items.filter(e=>e.verified===true&&(!seen||Date.parse(e.at||'')>Date.parse(seen))).length;
      badge.hidden=count===0;badge.textContent=count>9?'9+':String(count);
    }catch(_){const badge=$('#adminNotificationsCount');if(badge)badge.hidden=true}
  }
  function bindAdminProfileMenu(navigate=openView){
    const shell=$('#adminProfileShell'),toggle=$('#adminProfileToggle'),menu=$('#adminProfileDropdown');
    const photoButton=$('#adminProfileChangePhoto'),photoInput=$('#adminProfilePhotoInput'),photoStatus=$('#adminProfilePhotoStatus');
    if(!shell||!toggle||!menu)return;
    const close=(restoreFocus=false)=>{
      if(menu.hidden)return;
      menu.hidden=true;toggle.setAttribute('aria-expanded','false');
      if(restoreFocus)toggle.focus();
    };
    toggle.addEventListener('click',()=>{
      const opening=menu.hidden;
      menu.hidden=!opening;
      toggle.setAttribute('aria-expanded',String(opening));
    });
    document.addEventListener('pointerdown',event=>{if(!shell.contains(event.target))close()});
    document.addEventListener('keydown',event=>{if(event.key==='Escape'&&!menu.hidden){event.preventDefault();close(true)}});
    menu.addEventListener('click',event=>{
      const view=event.target.closest('button[data-profile-view]');
      if(view){navigate(view.dataset.profileView);close(true);return}
      if(event.target.closest('a'))close();
    });
    photoButton?.addEventListener('click',()=>photoInput?.click());
    photoInput?.addEventListener('change',async()=>{
      const photo=photoInput.files?.[0];
      photoInput.value='';
      if(!photo)return;
      const message=(value,error=false)=>{
        if(!photoStatus)return;
        photoStatus.hidden=false;photoStatus.textContent=value;photoStatus.classList.toggle('error',error);
      };
      if(!['image/jpeg','image/png','image/webp'].includes(photo.type)||photo.size>2*1024*1024||photo.size<1){
        message('Choose a JPEG, PNG or WebP photo smaller than 2 MB.',true);return;
      }
      photoButton.disabled=true;message('Uploading your profile photo…');
      try{
        const data=new FormData();data.append('photo',photo);
        const result=await uploadApi('profile-photo.php',data);
        const url=String(result.avatar_url||'api/profile-photo.php?v='+Date.now());
        for(const avatar of [$('#adminHeaderAvatar'),$('#adminProfileAvatar')])if(avatar)avatar.src=url;
        message('Profile photo updated.');
      }catch(error){message(error?.message||'Profile photo upload failed.',true)}
      finally{photoButton.disabled=false}
    });
  }
  function bindPrivateBuilderShell(){
    const navigate=(view,tool)=>location.assign('./?'+new URLSearchParams(tool?{view,tool}:{view}));
    bindAdminProfileMenu(navigate);
    void refreshAdminNotificationCount();
    $('#adminNav').addEventListener('click',e=>{
      const button=e.target.closest('button[data-view]');
      if(button)navigate(button.dataset.view);
    });
    $('#adminNotificationsButton').onclick=()=>navigate('brain','activity');
    $('#adminProfileDropdown [data-runway-debug]').onclick=()=>navigate('ai','runway');
    const mobile=matchMedia('(max-width: 760px)');
    const menu=$('#sidebar'),toggle=$('#sidebarToggle'),close=$('#closeBuilderNav'),backdrop=$('#builderNavBackdrop');
    toggle.setAttribute('aria-controls','sidebar');
    function drawer(open,focus=false){
      open=mobile.matches&&open;
      menu.classList.toggle('open',open);
      menu.inert=mobile.matches&&!open;
      $('.workspace').inert=open;
      document.body.classList.toggle('sf-drawer-open',open);
      backdrop.hidden=!open;
      toggle.setAttribute('aria-expanded',String(open));
      if(focus)(open?close:toggle).focus();
    }
    toggle.onclick=()=>drawer(true,true);
    close.onclick=backdrop.onclick=()=>drawer(false,true);
    document.addEventListener('keydown',event=>{
      if(event.key==='Escape'&&!backdrop.hidden)drawer(false,true);
    });
    mobile.addEventListener('change',()=>drawer(false));
    drawer(false);
  }
  function bindShell(){
    if(shellBound)return;shellBound=true;
    bindAdminProfileMenu();
    $('#adminNav').addEventListener('click',e=>{const b=e.target.closest('[data-view]');if(b)openView(b.dataset.view)});
    $('#sidebarToggle').onclick=()=>$('#sidebar').classList.toggle('open');
    $('#adminNotificationsButton').onclick=()=>{
      try{localStorage.setItem('stonefellow.admin.activity.seen',new Date().toISOString())}catch(_){/* storage optional */}
      const count=$('#adminNotificationsCount');if(count){count.hidden=true;count.textContent=''}
      window.SFAdminAgentCanvas?.showBrain?.('activity');
    };
    $('#adminChatPopupToggle').onclick=()=>window.SFAdminAgentCanvas?.togglePopup?.();
    $('#adminChatPopupClose').onclick=()=>window.SFAdminAgentCanvas?.togglePopup?.(false);
    $('#adminChatPopupFull').onclick=()=>openView('agent-chat');
    $('#adminChatPopupNew').onclick=()=>{window.SFAdminAgentCanvas?.newThread?.();$('#adminChatInput')?.focus()};
    $('#adminChatPopupVoice').onclick=toggleAdminSpeech;
    $('#adminFloatingAgent').onclick=()=>{
      if(adminSpeechActive)stopAdminSpeech();
      if(app.view!=='agent-chat'){window.SFAdminAgentCanvas?.togglePopup?.();return;}
      const mic=$('#adminVoiceButton');if(mic&&!mic.disabled)mic.click();else $('#adminChatInput')?.focus();
    };
    document.addEventListener('keydown',e=>{
      if(e.key==='Escape'&&!$('#adminAgentBrainDrawer')&&window.SFAdminAgentCanvas?.isPopupOpen?.())
        window.SFAdminAgentCanvas.togglePopup(false);
    });
    document.addEventListener('runway-open-test',openVideoTest);
    folderInput.addEventListener('change',()=>{const entries=[...folderInput.files].map(f=>({file:f,relativePath:f.webkitRelativePath||f.name,uid:crypto.randomUUID?.()||Math.random().toString(36).slice(2)}));scanEntries(entries,folderInput.files[0]?.webkitRelativePath?.split('/')[0]||'Selected folder');folderInput.value=''});
    updateAdminVoiceControl();bindAgent();
  }
  // Resolve the active route only. A failed list is never a valid empty collection.
  const routeData = {
    dashboard:['state'], catalog:['catalog'], uploads:['templates'], templates:['templates'],
    releases:['releases','catalog'], shows:['shows','catalog'], crm:['crm'], knowledge:['knowledge'],
    users:['users','packages'], 'user-create':['packages'], team:['users'], packages:['packages'],
    ai:['ai-providers'], customer:['customer-lifecycle'], settings:['settings'],
    media:['catalog','templates'], calendar:['releases','catalog','shows'],
    campaigns:['catalog','shows'], press:['releases'], 'image-generation':['catalog','releases']
  };
  const routeFeatures = {
    analytics:['analytics'], calendar:['operating-calendar'], 'vp3-music':['vp3'],
    media:['media','library'], uploads:['media'], releases:['media','streaming'], shows:['media'],
    crm:['inquiries'], automations:['automations'], campaigns:['campaigns','media'],
    partnerships:['partnerships'], products:['products','media'], payments:['stripe-connect'],
    'commerce-ops':['commerce-ops'], fulfillment:['fulfillment'], team:['team'],
    'production-review':['production'], 'canvas-permissions':['canvas-permissions'],
    'canvas-gallery':['canvas'], 'artist-playlists':['canvas-playlists'],
    membership:['membership','media'], ticketing:['ticketing'], ai:['ai'], rights:['rights'],
    'image-generation':['images'], 'song-moderation':['moments'], distribution:['distribution'],
    press:['press','media'], settings:['settings'], 'pwa-splash':['pwa-splash']
  };
  function checkSettings(result) {
    const site=result?.site;
    const flags=['splash_enabled','artist_homepage_enabled','guest_song_previews','fan_community_enabled',
      'lyrics_budget_override','announcement_enabled','maintenance_enabled'];
    const text=['announcement_text','maintenance_message','seo_title','seo_description','social_instagram',
      'social_youtube','social_bandcamp','social_spotify','privacy_text','terms_text'];
    if(!/^[a-f0-9]{64}$/.test(result?.revision||'') ||
       !['classic','agent_canvas','live_streaming'].includes(site?.homepage_template) ||
       !flags.every(key=>typeof site[key]==='boolean') || !text.every(key=>typeof site[key]==='string'))
      throw new Error('Public settings are incomplete. Reload Settings to verify the saved values.');
  }
  function acceptData(key,result) {
    const invalid=()=>{throw new Error('Incomplete response for '+key+'. Please retry.')};
    if(result.ok!==true)invalid();
    switch(key){
      case 'settings':
        checkSettings(result);
        app.site=result.site; app.siteRevision=result.revision; app.php=result.php;
        break;
      case 'state':
        if(!result.stats||typeof result.stats.users!=='number'||typeof result.stats.tracks!=='number')invalid();
        app.dashboard=result;
        break;
      case 'crm':
        if(!result.summary||!['contacts','community_posts','agent_engagements'].every(k=>Array.isArray(result[k])))invalid();
        app.crm=result;
        break;
      case 'knowledge':
        if(!Array.isArray(result.knowledge?.files)||!Array.isArray(result.knowledge?.folders))invalid();
        app.knowledge=result.knowledge;
        break;
      case 'ai-providers':
        if(!result.providers||!result.routing)invalid();
        app.ai=result;
        break;
      case 'customer-lifecycle':
        if(!result.email||!result.billing||!Array.isArray(result.outbox)||!Array.isArray(result.webhooks))invalid();
        app.lifecycle=result;
        break;
      default:
        if(!Array.isArray(result[key]))invalid();
        app[key]=result[key];
    }
  }
  function readData(key, force=false) {
    const prior=reads.get(key);
    if(prior?.pending)return prior.pending;
    if(!force && prior && Date.now()<prior.until)return Promise.resolve();
    const entry={};
    reads.set(key,entry);
    entry.pending=api(key+'.php').then(result=>{
      if(reads.get(key)!==entry)throw new Error('Data changed. Please refresh this view.');
      acceptData(key,result);
      // Share nearby navigation reads. Settings is always revalidated on entry.
      entry.until=Date.now()+(key==='settings'?0:15000);
      entry.pending=null;
    }).catch(error=>{
      if(reads.get(key)===entry)reads.delete(key);
      throw error;
    });
    return entry.pending;
  }
  function invalidateAfterWrite(path, body) {
    const key=path.split('.')[0];
    if(key==='vp3-music' && !['activate_hosting','import','resume'].includes(body?.action))return;
    reads.delete(key);
    reads.delete('state');
    if(['media','media-health','media-catalog','scan-private','vp3-music','agent-song-catalog','agent-actions','releases','catalog'].includes(key))
      reads.delete('catalog');
    if(key==='media')for(const related of ['releases','shows','settings'])reads.delete(related);
    if(key==='agent-actions')reads.delete('knowledge');
    if(key==='packages')reads.delete('users');
  }
  function reloadCore(keys=routeData[app.view]||[]) {
    return Promise.all(keys.map(key=>readData(key)));
  }
  async function prepareView(view) {
    if(!app.user || accessLost)throw new Error('Sign in to Admin before opening this view.');
    const groups=[...(routeFeatures[view]||[])];
    if(view==='settings'&&location.hash==='#vp3-return')groups.push('vp3');
    await Promise.all([window.SFAdminModules.load(...groups),
      ...(routeData[view]||[]).map(key=>readData(key))]);
  }
  function unavailable(label,error,retry) {
    canvas.innerHTML='<section class="panel" role="alert"><h2>'+esc(label)+' unavailable</h2><p>'+
      esc(error?.message||'Check the connection and try again.')+'</p>'+
      '<button id="retryAdminView" type="button" class="secondary">Retry loading</button></section>';
    $('#retryAdminView').onclick=retry;
  }
  const titles={'image-generation':'AI Image Studio','song-moderation':'Comment Moderation','song-moments':'Catalog','vp3-music':'VP3 Music','commerce-ops':'Commerce Operations',payments:'Payments & Stripe',dashboard:'Dashboard',catalog:'Catalog',media:'Media Library',uploads:'Folder Scan & Upload',templates:'Metadata Templates',releases:'Releases',distribution:'Distribution + Publishing',press:'EPK + Press',shows:'Shows + Live',crm:'Fans + CRM',automations:'Segments + Automations',campaigns:'Campaigns',products:'Merch + Products',partnerships:'Partnerships',knowledge:'Knowledge Base',orders:'Orders',fulfillment:'Fulfillment + Care',pod:'POD Handoffs',users:'Manage Users','user-create':'Create User',team:'Team Workspace','production-review':'AI Production Review','canvas-permissions':'Canvas Permissions','canvas-gallery':'Canvas Catalog','artist-playlists':'Artist Playlists',packages:'Monthly Packages',membership:'Membership + VIP',ticketing:'Tickets + VIP',ai:'AI Providers',brain:'Agent Brain','agent-chat':'Admin Agent Chat',customer:'Customer Lifecycle',analytics:'Performance Intelligence',calendar:'Operating Calendar',rights:'Rights + Licensing',operations:'Operations',settings:'Settings','pwa-splash':'PWA & Splash'};
  function openView(view,section){if(view==='agent-chat')window.SFAdminAgentCanvas?.togglePopup?.(false);if(view!=='settings')window.SFStoriesAdmin?.close?.(true);app.view=view;adminApp.classList.toggle('admin-agent-chat-active',view==='agent-chat');viewTitle.textContent=titles[view]||'Admin';$$('#adminNav [data-view]').forEach(b=>{const active=b.dataset.view===view;b.classList.toggle('active',active);if(active)b.setAttribute('aria-current','page');else b.removeAttribute('aria-current');});$('#sidebar').classList.remove('open');return ({'vp3-music':()=>window.SFVP3MusicAdmin?.render?.(section)||say('VP3 Music module is unavailable.'),dashboard:renderDashboard,catalog:renderCatalog,media:()=>window.SFMediaAdmin?.renderMediaLibrary?.()||say('Media module is unavailable.'),uploads:renderUploads,templates:renderTemplates,releases:renderReleases,distribution:()=>window.SFDistributionAdmin?.renderDistribution?.()||say('Distribution module is unavailable.'),press:()=>window.SFPressAdmin?.renderPress?.()||say('Press module is unavailable.'),shows:renderShows,crm:renderCRM,automations:()=>window.SFAutomationsAdmin?.renderAutomations?.()||say('Automation module is unavailable.'),campaigns:()=>window.SFCampaignAdmin?.renderCampaigns?.()||say('Campaign module is unavailable.'),partnerships:()=>window.SFPartnerships?.render?.()||say('Partnerships module unavailable.'),products:()=>window.SFProductsAdmin?.renderProducts?.()||say('Products module is unavailable.'),payments:()=>window.SFStripeConnectAdmin?.render?.()||say('Stripe connection module is unavailable.'),knowledge:renderKnowledge,orders:renderOrders,'commerce-ops':()=>window.SFCommerceOperations?.render?.()||say('Commerce Operations module unavailable.'),fulfillment:()=>window.SFFulfillmentAdmin?.renderFulfillment?.()||say('Fulfillment module is unavailable.'),pod:renderPod,users:renderUsers,'user-create':renderCreateUser,team:()=>window.SFTeamAdmin?.render?.()||say('Team Workspace unavailable.'),'production-review':()=>window.SFProductionReviewAdmin?.render?.()||say('Production Review unavailable.'),'canvas-permissions':()=>window.SFCanvasPermissionsAdmin?.renderInto?.(canvas)||say('Canvas Permissions unavailable.'),'canvas-gallery':()=>window.SFCanvasGalleryAdmin?.renderInto?.(canvas)||say('Canvas Catalog unavailable.'),'artist-playlists':()=>window.SFCanvasPlaylistsAdmin?.renderInto?.(canvas)||say('Artist Playlists unavailable.'),packages:renderPackages,membership:()=>window.SFMembershipAdmin?.renderMembership?.()||say('Membership module is unavailable.'),ticketing:()=>window.SFTicketingAdmin?.renderTicketing?.()||say('Ticketing module is unavailable.'),ai:renderAIProviders,brain:renderAgentBrain,'agent-chat':()=>window.SFAdminAgentCanvas?.render?.().catch(e=>say('Admin Agent unavailable.')),customer:renderCustomerLifecycle,analytics:renderAnalytics,calendar:()=>window.SFOperatingCalendar?.renderCalendar?.()||say('Operating Calendar module is unavailable.'),rights:()=>window.SFRightsAdmin?.renderRights?.()||say('Rights module is unavailable.'),operations:renderOperations,settings:renderSettings,'pwa-splash':()=>window.SFPwaSplashAdmin?.render?.()||say('PWA & Splash module is unavailable.')}[view]||renderDashboard)()}

  function head(kicker,title,copy,actions=''){return `<div class="canvas-head"><div><div class="eyebrow">${esc(kicker)}</div><h1>${esc(title)}</h1><p>${esc(copy)}</p></div>${actions?`<div class="actions">${actions}</div>`:''}</div>`}
  async function openCatalogTrack(id){
    if(app.view!=='catalog'&&!(await openView('catalog')))return false;
    const track=app.catalog.find(item=>String(item.id)===String(id));
    if(!track)return false;
    await renderCatalogEditor(track.id);return true;
  }
  // Old timeline links lead to Catalog. Keep the separate comment queue.
  const openExistingAdminView=openView;
  openView=function(view,section){
    if(view==='song-moments')return openExistingAdminView('catalog');
    if(view!=='song-moderation')return openExistingAdminView(view,section);
    return openSongMoments(view);
  };
  function openSongMoments(view,trackId){
    window.SFStoriesAdmin?.close?.(true);
    app.view=view;viewTitle.textContent='Comment Moderation';
    $$('#adminNav [data-view]').forEach(button=>{
      const active=button.dataset.view===view;
      button.classList.toggle('active',active);
      if(active)button.setAttribute('aria-current','page');
      else button.removeAttribute('aria-current');
    });
    $('#sidebar').classList.remove('open');
    return window.SFSongMomentsAdmin?.open?.('moderation',trackId)||say('Comment moderation unavailable.');
  }
  function openSongTimeline(id){return openCatalogTrack(id);}
  const openExistingImageView=openView;
  openView=function(view,section){
    window.SFCanvasPermissionsAdmin?.destroy?.();
    window.SFCanvasGalleryAdmin?.destroy?.();
    window.SFSongMomentsAdmin?.stopPreview?.();
    if(view!=='image-generation')return openExistingImageView(view,section);
    window.SFStoriesAdmin?.close?.(true);app.view=view;viewTitle.textContent='AI Image Studio';
    $$('#adminNav [data-view]').forEach(b=>{const active=b.dataset.view===view;b.classList.toggle('active',active);if(active)b.setAttribute('aria-current','page');else b.removeAttribute('aria-current');});
    $('#sidebar').classList.remove('open');
    return window.SFImageGenerationAdmin?.open?.()||say('AI Image Studio module unavailable.');
  };
  const displayView=openView;
  openView=async function(view,section,deep){
    if(view!=='vp3-music')stopVp3Announcements();
    if(!app.user || accessLost)return false;
    if(view==='song-moments')view='catalog';
    const ticket=++navigation;
    if(app.view==='vp3-music' && view!=='vp3-music')window.SFVP3MusicAdmin?.leave?.();
    app.view=view;
    $('#sidebar').classList.remove('open');
    const label=titles[view]||'Admin tools';
    viewTitle.textContent=label;
    canvas.innerHTML='<section class="panel" role="status"><h2>Loading '+esc(label)+'…</h2></section>';
    try{
      await prepareView(view);
      if(ticket!==navigation || accessLost)return false;
      await displayView(view,section);
      if(ticket!==navigation || accessLost)return false;
      if(deep){
        if(view==='catalog'&&deep.has('track'))await renderCatalogEditor(deep.get('track'));
        if(view==='releases'&&deep.has('release'))renderReleaseForm(deep.get('release'));
        if(view==='shows'&&deep.has('show'))renderShowForm(deep.get('show'));
        if(view==='products'&&deep.has('product'))await window.SFProductsAdmin?.openProduct?.(deep.get('product'));
        if(view==='media'&&deep.has('asset'))window.SFMediaAdmin?.openAsset?.(Number(deep.get('asset')));
      }
      return true;
    }catch(error){
      if(ticket===navigation&&!accessLost)unavailable(label,error,()=>openView(view,section,deep));
      return false;
    }
  };
  // Artwork actions live in several editors and the Agent. Load their tools on use.
  async function imageTool(method,...args) {
    try{
      await window.SFAdminModules.load('images');
      if(method==='previewByJobId')await Promise.all(['catalog','releases'].map(key=>readData(key)));
      return await window.SFImageGenerationAdmin[method](...args);
    }catch(error){say('Image Studio unavailable. '+error.message)}
  }
  function renderImageSummary(summary) {
    const imagePanel = $('#sfImageStudioDashboard');
    const fmt = n => Number(n).toLocaleString();
    imagePanel.innerHTML='<div class="panel-title"><div><h2>AI Image Studio</h2><p>Generated artwork and visual concept approvals</p></div>'+
      '<button type="button" class="secondary" id="imagegenDashboardOpen">Open Image Studio</button></div>'+
      (summary ? '<div class="imagegen-home-stats"><span><strong>'+fmt(summary.needs_review)+'</strong> images to review</span>'+
        '<span><strong>'+fmt(summary.approved)+'</strong> prompts approved</span><span><strong>'+fmt(summary.ready)+'</strong> images ready</span>'+
        '<span><strong>'+fmt(summary.today_attempts)+' / '+(summary.daily_cap===null?'Unlimited':fmt(summary.daily_cap))+'</strong> your paid requests today (UTC)</span></div>' :
        '<p class="hint">Image summary is temporarily unavailable.</p>');
    $('#imagegenDashboardOpen').onclick=()=>openView('image-generation');
  }
  // Keep existing handoff APIs available before the heavier Image Studio editor loads.
  window.SFImageGenerationAdmin={
    dashboard:renderImageSummary,
    openWithDraft:draft=>imageTool('openWithDraft',draft),
    previewByJobId:id=>imageTool('previewByJobId',id)
  };
  window.STONEFELLOW_ADMIN_CONTEXT={app,api,uploadApi,canvas,renderImageSummary,head,say,esc,slug,money,openView,openCatalogTrack,openSongTimeline,reloadCore,openCatalogPublishReview,openCatalogQuickUpload,bindSongCredits,toggleAdminSpeech,updateAdminVoiceControl};
  function renderDashboard(){
    const d=app.dashboard||{},s=d.stats||{},listening=d.listening||{},notifications=d.notification_analytics||{},search=d.search_analytics||{},library=d.library_analytics||{},crm=d.crm_summary||{},recentNotificationEvents=d.recent_notification_events||[],recentSearchEvents=d.recent_search_events||[],daily=listening.daily||[],topTracks=listening.tracks||[],recentUsers=d.recent_users||[],recentOrders=d.recent_orders||[],recentActivity=d.recent_activity||[],recentListening=d.recent_listening||[],recentBrain=d.recent_brain||[],maxDay=Math.max(1,...daily.map(x=>Number(x.listens||0)));
    canvas.innerHTML=head('STONEFELLOW OPERATIONS','Dashboard','Recent customers, purchases, listening, activity, Agent Brain, catalog health, and launch operations in one place.',`<button class="secondary" id="dashboardRefresh" type="button">Refresh</button>`)+
    `<div class="stats dashboard-primary-stats">
      <div class="stat"><strong>${Number(s.users||0).toLocaleString()}</strong><span>Total users</span></div>
      <div class="stat"><strong>${Number(s.orders||0).toLocaleString()}</strong><span>Total orders</span></div>
      <div class="stat"><strong>${money(s.revenue_30d_cents||0)}</strong><span>Revenue · 30 days</span></div>
      <div class="stat"><strong>${Number(s.purchase_conversion_30d||0)}%</strong><span>Listener → purchase</span></div>
    </div>
    <section class="panel dashboard-panel" id="sfImageStudioDashboard"><div class="panel-title"><h2>AI Image Studio</h2><p>Loading image generation summary…</p></div></section>

    <section class="panel crm-dashboard-panel">
      <div class="panel-title"><h2>Fan CRM</h2><button type="button" class="panel-link" data-view="crm">Open Fans + CRM →</button></div>
      <div class="dashboard-kpi-stack crm-kpi-stack">
        <button class="dashboard-kpi" data-view="crm"><small>CONTACTS</small><strong>${Number(crm.contacts||s.fan_contacts||0).toLocaleString()}</strong><span>fans + leads</span></button>
        <button class="dashboard-kpi" data-view="crm"><small>NEWSLETTER</small><strong>${Number(crm.newsletter||s.newsletter_subscribers||0).toLocaleString()}</strong><span>opted-in subscribers</span></button>
        <button class="dashboard-kpi" data-view="crm"><small>COMMUNITY</small><strong>${Number(crm.community_posts||s.community_posts||0).toLocaleString()}</strong><span>published posts</span></button>
        <button class="dashboard-kpi" data-view="brain"><small>AUTO AGENT</small><strong>${Number(crm.auto_engagements||s.fan_auto_engagements||0).toLocaleString()}</strong><span>governed fan touches</span></button>
      </div>
    </section>

    <section class="panel">
      <div class="panel-title"><h2>Audience pulse</h2><p>Last 30 days</p></div>
      <div class="dashboard-audience-grid">
        <div class="dashboard-kpi-stack">
          <button class="dashboard-kpi" data-view="analytics"><small>LISTENING</small><strong>${Number(listening.starts||0).toLocaleString()}</strong><span>starts · ${Number(listening.listeners||0)} listeners</span></button>
          <button class="dashboard-kpi" data-view="analytics"><small>COMPLETION</small><strong>${Number(listening.completion_rate||0)}%</strong><span>${Number(listening.completes||0)} full listens</span></button>
          <button class="dashboard-kpi" data-view="analytics"><small>SKIP RATE</small><strong>${Number(listening.skip_rate||0)}%</strong><span>${Number(listening.skips||0)} skips</span></button>
          <button class="dashboard-kpi" data-view="analytics"><small>REPEAT</small><strong>${Number(listening.repeat_starts||0).toLocaleString()}</strong><span>repeat starts</span></button>
          <button class="dashboard-kpi" data-view="analytics"><small>FAVORITES</small><strong>${Number(listening.favorites_added||0).toLocaleString()}</strong><span>added · 30 days</span></button>
          <button class="dashboard-kpi" data-view="analytics"><small>CUSTOM MEDIA</small><strong>${Number(listening.conversion?.custom_media_rate||0)}%</strong><span>listener → purchase</span></button>
        </div>
        <div>
          <div class="dashboard-subhead"><strong>Daily listens</strong><button type="button" data-view="analytics">Full analytics →</button></div>
          ${daily.length?`<div class="listen-chart dashboard-listen-chart">${daily.map(x=>`<div class="listen-bar" style="height:${Math.max(4,Math.round(Number(x.listens||0)/maxDay*100))}%"><span>${esc(x.day)} · ${Number(x.listens||0)}</span></div>`).join('')}</div>`:'<div class="empty compact">Listening telemetry will appear here as people play the catalog.</div>'}
        </div>
      </div>
      <div class="dashboard-top-tracks">
        ${topTracks.length?topTracks.slice(0,5).map((t,i)=>`<button type="button" data-view="analytics"><span>${i+1}</span><strong>${esc(t.title)}</strong><small>${Number(t.listens||0)} starts · ${Number(t.repeat_starts||0)} repeat · ${Number(t.completion_rate||0)}% complete · ${Number(t.skip_rate||0)}% skip</small></button>`).join(''):'<div class="empty compact">No top tracks yet.</div>'}
      </div>
    </section>

    <section class="panel dashboard-panel notification-dashboard-panel">
      <div class="panel-title"><h2>Notification re-engagement</h2><button type="button" class="panel-link" data-view="analytics">Full analytics →</button></div>
      <div class="dashboard-kpi-stack notification-kpi-stack">
        <button class="dashboard-kpi" data-view="analytics"><small>DELIVERED</small><strong>${Number(notifications.delivered||0)}</strong><span>last 30 days</span></button>
        <button class="dashboard-kpi" data-view="analytics"><small>CLICK RATE</small><strong>${Number(notifications.click_rate||0)}%</strong><span>${Number(notifications.clicks||0)} clicks</span></button>
        <button class="dashboard-kpi" data-view="analytics"><small>CLICK → LISTEN</small><strong>${Number(notifications.listen_conversion_rate||0)}%</strong><span>${Number(notifications.listen_conversions||0)} conversions</span></button>
        <button class="dashboard-kpi" data-view="analytics"><small>CLICK → PURCHASE</small><strong>${Number(notifications.purchase_conversion_rate||0)}%</strong><span>${Number(notifications.purchase_conversions||0)} conversions</span></button>
      </div>
      ${recentNotificationEvents.length?`<div class="dashboard-timeline notification-event-feed">${recentNotificationEvents.slice(0,6).map(x=>`<div class="dashboard-timeline-row"><span class="timeline-dot"></span><div><strong>${esc(x.title||String(x.kind||'notification').replaceAll('_',' '))}</strong><small>${esc(x.display_name||x.email||'User')} · ${esc(String(x.event_type||'event').replaceAll('_',' '))}</small></div><time>${esc((x.created_at||'').replace('T',' ').slice(0,16))}</time></div>`).join('')}</div>`:''}
    </section>

    <section class="panel dashboard-panel search-dashboard-panel">
      <div class="panel-title"><h2>Catalog discovery</h2><button type="button" class="panel-link" data-view="analytics">Search analytics →</button></div>
      <div class="dashboard-kpi-stack search-kpi-stack">
        <button class="dashboard-kpi" data-view="analytics"><small>SEARCHES</small><strong>${Number(search.searches||0)}</strong><span>last 30 days</span></button>
        <button class="dashboard-kpi" data-view="analytics"><small>RESULT CTR</small><strong>${Number(search.click_through_rate||0)}%</strong><span>${Number(search.clicks||0)} selected results</span></button>
        <button class="dashboard-kpi" data-view="analytics"><small>ZERO RESULTS</small><strong>${Number(search.zero_result_rate||0)}%</strong><span>${Number(search.zero_result_searches||0)} searches</span></button>
        <button class="dashboard-kpi" data-view="analytics"><small>TOP QUERY</small><strong>${esc(search.top_queries?.[0]?.query||'—')}</strong><span>${Number(search.top_queries?.[0]?.searches||0)} searches</span></button>
      </div>
      ${recentSearchEvents.length?`<div class="dashboard-timeline search-event-feed">${recentSearchEvents.slice(0,6).map(x=>`<div class="dashboard-timeline-row"><span class="timeline-dot search"></span><div><strong>${esc(x.query_text||x.result_id||'Catalog discovery')}</strong><small>${esc(x.display_name||x.email||'Guest')} · ${esc(String(x.event_type||'search').replaceAll('_',' '))}${x.event_type==='search'?' · '+Number(x.result_count||0)+' results':''}</small></div><time>${esc((x.created_at||'').replace('T',' ').slice(0,16))}</time></div>`).join('')}</div>`:''}
    </section>

    <section class="panel dashboard-panel library-dashboard-panel">
      <div class="panel-title"><h2>Customer libraries</h2><button type="button" class="panel-link" data-view="analytics">Library analytics →</button></div>
      <div class="dashboard-kpi-stack library-kpi-stack">
        <button class="dashboard-kpi" data-view="analytics"><small>LIBRARY USERS</small><strong>${Number(library.users_with_library||0)}</strong><span>customers saving content</span></button>
        <button class="dashboard-kpi" data-view="analytics"><small>SAVED ITEMS</small><strong>${Number(library.favorites||0)+Number(library.playlists||0)+Number(library.builds||0)+Number(library.purchases||0)}</strong><span>favorites + playlists + builds + owned</span></button>
        <button class="dashboard-kpi" data-view="analytics"><small>COLLECTIONS</small><strong>${Number(library.collections||0)}</strong><span>${Number(library.collection_items||0)} collected items</span></button>
        <button class="dashboard-kpi" data-view="analytics"><small>TOP SAVED</small><strong>${esc(library.top_tracks?.[0]?.title||'—')}</strong><span>${Number(library.top_tracks?.[0]?.saves||0)} saves</span></button>
      </div>
    </section>

    <div class="dashboard-two-col">
      <section class="panel dashboard-panel">
        <div class="panel-title"><h2>Most recent users</h2><button type="button" class="panel-link" data-view="users">All users →</button></div>
        ${recentUsers.length?`<div class="dashboard-feed">${recentUsers.map(u=>`<button type="button" class="dashboard-feed-row" data-dashboard-user="${u.id}"><span class="feed-avatar">${esc((u.display_name||u.email||'?').slice(0,1).toUpperCase())}</span><span class="feed-main"><strong>${esc(u.display_name||u.email)}</strong><small>${esc(u.email)} · ${u.email_verified_at?'verified':'unverified'}</small></span><span class="feed-time">${esc((u.created_at||'').replace('T',' ').slice(0,16))}</span></button>`).join('')}</div>`:'<div class="empty compact">No customer accounts yet.</div>'}
      </section>

      <section class="panel dashboard-panel">
        <div class="panel-title"><h2>Most recent purchases</h2><button type="button" class="panel-link" data-view="orders">All orders →</button></div>
        ${recentOrders.length?`<div class="dashboard-feed">${recentOrders.map(o=>`<button type="button" class="dashboard-feed-row" data-view="orders"><span class="feed-order">$</span><span class="feed-main"><strong>${esc(o.customer_name||o.customer_email||o.id)}</strong><small>${esc(o.id)} · ${esc(o.status||'new')} · ${esc(o.payment_status||o.payment_method||'')}</small></span><span class="feed-amount">${money(o.total_cents)}</span></button>`).join('')}</div>`:'<div class="empty compact">No purchases yet.</div>'}
      </section>
    </div>

    <div class="dashboard-two-col">
      <section class="panel dashboard-panel">
        <div class="panel-title"><h2>Recent activity</h2><button type="button" class="panel-link" data-view="analytics">User history →</button></div>
        ${recentActivity.length?`<div class="dashboard-timeline">${recentActivity.map(a=>`<div class="dashboard-timeline-row"><span class="timeline-dot"></span><div><strong>${esc(a.title)}</strong><small>${esc(a.display_name||a.email||'User')} · ${esc(a.event_type||'activity')}</small></div><time>${esc((a.created_at||'').replace('T',' ').slice(0,16))}</time></div>`).join('')}</div>`:'<div class="empty compact">User history will appear here.</div>'}
      </section>

      <section class="panel dashboard-panel">
        <div class="panel-title"><h2>Recent listening</h2><button type="button" class="panel-link" data-view="analytics">Listening dashboard →</button></div>
        ${recentListening.length?`<div class="dashboard-timeline">${recentListening.map(x=>`<div class="dashboard-timeline-row"><span class="timeline-dot listen"></span><div><strong>${esc(x.track_title||x.track_id)}</strong><small>${esc(x.display_name||x.email||'Guest')} · ${esc(x.event_type==='complete'?'completed':x.event_type==='skip'?'skipped':'started')}${x.track_release?' · '+esc(x.track_release):''}</small></div><time>${esc((x.created_at||'').replace('T',' ').slice(0,16))}</time></div>`).join('')}</div>`:'<div class="empty compact">No listening events yet.</div>'}
      </section>
    </div>

    <section class="panel">
      <div class="panel-title"><h2>Latest Agent Brain activity</h2><button type="button" class="panel-link" data-view="brain">Open Agent Brain →</button></div>
      ${recentBrain.length?`<div class="dashboard-brain-grid">${recentBrain.slice(0,8).map(b=>`<button type="button" class="dashboard-brain-card" data-view="brain"><small>${esc(b.phase||'decision')} · ${esc(b.provider_status||'')}</small><strong>${esc(b.route||b.action||'Agent decision')}</strong><p>${esc(b.request_excerpt||b.response_excerpt||'')}</p><span>${esc(b.display_name||b.email||'User')} · ${Number(b.input_tokens||0)+Number(b.output_tokens||0)} tokens</span></button>`).join('')}</div>`:'<div class="empty compact">No Agent Brain entries yet.</div>'}
    </section>

    <section class="panel">
      <div class="panel-title"><h2>Needs attention</h2><p>Catalog + operational shortcuts</p></div>
      <div class="quick-grid">
        <button class="quick-card" data-action="missing-isrc"><small>METADATA</small><strong>${s.missing_isrc||0} missing ISRC</strong><span>Open affected recordings</span></button>
        <button class="quick-card" data-action="missing-writer"><small>CREDITS</small><strong>${s.missing_writer||0} missing writer data</strong><span>Review composition credits</span></button>
        <button class="quick-card" data-view="uploads"><small>INGEST</small><strong>Scan music folder</strong><span>Bulk import MP3 / WAV</span></button>
        <button class="quick-card" data-view="releases"><small>PUBLISH</small><strong>${s.release_records||0} releases</strong><span>Build and publish releases</span></button>
        <button class="quick-card" data-view="knowledge"><small>AGENT KNOWLEDGE</small><strong>${s.knowledge_files||0} files</strong><span>${s.knowledge_folders||0} knowledge folders</span></button>
        <button class="quick-card" data-view="operations"><small>OPERATIONS</small><strong>Health + audit</strong><span>Providers, errors, publishing readiness</span></button>
      </div>
    </section>

    <div class="dashboard-two-col">
      <section class="panel dashboard-panel"><div class="panel-title"><h2>Recent imports</h2><p>${(d.recent_imports||[]).length} shown</p></div>${renderRecentImports()}</section>
      <section class="panel dashboard-panel"><div class="panel-title"><h2>Store status</h2><p>Commerce operations</p></div><div class="notice">Mode: <strong>${esc(d.store?.mode||'unknown')}</strong><br>Payment: <strong>${esc(d.store?.payment_provider||'unknown')}</strong><br>POD: <strong>${esc(d.store?.pod_provider||'unknown')}</strong></div></section>
    </div>`;
    bindViewLinks();
    window.SFImageGenerationAdmin?.dashboard?.(d.image_summary);
    $('#dashboardRefresh').onclick=()=>{reads.delete('state');return openView('dashboard')};
    const isrc=$('[data-action="missing-isrc"]',canvas),writer=$('[data-action="missing-writer"]',canvas);
    if(isrc)isrc.onclick=()=>{app.missingOnly='isrc';openView('catalog')};
    if(writer)writer.onclick=()=>{app.missingOnly='writer';openView('catalog')};
    $$('[data-dashboard-user]',canvas).forEach(b=>b.onclick=()=>{app.view='analytics';viewTitle.textContent=titles.analytics;$$('#adminNav [data-view]').forEach(x=>x.classList.toggle('active',x.dataset.view==='analytics'));renderAnalytics(Number(b.dataset.dashboardUser))});
  }
  function renderRecentImports(){const rows=app.dashboard?.recent_imports||[];if(!rows.length)return '<div class="empty">No completed folder imports yet.</div>';return `<table class="data-table"><thead><tr><th>Batch</th><th>Template</th><th>Release</th><th>Tracks</th><th>Completed</th></tr></thead><tbody>${rows.map(r=>`<tr><td class="mono">${esc(r.batch_id)}</td><td>${esc(r.template?.name||'')}</td><td>${esc(r.release||'')}</td><td>${r.imported?.length||0}</td><td>${esc((r.completed_at||'').replace('T',' ').slice(0,19))}</td></tr>`).join('')}</tbody></table>`}
  function bindViewLinks(r=canvas){$$('[data-view]',r).forEach(b=>b.onclick=()=>openView(b.dataset.view))}

  function renderTemplates(){canvas.innerHTML=head('REUSABLE RIGHTS + PRODUCTION DATA','Metadata Templates','Create a reusable metadata profile, then apply it in a song editor or to an entire scanned folder. Track-specific values such as ISRC remain overridable.',`<button class="primary" id="newTemplate" type="button">New template</button>`)+`<div class="notice">A full ISRC is unique to each recording, so reusable templates store the ISRC policy/prefix information rather than copying one ISRC to every upload.</div><section class="panel"><div class="template-grid" id="templateGrid">${app.templates.length?app.templates.map(templateCard).join(''):'<div class="empty">No templates yet. Create your first songwriting / production template.</div>'}</div></section>`;$('#newTemplate').onclick=()=>renderTemplateForm();$$('[data-template-id]',canvas).forEach(b=>b.onclick=()=>renderTemplateForm(b.dataset.templateId))}
  function templateCard(t){const d=t.defaults||{};return `<button type="button" class="template-card" data-template-id="${esc(t.id)}"><small>VERSION ${Number(t.version)||1}</small><strong>${esc(t.name)}</strong><p>${esc(t.description||'No description')}</p><span>${esc(d.words_by||d.music_by||'Writer not set')} · ${esc(d.pro_affiliation||'PRO not set')}</span></button>`}
  function blankTemplate(){return {id:'',name:'',description:'',defaults:{artist_display:'Stonefellow',artist_legal:'',words_by:'',music_by:'',performing_artist:'Stonefellow',pro_affiliation:'',ipi_cae:'',publisher:'',publisher_pro:'',publisher_ipi:'',composition_copyright:'',master_copyright:'',rights_notes:'',producer:'',co_producer:'',executive_producer:'',recording_engineer:'',mixing_engineer:'',mastering_engineer:'',studio:'',recording_location:'',release_year:new Date().getFullYear(),release_date:'',label:'',catalog_number:'',genre:'',subgenre:'',language:'English',isrc_policy:'per_track_optional',isrc_country:'US',isrc_registrant:'',isrc_year:String(new Date().getFullYear()).slice(-2),album_cover:'',back_cover:'',label_art_a:'',label_art_b:'',social_square:'',social_story:'',artwork_behavior:'inherit',price:2,pod_eligible:true,explicit:false,co_writers:[],performers:[]}}}
  function f(label,key,value='',cls=''){return `<label class="field ${cls}">${esc(label)}<input data-d="${esc(key)}" value="${esc(value)}"></label>`}
  function artField(label,key,value=''){return `<div class="art-field"><label class="field">${esc(label)}<input data-d="${esc(key)}" value="${esc(value||'')}" readonly placeholder="No artwork selected"></label><div class="art-actions"><button type="button" class="secondary art-upload" data-art-key="${esc(key)}">Upload</button>${value?`<img src="../${esc(value)}" alt="${esc(label)} preview">`:''}</div></div>`}
  async function uploadArtwork(key,file,scope=document){const fd=new FormData();fd.append('file',file,file.name);const j=await uploadApi('artwork.php',fd);const input=scope.querySelector(`[data-d="${key}"]`)||scope.querySelector(`[data-art-path="${key}"]`);if(input)input.value=j.path;return j.path}
  function bindArtworkButtons(scope=document){$$('.art-upload',scope).forEach(b=>b.onclick=()=>{const inp=document.createElement('input');inp.type='file';inp.accept='image/jpeg,image/png,image/webp';inp.onchange=async()=>{if(!inp.files?.[0])return;try{b.disabled=true;b.textContent='Uploading…';const path=await uploadArtwork(b.dataset.artKey,inp.files[0],scope);b.textContent='Replace';let img=b.parentElement.querySelector('img');if(!img){img=document.createElement('img');b.parentElement.appendChild(img)}img.src='../'+path;say('Artwork uploaded. Save this record to keep the assignment.')}catch(e){alert(e.message)}finally{b.disabled=false;if(b.textContent==='Uploading…')b.textContent='Upload'}};inp.click()})}
  function renderTemplateForm(id=''){const t=id?app.templates.find(x=>x.id===id):blankTemplate(),d=t?.defaults||blankTemplate().defaults;canvas.innerHTML=`<div class="breadcrumbs"><button type="button" id="backTemplates">Metadata Templates</button> / ${id?'Edit':'New'}</div>${head('METADATA TEMPLATE',id?'Edit template':'Create template','Defaults flow into every imported recording and can be overridden per track.')}
<form id="templateForm"><div class="form-grid"><label class="field span2">Template name<input id="templateName" value="${esc(t?.name||'')}" required></label><label class="field">Template id<input id="templateId" value="${esc(t?.id||'')}" placeholder="auto from name" ${id?'readonly':''}></label><label class="field span3">Description<textarea id="templateDescription">${esc(t?.description||'')}</textarea></label></div>
<section class="form-section"><h3>Artist + songwriting</h3><div class="form-grid">${f('Artist display','artist_display',d.artist_display)}${f('Artist legal name','artist_legal',d.artist_legal)}${f('Performing artist','performing_artist',d.performing_artist)}${f('Words by','words_by',d.words_by)}${f('Music by','music_by',d.music_by)}<label class="field">PRO affiliation<select data-d="pro_affiliation"><option value="">—</option>${['BMI','ASCAP','SESAC','SOCAN','PRS','Other'].map(x=>`<option ${d.pro_affiliation===x?'selected':''}>${x}</option>`).join('')}</select></label>${f('IPI / CAE','ipi_cae',d.ipi_cae)}${f('Publisher','publisher',d.publisher)}${f('Publisher PRO','publisher_pro',d.publisher_pro)}${f('Publisher IPI','publisher_ipi',d.publisher_ipi)}${f('© Composition copyright','composition_copyright',d.composition_copyright)}${f('℗ Master copyright','master_copyright',d.master_copyright)}<label class="field span3">Rights notes<textarea data-d="rights_notes">${esc(d.rights_notes||'')}</textarea></label></div></section>
<section class="form-section"><div class="panel-title"><h3>Co-writers</h3><button type="button" class="secondary" id="addCowriter">Add co-writer</button></div><div class="repeater" id="cowriterRows"></div></section>
<section class="form-section"><h3>Production</h3><div class="form-grid">${f('Producer','producer',d.producer)}${f('Co-producer','co_producer',d.co_producer)}${f('Executive producer','executive_producer',d.executive_producer)}${f('Recording engineer','recording_engineer',d.recording_engineer)}${f('Mixing engineer','mixing_engineer',d.mixing_engineer)}${f('Mastering engineer','mastering_engineer',d.mastering_engineer)}${f('Studio','studio',d.studio)}${f('Recording location','recording_location',d.recording_location)}</div></section>
<section class="form-section"><div class="panel-title"><h3>Performers</h3><button type="button" class="secondary" id="addPerformer">Add performer</button></div><div class="repeater" id="performerRows"></div></section>
<section class="form-section"><h3>Release defaults</h3><div class="form-grid">${f('Release year','release_year',d.release_year)}${f('Release date','release_date',d.release_date)}${f('Label','label',d.label)}${f('Catalog number','catalog_number',d.catalog_number)}${f('Genre','genre',d.genre)}${f('Subgenre','subgenre',d.subgenre)}${f('Language','language',d.language)}${f('Default digital price','price',d.price)}<label class="check-field"><input type="checkbox" data-check="pod_eligible" ${d.pod_eligible!==false?'checked':''}> Eligible for custom vinyl/cassette</label><label class="check-field"><input type="checkbox" data-check="explicit" ${d.explicit?'checked':''}> Explicit content</label></div></section>
<section class="form-section"><h3>Artwork defaults</h3><p class="hint">Album/release art is part of the metadata template. New uploads can inherit these image defaults, while an individual release can override them later.</p><div class="form-grid"><label class="field">Artwork behavior<select data-d="artwork_behavior"><option value="inherit" ${d.artwork_behavior!=='required'&&d.artwork_behavior!=='none'?'selected':''}>Inherit template art</option><option value="required" ${d.artwork_behavior==='required'?'selected':''}>Require cover before publish</option><option value="none" ${d.artwork_behavior==='none'?'selected':''}>No default art</option></select></label>${artField('Album cover','album_cover',d.album_cover)}${artField('Back cover','back_cover',d.back_cover)}${artField('Label art — Side A','label_art_a',d.label_art_a)}${artField('Label art — Side B','label_art_b',d.label_art_b)}${artField('Social square','social_square',d.social_square)}${artField('Social story','social_story',d.social_story)}</div></section>
<section class="form-section"><h3>ISRC handling</h3><p class="hint">ISRC is unique per recording. Choose whether imports may leave it blank or must supply a track-specific code. Prefix pieces are reference fields for your registrant account; v0.4 does not invent designation codes.</p><div class="form-grid"><label class="field">Policy<select data-d="isrc_policy"><option value="per_track_optional" ${d.isrc_policy!=='required_on_import'?'selected':''}>Per-track / optional</option><option value="required_on_import" ${d.isrc_policy==='required_on_import'?'selected':''}>Required on import</option></select></label>${f('Country code','isrc_country',d.isrc_country)}${f('Registrant code','isrc_registrant',d.isrc_registrant)}${f('Reference year (2 digits)','isrc_year',d.isrc_year)}</div></section>
<div class="actions" style="margin-top:26px"><button class="primary" type="submit">Save template</button>${id?'<button class="danger" type="button" id="deleteTemplate">Delete</button>':''}</div><p id="templateError" class="form-error"></p></form>`;
    $('#backTemplates').onclick=renderTemplates;$('#addCowriter').onclick=()=>addCowriterRow();$('#addPerformer').onclick=()=>addPerformerRow();(d.co_writers||[]).forEach(addCowriterRow);(d.performers||[]).forEach(addPerformerRow);if(!(d.co_writers||[]).length)addCowriterRow();if(!(d.performers||[]).length)addPerformerRow();$('#templateForm').onsubmit=saveTemplate;bindArtworkButtons($('#templateForm'));if(id)$('#deleteTemplate').onclick=()=>deleteTemplate(id)}
  function addCowriterRow(v={}){const r=document.createElement('div');r.className='repeater-row cowriter-row';r.innerHTML=`<input placeholder="Name" data-k="name" value="${esc(v.name||'')}"><input placeholder="Role" data-k="role" value="${esc(v.role||'')}"><input placeholder="Split %" data-k="split_percent" type="number" min="0" max="100" step=".01" value="${esc(v.split_percent??'')}"><input placeholder="PRO" data-k="pro" value="${esc(v.pro||'')}"><input placeholder="IPI" data-k="ipi" value="${esc(v.ipi||'')}"><button type="button" class="remove-row">×</button>`;$('.remove-row',r).onclick=()=>r.remove();$('#cowriterRows').appendChild(r)}
  function addPerformerRow(v={}){const r=document.createElement('div');r.className='repeater-row performer performer-row';r.innerHTML=`<input placeholder="Name" data-k="name" value="${esc(v.name||'')}"><input placeholder="Instrument" data-k="instrument" value="${esc(v.instrument||'')}"><input placeholder="Role" data-k="role" value="${esc(v.role||'')}"><button type="button" class="remove-row">×</button>`;$('.remove-row',r).onclick=()=>r.remove();$('#performerRows').appendChild(r)}
  async function saveTemplate(e){e.preventDefault();const err=$('#templateError');err.textContent='';const defaults={};$$('[data-d]',e.currentTarget).forEach(el=>defaults[el.dataset.d]=el.value);$$('[data-check]',e.currentTarget).forEach(el=>defaults[el.dataset.check]=el.checked);defaults.co_writers=$$('.cowriter-row').map(row=>Object.fromEntries($$('[data-k]',row).map(i=>[i.dataset.k,i.value]))).filter(x=>x.name.trim());defaults.performers=$$('.performer-row').map(row=>Object.fromEntries($$('[data-k]',row).map(i=>[i.dataset.k,i.value]))).filter(x=>x.name.trim());try{const j=await api('templates.php',{action:'save',template:{id:$('#templateId').value.trim(),name:$('#templateName').value.trim(),description:$('#templateDescription').value.trim(),defaults}});await reloadCore();say('Saved metadata template “'+j.template.name+'” version '+j.template.version+'.');renderTemplates()}catch(x){err.textContent=x.message}}
  async function deleteTemplate(id){if(!confirm('Delete this metadata template? Existing catalog records keep their copied metadata.'))return;await api('templates.php',{action:'delete',id});await reloadCore();say('Template deleted.');renderTemplates()}

  function renderCatalog(){
    const actions='<button class="primary" id="catalogQuickUpload" type="button">Upload Song</button><button class="secondary" data-view="uploads" type="button">Import music</button><button class="secondary" data-view="vp3-music" type="button">Import Music from VP3</button><button class="secondary" type="button" id="catalogVP3Publish">Publish to VP3</button>';
    canvas.innerHTML=head('MASTER CATALOG','Catalog','Every recording and its authoritative Stonefellow metadata.',actions)+
      `<div id="catalogPublishResult" role="status" aria-live="polite" hidden></div><div id="catalogLifecycleNotice" class="notice" role="status" ${app.catalogNotice?'':'hidden'}>${esc(app.catalogNotice)}</div><div class="toolbar"><input id="catalogSearch" type="search" placeholder="Search title, filename, release, ISRC…" value="${esc(app.catalogFilter)}"></div><section class="panel catalog-private-panel"><div class="panel-title"><div><h2>Private Catalog drafts</h2><p>These songs are private in Media Library. Use Add to Catalog there to make a song public, or plan a single here.</p></div><button type="button" class="secondary" id="catalogDraftRefresh">Refresh drafts</button></div><div id="catalogDraftList" role="status">Loading saved songs…</div></section><div class="toolbar"><button class="secondary" id="missingToggle" type="button">${app.missingOnly?'Show all':'Show metadata gaps'}</button><button class="secondary" id="catalogTrashToggle" type="button" aria-pressed="${app.catalogTrashView}">${app.catalogTrashView?'Back to songs':'Trash'}</button></div><div id="catalogTable"></div>`;
    bindViewLinks();
    $('#catalogQuickUpload').onclick=openCatalogQuickUpload;
    $('#catalogVP3Publish').onclick=()=>openView('vp3-music','publish');
    $('#catalogSearch').oninput=e=>{app.catalogFilter=e.target.value;renderPrivateCatalogRows();renderCatalogRows()};
    $('#catalogDraftRefresh').onclick=()=>loadCatalogDrafts();
    $('#missingToggle').onclick=()=>{app.missingOnly=app.missingOnly?'':'all';renderCatalog()};
    $('#catalogTrashToggle').onclick=()=>{app.catalogTrashView=!app.catalogTrashView;app.missingOnly='';renderCatalog()};
    renderCatalogRows();
    void loadCatalogDrafts();
  }
  // Explicitly fill blank credits only. Never replace a template credit or a manual edit.
  function bindSongCredits(toggle,artist,credits){
    const copied=new Map();
    const sync=()=>{
      for(const input of credits){
        if(copied.has(input)&&input.value!==copied.get(input))copied.delete(input);
        if(!toggle.checked){
          if(copied.has(input))input.value='';
          copied.delete(input);
        }else if(!input.value.trim()||copied.has(input)){
          input.value=artist.value.trim();copied.set(input,input.value);
        }
      }
    };
    toggle.onchange=sync;artist.oninput=sync;
    return ()=>{toggle.checked=false;copied.clear()};
  }
  function songUploadWarning(file){
    const limit=Number(adminApp.dataset.uploadLimit ?? app.dashboard?.php?.upload_max_bytes);
    if(!file||!(limit>0)||file.size<=limit)return '';
    const size=n=>n>=1048576?Number((n/1048576).toFixed(2))+' MB':Math.ceil(n/1024)+' KB';
    return file.name+' ('+size(file.size)+') exceeds the server upload limit of '+size(limit)+
      '. Choose a smaller file or check Settings → Upload Limits.';
  }
  async function openCatalogQuickUpload(){
    const ticket=navigation;
    try{await Promise.all([window.SFAdminModules.load('media'),readData('templates')])}
    catch(error){if(ticket===navigation)say('Song upload unavailable. '+error.message);return}
    if(ticket!==navigation)return;
    document.querySelector('#catalogQuickOverlay')?.remove();
    const previous=document.activeElement;
    const templates=app.templates||[];
    const options=templates.map(t=>'<option value="'+esc(t.id)+'">'+esc(t.name)+'</option>').join('');
    const overlay=document.createElement('div');overlay.id='catalogQuickOverlay';overlay.className='catalog-publish-backdrop';
    overlay.innerHTML='<section class="catalog-publish-dialog" role="dialog" aria-modal="true" aria-labelledby="catalogQuickTitle">'+
      '<div class="catalog-publish-header"><div><small>MEDIA LIBRARY</small><h2 id="catalogQuickTitle">Upload a song</h2></div><button type="button" class="secondary" data-quick-close aria-label="Close">×</button></div>'+
      '<p>This upload stays private. Choose <strong>Add to Catalog</strong> in Media Library when you want everyone to hear it.</p>'+
      '<form id="catalogQuickForm"><label class="field catalog-publish-copy">Song file · MP3 or WAV<input type="file" name="audio" accept=".mp3,.wav,audio/mpeg,audio/wav" required></label>'+
      '<div class="catalog-publish-fields"><label class="field">Song title<input name="title" maxlength="180" required></label>'+
      '<label class="field">Metadata template<select name="template_id">'+options+'<option value="">No template</option></select></label>'+
      '<label class="field">Artist<input name="artist_display" maxlength="180" value="Stonefellow" required></label>'+
      '<label class="field">Release / album<input name="release" maxlength="180" value="Unreleased"></label>'+
      '<label class="field">ISRC (optional)<input name="isrc" maxlength="16"></label></div>'+
      '<details class="library-credits"><summary>Songwriting and ownership credits (optional at upload)</summary>'+
      '<label class="check-field catalog-quick-credit-toggle"><input type="checkbox" id="catalogQuickSameCredits"> Use the artist name for missing credits and rights holders if accurate</label>'+
      '<div class="catalog-publish-fields"><label class="field">Words by<input name="words_by" maxlength="180"></label>'+
      '<label class="field">Music by<input name="music_by" maxlength="180"></label>'+
      '<label class="field">Master recording owner<input name="master_owner" maxlength="180"></label>'+
      '<label class="field">Composition rights owner<input name="composition_owner" maxlength="180"></label></div></details>'+
      '<details class="library-credits"><summary>Store options (optional)</summary><p>These choices are reviewed when you add the song to Catalog.</p>'+
      '<label class="field">Digital download price ($)<input type="number" name="digital_price" min="0" max="1000" step="0.01" value="2.00" required></label>'+
      '<label class="check-field"><input type="checkbox" name="digital_purchase_enabled"> Offer digital downloads</label>'+
      '<label class="check-field"><input type="checkbox" name="pod_eligible"> Available for vinyl printing</label></details>'+
      '<p class="form-error" id="catalogQuickError" role="alert" aria-live="assertive"></p>'+
      '<p class="status-line" id="catalogQuickStatus" role="status" aria-live="polite"></p>'+
      '<div class="actions catalog-publish-actions"><button type="button" class="secondary" data-quick-close>Cancel</button><button class="primary" type="submit" id="catalogQuickSubmit">Upload to Media Library</button></div></form></section>';
    document.body.appendChild(overlay);
    const close=()=>{overlay.remove();previous?.isConnected&&previous.focus?.()};
    $$('[data-quick-close]',overlay).forEach(b=>b.onclick=close);
    overlay.onclick=e=>{if(e.target===overlay)close()};
    overlay.onkeydown=e=>{if(e.key==='Escape'){e.preventDefault();close()}};
    const form=$('#catalogQuickForm',overlay);
    const resetCredits=bindSongCredits($('#catalogQuickSameCredits',form),form.elements.artist_display,
      ['words_by','music_by','master_owner','composition_owner'].map(name=>form.elements[name]));
    const fillTemplate=()=>{
      const defaults=templates.find(t=>t.id===form.elements.template_id.value)?.defaults||{};
      form.elements.artist_display.value=defaults.performing_artist||defaults.artist_display||'Stonefellow';
      form.elements.words_by.value=defaults.words_by||'';
      form.elements.music_by.value=defaults.music_by||'';
      form.elements.master_owner.value=defaults.master_copyright||defaults.artist_legal||'';
      form.elements.composition_owner.value=defaults.composition_copyright||defaults.artist_legal||'';
      form.elements.digital_price.value=Number(defaults.price??2).toFixed(2);
      resetCredits();
    };
    form.elements.template_id.onchange=fillTemplate;
    fillTemplate();
    let suggestedTitle='';
    form.elements.audio.onchange=()=>{const file=form.elements.audio.files?.[0];
      $('#catalogQuickError',form).textContent=songUploadWarning(file);
      if(file&&(!form.elements.title.value.trim()||form.elements.title.value===suggestedTitle)){
        suggestedTitle=file.name.replace(/\.(mp3|wav)$/i,'').replace(/[_-]+/g,' ').trim();
        form.elements.title.value=suggestedTitle;
      }
    };
    form.onsubmit=async e=>{
      e.preventDefault();const errors=$('#catalogQuickError',form),status=$('#catalogQuickStatus',form),button=$('#catalogQuickSubmit',form);
      errors.textContent='';const audio=form.elements.audio.files?.[0];if(!audio)return;
      const warning=songUploadWarning(audio);
      if(warning){errors.textContent=warning;return}
      if(!/\.(mp3|wav)$/i.test(audio.name)){errors.textContent='Upload an MP3 or WAV song.';return}
      if(button.disabled)return;
      const values=Object.fromEntries(['title','release','artist_display','words_by','music_by','master_owner','composition_owner','isrc','template_id','digital_price']
        .map(name=>[name,String(form.elements[name].value||'').trim()]));
      values.pod_eligible=form.elements.pod_eligible.checked;
      values.digital_purchase_enabled=form.elements.digital_purchase_enabled.checked;
      if(!values.title||!values.artist_display){errors.textContent='Enter the song title and artist.';return}
      const isrc=values.isrc.toUpperCase().replace(/[^A-Z0-9]/g,'');
      if(values.isrc&&!/^[A-Z]{2}[A-Z0-9]{3}[0-9]{7}$/.test(isrc)){errors.textContent='Enter a valid ISRC or leave it blank.';return}
      button.disabled=true;
      let assetId=0;
      try{
        status.textContent='Uploading to Media Library…';
        const fd=new FormData();fd.append('file',audio,audio.name);
        const uploaded=await uploadApi('media-upload.php',fd);
        assetId=Number(uploaded.asset?.id);
        if(!assetId||uploaded.asset.category!=='audio')throw new Error('The upload did not return a verified recording.');
        const key=Array.from(crypto.getRandomValues(new Uint8Array(16)),v=>v.toString(16).padStart(2,'0')).join('');
        const result=await api('media-catalog.php',{action:'intake_asset',simple_upload:true,asset_id:assetId,request_key:key,...values});
        if(!['not_published','existing'].includes(result.publication))throw new Error('Check this recording in Media Library.');
        if(!button.isConnected)return;
        close();
        await window.SFMediaAdmin.showUploadedSong(assetId,result.publication==='existing'?'This recording is already in Media Library. No duplicate was added.':'Saved privately. Choose Add to Catalog to make this song public.');
      }catch(error){
        errors.textContent=error.message||'Could not finish the upload.';
        status.textContent=assetId?'The file is in Media Library. The song details were not saved.':'';
      }finally{button.disabled=false}
    };
    form.elements.audio.focus();
  }
  function metadataGaps(t){const m=t.metadata||{};const gaps=[];if(!m.isrc)gaps.push('ISRC');if(!m.words_by&&!m.music_by)gaps.push('writer');if(!m.pro_affiliation)gaps.push('PRO');return gaps}
  async function loadCatalogDrafts(){
    const host=$('#catalogDraftList');if(!host)return;
    try{const result=await api('media-catalog.php');app.catalogDrafts=result.drafts||[];
      if(host.isConnected&&app.view==='catalog'){
        renderPrivateCatalogRows();
        const id=new URLSearchParams(location.search).get('draft');
        if(id){const row=$$('[data-draft-id]',host).find(x=>x.dataset.draftId===id);
          row?.scrollIntoView?.({block:'center'});}
      }
    }catch(error){if(host.isConnected)host.textContent='Private Catalog drafts could not load: '+error.message}
  }
  function renderPrivateCatalogRows(){
    const host=$('#catalogDraftList');if(!host)return;
    const q=app.catalogFilter.toLowerCase().trim();
    const drafts=(app.catalogDrafts||[]).filter(d=>!q||[d.title,d.filename,d.review?.release,d.review?.isrc].some(v=>String(v||'').toLowerCase().includes(q)));
    host.innerHTML=drafts.length?'<div class="catalog-draft-list">'+drafts.map(d=>
      '<article class="catalog-draft-card" data-draft-id="'+esc(d.id)+'"><div><span class="badge warn">PRIVATE · '+esc(d.status||'draft')+'</span>'+
      '<h3>'+esc(d.title)+'</h3><p>'+esc(d.filename||'Audio source')+' · '+esc(d.template?.name||'No template')+
      ' · '+esc((d.created_at||'').replace('T',' ').slice(0,16))+'</p>'+
      (Object.keys(d.missing_fields||{}).length?'<p class="catalog-draft-missing">Needs review: '+esc(Object.values(d.missing_fields).join(', '))+'</p>':'<p class="catalog-draft-ready">Metadata ready for publication review.</p>')+
      '</div><div class="actions">'+
      '<button type="button" class="secondary" data-draft-plan="'+esc(d.id)+'">Plan single</button>'+
      (d.status==='draft'?'<button class="primary" type="button" data-draft-publish="'+esc(d.request_key)+'">Review &amp; Publish</button>':
        '<button class="secondary" type="button" data-draft-review="'+esc(d.request_key)+'">Review prepared draft</button>')+
      '</div></article>').join('')+'</div>':q?'<div class="empty compact">No matching private drafts.</div>':'<div class="empty compact">No private song drafts. Published songs appear in the table below.</div>';
    $$('[data-draft-plan]',host).forEach(b=>b.onclick=()=>{
      const draft=drafts.find(d=>d.id===b.dataset.draftPlan);
      if(draft)window.SFAdminModules.load('operating-calendar').then(()=>window.SFOperatingCalendar.planSingle(draft.title)).catch(error=>say(error.message));
    });
    $$('[data-draft-review]',host).forEach(b=>b.onclick=()=>window.SFAdminAgentCanvas?.openSongDraft?.(b.dataset.draftReview).catch(e=>say(e.message)));
    $$('[data-draft-publish]',host).forEach(b=>b.onclick=()=>{
      const d=drafts.find(x=>x.request_key===b.dataset.draftPublish);
      if(d)openCatalogPublishReview(d);
    });
  }
  function openCatalogPublishReview(d,onPublished=null){
    document.querySelector('#catalogPublishOverlay')?.remove();
    const previous=document.activeElement;
    const required=[['title','Song title'],['artist_display','Artist'],['words_by','Words by'],
      ['music_by','Music by'],['master_owner','Master recording owner'],['composition_owner','Composition rights owner']];
    const fields=[...required,['release','Release / album'],['isrc','ISRC (optional)']];
    const overlay=document.createElement('div');overlay.id='catalogPublishOverlay';overlay.className='catalog-publish-backdrop';
    overlay.innerHTML='<section class="catalog-publish-dialog" role="dialog" aria-modal="true" aria-labelledby="catalogPublishTitle">'+
      '<div class="catalog-publish-header"><div><small>PRIVATE SONG · PUBLICATION REVIEW</small><h2 id="catalogPublishTitle">'+esc(d.title)+'</h2></div><button type="button" class="secondary" id="catalogPublishClose" aria-label="Close publication review">×</button></div>'+
      '<p>Review the song credits and ownership below. Confirm your rights and select <strong>Add to Catalog</strong> to make the song public.</p>'+
      '<p class="catalog-publish-source">Source: '+esc(d.filename||'Audio file')+' · Template: '+esc(d.template?.name||'Unassigned')+
      ' · Digital price: $'+Number(d.digital_price||0).toFixed(2)+'</p>'+
      '<div class="notice">Choose how this song is used. Public listening is enabled when you publish; digital sales and vinyl are optional. The source master stays private when either is selected.</div>'+
      '<form id="catalogPublishForm"><div class="catalog-publish-fields">'+fields.map(([key,label])=>
        '<label class="field">'+esc(label)+'<input data-catalog-review="'+esc(key)+'" value="'+esc(d.review?.[key]??'')+'" maxlength="180" '+
        (required.some(([k])=>k===key)?'required':'')+' autocomplete="off"></label>').join('')+'</div>'+
      '<label class="check-field"><input type="checkbox" id="catalogReviewSameCredits"> Use the artist name for missing credits and rights holders if accurate</label><div class="catalog-publish-usage"><label class="check-field"><input type="checkbox" checked disabled> Public listening player (streaming)</label>'+
      '<label class="check-field"><input id="catalogPublishDigital" type="checkbox" '+(d.digital_purchase_enabled?'checked':'')+'> Enable digital downloads ($'+Number(d.digital_price||0).toFixed(2)+')</label>'+
      '<label class="check-field"><input id="catalogPublishVinyl" type="checkbox" '+(d.vinyl_print_enabled?'checked':'')+'> Available for vinyl print</label></div>'+
      '<label class="field catalog-publish-copy">Public listening MP3 (optional)<input id="catalogPublishListening" type="file" accept=".mp3,audio/mpeg"><small>Normally no second upload is needed: protected MP3 masters get a separate metadata-clean listening copy, even without FFmpeg. Protected WAV masters need server conversion or a separate listening MP3.</small></label>'+
      '<label class="check-field catalog-publish-consent"><input id="catalogPublishRights" type="checkbox" required> I confirm that I have authority to publish this recording and its composition on Stonefellow.</label>'+
      '<p id="catalogPublishError" class="form-error" role="alert" aria-live="assertive"></p>'+
      '<div class="actions catalog-publish-actions"><button type="button" class="secondary" id="catalogPublishCancel">Cancel</button><button class="primary" type="submit" id="catalogPublishConfirm">Add to Catalog</button></div></form></section>';
    document.body.appendChild(overlay);
    const close=()=>{overlay.remove();if(previous?.isConnected)previous.focus()};
    overlay.querySelector('#catalogPublishClose').onclick=close;
    overlay.querySelector('#catalogPublishCancel').onclick=close;
    overlay.onclick=e=>{if(e.target===overlay)close()};
    overlay.onkeydown=e=>{
      if(e.key==='Escape'){e.preventDefault();close();return}
      if(e.key!=='Tab')return;
      const items=Array.from(overlay.querySelectorAll('button,input')).filter(x=>!x.disabled);
      if(!items.length)return;
      if(e.shiftKey&&document.activeElement===items[0]){e.preventDefault();items.at(-1).focus()}
      if(!e.shiftKey&&document.activeElement===items.at(-1)){e.preventDefault();items[0].focus()}
    };
    bindSongCredits($('#catalogReviewSameCredits',overlay),$('[data-catalog-review="artist_display"]',overlay),
      ['words_by','music_by','master_owner','composition_owner'].map(key=>$('[data-catalog-review="'+key+'"]',overlay)));
    overlay.querySelector('[data-catalog-review]')?.focus();
    overlay.querySelector('#catalogPublishForm').onsubmit=async e=>{
      e.preventDefault();
      const form=e.currentTarget,errors=form.querySelector('#catalogPublishError');errors.textContent='';
      const review={};$$('[data-catalog-review]',form).forEach(input=>review[input.dataset.catalogReview]=input.value.trim());
      const missing=required.filter(([key])=>!review[key]);
      if(missing.length){errors.textContent='Complete these fields: '+missing.map(([,label])=>label).join(', ')+'.';
        form.querySelector('[data-catalog-review="'+missing[0][0]+'"]')?.focus();return}
      if(!form.querySelector('#catalogPublishRights').checked){errors.textContent='Confirm publishing rights before continuing.';return}
      const button=form.querySelector('#catalogPublishConfirm');button.disabled=true;button.textContent='Publishing…';
      try{
        let previewId=0;const listeningFile=form.querySelector('#catalogPublishListening').files?.[0];
        if(listeningFile){
          if(!/\.mp3$/i.test(listeningFile.name))throw new Error('A separate listening copy must be an MP3 file.');
          button.textContent='Uploading listening MP3…';
          const upload=new FormData();upload.append('file',listeningFile,listeningFile.name);
          const result=await uploadApi('media-upload.php',upload);previewId=Number(result.asset?.id||0);
          if(!previewId)throw new Error('Listening MP3 upload did not return a verified media asset.');
          button.textContent='Publishing…';
        }
        const result=await api('media-catalog.php',{action:'review_publish_draft',request_key:d.request_key,
          expected_hash:d.payload_hash,review,preview_asset_id:previewId,
          digital_purchase_enabled:form.querySelector('#catalogPublishDigital').checked,
          pod_eligible:form.querySelector('#catalogPublishVinyl').checked,
          rights_confirmed:true,confirmed:true});
        if(result.publication!=='published'||!result.track_id)throw new Error('Public availability could not be verified.');
        close();
        if(onPublished){await onPublished(result,review.title);return}
        // Publication is committed. A refresh failure must never report a false publishing failure.
        let refreshed=false;
        try{const list=await api('catalog.php');app.catalog=list.catalog||[];refreshed=true}
        catch(_){/* A visible receipt below still confirms the committed track. */}
        renderCatalog();
        const receipt=$('#catalogPublishResult');if(receipt){receipt.hidden=false;
          receipt.className='catalog-publish-success';
          receipt.innerHTML='<strong>✓ Published: '+esc(review.title)+'</strong><p>Catalog track '+esc(result.track_id)+
            ' is now public in the listening player.'+(result.preview_only?' Listening-only; paid downloads and vinyl require a separate private master.':'')+
            (!refreshed?' Catalog list refresh is temporarily unavailable; reload to see the track.':'')+'</p>'+
            '<button class="secondary" type="button" id="catalogPublishOpenTrack">Open published track</button>';
          $('#catalogPublishOpenTrack').onclick=()=>openCatalogTrack(result.track_id);}
        say('Published "'+review.title+'" to the public Catalog.');
      }catch(error){errors.textContent='Song was not published: '+error.message;
        // Review metadata may have been saved before the public media preflight
        // failed. Refresh its exact hash so a listening-copy retry can succeed
        // in this same dialog without a stale-revision loop.
        try{const snapshot=await api('media-catalog.php');
          const current=(snapshot.drafts||[]).find(x=>x.request_key===d.request_key);
          if(current){d.payload_hash=current.payload_hash;d.digital_purchase_enabled=current.digital_purchase_enabled;
            d.vinyl_print_enabled=current.vinyl_print_enabled;}
        }catch(_){errors.textContent+=' If a retry reports a changed draft, reopen this review.';}
        errors.scrollIntoView?.({block:'nearest'});}
      finally{if(button.isConnected){button.disabled=false;button.textContent='Add to Catalog'}}
    };
  }
  function renderCatalogRows(){const host=$('#catalogTable');if(!host)return;const q=app.catalogFilter.toLowerCase().trim();let rows=app.catalog.filter(t=>{if((String(t.state||'published')==='deleted')!==app.catalogTrashView)return false;const m=t.metadata||{},hay=[t.title,t.release,m.isrc,m.words_by,m.music_by,m.pro_affiliation].join(' ').toLowerCase();if(q&&!hay.includes(q))return false;const gaps=metadataGaps(t);if(app.missingOnly==='isrc'&&!gaps.includes('ISRC'))return false;if(app.missingOnly==='writer'&&!gaps.includes('writer'))return false;if(app.missingOnly==='all'&&!gaps.length)return false;return true});if(!rows.length){host.innerHTML=`<div class="empty">${app.catalogTrashView?'Trash is empty.':'No active catalog records match this filter.'}</div>`;return}host.innerHTML=`<table class="data-table"><thead><tr><th>Title</th><th>Release</th><th>ISRC</th><th>Writer / PRO</th><th>Template</th><th>Status</th></tr></thead><tbody>${rows.map(t=>{const m=t.metadata||{},g=metadataGaps(t);return `<tr class="clickable" data-track-id="${esc(t.id)}"><td><strong>${esc(t.title)}</strong><div class="file-list">${time(t.duration)} · ${esc(t.audio||'')}</div></td><td>${esc(t.release||'Unreleased')}</td><td class="mono">${esc(m.isrc||'—')}</td><td>${esc(m.words_by||m.music_by||'—')}<div class="file-list">${esc(m.pro_affiliation||'No PRO')}</div></td><td>${esc(m.template?.name||'Legacy')}</td><td>${g.length?`<span class="badge warn">${esc(g.join(', '))}</span>`:'<span class="badge good">Complete</span>'}</td></tr>`}).join('')}</tbody></table>`;$$('[data-track-id]',host).forEach(r=>r.onclick=()=>renderCatalogEditor(r.dataset.trackId))}
  function vinylPackageText(packs){return (packs||[]).map(p=>String(p.licenses)+':'+(Number(p.price_cents||0)/100).toFixed(2)).join(', ')}
  function parseVinylPackageText(text){
    if(!String(text||'').trim())return [];
    return String(text).split(',').map(token=>{
      const m=token.trim().match(/^(1|2|3|5|10)\s*:\s*(\d+(?:\.\d{1,2})?)$/);
      if(!m)throw new Error('Use license packs such as 1:2.00, 3:5.00, 5:8.00 (USD).');
      const cents=Math.round(Number(m[2])*100);
      if(cents<50||cents>100000)throw new Error('Print license price must be between $0.50 and $1,000.');
      return {licenses:Number(m[1]),price_cents:cents};
    });
  }
  function builderLink(id){
    const query=id?'?release='+encodeURIComponent(id):'';
    return `<a class="secondary" href="vp3-builder.php${esc(query)}">Create .vp3</a>`;
  }
  function renderCatalogEditor(id){const t=app.catalog.find(x=>x.id===id);if(!t)return renderCatalog();const m=t.metadata||{},a=t.archive||{};canvas.innerHTML=`<div class="breadcrumbs"><button type="button" id="backCatalog">Catalog</button> / ${esc(t.title)} ${builderLink(t.release_id||app.releases?.find(r=>r.track_ids?.includes(t.id))?.id)}</div>${head('TRACK METADATA',t.title,'Edit track-specific overrides without changing the reusable metadata template.')}<form id="trackForm" class="catalog-editor"><section id="trackTemplate" aria-label="Metadata template"></section><div class="form-grid"><label class="field span2">Title<input data-p="title" value="${esc(t.title)}"></label><label class="field">Release<input data-p="release" value="${esc(t.release||'')}"></label><label class="field">Year<input data-p="year" type="number" value="${esc(t.year||'')}"></label><label class="field">Duration seconds<input data-p="duration" type="number" value="${esc(t.duration||0)}"></label><label class="field">Digital price<input data-p="price" type="number" step=".01" value="${esc(t.price??2)}"></label><label class="field span2">Mood tags<input data-list="mood" value="${esc((t.mood||[]).join(', '))}"></label><label class="field">Energy 1–5<input data-p="energy" type="number" min="1" max="5" value="${esc(t.energy||3)}"></label><label class="check-field"><input data-check-p="digital_purchase_enabled" type="checkbox" ${t.private_master_audio&&t.digital_purchase_enabled!==false&&t.audio_publishing_mode!=='preview_only'?'checked':''} ${!t.private_master_audio||t.audio_publishing_mode==='preview_only'?'disabled title="Attach a private master before enabling digital sales"':''}> Enable paid digital download</label><label class="check-field"><input data-check-p="podEligible" type="checkbox" ${t.podEligible?'checked':''}> Available for vinyl print</label><label class="field span2">Additional vinyl print license packages (copies:price USD)<input data-vinyl-packages="track" placeholder="1:2.00, 3:5.00, 5:8.00" value="${esc(vinylPackageText(t.vinyl_license_packages))}"></label></div><section class="form-section"><h3>Songwriting + rights</h3><div class="form-grid">${metaField('ISRC','isrc',m.isrc)}${metaField('Words by','words_by',m.words_by)}${metaField('Music by','music_by',m.music_by)}${metaField('PRO','pro_affiliation',m.pro_affiliation)}${metaField('IPI / CAE','ipi_cae',m.ipi_cae)}${metaField('Publisher','publisher',m.publisher)}${metaField('Publisher PRO','publisher_pro',m.publisher_pro)}${metaField('Publisher IPI','publisher_ipi',m.publisher_ipi)}${metaField('© Composition copyright','composition_copyright',m.composition_copyright)}${metaField('℗ Master copyright','master_copyright',m.master_copyright)}</div></section><section class="form-section"><h3>Production</h3><div class="form-grid">${metaField('Producer','producer',m.producer)}${metaField('Co-producer','co_producer',m.co_producer)}${metaField('Recording engineer','recording_engineer',m.recording_engineer)}${metaField('Mixing engineer','mixing_engineer',m.mixing_engineer)}${metaField('Mastering engineer','mastering_engineer',m.mastering_engineer)}${metaField('Studio','studio',m.studio)}${metaField('Recording location','recording_location',m.recording_location)}</div></section><section class="form-section"><h3>Public story</h3><div class="form-grid"><label class="field span3">Story<textarea data-p="story">${esc(t.story||'')}</textarea></label></div></section><section id="trackLyrics" class="form-section" aria-label="Lyrics">
    <div class="song-editor-row"><h3>Lyrics</h3><div class="song-editor-buttons">
      <button type="button" class="primary" id="translateLyrics">Transcribe lyrics</button>
      <button type="button" class="secondary" id="pauseLyrics" hidden>Pause</button>
    </div></div>
    <p class="hint" id="lyricsHelp">Transcribe the entire listening copy in the language of the performance. Review the words before saving.</p>
    <progress id="lyricsProgress" aria-label="Song transcription progress" hidden></progress>
    <p id="lyricsStatus" role="status"></p>
    <label class="field">Words as sung<textarea rows="10" dir="auto" data-p="lyrics">${esc(t.lyrics||'')}</textarea></label>
    <p class="hint" id="lyricVisibility">Canonical lyrics remain private until the Songbook below is explicitly published. If already published, saving updates its public lyrics.</p>
    <div id="languageEditor"></div>
    <button class="secondary" type="submit" id="saveWithLyrics">Save track with lyrics</button>
    <p id="lyricsSaveError" role="alert"></p>
    </section><section class="form-section song-media-section"><h3>Media</h3><p class="hint">Upload or choose audio, artwork, photos, video, documents and archive material. Uploaded audio is analyzed before you explicitly publish a replacement.</p><div id="trackMediaPanel">${window.SFMediaAdmin?.trackSection?.(t)||'<div class="empty compact">Media module loading…</div>'}</div></section><section class="form-section"><h3>Archive + version history</h3><p class="hint">Connect demos, live takes, remasters and alternate mixes to the same composition without creating a second catalog.</p><div class="form-grid">${archiveField('Era','era',a.era)}${archiveField('Canonical work ID','canonical_work_id',a.canonical_work_id)}${archiveField('Version type','version_type',a.version_type)}${archiveField('Version label','version_label',a.version_label)}${archiveField('Version of track ID','version_of',a.version_of)}${archiveField('Recorded date','recorded_date',a.recorded_date,'date')}${archiveField('Session','session',a.session)}<label class="field span3">Alternate track IDs <input data-archive-list="alternate_track_ids" value="${esc((a.alternate_track_ids||[]).join(', '))}" placeholder="demo-id, live-id"></label><label class="field span3">Source / archive notes<textarea data-a="source_notes">${esc(a.source_notes||'')}</textarea></label><label class="field span3">Personnel <textarea data-archive-personnel placeholder="Name | Instrument | Role">${esc((a.personnel||[]).map(p=>[p.name,p.instrument,p.role].filter(Boolean).join(' | ')).join('\n'))}</textarea></label><div class="notice span3">Archive files are managed in the Media section above. Existing legacy archive links remain readable, but new files should be uploaded or selected from the Media Library.</div></div></section><div class="actions" style="margin-top:24px"><button class="primary" type="submit">Save track</button></div><p id="trackError" class="form-error"></p></form><details class="song-publication"><summary>Public lyrics &amp; annotations (Songbook)</summary>${window.SFSongbookAdmin?.section?.(t)||''}</details>${window.SFStemStudio?.section?.(t)||''}`;$('#backCatalog').onclick=()=>{app.missingOnly='';renderCatalog()};$('#trackForm').onsubmit=e=>saveTrack(e,t.id);window.SFMediaAdmin?.bindTrackMedia?.(t.id,t);window.SFSongbookAdmin?.bindTrack?.(t.id);window.SFStemStudio?.bind?.(t.id)}
  function metaField(label,key,val=''){return `<label class="field">${esc(label)}<input data-m="${esc(key)}" value="${esc(val||'')}"></label>`}
  function bindTrackLifecycle(track){
    const state=String(track.state||'published');
    $('#trackForm').insertAdjacentHTML('beforebegin',`<section class="panel" aria-label="Song visibility and lifecycle"><div class="panel-title"><div><h2>Visibility &amp; lifecycle <span class="badge ${state==='published'?'good':''}">${esc(state.toUpperCase())}</span></h2><p>Hide removes this song from the site and Agent; Archive retires it; Delete moves it to recoverable Trash. Audio, catalog ID and listening history remain intact.</p></div></div><div class="actions"><button class="secondary" type="button" data-track-lifecycle="hidden">Hide</button><button class="secondary" type="button" data-track-lifecycle="archived">Archive</button><button class="danger" type="button" data-track-lifecycle="deleted">Delete to Trash</button><button class="primary" type="button" data-track-lifecycle="published">Restore / publish</button></div><p id="trackLifecycleStatus" class="status-line" role="status" aria-live="polite"></p></section>`);
    $$('[data-track-lifecycle]',canvas).forEach(button=>button.onclick=()=>setTrackLifecycle(track,button.dataset.trackLifecycle));
  }
  async function setTrackLifecycle(track,state){
    const action={hidden:'Hide',archived:'Archive',deleted:'Delete to Trash',published:'Restore and publish'}[state];
    const form=$('#trackForm',canvas);
    if(!action||!form||form.inert||form.dataset.lyricsBusy)return;
    const confirmed=await window.SFAdminConfirm.ask({title:action+' “'+track.title+'”?',description:state==='deleted'?'This song will disappear from the public site and Agent, but its audio, catalog identity and history remain recoverable.':'This changes song visibility while preserving its identity and listening history.',actionLabel:action,danger:state==='deleted'});
    if(!confirmed||!form.isConnected||form.inert)return;
    const status=$('#trackLifecycleStatus');
    const button=$(`[data-track-lifecycle="${state}"]`);
    form.inert=true;
    if(button){button.disabled=true;button.textContent='Applying…'}
    if(status)status.textContent='Updating song status…';
    try{
      const receipt=await api('catalog.php',{action:'lifecycle',id:track.id,state,confirmed:true});
      if(String(receipt.track?.id)!==String(track.id)||receipt.track?.state!==state)throw new Error('Song status was not confirmed by the server.');
      // The exact catalog GET is authoritative. Do not let an unrelated CRM,
      // payments or AI-provider refresh make an already-applied delete look failed.
      const latest=await api('catalog.php');
      const saved=(latest.catalog||[]).find(item=>String(item.id)===String(track.id));
      if(!saved||saved.state!==state)throw new Error('Song status did not persist. Refresh and try again.');
      app.catalog=latest.catalog||[];
      if(!form.isConnected)return;
      if(state==='deleted'){
        app.catalogTrashView=false;
        app.catalogNotice='“'+track.title+'” moved to Trash. Use the Trash button to restore it.';
        renderCatalog();
        say('Song moved to Trash.');
      }else{
        const editor=await renderCatalogEditor(track.id,form);
        if(!editor?.isConnected)return;
        const updated=$('#trackLifecycleStatus',canvas);if(updated)updated.textContent='Saved: '+action+'.';
        say('Song status changed to '+state+'.');
      }
    }catch(err){if(!form.isConnected)return;if(status)status.textContent='Could not update this song: '+(err.message||'Unknown error');say('Song update failed: '+(err.message||'Unknown error'))}
    finally{form.inert=false;if(button?.isConnected){button.disabled=false;button.textContent=action}}
  }
  const renderCatalogEditorBase=renderCatalogEditor;
  renderCatalogEditor=async function(id,sourceForm){
    const ticket=navigation;
    // Back to Catalog can replace the form without changing the navigation ticket.
    const current=()=>ticket===navigation&&(!sourceForm||sourceForm.isConnected);
    try{
      await Promise.all([window.SFAdminModules.load('editor','media','stem'),readData('templates'),readData('settings')]);
    }catch(error){
      if(current())unavailable('Song editor',error,()=>renderCatalogEditor(id));
      return;
    }
    if(!current())return;
    renderCatalogEditorBase(id);
    const track=app.catalog.find(row=>row.id===id);
    const form=$('#trackForm',canvas);
    if(!track||!form)return;
    bindTrackLifecycle(track);
    window.SFCatalogSongEditor.mount(form,track,{api,esc,templates:app.templates||[],site:app.site||{}});
    return form;
  };
  const renderCatalogRowsBase=renderCatalogRows;
  renderCatalogRows=function(){
    renderCatalogRowsBase();
    $$('#catalogTable tr[data-track-id]').forEach(row=>{
      const track=app.catalog.find(item=>item.id===row.dataset.trackId);
      if(!track)return;
      const state=(track.public_visible===false&&(!track.state||track.state==='published'))?'hidden':String(track.state||'published');
      const cell=row.lastElementChild;
      if(cell)cell.insertAdjacentHTML('afterbegin',`<span class="badge ${state==='published'?'good':''}">${esc(state.toUpperCase())}</span><br>`);
    });
  };
  function archiveField(label,key,val='',type='text'){return `<label class="field">${esc(label)}<input type="${esc(type)}" data-a="${esc(key)}" value="${esc(val||'')}"></label>`}
  function pipeRows(value,keys){return String(value||'').split(/\r?\n/).map(line=>line.trim()).filter(Boolean).map(line=>{const parts=line.split('|').map(x=>x.trim()),row={};keys.forEach((k,i)=>row[k]=parts[i]||'');return row})}
  async function saveTrack(e,id){e.preventDefault();const form=e.currentTarget,patch={},metadata={},archive={};$$('[data-p]',form).forEach(x=>patch[x.dataset.p]=x.value);$$('[data-check-p]',form).forEach(x=>patch[x.dataset.checkP]=x.checked);$$('[data-list]',form).forEach(x=>patch[x.dataset.list]=x.value.split(',').map(v=>v.trim()).filter(Boolean));$$('[data-m]',form).forEach(x=>metadata[x.dataset.m]=x.value);$$('[data-a]',form).forEach(x=>archive[x.dataset.a]=x.value);$$('[data-archive-list]',form).forEach(x=>archive[x.dataset.archiveList]=x.value.split(',').map(v=>v.trim()).filter(Boolean));archive.personnel=pipeRows($('[data-archive-personnel]',form)?.value,['name','instrument','role']);if($('[data-archive-media]',form))archive.media=pipeRows($('[data-archive-media]',form)?.value,['type','title','url','caption','date']);patch.metadata=metadata;patch.archive=archive;
    try{patch.vinyl_license_packages=parseVinylPackageText($('[data-vinyl-packages="track"]',form)?.value||'');}
    catch(err){$('#trackError').textContent=err.message;return}
    if(form.dataset.lyricsBusy||form.dataset.saving)return;
    const error=$('#trackError',form),inline=$('#lyricsSaveError',form);
    error.textContent=inline.textContent='';
    try{
      const extra=window.SFCatalogSongEditor.collect(form,patch);
      form.dataset.saving='1';
      form.inert=true;
      const result=await api('catalog.php',{id,track:patch,...extra});
      if(result.track?.id!==id)throw new Error('The server did not confirm the song update.');
      const index=app.catalog.findIndex(row=>row.id===id);
      if(index>=0)app.catalog[index]=result.track;
      if(!form.isConnected)return;
      const fromLyrics=e.submitter?.id==='saveWithLyrics';
      const editor=await renderCatalogEditor(id,form);
      if(!editor?.isConnected)return;
      say('Saved track metadata and lyrics.');
      if(fromLyrics){
        requestAnimationFrame(()=>$('#trackLyrics',editor)?.scrollIntoView({block:'start'}));
        $('#lyricsSaveError',editor).textContent='Saved lyrics and metadata to this song.';
      }
    }catch(err){error.textContent=inline.textContent=err.message;}
    finally{delete form.dataset.saving;form.inert=false;}
  }

  function renderUploads(){const opts=app.templates.map(t=>`<option value="${esc(t.id)}" ${app.scanTemplate===t.id?'selected':''}>${esc(t.name)} · v${t.version}</option>`).join('');canvas.innerHTML=head('PRIVATE SONG INTAKE','Folder Scan & Upload','Select MP3 or WAV recordings and upload the songs you want to Media Library.',`<button class="secondary" id="clearScan" type="button">Clear scan</button>`)+`<div class="toolbar"><select id="scanTemplate" aria-label="Metadata template">${opts}<option value="" ${app.scanTemplate===''?'selected':''}>No template</option></select><input id="scanRelease" aria-label="Release or album" placeholder="Release / album (optional)" value="${esc(app.scanRelease)}"></div><div class="drop-zone"><strong>${app.folderName?esc(app.folderName):'Attach your music folder'}</strong><p>Uploading saves recordings privately. Publish later with Add to Catalog in Media Library.</p><div class="actions" style="justify-content:center"><button class="primary" id="attachFolder" type="button">Choose folder</button><button class="secondary" id="rememberFolder" type="button" ${'showDirectoryPicker' in window?'':'disabled title="Not supported in this browser"'}>Attach & remember folder</button><button class="secondary" id="scanRemembered" type="button" ${'showDirectoryPicker' in window?'':'disabled'}>Rescan remembered</button></div></div><div id="scanHost"></div>`;bindViewLinks();$('#clearScan').onclick=()=>{if(app.scanGroups.some(g=>g.state==='uploading')){say('Wait for the current private upload to finish.');return}app.scanGroups=[];app.scanEntries=[];app.folderName='';renderUploads()};$('#scanTemplate').onchange=e=>{app.scanTemplate=e.target.value;app.scanGroups.filter(g=>['ready','error'].includes(g.state)).forEach(g=>{g.templateId=e.target.value;g.price=Number((app.templates.find(t=>t.id===e.target.value)?.defaults||{}).price??2)});renderScanGroups()};$('#scanRelease').oninput=e=>app.scanRelease=e.target.value;$('#attachFolder').onclick=()=>folderInput.click();$('#rememberFolder').onclick=rememberFolder;$('#scanRemembered').onclick=scanRemembered;renderScanGroups()}
  function normalizedStem(name){let s=name.replace(/\.(mp3|wav|wave)$/i,'');let old='';while(old!==s){old=s;s=s.replace(/[ _-]+(?:master|final|mixdown|24bit|24-bit|16bit|16-bit|44k|48k|96k|hires|hi-res)$/i,'')}return s.trim()||name.replace(/\.[^.]+$/,'')}
  function displayTitle(stem){return stem.replace(/[_-]+/g,' ').replace(/\s+/g,' ').trim().replace(/\b\w/g,m=>m.toUpperCase())}
  async function audioDuration(file){return new Promise(resolve=>{const a=document.createElement('audio'),u=URL.createObjectURL(file),done=v=>{URL.revokeObjectURL(u);resolve(Number.isFinite(v)?v:0)};const timer=setTimeout(()=>done(0),7000);a.preload='metadata';a.onloadedmetadata=()=>{clearTimeout(timer);done(a.duration)};a.onerror=()=>{clearTimeout(timer);done(0)};a.src=u})}
  async function scanEntries(entries,name='Music folder'){if(app.scanGroups.some(g=>g.state==='uploading')){say('Please wait for the current upload before rescanning.');return}const audio=entries.filter(e=>/\.(mp3|wav|wave)$/i.test(e.file.name));app.folderName=name;if(!audio.length){app.scanGroups=[];renderUploads();say('I did not find any MP3 or WAV files in that folder.');return}say('Scanning '+audio.length+' audio files…');const map=new Map();for(const e of audio){const rel=e.relativePath||e.file.name,parts=rel.split('/'),stem=normalizedStem(parts.pop()),dir=parts.join('/').toLowerCase(),key=(dir?dir+'/':'')+stem.toLowerCase();if(!map.has(key))map.set(key,{id:slug(key)+'-'+Math.random().toString(36).slice(2,7),key,title:displayTitle(stem),files:[],duration:0,isrc:'',mood:[],themes:[],energy:3,podEligible:false,templateId:$('#scanTemplate')?.value??app.templates[0]?.id??'',price:Number((app.templates.find(t=>t.id===($('#scanTemplate')?.value??app.templates[0]?.id))?.defaults||{}).price??2),artist_display:'',words_by:'',music_by:'',master_owner:'',composition_owner:'',state:'ready',progress:0});map.get(key).files.push(e)}const groups=[...map.values()];for(const g of groups){const wavs=g.files.filter(e=>/\.wav(e)?$/i.test(e.file.name)).sort((a,b)=>b.file.size-a.file.size),mp3s=g.files.filter(e=>/\.mp3$/i.test(e.file.name)).sort((a,b)=>b.file.size-a.file.size);g.masterUid=(wavs[0]||mp3s[0]||g.files[0]).uid;g.previewUid=(mp3s[0]||wavs[0]||g.files[0]).uid;g.duration=await audioDuration((g.files.find(e=>e.uid===g.previewUid)||g.files[0]).file)}app.scanEntries=audio;app.scanGroups=groups;renderUploads();say('Found '+groups.length+' recording group'+(groups.length===1?'':'s')+' from '+audio.length+' audio files. Review and upload each song privately.')}
  function renderScanGroups(){const host=$('#scanHost');if(!host||!app.scanGroups.length)return;const files=app.scanGroups.reduce((n,g)=>n+g.files.length,0),size=app.scanGroups.reduce((n,g)=>n+g.files.reduce((a,e)=>a+e.file.size,0),0),saved=app.scanGroups.filter(g=>g.state==='private'||g.state==='existing').length;host.innerHTML=`<div class="scan-summary"><span><strong>${app.scanGroups.length}</strong> recordings</span><span><strong>${files}</strong> audio files</span><span><strong>${(size/1024/1024).toFixed(1)} MB</strong> selected</span><span><strong>${saved}</strong> in Media Library</span></div><div class="notice"><strong>Scanning only lists files.</strong> Choose <strong>Upload to Media Library</strong> on each song. You can edit the title and credits first.</div><div class="scan-recordings">${app.scanGroups.map(scanRow).join('')}</div><p class="status-line">Each upload stays private until you choose Add to Catalog in Media Library. When a master stays private, publishing can create a separate listening MP3. Both files belong to the same song.</p>`;$$('[data-g-template]',host).forEach(i=>i.onchange=()=>{const g=group(i.dataset.gTemplate);g.templateId=i.value;g.price=Number((app.templates.find(t=>t.id===i.value)?.defaults||{}).price??2);renderScanGroups()});$$('[data-g-price]',host).forEach(i=>i.oninput=()=>group(i.dataset.gPrice).price=Math.max(0,Number(i.value)||0));$$('[data-g-credit]',host).forEach(i=>i.oninput=()=>group(i.dataset.gCredit)[i.dataset.creditField]=i.value);$$('[data-g-title]',host).forEach(i=>i.oninput=()=>group(i.dataset.gTitle).title=i.value);$$('[data-g-isrc]',host).forEach(i=>i.oninput=()=>group(i.dataset.gIsrc).isrc=i.value);$$('[data-g-master]',host).forEach(i=>i.onchange=()=>group(i.dataset.gMaster).masterUid=i.value);$$('[data-g-preview]',host).forEach(i=>i.onchange=()=>group(i.dataset.gPreview).previewUid=i.value);$$('[data-g-vinyl]',host).forEach(i=>i.onchange=()=>group(i.dataset.gVinyl).podEligible=i.checked);$$('[data-g-upload]',host).forEach(b=>b.onclick=()=>uploadPrivateSong(group(b.dataset.gUpload)));$$('[data-g-library]',host).forEach(b=>b.onclick=()=>{
      const song=group(b.dataset.gLibrary);
      window.SFMediaAdmin.showUploadedSong(song.assetId,song.message);
    });
  }
  function group(id){return app.scanGroups.find(g=>g.id===id)}
  function scanRow(g){const locked=['uploading','private','existing'].includes(g.state),dis=locked?'disabled':'',templateOpts=(app.templates||[]).map(t=>`<option value="${esc(t.id)}" ${t.id===g.templateId?'selected':''}>${esc(t.name)}</option>`).join(''),fileOpts=selected=>g.files.map(e=>`<option value="${esc(e.uid)}" ${e.uid===selected?'selected':''}>${esc(e.file.name)}</option>`).join('');return `<article class="scan-recording" data-scan-row="${esc(g.id)}">
      <div class="scan-name"><label>Song title<input class="table-input" data-g-title="${esc(g.id)}" value="${esc(g.title)}" ${dis}></label>
        <div class="file-list">${esc(g.files.map(e=>e.relativePath).join(' · '))}</div></div>
      <div><label>Metadata template<select class="table-input" data-g-template="${esc(g.id)}" ${dis}>${templateOpts}<option value="" ${!g.templateId?'selected':''}>No template</option></select></label><label class="scan-price">Digital price $<input type="number" min="0" step="0.01" class="table-input" data-g-price="${esc(g.id)}" value="${Number(g.price||0).toFixed(2)}" ${dis}></label></div>
      <div class="scan-options"><label class="scan-vinyl"><input type="checkbox" data-g-vinyl="${esc(g.id)}" ${g.podEligible?'checked':''} ${dis}> Available for vinyl print</label><small>Optional when published</small></div>
      <div class="scan-actions">
        ${g.assetId?`<button type="button" class="secondary" data-g-library="${esc(g.id)}">View in Media Library</button>`:
          `<button type="button" class="primary" data-g-upload="${esc(g.id)}" ${dis}>${locked?'Uploading…':'Upload to Media Library'}</button>`}
        <p class="scan-song-status" data-g-status="${esc(g.id)}" role="status">${esc(g.message||'Not uploaded')}</p>
        <div class="progress scan-song-progress"><span style="width:${Math.max(0,Math.min(100,g.progress||0))}%" data-g-progress="${esc(g.id)}"></span></div>
      </div>
      <details class="scan-metadata-detail"><summary>Audio files, ISRC &amp; credits · ${g.files.length} file${g.files.length===1?'':'s'} · ${time(g.duration)}</summary>
        <div class="scan-fields"><label>Original<select class="table-input" data-g-master="${esc(g.id)}" ${dis}>${fileOpts(g.masterUid)}</select></label><label>Candidate MP3<select class="table-input" data-g-preview="${esc(g.id)}" ${dis}>${fileOpts(g.previewUid)}</select></label><label>ISRC<input class="table-input mono" data-g-isrc="${esc(g.id)}" value="${esc(g.isrc)}" placeholder="Optional" ${dis}></label>
        ${[['artist_display','Artist'],['words_by','Words by'],['music_by','Music by'],['master_owner','Master owner'],['composition_owner','Composition owner']].map(([field,label])=>`<label>${label}<input class="table-input" data-g-credit="${esc(g.id)}" data-credit-field="${field}" value="${esc(g[field]||'')}" placeholder="Use metadata template" ${dis}></label>`).join('')}</div>
      </details>
    </article>`
  }
  function syncSelects(){$$('[data-g-master]').forEach(m=>{const g=group(m.dataset.gMaster);if(g)m.value=g.masterUid});$$('[data-g-preview]').forEach(p=>{const g=group(p.dataset.gPreview);if(g)p.value=g.previewUid})}
  const _renderScanGroups=renderScanGroups;renderScanGroups=function(){_renderScanGroups();setTimeout(syncSelects,0)};
  async function uploadOne(batch,g,e){const fd=new FormData();fd.append('batch_id',batch);fd.append('track_key',slug(g.title));fd.append('relative_path',e.relativePath||e.file.name);fd.append('file',e.file,e.file.name);return uploadApi('upload.php',fd)}
  async function uploadPrivateSong(g){if(!g||g.assetId||g.state==='uploading')return;
    for(const entry of g.files){
      const warning=songUploadWarning(entry.file);
      if(warning){g.state='error';g.message=warning;renderScanGroups();return}
    }
    const template=g.templateId||'',release=$('#scanRelease')?.value.trim()||'Unreleased';const isrc=String(g.isrc||'').toUpperCase().replace(/[^A-Z0-9]/g,'');if(isrc&&!/^[A-Z]{2}[A-Z0-9]{3}[0-9]{7}$/.test(isrc)){g.message='Invalid ISRC. Correct it before uploading.';renderScanGroups();return}if(!g.title.trim()){g.message='Song title is required.';renderScanGroups();return}if(!window.confirm('Add "'+g.title+'" ('+g.files.length+' audio files) to Media Library? This upload stays private.'))return;
    g.state='uploading';g.message='Preparing private upload…';g.progress=0;g.requestKey=g.requestKey||Array.from(crypto.getRandomValues(new Uint8Array(16)),x=>x.toString(16).padStart(2,'0')).join('');g.batch=g.batch||'batch-'+Date.now().toString(36)+'-'+Math.random().toString(36).slice(2,10);renderScanGroups();
    const status=()=>{const el=$(`[data-g-status="${CSS.escape(g.id)}"]`),progress=$(`[data-g-progress="${CSS.escape(g.id)}"]`);if(el)el.textContent=g.message;if(progress)progress.style.width=g.progress+'%'};
    try{const ids=new Map();for(let i=0;i<g.files.length;i++){const file=g.files[i];g.message='Uploading '+file.file.name+' ('+(i+1)+'/'+g.files.length+')…';status();const uploaded=await uploadOne(g.batch,g,file);ids.set(file.uid,uploaded.upload.id);g.progress=Math.round((i+1)/g.files.length*85);status()}g.message='Saving to Media Library…';status();const result=await api('scan-private.php',{batch_id:g.batch,request_key:g.requestKey,template_id:template,release,track:{title:g.title,isrc:g.isrc,upload_ids:[...ids.values()],master_upload_id:ids.get(g.masterUid),preview_upload_id:ids.get(g.previewUid),pod_eligible:g.podEligible,digital_price:Number(g.price||0),artist_display:g.artist_display,words_by:g.words_by,music_by:g.music_by,master_owner:g.master_owner,composition_owner:g.composition_owner}});
      const existing=result.publication==='existing';
      if(!Number(result.asset_id)||(!existing&&(result.publication!=='not_published'||result.draft?.status!=='draft')))
        throw new Error('Check Media Library before retrying this upload.');
      g.assetId=Number(result.asset_id);
      g.state=existing?'existing':'private';
      g.progress=100;
      g.message=existing?'Already in Media Library. No duplicate added.':'Saved in Media Library.';
      renderScanGroups();
      say(g.title+' · '+g.message);
    }catch(err){g.state='error';g.message='Upload stopped: '+err.message;renderScanGroups();say(g.message)}}

  function openDB(){return new Promise((resolve,reject)=>{const req=indexedDB.open('stonefellow-admin',1);req.onupgradeneeded=()=>{if(!req.result.objectStoreNames.contains('handles'))req.result.createObjectStore('handles')};req.onsuccess=()=>resolve(req.result);req.onerror=()=>reject(req.error)})}
  async function saveHandle(h){const db=await openDB();return new Promise((res,rej)=>{const tx=db.transaction('handles','readwrite');tx.objectStore('handles').put(h,'musicFolder');tx.oncomplete=()=>res();tx.onerror=()=>rej(tx.error)})}
  async function loadHandle(){const db=await openDB();return new Promise((res,rej)=>{const q=db.transaction('handles').objectStore('handles').get('musicFolder');q.onsuccess=()=>res(q.result||null);q.onerror=()=>rej(q.error)})}
  async function rememberFolder(){try{const h=await window.showDirectoryPicker({mode:'read'});try{await saveHandle(h)}catch(_){/* still usable this session */}await scanDirectoryHandle(h)}catch(err){if(err.name!=='AbortError')say('Folder access failed: '+err.message)}}
  async function scanRemembered(){try{const h=await loadHandle();if(!h){say('No remembered folder yet. Use “Attach & remember folder” first.');return}let p=await h.queryPermission?.({mode:'read'});if(p!=='granted')p=await h.requestPermission?.({mode:'read'});if(p!=='granted'){say('Folder permission is required to rescan it.');return}await scanDirectoryHandle(h)}catch(err){say('Could not reopen the folder: '+err.message)}}
  async function scanDirectoryHandle(handle){const entries=[];async function walk(dir,prefix){for await(const [name,h] of dir.entries()){if(entries.length>1500)throw new Error('Folder contains more than 1,500 files. Narrow the folder and scan again.');if(h.kind==='directory')await walk(h,prefix+name+'/');else if(/\.(mp3|wav|wave)$/i.test(name)){const f=await h.getFile();entries.push({file:f,relativePath:prefix+name,uid:crypto.randomUUID?.()||Math.random().toString(36).slice(2)})}}}await walk(handle,'');await scanEntries(entries,handle.name)}

  async function renderOrders(){canvas.innerHTML=head('DIRECT SALES','Orders','Review customer purchases, payment state, and physical fulfillment.','<a class="secondary" href="index.php?stripe=payments">Payments &amp; Stripe →</a> <a class="secondary" href="index.php?commerce=ops">Commerce Operations →</a>')+'<div class="empty">Loading orders…</div>';try{const j=await api('orders.php');if(!j.orders.length){canvas.innerHTML=head('DIRECT SALES','Orders','Review customer purchases, payment state, and physical fulfillment.','<a class="secondary" href="index.php?stripe=payments">Payments &amp; Stripe →</a> <a class="secondary" href="index.php?commerce=ops">Commerce Operations →</a>')+'<div class="empty">No orders yet.</div>';return}canvas.innerHTML=head('DIRECT SALES','Orders','Review customer purchases, payment state, and physical fulfillment.','<a class="secondary" href="index.php?stripe=payments">Payments &amp; Stripe →</a> <a class="secondary" href="index.php?commerce=ops">Commerce Operations →</a>')+`<table class="data-table"><thead><tr><th>Order</th><th>Customer</th><th>Items</th><th>Total</th><th>Payment</th><th>Fulfillment</th><th>Created</th><th></th></tr></thead><tbody>${j.orders.map(o=>`<tr><td class="mono">${esc(o.id)}</td><td>${esc(o.customer.name)}<div class="file-list">${esc(o.customer.email)}</div></td><td>${o.items}</td><td class="money">${money(o.total_cents)}</td><td><span class="badge">${esc(o.payment_method||o.payment_provider||'—')}</span><div class="file-list">${esc(o.payment_status||'')}</div>${o.payment_review?'<div class="file-list">⚠ Payment review</div>':''}</td><td><span class="badge">${esc(o.fulfillment?.status||'not_required')}</span>${o.fulfillment?.tracking_number?`<div class="file-list">${esc(o.fulfillment.carrier||'')} ${esc(o.fulfillment.tracking_number)}</div>`:''}</td><td>${esc((o.created_at||'').replace('T',' ').slice(0,19))}</td><td><button class="secondary" type="button" data-order-manage="${esc(o.id)}">Manage</button></td></tr>`).join('')}</tbody></table>`;$$('[data-order-manage]',canvas).forEach(b=>b.onclick=()=>renderOrderEditor(b.dataset.orderManage))}catch(e){canvas.innerHTML=head('DIRECT SALES','Orders','Review customer purchases, payment state, and physical fulfillment.','<a class="secondary" href="index.php?stripe=payments">Payments &amp; Stripe →</a> <a class="secondary" href="index.php?commerce=ops">Commerce Operations →</a>')+`<div class="empty">${esc(e.message)}</div>`}}
  async function renderOrderEditor(id){canvas.innerHTML=head('ORDER MANAGEMENT',id,'Loading order details…')+'<div class="empty">Loading…</div>';try{const j=await api('orders.php?id='+encodeURIComponent(id)),o=j.order||{},q=o.quote||{},f=o.fulfillment||{},physical=!!q.physical;canvas.innerHTML=head('ORDER MANAGEMENT',id,physical?'Manage customer order and shipment lifecycle.':'This digital order does not require physical fulfillment.',`<button class="secondary" id="backOrders" type="button">Back to orders</button>`)+`<section class="panel"><div class="panel-title"><h2>Customer + payment</h2><p>${esc(o.customer?.email||'')}</p></div><div class="stats"><div class="stat"><strong>${esc(o.status||'')}</strong><span>Order</span></div><div class="stat"><strong>${esc(o.payment?.status||'')}</strong><span>Payment</span></div><div class="stat"><strong>${money(q.total_cents||0)}</strong><span>Total</span></div><div class="stat"><strong>${esc((o.created_at||'').slice(0,10))}</strong><span>Placed</span></div></div></section>${o.payment?.provider==='stripe'?`<section class="panel" id="stripePaymentPanel"><div class="panel-title"><h2>Stripe payment & refunds</h2><p>Verified provider state. No browser action marks funds collected or refunded.</p></div><div class="actions"><button type="button" class="secondary" id="stripeReconcileButton">Check Stripe status</button></div><p class="status-line" role="status" id="stripeReconcileResult"></p>${Object.entries(o.payment?.refund_requests||{}).length?`<div class="file-list">${Object.values(o.payment.refund_requests).map(r=>`<div>Refund ${money(Number(r.amount_cents)||0)} — ${esc(r.status||'review required')} ${r.refund_id?`(${esc(r.refund_id)})`:''}</div>`).join('')}</div>`:''}${['paid','partially_refunded'].includes(String(o.payment?.status||''))?`<form id="stripeRefundForm" class="form-grid"><label class="field">Refund amount (USD)<input type="number" min="0.01" step="0.01" name="amount" inputmode="decimal" required placeholder="0.00"></label><label class="field">Reason<select name="reason"><option value="requested_by_customer">Customer requested</option><option value="duplicate">Duplicate payment</option><option value="fraudulent">Fraudulent payment</option></select></label><div class="actions span3"><button type="submit" class="secondary">Request Stripe refund</button></div><p class="status-line span3" role="status" id="stripeRefundResult">Refund requests are sent to Stripe; only verified refunds update the order.</p></form>`:'<p class="file-list">Refund requests require a confirmed paid payment.</p>'}</section>`:''}<section class="panel"><div class="panel-title"><h2>Items</h2><p>${(q.items||[]).length} item(s)</p></div>${(q.items||[]).map(i=>`<div class="account-order"><div><strong>${esc(i.label||i.type)}</strong><small>${esc(i.type||'item')}</small></div><strong>${money(i.price_cents||0)}</strong></div>`).join('')}</section><section class="panel"><div class="panel-title"><h2>Order controls</h2><p>Cancellation/refund state is audited. Provider-backed refunds require provider confirmation.</p></div><div class="actions">${o.payment?.provider==='stripe'?'<span class="file-list">Stripe cancellation and refunds require provider verification.</span>':'<button class="secondary" type="button" data-order-state="canceled">Cancel order</button><button class="secondary" type="button" data-order-state="refund_requested">Request refund</button>'}${['test','cash_simulation'].includes(String(o.payment?.provider||''))?'<button class="secondary" type="button" data-order-state="refunded">Mark refunded</button>':''}${physical?'<button class="secondary" type="button" id="retryPod">Retry POD handoff</button>':''}</div></section>${physical?`<section class="panel"><div class="panel-title"><h2>Fulfillment</h2><p>Shipment updates are visible in My Account and can trigger transactional email.</p></div><form id="fulfillmentForm" class="form-grid"><label class="field">Status<select name="status">${['pending','preparing','in_production','shipped','delivered','canceled'].map(x=>`<option value="${x}" ${String(f.status||'pending')===x?'selected':''}>${x.replaceAll('_',' ')}</option>`).join('')}</select></label><label class="field">Carrier<input name="carrier" value="${esc(f.carrier||'')}"></label><label class="field">Tracking number<input name="tracking_number" value="${esc(f.tracking_number||'')}"></label><label class="field span2">Tracking URL<input name="tracking_url" value="${esc(f.tracking_url||'')}" placeholder="https://..."></label><label class="field span3">Customer note<textarea name="note">${esc(f.note||'')}</textarea></label><div class="actions span3"><button class="primary" type="submit">Save fulfillment</button></div><p class="status-line span3" id="fulfillmentStatus"></p></form></section>`:'<section class="panel"><div class="notice">Digital order — no fulfillment update required.</div></section>'}`;$('#backOrders').onclick=renderOrders;
    if(o.payment?.provider==='stripe'){
      const rec=$('#stripeReconcileButton');
      if(rec)rec.onclick=async()=>{const output=$('#stripeReconcileResult');rec.disabled=true;output.textContent='Checking existing Stripe payment and refunds…';try{const result=await api('orders.php',{action:'reconcile_stripe_payment',id});const info=result.reconciliation;output.textContent=[info.checkout,info.payment_status,info.refunds_checked+' refund(s) checked',...(info.warnings||[])].join(' · ');say('Stripe payment reconciliation completed.');}catch(e){output.textContent=e.message;}finally{rec.disabled=false;}};
      const form=$('#stripeRefundForm');
      if(form)form.onsubmit=async e=>{e.preventDefault();const fields=new FormData(form),amountText=String(fields.get('amount')||'').trim(),reason=String(fields.get('reason')||''),cents=Math.round(Number(amountText)*100),status=$('#stripeRefundResult');if(!Number.isSafeInteger(cents)||cents<1||!/^\d+(?:\.\d{1,2})?$/.test(amountText)){status.textContent='Enter an exact positive amount with up to two decimals.';return;}const total=Number(q.total_cents||0),confirmed=Number(o.payment?.refunded_cents||0),pending=Object.values(o.payment?.refund_requests||{}).filter(r=>['requested','pending','requires_action'].includes(r.status)).reduce((n,r)=>n+Number(r.amount_cents||0),0);if(cents>total-confirmed-pending){status.textContent='Amount exceeds the refundable balance after pending refunds.';return;}if(!confirm('Request a real Stripe refund of '+money(cents)+'? Verify amount and customer before proceeding.'))return;const tokenName='stonefellow.refund.retry.'+id;let saved;try{saved=JSON.parse(sessionStorage.getItem(tokenName)||'null')}catch(_){}if(saved&&(saved.amount!==cents||saved.reason!==reason)){status.textContent='A different refund attempt may be pending. Check Stripe status before starting a new request.';return;}const requestKey=saved?.key||('refund_'+(crypto.randomUUID?.()||Date.now().toString(36)+'_'+Math.random().toString(36).slice(2)));sessionStorage.setItem(tokenName,JSON.stringify({key:requestKey,amount:cents,reason}));const button=form.querySelector('[type="submit"]');button.disabled=true;status.textContent='Sending the reviewed refund request…';try{const response=await api('orders.php',{action:'request_stripe_refund',id,amount_cents:cents,reason,request_key:requestKey});sessionStorage.removeItem(tokenName);status.textContent='Stripe accepted the refund request; provider confirmation is pending. '+(response.refund?.status||'pending');say('Stripe refund request submitted.');}catch(e){status.textContent=e.message+' Retrying uses the same request reference to avoid duplicate refunds.';}finally{button.disabled=false;}};
    }$$('[data-order-state]',canvas).forEach(b=>b.onclick=async()=>{if(!confirm('Set order state to '+b.dataset.orderState.replaceAll('_',' ')+'?'))return;try{await api('orders.php',{action:'update_order_status',id,status:b.dataset.orderState});say('Order state updated.');renderOrderEditor(id)}catch(x){alert(x.message)}});if(physical&&$('#retryPod'))$('#retryPod').onclick=async()=>{try{await api('orders.php',{action:'retry_pod',id});say('POD handoff regenerated.');renderOrderEditor(id)}catch(x){alert(x.message)}};if(physical)$('#fulfillmentForm').onsubmit=async e=>{e.preventDefault();const fd=new FormData(e.currentTarget),status=$('#fulfillmentStatus');status.textContent='Saving…';try{await api('orders.php',{action:'update_fulfillment',id,status:fd.get('status'),carrier:fd.get('carrier'),tracking_number:fd.get('tracking_number'),tracking_url:fd.get('tracking_url'),note:fd.get('note')});status.textContent='Fulfillment updated.';say('Order fulfillment updated.')}catch(x){status.textContent=x.message}}}catch(e){canvas.innerHTML=head('ORDER MANAGEMENT',id,e.message,`<button class="secondary" id="backOrders" type="button">Back to orders</button>`);$('#backOrders').onclick=renderOrders}}
  async function renderPod(){canvas.innerHTML=head('PHYSICAL FULFILLMENT','POD Handoffs','Provider-agnostic manufacturing handoffs generated from custom vinyl and cassette orders.')+'<div class="empty">Loading handoffs…</div>';try{const j=await api('pod.php');canvas.innerHTML=head('PHYSICAL FULFILLMENT','POD Handoffs','Provider-agnostic manufacturing handoffs generated from custom vinyl and cassette orders.')+(j.handoffs.length?`<table class="data-table"><thead><tr><th>Order</th><th>Format</th><th>Title</th><th>Side A</th><th>Side B</th><th>Status</th><th>Created</th></tr></thead><tbody>${j.handoffs.map(h=>`<tr><td class="mono">${esc(h.order_id)}</td><td>${esc(h.format)}</td><td>${esc(h.title)}</td><td>${time(h.side_a_seconds)}</td><td>${time(h.side_b_seconds)}</td><td><span class="badge">${esc(h.status)}</span></td><td>${esc((h.created_at||'').replace('T',' ').slice(0,19))}</td></tr>`).join('')}</tbody></table>`:'<div class="empty">No POD handoffs yet.</div>')}catch(e){canvas.innerHTML+=`<div class="empty">${esc(e.message)}</div>`}}

  function renderReleases(){
    canvas.innerHTML=head('RELEASE MANAGEMENT','Releases','Build albums, EPs and singles from the master catalog, inherit artwork from metadata templates, review the package, and control publishing state.',`<button class="primary" id="newRelease" type="button">New release</button>`)+`<section class="panel"><div class="release-grid">${app.releases.length?app.releases.map(releaseCard).join(''):'<div class="empty">No releases yet. Create the first release from your catalog.</div>'}</div></section>`;
    window.SFStreamingAdmin.spotlight();
    $('#newRelease').onclick=()=>renderReleaseForm();$$('[data-release-id]',canvas).forEach(b=>b.onclick=()=>renderReleaseForm(b.dataset.releaseId));
  }
  function releaseCard(r){const cover=r.artwork?.cover||'';return `<button type="button" class="release-card" data-release-id="${esc(r.id)}">${cover?`<img src="../${esc(cover)}" alt="">`:'<div class="release-cover-empty">SF</div>'}<div><small>${esc((r.state||'draft').toUpperCase())} · ${esc(r.type||'album')}</small><strong>${esc(r.title)}</strong><span>${(r.track_ids||[]).length} tracks${r.release_date?' · '+esc(r.release_date):''}</span></div></button>`}
  function releaseArtField(label,key,value=''){return `<div class="art-field"><label class="field">${esc(label)}<input data-art-path="${esc(key)}" value="${esc(value||'')}" readonly placeholder="No artwork selected"></label><div class="art-actions"><button type="button" class="secondary release-art-upload" data-release-art="${esc(key)}">Upload</button>${value?`<img src="../${esc(value)}" alt="${esc(label)} preview">`:''}</div></div>`}
  function renderReleaseForm(id=''){
    const r=id?app.releases.find(x=>x.id===id):null,rel=r||{id:'',title:'',type:'album',state:'draft',release_date:'',catalog_number:'',upc_ean:'',label:'',genre:'',description:'',liner_notes:'',credits:[],archive:{},track_ids:[],featured_track_id:'',digital_price:10,purchasable:true,agent_discoverable:true,public_visible:false,artwork:{}},ra=rel.archive||{};
    app.releaseDraftTracks=[...(rel.track_ids||[])];
    const mediaHtml=window.SFMediaAdmin?.entitySection?.('release',id,{roles:['cover','back','label_a','label_b','social_square','social_story','photo','video','document','archive'],publishRoles:['cover','back','label_a','label_b','social_square','social_story']})||'<div class="empty compact">Media module loading…</div>';
    canvas.innerHTML=`<div class="breadcrumbs"><button type="button" id="backReleases">Releases</button> / ${id?'Edit':'New'} ${id?builderLink(id):''}</div>${head('RELEASE BUILDER',id?'Edit release':'Create release','Arrange catalog tracks, media, archival context and publishing controls as one release object.')}<form id="releaseForm"><div class="form-grid"><label class="field span2">Release title<input id="releaseTitle" value="${esc(rel.title)}" required></label><label class="field">Type<select id="releaseType">${['album','EP','single','demo','live','compilation'].map(x=>`<option value="${x}" ${rel.type===x?'selected':''}>${x}</option>`).join('')}</select></label><label class="field">State<select id="releaseState">${['draft','review','scheduled','published','archived'].map(x=>`<option value="${x}" ${rel.state===x?'selected':''}>${x}</option>`).join('')}</select></label><label class="field">Release date<input id="releaseDate" type="date" value="${esc(rel.release_date)}"></label><label class="field">Catalog number<input id="releaseCatalog" value="${esc(rel.catalog_number)}"></label><label class="field">UPC / EAN<input id="releaseUpc" value="${esc(rel.upc_ean)}"></label><label class="field">Label<input id="releaseLabel" value="${esc(rel.label)}"></label><label class="field">Genre<input id="releaseGenre" value="${esc(rel.genre)}"></label><label class="field">Digital album price<input id="releasePrice" type="number" step=".01" value="${esc(rel.digital_price)}"></label><label class="check-field"><input id="releaseVinylEnabled" type="checkbox" ${rel.vinyl_enabled?'checked':''}> Sell locked album vinyl (print on demand)</label><label class="field">Locked album vinyl price (USD)<input id="releaseVinylPrice" type="number" step=".01" min="0" value="${(Number(rel.vinyl_price_cents||0)/100).toFixed(2)}"></label><label class="field">Last track on Side A (track number)<input id="releaseVinylSideA" type="number" min="1" max="40" value="${Number(rel.vinyl_side_a_count||0)||''}"></label><label class="field span2">Extra album print licenses (copies:price USD)<input id="releaseVinylLicenses" placeholder="1:8.00, 3:20.00, 5:30.00" value="${esc(vinylPackageText(rel.vinyl_license_packages))}"></label><p class="player-note">Album vinyl uses the locked track order and front/back artwork. Each song requires one print license per record; license packs do not include a digital download.</p><label class="field span3">Description<textarea id="releaseDescription">${esc(rel.description)}</textarea></label><label class="field span3">Liner notes<textarea id="releaseLinerNotes">${esc(rel.liner_notes||rel.notes||'')}</textarea></label><label class="field span3">Credits<textarea id="releaseCredits" placeholder="One credit per line">${esc((rel.credits||[]).join('\n'))}</textarea></label><label class="check-field"><input id="releasePurchasable" type="checkbox" ${rel.purchasable!==false?'checked':''}> Purchasable</label><label class="check-field"><input id="releaseAgent" type="checkbox" ${rel.agent_discoverable!==false?'checked':''}> Agent discoverable</label><label class="check-field"><input id="releasePublic" type="checkbox" ${rel.public_visible?'checked':''}> Publicly visible</label></div><section class="form-section"><h3>Archive context</h3><div class="form-grid">${archiveField('Era','release-era',ra.era)}${archiveField('Edition','release-edition',ra.edition)}${archiveField('Original release date','release-original-date',ra.original_release_date,'date')}${archiveField('Reissue of release ID','release-reissue-of',ra.reissue_of)}<div class="notice span3">Release photos, liner-note PDFs, video, alternate/reissue artwork and archival scans are now managed through the Media Library below. Existing legacy archive links are preserved.</div></div></section><section class="form-section"><h3>Release media</h3><p class="hint">Publish the front cover to show it on every song in this release, including the player and lock screen. Individual song artwork stays saved.</p><div id="releaseMediaPanel">${mediaHtml}</div></section><section class="form-section"><div class="panel-title"><h3>Track sequence</h3><p>Use + to add, then ↑ / ↓ to order.</p></div><div class="release-track-layout"><div><div class="eyebrow">CATALOG</div><div id="releaseCatalogTracks" class="track-picker"></div></div><div><div class="eyebrow">RELEASE ORDER</div><div id="releaseTrackOrder" class="track-order"></div></div></div></section><div class="actions" style="margin-top:24px"><button class="primary" type="submit">Save release</button>${id?'<button class="danger" id="deleteRelease" type="button">Delete</button>':''}</div><p id="releaseError" class="form-error"></p></form>`;
    window.SFStreamingAdmin.releaseForm(rel);
    $('#backReleases').onclick=renderReleases;renderReleaseTrackLists();$('#releaseForm').onsubmit=e=>saveRelease(e,id);if(id){
      $('#releaseState').insertAdjacentHTML('beforeend','<option value="hidden">hidden</option>'+(r?.state==='deleted'?'<option value="deleted">deleted (Trash)</option>':''));$('#releaseState').value=r?.state||'draft';
      $('#deleteRelease').textContent='Delete to Trash';
      $('#deleteRelease').insertAdjacentHTML('beforebegin','<button type="button" class="secondary" data-release-lifecycle="hidden">Hide</button><button type="button" class="secondary" data-release-lifecycle="archived">Archive</button><button type="button" class="secondary" data-release-lifecycle="published">Restore / publish</button>');
      $('#deleteRelease').onclick=()=>changeReleaseLifecycle(id,'deleted');
      $$('[data-release-lifecycle]',canvas).forEach(b=>b.onclick=()=>changeReleaseLifecycle(id,b.dataset.releaseLifecycle));
      $('#releaseForm').insertAdjacentHTML('beforeend','<p class="notice">Hide, Archive and Delete to Trash remove the release from public browsing while preserving its track references. Trash can be restored.</p>');
      window.SFMediaAdmin?.bindEntityMedia?.('release',id,{roles:['cover','back','label_a','label_b','social_square','social_story','photo','video','document','archive'],publishRoles:['cover','back','label_a','label_b','social_square','social_story']})
    }
  }
  function renderReleaseTrackLists(){const cat=$('#releaseCatalogTracks'),ord=$('#releaseTrackOrder');if(!cat||!ord)return;cat.innerHTML=app.catalog.map(t=>`<button type="button" class="picker-track" data-add-track="${esc(t.id)}"><span><strong>${esc(t.title)}</strong><small>${esc(t.release||'Unreleased')}</small></span><b>+</b></button>`).join('');ord.innerHTML=app.releaseDraftTracks.length?app.releaseDraftTracks.map((id,i)=>{const t=app.catalog.find(x=>x.id===id);return t?`<div class="ordered-track"><span><b>${String(i+1).padStart(2,'0')}</b> ${esc(t.title)}</span><div><button type="button" data-move-up="${i}" ${i===0?'disabled':''}>↑</button><button type="button" data-move-down="${i}" ${i===app.releaseDraftTracks.length-1?'disabled':''}>↓</button><button type="button" data-remove-track="${i}">×</button></div></div>`:''}).join(''):'<div class="empty compact">No tracks selected.</div>';$$('[data-add-track]',cat).forEach(b=>b.onclick=()=>{app.releaseDraftTracks.push(b.dataset.addTrack);renderReleaseTrackLists()});$$('[data-remove-track]',ord).forEach(b=>b.onclick=()=>{app.releaseDraftTracks.splice(Number(b.dataset.removeTrack),1);renderReleaseTrackLists()});$$('[data-move-up]',ord).forEach(b=>b.onclick=()=>moveReleaseTrack(b.dataset.moveUp,-1));$$('[data-move-down]',ord).forEach(b=>b.onclick=()=>moveReleaseTrack(b.dataset.moveDown,1))}
  function moveReleaseTrack(index,delta){const i=Number(index),j=i+delta;if(i<0||j<0||j>=app.releaseDraftTracks.length)return;[app.releaseDraftTracks[i],app.releaseDraftTracks[j]]=[app.releaseDraftTracks[j],app.releaseDraftTracks[i]];renderReleaseTrackLists()}
  function bindReleaseArtwork(){ $$('.release-art-upload',canvas).forEach(b=>b.onclick=()=>{const inp=document.createElement('input');inp.type='file';inp.accept='image/jpeg,image/png,image/webp';inp.onchange=async()=>{if(!inp.files?.[0])return;const fd=new FormData();fd.append('file',inp.files[0],inp.files[0].name);try{b.disabled=true;b.textContent='Uploading…';const j=await uploadApi('artwork.php',fd);const target=$(`[data-art-path="${b.dataset.releaseArt}"]`,canvas);target.value=j.path;let im=b.parentElement.querySelector('img');if(!im){im=document.createElement('img');b.parentElement.appendChild(im)}im.src='../'+j.path;b.textContent='Replace'}catch(e){alert(e.message)}finally{b.disabled=false}};inp.click()}) }
  async function saveRelease(e,id){
    e.preventDefault();const current=id?app.releases.find(x=>x.id===id):null,art=current?.artwork||{},legacyMedia=current?.archive?.media||[];
    const release={id:id||'',title:$('#releaseTitle').value.trim(),type:$('#releaseType').value,state:$('#releaseState').value,release_date:$('#releaseDate').value,catalog_number:$('#releaseCatalog').value.trim(),upc_ean:$('#releaseUpc').value.trim(),label:$('#releaseLabel').value.trim(),genre:$('#releaseGenre').value.trim(),digital_price:$('#releasePrice').value,description:$('#releaseDescription').value.trim(),liner_notes:$('#releaseLinerNotes').value.trim(),credits:$('#releaseCredits').value.split(/\r?\n/).map(x=>x.trim()).filter(Boolean),archive:{era:$('[data-a="release-era"]',e.currentTarget)?.value||'',edition:$('[data-a="release-edition"]',e.currentTarget)?.value||'',original_release_date:$('[data-a="release-original-date"]',e.currentTarget)?.value||'',reissue_of:$('[data-a="release-reissue-of"]',e.currentTarget)?.value||'',media:legacyMedia},purchasable:$('#releasePurchasable').checked,agent_discoverable:$('#releaseAgent').checked,public_visible:$('#releasePublic').checked,track_ids:[...app.releaseDraftTracks],artwork:art};
    try{
      release.stream_page=e.currentTarget.streamPage();
      release.vinyl_enabled=!!$('#releaseVinylEnabled')?.checked;
      release.vinyl_price_cents=Math.round(Math.max(0,Number($('#releaseVinylPrice')?.value||0))*100);
      release.vinyl_side_a_count=Number($('#releaseVinylSideA')?.value||0);
      release.vinyl_license_packages=parseVinylPackageText($('#releaseVinylLicenses')?.value||'');
    }catch(err){$('#releaseError').textContent=err.message;return}
    try{const j=await api('releases.php',{action:'save',release});await reloadCore();say('Saved release “'+j.release.title+'” as '+j.release.state+'.');renderReleaseForm(j.release.id)}catch(x){$('#releaseError').textContent=x.message}
  }
  async function changeReleaseLifecycle(id,state){
    const verbs={hidden:'Hide',archived:'Archive',deleted:'Delete to Trash',published:'Restore and publish'};
    const release=app.releases.find(r=>r.id===id);
    const confirmed=await window.SFAdminConfirm.ask({title:verbs[state]+' “'+(release?.title||'this release')+'”?',description:'Tracks and historical references will be preserved. Deleted releases stay recoverable in Trash.',actionLabel:verbs[state],danger:state==='deleted'});
    if(!confirmed)return;
    try{await api('releases.php',{action:'lifecycle',id,state,confirmed:true});await reloadCore();say('Release status updated to '+state+'.');renderReleaseForm(id)}catch(err){say(err.message)}
  }

  function showLocation(s){return [s.city,s.region,s.country].filter(Boolean).join(', ')}
  function renderShows(){
    const ordered=[...app.shows].sort((a,b)=>String(b.date||'').localeCompare(String(a.date||'')));
    canvas.innerHTML=head('LIVE ARCHIVE','Shows + Live','Manage upcoming performances and the historical Stonefellow live archive. Setlists and playable show recordings reference the existing catalog.',`<button class="primary" id="newShow" type="button">New show</button>`)+`<section class="panel"><div class="release-grid">${ordered.length?ordered.map(showCard).join(''):'<div class="empty">No shows yet. Add the first Stonefellow performance.</div>'}</div></section>`;
    $('#newShow').onclick=()=>renderShowForm();$$('[data-show-id]',canvas).forEach(b=>b.onclick=()=>renderShowForm(b.dataset.showId));
  }
  function showCard(s){return `<button type="button" class="release-card" data-show-id="${esc(s.id)}">${s.poster?`<img src="../${esc(s.poster)}" alt="">`:'<div class="release-cover-empty">LIVE</div>'}<div><small>${esc((s.status||'scheduled').toUpperCase())} · ${esc(s.date||'DATE TBD')}</small><strong>${esc(s.title||s.venue||'Stonefellow live')}</strong><span>${esc(s.venue||'')}${showLocation(s)?' · '+esc(showLocation(s)):''}</span><span>${esc(s.tour||s.era||'')}</span></div></button>`}
  function renderShowForm(id=''){
    const s=id?app.shows.find(x=>x.id===id):null,sh=s||{id:'',title:'',date:'',status:'scheduled',venue:'',city:'',region:'',country:'US',tour:'',era:'',description:'',archive_notes:'',ticket_url:'',poster:'',public_visible:true,featured:false,setlist_track_ids:[],live_recording_track_ids:[],media:[]};
    const setIds=[...(sh.setlist_track_ids||[])],liveIds=[...(sh.live_recording_track_ids||[])],mediaHtml=window.SFMediaAdmin?.entitySection?.('show',id,{roles:['poster','photo','alternate_audio','video','document','archive'],publishRoles:['poster']})||'<div class="empty compact">Media module loading…</div>';
    canvas.innerHTML=`<div class="breadcrumbs"><button type="button" id="backShows">Shows + Live</button> / ${id?'Edit':'New'}</div>${head('SHOW RECORD',id?'Edit show':'Create show','One canonical performance record connected to Stonefellow catalog tracks and reusable media.')}<form id="showForm"><div class="form-grid"><label class="field span2">Display title<input id="showTitle" value="${esc(sh.title||'')}" placeholder="Optional — defaults to venue"></label><label class="field">Date / time<input id="showDate" type="datetime-local" value="${esc(sh.date||'')}"></label><label class="field">Status<select id="showStatus">${['scheduled','completed','cancelled','postponed','archived'].map(x=>`<option value="${x}" ${sh.status===x?'selected':''}>${x}</option>`).join('')}</select></label><label class="field span2">Venue<input id="showVenue" value="${esc(sh.venue||'')}" required></label><label class="field">City<input id="showCity" value="${esc(sh.city||'')}"></label><label class="field">State / region<input id="showRegion" value="${esc(sh.region||'')}"></label><label class="field">Country<input id="showCountry" value="${esc(sh.country||'')}"></label><label class="field">Tour<input id="showTour" value="${esc(sh.tour||'')}"></label><label class="field">Era<input id="showEra" value="${esc(sh.era||'')}"></label><label class="field span3">Description<textarea id="showDescription">${esc(sh.description||'')}</textarea></label><label class="field span3">Archive / show notes<textarea id="showArchiveNotes">${esc(sh.archive_notes||'')}</textarea></label><label class="field span2">Ticket URL<input id="showTicketUrl" value="${esc(sh.ticket_url||'')}"></label><label class="check-field"><input id="showPublic" type="checkbox" ${sh.public_visible!==false?'checked':''}> Publicly visible</label><label class="check-field"><input id="showFeatured" type="checkbox" ${sh.featured?'checked':''}> Featured show</label></div><section class="form-section"><h3>Setlist</h3><p class="hint">One catalog track ID per line, in performance order.</p><textarea id="showSetlist" class="full-textarea">${esc(setIds.join('\n'))}</textarea></section><section class="form-section"><h3>Playable live recordings</h3><p class="hint">Catalog track IDs for live recordings from this show. These can be played from the public show page.</p><textarea id="showLiveRecordings" class="full-textarea">${esc(liveIds.join('\n'))}</textarea></section><section class="form-section"><h3>Show media</h3><p class="hint">Upload or reuse posters, venue/show photos, live audio, video, setlist scans, ticket stubs, press clippings and documents.</p><div id="showMediaPanel">${mediaHtml}</div></section><div class="actions"><button class="primary" type="submit">Save show</button>${id?'<button class="danger" id="deleteShow" type="button">Delete</button>':''}</div><p id="showError" class="form-error"></p></form>`;
    $('#backShows').onclick=renderShows;$('#showForm').onsubmit=e=>saveShow(e,id);if(id){
      $('#showStatus').insertAdjacentHTML('beforeend','<option value="hidden">hidden</option>'+(s?.status==='deleted'?'<option value="deleted">deleted (Trash)</option>':''));$('#showStatus').value=s?.status||'scheduled';
      $('#deleteShow').textContent='Delete to Trash';
      $('#deleteShow').insertAdjacentHTML('beforebegin','<button type="button" class="secondary" data-show-lifecycle="hidden">Hide</button><button type="button" class="secondary" data-show-lifecycle="archived">Archive</button><button type="button" class="secondary" data-show-lifecycle="restore">Restore / show</button>');
      $('#deleteShow').onclick=()=>changeShowLifecycle(id,'deleted');
      $$('[data-show-lifecycle]',canvas).forEach(b=>b.onclick=()=>changeShowLifecycle(id,b.dataset.showLifecycle));
      $('#showForm').insertAdjacentHTML('beforeend','<p class="notice">Hidden, archived and trashed shows stay in Admin with their historical setlists, ticket offers and recordings preserved.</p>');
      window.SFMediaAdmin?.bindEntityMedia?.('show',id,{roles:['poster','photo','alternate_audio','video','document','archive'],publishRoles:['poster']})
    }
  }
  async function saveShow(e,id){
    e.preventDefault();const lines=v=>String(v||'').split(/\r?\n/).map(x=>x.trim()).filter(Boolean),current=id?app.shows.find(x=>x.id===id):null,media=current?.media||[];
    const show={id:id||'',title:$('#showTitle').value.trim(),date:$('#showDate').value,status:$('#showStatus').value,venue:$('#showVenue').value.trim(),city:$('#showCity').value.trim(),region:$('#showRegion').value.trim(),country:$('#showCountry').value.trim(),tour:$('#showTour').value.trim(),era:$('#showEra').value.trim(),description:$('#showDescription').value.trim(),archive_notes:$('#showArchiveNotes').value.trim(),ticket_url:$('#showTicketUrl').value.trim(),poster:current?.poster||'',public_visible:$('#showPublic').checked,featured:$('#showFeatured').checked,setlist_track_ids:lines($('#showSetlist').value),live_recording_track_ids:lines($('#showLiveRecordings').value),media};
    try{const j=await api('shows.php',{action:'save',show});await reloadCore();say('Saved show at '+j.show.venue+'.');renderShowForm(j.show.id)}catch(x){$('#showError').textContent=x.message}
  }
  async function changeShowLifecycle(id,status){
    const verbs={hidden:'Hide',archived:'Archive',deleted:'Delete to Trash',restore:'Restore'};
    const show=app.shows.find(s=>s.id===id);
    const confirmed=await window.SFAdminConfirm.ask({title:verbs[status]+' “'+(show?.title||show?.venue||'this show')+'”?',description:'Ticket reservations, setlists and recordings remain intact. Deleted shows can be restored from Trash.',actionLabel:verbs[status],danger:status==='deleted'});
    if(!confirmed)return;
    try{await api('shows.php',{action:'lifecycle',id,status,confirmed:true});await reloadCore();say('Show visibility updated.');renderShowForm(id)}catch(err){say(err.message)}
  }

  async function reloadCRM(q=''){const path='crm.php'+(q?'?q='+encodeURIComponent(q):'');const j=await api(path);app.crm={summary:j.summary||{},contacts:j.contacts||[],community_posts:j.community_posts||[],agent_engagements:j.agent_engagements||[]};return j}
  function crmTags(c){try{const x=JSON.parse(c.tags_json||'[]');return Array.isArray(x)?x:[]}catch(_){return[]}}
  function renderCRM(){const s=app.crm.summary||{},contacts=app.crm.contacts||[],posts=app.crm.community_posts||[],eng=app.crm.agent_engagements||[];canvas.innerHTML=head('FAN RELATIONSHIPS','Fans + CRM','One fan record connecting accounts, newsletter consent, purchases, listening, community activity and Agent engagement.',`<button class="secondary" id="crmRefresh" type="button">Refresh</button>`)+`
    <div class="stats crm-stats"><div class="stat"><strong>${Number(s.contacts||0)}</strong><span>Contacts</span></div><div class="stat"><strong>${Number(s.newsletter||0)}</strong><span>Newsletter</span></div><div class="stat"><strong>${Number(s.customers||0)}</strong><span>Customers / members</span></div><div class="stat"><strong>${Number(s.auto_engagements||0)}</strong><span>Agent engagements</span></div></div>
    <section class="panel"><div class="panel-title"><div><h2>Fan contacts</h2><p>CRM stage, consent and account linkage</p></div><div class="crm-search"><input id="crmSearch" placeholder="Search name, email or stage"><button class="secondary" id="crmSearchButton" type="button">Search</button></div></div><div class="table-scroll">${contacts.length?`<table class="data-table crm-table"><thead><tr><th>Fan</th><th>Stage</th><th>Newsletter</th><th>Agent</th><th>Source</th><th>Last engagement</th><th></th></tr></thead><tbody>${contacts.map(c=>`<tr><td><strong>${esc(c.display_name||'Fan')}</strong><div class="file-list">${esc(c.email)}${c.user_id?' · account #'+c.user_id:' · guest/lead'}</div></td><td><span class="badge">${esc(c.status||'lead')}</span></td><td>${Number(c.marketing_opt_in)?'opted in':'—'}</td><td>${Number(c.agent_auto_engage)?'automatic':'off'}</td><td>${esc(c.source||'')}</td><td>${esc((c.last_engaged_at||c.updated_at||'').replace('T',' ').slice(0,19))}</td><td><button class="secondary" type="button" data-crm-contact="${c.id}">Open</button></td></tr>`).join('')}</tbody></table>`:'<div class="empty">No fan contacts yet.</div>'}</div></section>
    <section class="crm-two-col"><div class="panel"><div class="panel-title"><h2>Community moderation</h2><p>${posts.length} recent posts</p></div>${posts.length?posts.slice(0,15).map(p=>`<article class="crm-feed-row"><div><strong>${esc(p.display_name||p.email||'Fan')}</strong><small>${esc((p.created_at||'').replace('T',' ').slice(0,19))} · ${esc(p.status)}</small><p>${esc(p.body_text)}</p></div><div class="actions"><button class="secondary" type="button" data-crm-post="${p.id}" data-status="published">Publish</button><button class="secondary" type="button" data-crm-post="${p.id}" data-status="hidden">Hide</button></div></article>`).join(''):'<div class="empty">No community posts yet.</div>'}</div>
    <div class="panel"><div class="panel-title"><h2>Recent Agent outreach</h2><p>Automatic + Admin-approved</p></div>${eng.length?eng.slice(0,15).map(e=>`<article class="crm-feed-row"><div><strong>${esc(e.display_name||e.email||'Fan')}</strong><small>${esc(e.trigger_type||'engagement')} · ${esc((e.created_at||'').replace('T',' ').slice(0,19))}</small><p>${esc(e.message_text||'')}</p><em>${esc(e.reason||'')}</em></div></article>`).join(''):'<div class="empty">No Agent outreach yet.</div>'}</div></section>`;canvas.insertAdjacentHTML('beforeend','<section class="panel" id="professionalInquiriesPanel"><div class="empty compact">Loading professional inquiries…</div></section>');$('#crmRefresh').onclick=async()=>{await reloadCRM();renderCRM()};$('#crmSearchButton').onclick=async()=>{await reloadCRM($('#crmSearch').value.trim());renderCRM()};$$('[data-crm-contact]',canvas).forEach(b=>b.onclick=()=>renderCRMContact(Number(b.dataset.crmContact)));$$('[data-crm-post]',canvas).forEach(b=>b.onclick=()=>moderateCRMPost(Number(b.dataset.crmPost),b.dataset.status));window.SFInquiriesAdmin?.renderInto?.('professionalInquiriesPanel')}
  async function renderCRMContact(id){try{const j=await api('crm.php?contact_id='+encodeURIComponent(id)),d=j.detail||{},c=d.contact||{},events=d.events||[],brain=d.agent_brain||[],auto=d.agent_engagements||[],activity=d.account_activity||[],merch=d.merch_purchases||[],membership=d.membership||null,tags=crmTags(c),merchSpend=merch.reduce((n,x)=>n+Number(x.subtotal_cents||0),0);canvas.innerHTML=head('FAN CRM','Fan profile','Cross-system relationship timeline with communication consent and Agent history.',`<button class="secondary" id="backCRM" type="button">Back to CRM</button>`)+`<section class="panel"><div class="crm-profile-head"><div><div class="eyebrow">${esc(String(c.status||'lead').toUpperCase())}</div><h2>${esc(c.display_name||'Fan')}</h2><p>${esc(c.email)}${c.user_id?' · linked account #'+c.user_id:' · no linked account'}</p></div><div class="crm-profile-badges"><span class="badge ${Number(c.marketing_opt_in)?'good':''}">Newsletter ${Number(c.marketing_opt_in)?'on':'off'}</span><span class="badge ${Number(c.agent_auto_engage)?'good':''}">Agent ${Number(c.agent_auto_engage)?'auto':'off'}</span>${membership?'<span class="badge '+(membership.active?'good':'')+'">'+esc(membership.active?(membership.badge||membership.package_name||'MEMBER'):'MEMBERSHIP '+membership.status)+'</span>':''}</div></div><form id="crmContactForm" class="form-grid"><label class="field">Stage<select name="status">${['lead','fan','customer','member','inactive'].map(x=>`<option value="${x}" ${c.status===x?'selected':''}>${x}</option>`).join('')}</select></label><div class="crm-consent-readonly"><small>NEWSLETTER CONSENT</small><strong>${Number(c.marketing_opt_in)?'Opted in by fan':'Not opted in'}</strong></div><label class="check-field"><input name="agent_auto_engage" type="checkbox" ${Number(c.agent_auto_engage)?'checked':''}>Allow proactive Agent</label><label class="field span3">Tags<input name="tags" value="${esc(tags.join(', '))}" placeholder="superfan, vinyl, phoenix"></label><label class="field span3">Admin notes<textarea name="notes">${esc(c.notes||'')}</textarea></label><div class="actions span3"><button class="primary" type="submit">Save fan profile</button>${c.user_id?'<button class="secondary" id="crmAgentMessage" type="button">Send Agent message</button>':''}</div></form></section>${membership?'<section class="panel crm-membership"><div class="panel-title"><div><h2>Membership</h2><p>Subscription-backed VIP/member state</p></div><span class="badge '+(membership.active?'good':'')+'">'+esc(membership.status||'none')+'</span></div><div class="stats"><div class="stat"><strong>'+esc(membership.package_name||'—')+'</strong><span>Tier</span></div><div class="stat"><strong>'+esc(membership.badge||'—')+'</strong><span>Badge</span></div><div class="stat"><strong>'+Number(membership.rank||0)+'</strong><span>Rank</span></div><div class="stat"><strong>'+Number(membership.benefits?.merch_discount_percent||0)+'%</strong><span>Merch benefit</span></div></div></section>':''}<section class="panel crm-commerce-history"><div class="panel-title"><div><h2>Merch purchase history</h2><p>${merch.length} line items · ${money(merchSpend)}</p></div></div>${merch.length?'<table class="data-table"><thead><tr><th>Product</th><th>SKU</th><th>Qty</th><th>Spend</th><th>Order</th><th>State</th></tr></thead><tbody>'+merch.map(x=>'<tr><td><strong>'+esc(x.title)+'</strong><div class="file-list">'+esc(x.variant_title||'Base product')+'</div></td><td>'+esc(x.sku||'')+'</td><td>'+Number(x.quantity||0)+'</td><td>'+money(x.subtotal_cents||0)+'</td><td>'+esc(x.order_id)+'</td><td>'+esc(x.inventory_status)+'</td></tr>').join('')+'</tbody></table>':'<div class="empty compact">No merch purchases yet.</div>'}</section><section class="crm-detail-grid"><div class="panel"><div class="panel-title"><h2>CRM timeline</h2><p>${events.length} events</p></div>${events.length?events.map(e=>`<div class="crm-timeline-row"><span></span><div><strong>${esc(e.title||e.event_type)}</strong><small>${esc(e.event_type)} · ${esc((e.created_at||'').replace('T',' ').slice(0,19))}</small></div></div>`).join(''):'<div class="empty">No CRM events.</div>'}</div><div class="panel"><div class="panel-title"><h2>Account activity</h2><p>Canonical account ledger</p></div>${activity.length?activity.slice(0,40).map(e=>`<div class="crm-timeline-row"><span></span><div><strong>${esc(e.title||e.event_type)}</strong><small>${esc((e.created_at||'').replace('T',' ').slice(0,19))}</small></div></div>`).join(''):'<div class="empty">No linked account activity.</div>'}</div><div class="panel"><div class="panel-title"><h2>Agent Brain</h2><p>Decisions + proactive touches</p></div>${auto.length?auto.map(e=>`<div class="crm-agent-row"><strong>${esc(e.trigger_type)}</strong><p>${esc(e.message_text)}</p><small>${esc(e.reason)} · ${esc((e.created_at||'').replace('T',' ').slice(0,19))}</small></div>`).join(''):''}${brain.length?brain.slice(0,30).map(e=>`<div class="crm-agent-row"><strong>${esc(e.route||e.phase)}</strong><p>${esc(e.request_excerpt||e.response_excerpt||'')}</p><small>${esc(e.phase)} · ${esc((e.created_at||'').replace('T',' ').slice(0,19))}</small></div>`).join(''):'<div class="empty">No Agent Brain activity.</div>'}</div></section>`;$('#backCRM').onclick=renderCRM;$('#crmContactForm').onsubmit=e=>saveCRMContact(e,id);const msg=$('#crmAgentMessage');if(msg)msg.onclick=()=>sendCRMAgentMessage(id)}catch(e){canvas.innerHTML=head('FAN CRM','Unavailable',e.message)}}
  async function saveCRMContact(e,id){e.preventDefault();const f=new FormData(e.currentTarget),tags=String(f.get('tags')||'').split(',').map(x=>x.trim()).filter(Boolean);try{await api('crm.php',{action:'update_contact',id,status:f.get('status'),agent_auto_engage:f.get('agent_auto_engage')==='on',tags,notes:f.get('notes')});await reloadCRM();say('Fan CRM profile updated.');renderCRMContact(id)}catch(x){alert(x.message)}}
  async function moderateCRMPost(id,status){try{await api('crm.php',{action:'moderate_post',id,status});await reloadCRM();say('Community post '+status+'.');renderCRM()}catch(e){alert(e.message)}}
  async function sendCRMAgentMessage(id){const message=prompt('Agent message to this fan:','');if(!message)return;try{await api('crm.php',{action:'send_agent_message',id,message});await reloadCRM();say('Agent message delivered and logged.');renderCRMContact(id)}catch(e){alert(e.message)}}

  function renderKnowledge(){
    const folders=app.knowledge.folders||[],files=app.knowledge.files||[];if(app.knowledgeFolder&&!folders.some(f=>f.id===app.knowledgeFolder))app.knowledgeFolder='';const shown=files.filter(f=>(f.folder_id||'')===app.knowledgeFolder);const folderName=app.knowledgeFolder?(folders.find(f=>f.id===app.knowledgeFolder)?.name||'Folder'):'Unfiled';
    canvas.innerHTML=head('AGENT REFERENCE LIBRARY','Knowledge Base','Organize private documents and images for the Stonefellow agent. Files are admin-only unless you explicitly allow the public agent to use them.',`<button class="primary" id="newKnowledgeFolder" type="button">New folder</button>`)+`<div class="knowledge-layout"><aside class="knowledge-folders"><button type="button" data-kfolder="" class="${app.knowledgeFolder===''?'active':''}">Unfiled <span>${files.filter(f=>!f.folder_id).length}</span></button>${folders.map(f=>`<button type="button" data-kfolder="${esc(f.id)}" class="${app.knowledgeFolder===f.id?'active':''}">${esc(f.name)} <span>${files.filter(x=>x.folder_id===f.id).length}</span></button>`).join('')}</aside><section class="knowledge-main"><div class="panel-title"><div><h2>${esc(folderName)}</h2><p>Documents, images and agent reference material</p></div><div class="actions">${app.knowledgeFolder?'<button class="secondary" id="renameKnowledgeFolder" type="button">Rename folder</button><button class="danger" id="deleteKnowledgeFolder" type="button">Delete folder</button>':''}<button class="primary" id="uploadKnowledge" type="button">Upload files</button></div></div><div class="toolbar"><input id="knowledgeSearch" type="search" placeholder="Search indexed knowledge…"><button class="secondary" id="runKnowledgeSearch" type="button">Search</button></div><div id="knowledgeSearchResults"></div><div class="knowledge-files">${shown.length?shown.map(knowledgeFileCard).join(''):'<div class="empty">No files in this folder.</div>'}</div></section></div>`;
    $$('[data-kfolder]',canvas).forEach(b=>b.onclick=()=>{app.knowledgeFolder=b.dataset.kfolder;renderKnowledge()});$('#newKnowledgeFolder').onclick=createKnowledgeFolder;$('#uploadKnowledge').onclick=uploadKnowledgeFiles;if(app.knowledgeFolder){$('#renameKnowledgeFolder').onclick=renameKnowledgeFolder;$('#deleteKnowledgeFolder').onclick=deleteKnowledgeFolder}$$('[data-kdelete]',canvas).forEach(b=>b.onclick=()=>deleteKnowledgeFile(b.dataset.kdelete));$$('[data-kpublic]',canvas).forEach(c=>c.onchange=()=>updateKnowledgeFile(c.dataset.kpublic,{public_agent:c.checked}));$$('[data-krename]',canvas).forEach(b=>b.onclick=()=>renameKnowledgeFile(b.dataset.krename));$('#runKnowledgeSearch').onclick=searchKnowledge;$('#knowledgeSearch').onkeydown=e=>{if(e.key==='Enter'){e.preventDefault();searchKnowledge()}}
  }
  function knowledgeFileCard(f){const icon=f.type==='image'?'IMAGE':'DOC';return `<article class="knowledge-file"><div><small>${icon} · ${esc((f.extension||'').toUpperCase())}</small><strong>${esc(f.name)}</strong><span>${Math.max(1,Math.round((f.size||0)/1024))} KB · ${f.text_indexed?'text indexed':'stored'}</span></div><label class="check-field"><input type="checkbox" data-kpublic="${esc(f.id)}" ${f.public_agent?'checked':''}> Public agent may use</label><div class="actions"><button class="secondary" data-krename="${esc(f.id)}" type="button">Rename</button><button class="danger" data-kdelete="${esc(f.id)}" type="button">Delete</button></div></article>`}
  async function createKnowledgeFolder(){const name=prompt('Folder name');if(!name)return;const j=await api('knowledge.php',{action:'folder_create',name});app.knowledge=j.knowledge;app.knowledgeFolder=j.knowledge.folders.at(-1)?.id||'';say('Knowledge folder created.');renderKnowledge()}
  async function renameKnowledgeFolder(){const f=(app.knowledge.folders||[]).find(x=>x.id===app.knowledgeFolder);const name=prompt('Folder name',f?.name||'');if(!name)return;const j=await api('knowledge.php',{action:'folder_rename',id:app.knowledgeFolder,name});app.knowledge=j.knowledge;renderKnowledge()}
  async function deleteKnowledgeFolder(){const f=(app.knowledge.folders||[]).find(x=>x.id===app.knowledgeFolder);if(!confirm('Delete “'+(f?.name||'folder')+'” and every file inside it?'))return;const j=await api('knowledge.php',{action:'folder_delete',id:app.knowledgeFolder});app.knowledge=j.knowledge;app.knowledgeFolder='';say('Knowledge folder deleted.');renderKnowledge()}
  function uploadKnowledgeFiles(){const inp=document.createElement('input');inp.type='file';inp.multiple=true;inp.accept='.txt,.md,.pdf,.doc,.docx,.rtf,.csv,.json,.html,.htm,.jpg,.jpeg,.png,.webp,.gif';inp.onchange=async()=>{for(const file of [...(inp.files||[])]){const fd=new FormData();fd.append('folder_id',app.knowledgeFolder);fd.append('file',file,file.name);say('Uploading '+file.name+'…');let j;try{j=await uploadApi('knowledge-upload.php',fd)}catch(e){alert(e.message);break}app.knowledge=j.knowledge}say('Knowledge upload complete.');renderKnowledge()};inp.click()}
  async function updateKnowledgeFile(id,patch){const j=await api('knowledge.php',{action:'file_update',id,...patch});app.knowledge=j.knowledge;say(patch.public_agent?'This file is now available to the public Stonefellow agent.':'This file is private to Admin.')}
  async function renameKnowledgeFile(id){const f=(app.knowledge.files||[]).find(x=>x.id===id),name=prompt('File display name',f?.name||'');if(!name)return;const j=await api('knowledge.php',{action:'file_update',id,name});app.knowledge=j.knowledge;renderKnowledge()}
  async function deleteKnowledgeFile(id){const f=(app.knowledge.files||[]).find(x=>x.id===id);if(!confirm('Delete “'+(f?.name||'file')+'”?'))return;const j=await api('knowledge.php',{action:'file_delete',id});app.knowledge=j.knowledge;renderKnowledge()}
  async function searchKnowledge(){const q=$('#knowledgeSearch').value.trim(),host=$('#knowledgeSearchResults');if(!q){host.innerHTML='';return}try{const j=await api('knowledge.php',{action:'search',query:q});host.innerHTML=j.hits?.length?`<div class="search-results">${j.hits.map(h=>`<div><strong>${esc(h.name)}</strong><small>${h.public_agent?'PUBLIC AGENT':'ADMIN ONLY'}</small><p>${esc(h.snippet||'No text preview available.')}</p></div>`).join('')}</div>`:'<div class="notice">No indexed knowledge matched that search.</div>';say('Found '+(j.hits?.length||0)+' knowledge result'+((j.hits?.length||0)===1?'':'s')+'.')}catch(e){host.innerHTML='<div class="notice">'+esc(e.message)+'</div>'}}
  function userPackageOptions(selected=0){return '<option value="0">No package selected</option>'+app.packages.filter(p=>Number(p.is_active)!==0).map(p=>`<option value="${p.id}" ${Number(selected)===Number(p.id)?'selected':''}>${esc(p.name)}</option>`).join('')}
  function renderUsers(){
    const users=app.users||[],packageOptions=app.packages.filter(p=>Number(p.is_active)!==0).map(p=>`<option value="${p.id}">${esc(p.name)}</option>`).join('');
    canvas.innerHTML=head('ACCOUNTS + AI ACCESS','User Management','Create and manage accounts, complimentary packages, free Active Tokens, and usage.', '<button class="primary" type="button" id="createUser">+ Create User</button>')+
      '<section class="panel"><div class="panel-title"><div><h2>Accounts + AI usage</h2><p>Ledger-measured Active Token activity. Admin accounts use the existing unlimited allowance.</p></div><label class="field">Period<select id="userUsageDays"><option value="7">7 days</option><option value="30" selected>30 days</option><option value="90">90 days</option></select></label></div><div id="userUsageSummary" class="stats"><div class="empty">Loading account usage…</div></div><div id="userProviderUsage" class="table-scroll"></div></section>'+
      `<section class="panel"><label class="field">Search users<input id="userSearch" type="search" placeholder="Name, email, role or package"></label><div class="table-scroll"><table class="data-table"><thead><tr><th>User</th><th>Active Tokens</th><th>Package</th><th>Role</th><th>Status</th><th>Actions</th></tr></thead><tbody id="userRows">${users.map(u=>`<tr data-user-search="${esc([u.display_name,u.email,u.role,u.subscription?.package_name].join(' ').toLowerCase())}"><td><strong>${esc(u.display_name)}</strong><div class="file-list">${esc(u.email)} · ${u.email_verified?'verified':'unverified'} · ${Number(u.active_sessions||0)} sessions</div></td><td><strong>${u.role==='admin'?'Unlimited':Number(u.active_tokens||0).toLocaleString()}</strong><div class="file-list">${esc(u.subscription?.status||'no plan')}</div></td><td>${esc(u.subscription?.package_name||'—')}</td><td><select data-user-role="${u.id}"><option value="user" ${u.role==='user'?'selected':''}>User</option><option value="admin" ${u.role==='admin'?'selected':''}>Administrator</option></select></td><td><select data-user-status="${u.id}"><option value="active" ${u.status==='active'?'selected':''}>Active</option><option value="disabled" ${u.status==='disabled'?'selected':''}>Disabled</option></select></td><td><button class="secondary" type="button" data-manage-user="${u.id}">Manage</button><button class="secondary" type="button" data-grant-tokens="${u.id}">Grant tokens</button><select data-package-user="${u.id}"><option value="">Assign package…</option>${packageOptions}</select></td></tr>`).join('')}</tbody></table></div><p id="userSearchEmpty" class="empty" hidden>No users match that search.</p></section>`;
    $('#createUser').onclick=renderCreateUser;
    $('#userUsageDays').onchange=loadUserUsageSummary;
    loadUserUsageSummary();
    $('#userSearch').oninput=e=>{const needle=e.target.value.trim().toLowerCase();let shown=0;$$('[data-user-search]',canvas).forEach(row=>{row.hidden=!row.dataset.userSearch.includes(needle);if(!row.hidden)shown++});$('#userSearchEmpty').hidden=shown>0};
    $$('[data-manage-user]',canvas).forEach(b=>b.onclick=()=>renderUserDetail(Number(b.dataset.manageUser)));
    $$('[data-user-role]',canvas).forEach(x=>x.onchange=()=>updateUser(x.dataset.userRole));
    $$('[data-user-status]',canvas).forEach(x=>x.onchange=()=>updateUser(x.dataset.userStatus));
    $$('[data-grant-tokens]',canvas).forEach(b=>b.onclick=()=>grantTokens(Number(b.dataset.grantTokens)));
    $$('[data-package-user]',canvas).forEach(x=>x.onchange=()=>assignPackage(Number(x.dataset.packageUser),Number(x.value)));
  }
  async function loadUserUsageSummary(){
    const days=Number($('#userUsageDays')?.value||30),host=$('#userUsageSummary');if(!host)return;
    try{
      const j=await api('users.php?summary=1&days='+days),r=j.report||{},a=r.accounts||{},u=r.usage||{};
      if($('#userUsageSummary')!==host||Number($('#userUsageDays')?.value||30)!==days)return;
      const stat=(value,label)=>`<div class="stat"><strong>${Number(value||0).toLocaleString()}</strong><span>${esc(label)}</span></div>`;
      host.innerHTML=stat(a.total,'Accounts')+stat(a.active,'Active users')+stat(a.low_balance,'At or below 1,000 tokens')+stat(u.tokens_consumed,'AI tokens consumed')+stat(u.free_tokens_granted,'Free tokens granted')+stat(u.package_tokens_granted,'Package tokens granted');
      const providers=$('#userProviderUsage');if(providers)providers.innerHTML='<h3>Usage by feature</h3><table class="data-table"><thead><tr><th>Feature</th><th>Requests</th><th>Active Tokens</th></tr></thead><tbody>'+((r.features||[]).map(f=>`<tr><td>${esc(f.feature)}</td><td>${Number(f.events||0).toLocaleString()}</td><td>${Number(f.consumed||0).toLocaleString()}</td></tr>`).join('')||'<tr><td colspan="3">No metered feature usage.</td></tr>')+'</tbody></table><h3>Provider + model usage</h3><table class="data-table"><thead><tr><th>Provider</th><th>Model</th><th>Active Tokens</th><th>Input</th><th>Output</th><th>Voice chars</th></tr></thead><tbody>'+((r.providers||[]).map(p=>`<tr><td>${esc(p.provider||'Unknown')}</td><td>${esc(p.model||'—')}</td><td>${Number(p.consumed||0).toLocaleString()}</td><td>${Number(p.input_tokens||0).toLocaleString()}</td><td>${Number(p.output_tokens||0).toLocaleString()}</td><td>${Number(p.voice_chars||0).toLocaleString()}</td></tr>`).join('')||'<tr><td colspan="6">No provider usage in this period.</td></tr>')+'</tbody></table>';
    }catch(err){if($('#userUsageSummary')===host&&Number($('#userUsageDays')?.value||30)===days)host.innerHTML='<div class="notice">Usage overview unavailable. '+esc(err.message)+'</div>'}
  }
  function renderCreateUser(){
    canvas.innerHTML=head('USER MANAGEMENT','Create User','Create a secure account, optionally assign a complimentary package and send a one-time invitation.','<button class="secondary" id="backUsers" type="button">Back to Users</button>')+
      `<section class="panel"><form id="createUserForm" class="form-grid"><label class="field">Display name<input name="display_name" maxlength="100" required autocomplete="name"></label><label class="field">Email<input name="email" type="email" required autocomplete="off"></label><label class="field">Role<select name="role"><option value="user">User</option><option value="admin">Administrator</option></select></label><label class="field">Complimentary package<select name="package_id">${userPackageOptions()}</select></label><label class="field">Initial free Active Tokens<input name="free_tokens" type="number" min="0" max="100000000" step="1" value="0"></label><label class="field span2">Grant reason<input name="grant_reason" maxlength="180" placeholder="Required when granting free tokens"></label><label class="check-field span2"><input name="send_invite" type="checkbox" checked> Send secure account invitation (set password)</label><div class="notice span3">The user chooses their own password through a one-time link. No password is shown to administrators. Complimentary package allocations and one-time free token grants are tracked separately.</div><div class="actions span3"><button class="primary" type="submit" id="saveNewUser">Create User</button><button class="secondary" type="button" id="cancelNewUser">Cancel</button></div><p class="status-line span3" id="newUserStatus"></p></form></section>`;
    $('#backUsers').onclick=renderUsers;$('#cancelNewUser').onclick=renderUsers;
    $('#createUserForm').onsubmit=async e=>{
      e.preventDefault();const form=e.currentTarget,d=new FormData(form),role=String(d.get('role')),freeTokens=Number(d.get('free_tokens')||0),status=$('#newUserStatus'),button=$('#saveNewUser');
      if(role==='admin'&&!confirm('Create a new administrator with full platform access?'))return;
      if(freeTokens>0&&!String(d.get('grant_reason')||'').trim()){status.textContent='A reason is required for free tokens.';return}
      button.disabled=true;status.textContent='Creating account…';
      try{
        const j=await api('users.php',{action:'create',display_name:d.get('display_name'),email:d.get('email'),role,confirm_admin:role==='admin',package_id:Number(d.get('package_id')||0),free_tokens:freeTokens,grant_reason:d.get('grant_reason'),send_invite:d.get('send_invite')==='on'});
        await reloadCore();say('User created. Invitation: '+esc(j.invitation_status||'not requested')+'.');
        if(j.warnings?.length)alert(j.warnings.join('\n'));
        await renderUserDetail(Number(j.id));
      }catch(err){status.textContent=err.message;button.disabled=false}
    };
  }
  function userImageQuotaSummary(user){
    const cap=user.image_daily_cap;
    const source=user.image_daily_cap_override==null?'default':'custom';
    const usage=user.image_attempts_today==null?'':` · ${Number(user.image_attempts_today).toLocaleString()} paid attempts today (UTC)`;
    if(cap===0)return 'Image generation disabled for this account'+usage;
    if(cap===null)return `Unlimited daily image generation (${source})`+usage;
    return `Current limit · ${cap} per UTC day (${source})`+usage;
  }
  function userImageQuotaPlaceholder(user){
    const cap=user.image_default_daily_cap;
    return cap===null?'Default (unlimited)':`Default (${cap})`;
  }
  async function renderUserDetail(id,offset=0){
    let j;try{j=await api('users.php?id='+encodeURIComponent(id)+'&offset='+encodeURIComponent(offset))}catch(e){alert(e.message);renderUsers();return}
    const u=j.user||{},ent=j.entitlement||{},sub=ent.subscription||{},stats=j.usage_30d||{},ledger=j.ledger||[],providers=j.by_provider||[],features=j.by_feature||[];
    canvas.innerHTML=head('USER MANAGEMENT','Manage '+(u.display_name||'User'),'Account, subscription, grant history, and AI usage audit.','<button class="secondary" id="backUserList" type="button">Back to Users</button>')+
      `<div class="stats"><div class="stat"><strong>${u.role==='admin'?'Unlimited':Number(ent.balance||0).toLocaleString()}</strong><span>Active Tokens</span></div><div class="stat"><strong>${Number(stats.consumed||0).toLocaleString()}</strong><span>Used · last 30 days</span></div><div class="stat"><strong>${Number(stats.free_grants||0).toLocaleString()}</strong><span>Free tokens granted · 30 days</span></div><div class="stat"><strong>${Number(stats.events||0)}</strong><span>Ledger events · 30 days</span></div></div>`+
      `<section class="panel"><div class="panel-title"><div><h2>Account</h2><p>${esc(u.email)} · Joined ${esc((u.created_at||'').slice(0,10))} · ${u.active_sessions||0} active sessions</p></div></div><form id="manageUserForm" class="form-grid"><label class="field">Display name<input name="display_name" value="${esc(u.display_name)}" required maxlength="100"></label><label class="field">Role<select name="role"><option value="user" ${u.role==='user'?'selected':''}>User</option><option value="admin" ${u.role==='admin'?'selected':''}>Administrator</option></select></label><label class="field">Status<select name="status"><option value="active" ${u.status==='active'?'selected':''}>Active</option><option value="disabled" ${u.status==='disabled'?'selected':''}>Disabled</option></select></label><div class="actions span3"><button class="primary" type="submit">Save account</button><button class="secondary" id="userInvite" type="button">Send invitation</button>${u.email_verified?'':'<button class="secondary" id="userVerify" type="button">Send verification</button>'}<button class="secondary" id="userRevokeSessions" type="button">Sign out sessions</button></div><p class="status-line span3" id="manageUserStatus"></p></form></section>`+
      `<section class="panel">
        <div class="panel-title"><div><h2>Image generation</h2><p id="userImageQuotaSummary">${esc(userImageQuotaSummary(u))}</p></div></div>
        <form id="userImageQuotaForm" class="form-grid">
          <label class="field">Daily image limit override<input name="image_daily_cap_override" type="number" min="0" max="50" step="1" value="${esc(u.image_daily_cap_override??'')}" placeholder="${esc(userImageQuotaPlaceholder(u))}" aria-describedby="userImageQuotaHint"></label>
          <div class="actions"><button class="secondary" type="submit">Save image limit</button></div>
          <p class="hint span3" id="userImageQuotaHint">Leave blank to use the AI Image Studio default for ${u.role==='admin'?'administrator':'listener'} accounts. Enter 0 to disable paid image generation for this account. Image Studio and canvas requests count toward the same account limit, which resets at midnight UTC.</p>
          <p class="status-line span3" id="userImageQuotaStatus" role="status"></p>
        </form>
      </section>`+
      `<section class="panel"><div class="panel-title"><div><h2>Package + Free Tokens</h2><p>Current package: ${esc(sub.package_name||'None')} · ${esc(sub.status||'not enrolled')}</p></div></div><div class="form-grid"><label class="field">Assign complimentary package<select id="manageUserPackage">${userPackageOptions(sub.package_id||0)}</select></label><div class="actions"><button class="secondary" id="applyUserPackage" type="button">Apply package</button></div><label class="field">Free token top-up<input id="manageGrantAmount" type="number" min="1" max="100000000" step="1" placeholder="e.g. 10000"></label><label class="field span2">Grant reason<input id="manageGrantReason" maxlength="180" placeholder="Promotion, testing, goodwill…"></label><div class="actions span3"><button class="primary" id="manageGrant" type="button">Grant free tokens</button></div><p class="status-line span3" id="manageGrantStatus"></p></div></section>`+
      `<section class="panel"><div class="panel-title"><div><h2>AI usage · last 30 days</h2><p>Input: ${Number(stats.input_tokens||0).toLocaleString()} · Output: ${Number(stats.output_tokens||0).toLocaleString()} · Voice characters: ${Number(stats.voice_chars||0).toLocaleString()}</p></div></div><div class="table-scroll"><h3>Feature usage</h3><table class="data-table"><thead><tr><th>Feature</th><th>Requests</th><th>Consumed</th></tr></thead><tbody>${features.map(f=>`<tr><td>${esc(f.feature)}</td><td>${Number(f.events||0).toLocaleString()}</td><td>${Number(f.consumed||0).toLocaleString()}</td></tr>`).join('')||'<tr><td colspan="3">No feature usage.</td></tr>'}</tbody></table><h3>Provider usage</h3><table class="data-table"><thead><tr><th>Provider</th><th>Model</th><th>Consumed</th><th>Input</th><th>Output</th><th>Voice chars</th></tr></thead><tbody>${providers.map(p=>`<tr><td>${esc(p.provider||'Local')}</td><td>${esc(p.model||'—')}</td><td>${Number(p.consumed||0).toLocaleString()}</td><td>${Number(p.input_tokens||0).toLocaleString()}</td><td>${Number(p.output_tokens||0).toLocaleString()}</td><td>${Number(p.voice_chars||0).toLocaleString()}</td></tr>`).join('')||'<tr><td colspan="6">No metered usage in this period.</td></tr>'}</tbody></table></div></section>`+
      `<section class="panel"><div class="panel-title"><div><h2>Token ledger</h2><p>Each credit, debit and package allocation is recorded separately.</p></div></div><div class="table-scroll"><table class="data-table"><thead><tr><th>Date</th><th>Type</th><th>Change</th><th>Balance</th><th>Source</th><th>Reason</th></tr></thead><tbody>${ledger.map(x=>`<tr><td>${esc((x.created_at||'').replace('T',' ').slice(0,19))}</td><td>${esc(x.entry_type)}</td><td>${Number(x.delta)>0?'+':''}${Number(x.delta||0).toLocaleString()}</td><td>${Number(x.balance_after||0).toLocaleString()}</td><td>${esc(x.source||x.provider||'—')}</td><td>${esc(x.note||'—')}</td></tr>`).join('')||'<tr><td colspan="6">No token history.</td></tr>'}</tbody></table></div><div class="actions">${offset>0?'<button type="button" class="secondary" id="ledgerNewer">Newer entries</button>':''}${ledger.length===100?'<button type="button" class="secondary" id="ledgerOlder">Older entries</button>':''}</div></section>`;
    $('#backUserList').onclick=renderUsers;
    $('#userImageQuotaForm').onsubmit=async e=>{
      e.preventDefault();
      const form=e.currentTarget,input=form.elements.image_daily_cap_override,button=$('button[type="submit"]',form);
      if(button.disabled||!input.reportValidity())return;
      const override=input.value===''?null:input.valueAsNumber;
      const status=$('#userImageQuotaStatus'),summary=$('#userImageQuotaSummary');
      button.disabled=true;input.disabled=true;status.textContent='Saving image limit…';
      try{
        const {user}=await api('users.php',{action:'save_image_quota',id,image_daily_cap_override:override});
        input.value=user.image_daily_cap_override??'';
        input.placeholder=userImageQuotaPlaceholder(user);
        summary.textContent=userImageQuotaSummary(user);
        status.textContent='Image limit saved.';
      }catch(err){status.textContent=err.message}
      finally{input.disabled=false;button.disabled=false}
    };
    $('#manageUserForm').onsubmit=async e=>{e.preventDefault();const f=new FormData(e.currentTarget),role=String(f.get('role')),confirmAdmin=role==='admin'&&u.role!=='admin';if(confirmAdmin&&!confirm('Grant this user full administrator access?'))return;try{await api('users.php',{action:'update',id,display_name:f.get('display_name'),role,status:f.get('status'),confirm_admin:confirmAdmin});await reloadCore();say('Account updated.');renderUserDetail(id)}catch(err){$('#manageUserStatus').textContent=err.message}};
    $('#userInvite').onclick=async()=>{try{const r=await api('users.php',{action:'invite',id});say('Invitation status: '+(r.delivery_status||'queued'))}catch(err){$('#manageUserStatus').textContent=err.message}};
    const verify=$('#userVerify');if(verify)verify.onclick=async()=>{try{await api('users.php',{action:'send_verification',id});say('Verification requested.')}catch(err){$('#manageUserStatus').textContent=err.message}};
    $('#userRevokeSessions').onclick=()=>revokeUserSessions(id);
    $('#applyUserPackage').onclick=async()=>{const packageId=Number($('#manageUserPackage').value||0);if(!packageId){$('#manageGrantStatus').textContent='Choose a package first.';return}if(!confirm('Assign this complimentary package?'))return;try{await assignPackage(id,packageId);await renderUserDetail(id)}catch(err){$('#manageGrantStatus').textContent=err.message}};
    $('#manageGrant').onclick=async()=>{const amount=Number($('#manageGrantAmount').value||0),note=$('#manageGrantReason').value.trim();if(!Number.isSafeInteger(amount)||amount<1||amount>100000000||!note){$('#manageGrantStatus').textContent='Enter a valid amount and grant reason.';return}if(!confirm('Grant '+amount.toLocaleString()+' free tokens to '+u.display_name+'?'))return;await submitUserTokenGrant(id,amount,note,'#manageGrantStatus',()=>renderUserDetail(id))};
    const older=$('#ledgerOlder'),newer=$('#ledgerNewer');if(older)older.onclick=()=>renderUserDetail(id,offset+100);if(newer)newer.onclick=()=>renderUserDetail(id,Math.max(0,offset-100));
  }
  async function revokeUserSessions(id){if(!confirm('Sign this user out on every device?'))return;try{await api('users.php',{action:'revoke_sessions',id});await reloadCore();say('User sessions revoked.');renderUsers()}catch(e){alert(e.message)}}
  const pendingUserGrants=new Map();
  async function submitUserTokenGrant(id,amount,note,statusSelector,onSuccess){
    const prior=pendingUserGrants.get(id);
    if(prior?.inFlight)return;
    const same=prior&&prior.amount===amount&&prior.note===note;
    const requestId=same?prior.requestId:crypto.randomUUID();
    pendingUserGrants.set(id,{amount,note,requestId,inFlight:true});
    try{
      const result=await api('users.php',{action:'grant_tokens',id,amount,note,request_id:requestId});
      pendingUserGrants.delete(id);await reloadCore();
      say(result.applied===false?'This grant was already applied.':'Free Active Tokens granted.');onSuccess();
    }catch(err){pendingUserGrants.set(id,{amount,note,requestId,inFlight:false});const status=statusSelector?$(statusSelector):null;if(status)status.textContent=err.message+' · Retry with the same amount and reason to safely reuse this request.';else alert(err.message+' Retry will reuse this grant request.')}
  }
  async function grantTokens(id){const prior=pendingUserGrants.get(id),amount=prior?.amount??Number(prompt('How many free Active Tokens should be granted?','10000'));if(!Number.isSafeInteger(amount)||amount<1||amount>100000000)return;const note=prior?.note??prompt('Reason for this complimentary token grant (required):','Promotional credit');if(!note?.trim())return;if(!confirm((prior?'Retry':'Grant')+' '+amount.toLocaleString()+' free tokens?'))return;await submitUserTokenGrant(id,amount,note.trim(),null,renderUsers)}
  async function assignPackage(id,packageId){if(!packageId)return;try{await api('users.php',{action:'assign_package',id,package_id:packageId});await reloadCore();say('Package assigned and allocation applied.');renderUsers()}catch(e){alert(e.message)}}
  async function sendUserVerification(id){try{const j=await api('users.php',{action:'send_verification',id});say(j.message||'Verification email queued.');await reloadCore();renderUsers()}catch(e){alert(e.message)}}

  function renderPackages(){canvas.innerHTML=head('MEMBERSHIP + AI ACCESS','Monthly Packages','Build the public plans used by account onboarding. Each package can include monthly Active Tokens and its own free-trial allowance.',`<button class="primary" id="newPackage" type="button">New package</button>`)+`<section class="panel"><div class="template-grid">${app.packages.map(p=>`<button type="button" class="template-card" data-package-id="${p.id}"><small>${Number(p.is_public)?'PUBLIC':'HIDDEN'} · ${Number(p.is_active)?'ACTIVE':'DISABLED'}</small><strong>${esc(p.name)}</strong><p>${money(p.monthly_price_cents)}/month · ${Number(p.monthly_tokens||0).toLocaleString()} tokens/month</p><span>${Number(p.trial_days||0)}-day trial · ${Number(p.trial_tokens||0).toLocaleString()} trial tokens</span><small>Agent access ${p.membership?.agent_access?'on':'off'}</small></button>`).join('')||'<div class="empty">No packages yet.</div>'}</div></section>`;$('#newPackage').onclick=()=>renderPackageForm();$$('[data-package-id]',canvas).forEach(b=>b.onclick=()=>renderPackageForm(Number(b.dataset.packageId)))}
  function bindAgentAccess(form,choice){
    const {agent_access:box,monthly_tokens:monthly,trial_tokens:trial}=form.elements;
    const reset=form.querySelector('[data-agent-default]');
    const update=()=>{
      box.checked=choice??(Number(monthly.value)>0||Number(trial.value)>0);
      reset.hidden=choice==null;
    };
    monthly.addEventListener('input',update);
    trial.addEventListener('input',update);
    box.addEventListener('change',()=>{choice=box.checked;update()});
    reset.addEventListener('click',()=>{choice=null;update();box.focus()});
    update();
    return ()=>choice??null;
  }
  function renderPackageForm(id=0){const p=app.packages.find(x=>Number(x.id)===Number(id))||{id:0,name:'',slug:'',description:'',monthly_price_cents:0,monthly_tokens:0,trial_days:0,trial_tokens:0,is_public:1,is_active:1,is_featured:0,sort_order:0,features:[],provider_price_id:'',membership:{enabled:false,rank:0,badge:'',benefits:{merch_discount_percent:0,early_access_days:0,vip_access:false,priority_presale:false,member_content:false,exclusive_downloads:false,member_only_offers:false}}};canvas.innerHTML=head('PACKAGE BUILDER',id?'Edit package':'New package','Public packages appear on the Plans page and in create-account onboarding.')+`<section class="panel"><form id="packageForm" class="form-grid"><label class="field">Name<input name="name" value="${esc(p.name)}" required></label><label class="field">Slug<input name="slug" value="${esc(p.slug||'')}"></label><label class="field">Monthly price ($)<input name="price" type="number" min="0" step="0.01" value="${(Number(p.monthly_price_cents||0)/100).toFixed(2)}"></label><label class="field">Monthly Active Tokens<input name="monthly_tokens" type="number" min="0" value="${Number(p.monthly_tokens||0)}"></label><label class="field">Trial days<input name="trial_days" type="number" min="0" value="${Number(p.trial_days||0)}"></label><label class="field">Trial tokens<input name="trial_tokens" type="number" min="0" value="${Number(p.trial_tokens||0)}"></label><div class="span3"><div class="actions"><label class="check-field"><input name="agent_access" type="checkbox" aria-describedby="agentAccessHint">Agent access</label><button type="button" data-agent-default hidden>Use default</button></div><small id="agentAccessHint">On by default for packages with monthly or trial tokens. Token limits still apply.</small></div><label class="field span3">Stripe Price ID<input name="provider_price_id" value="${esc(p.provider_price_id||'')}" placeholder="price_... — required only for production Stripe subscriptions"></label><label class="field span3">Description<textarea name="description">${esc(p.description||'')}</textarea></label><label class="field span3">Features — one per line<textarea name="features">${esc((p.features||[]).join('\n'))}</textarea></label><div class="span3 membership-package-box"><div class="panel-title"><div><h3>Membership / VIP benefits</h3><p>This package can also act as a fan membership tier.</p></div></div><div class="form-grid"><label class="check-field"><input name="membership_enabled" type="checkbox" ${p.membership?.enabled?'checked':''}>Membership tier</label><label class="field">Tier rank<input name="membership_rank" type="number" min="0" max="1000" value="${Number(p.membership?.rank||0)}"></label><label class="field">Badge / tier label<input name="membership_badge" value="${esc(p.membership?.badge||'')}" placeholder="VIP, Backstage, Founding Member"></label><label class="field">Merch discount %<input name="merch_discount_percent" type="number" min="0" max="100" value="${Number(p.membership?.benefits?.merch_discount_percent||0)}"></label><label class="field">Early access days<input name="early_access_days" type="number" min="0" max="365" value="${Number(p.membership?.benefits?.early_access_days||0)}"></label><label class="check-field"><input name="vip_access" type="checkbox" ${p.membership?.benefits?.vip_access?'checked':''}>VIP access</label><label class="check-field"><input name="priority_presale" type="checkbox" ${p.membership?.benefits?.priority_presale?'checked':''}>Priority presale</label><label class="check-field"><input name="member_content" type="checkbox" ${p.membership?.benefits?.member_content?'checked':''}>Member content</label><label class="check-field"><input name="exclusive_downloads" type="checkbox" ${p.membership?.benefits?.exclusive_downloads?'checked':''}>Exclusive downloads</label><label class="check-field"><input name="member_only_offers" type="checkbox" ${p.membership?.benefits?.member_only_offers?'checked':''}>Member-only offers</label></div></div><label class="check-field"><input name="is_public" type="checkbox" ${Number(p.is_public)?'checked':''}>Public</label><label class="check-field"><input name="is_active" type="checkbox" ${Number(p.is_active)?'checked':''}>Active</label><label class="check-field"><input name="is_featured" type="checkbox" ${Number(p.is_featured)?'checked':''}>Featured</label><div class="actions span3"><button class="primary" type="submit">Save package</button><button class="secondary" id="backPackages" type="button">Back</button>${id?'<button class="danger" id="deletePackage" type="button">Delete</button>':''}</div><p id="packageError" class="form-error span3"></p></form></section>`;$('#backPackages').onclick=renderPackages;const agentChoice=bindAgentAccess($('#packageForm'),p.agent_access);$('#packageForm').onsubmit=async e=>{e.preventDefault();const f=new FormData(e.currentTarget);try{await api('packages.php',{action:'save',id:Number(id)||0,name:f.get('name'),slug:f.get('slug'),description:f.get('description'),monthly_price_cents:Math.round(Number(f.get('price')||0)*100),monthly_tokens:Number(f.get('monthly_tokens')||0),trial_days:Number(f.get('trial_days')||0),trial_tokens:Number(f.get('trial_tokens')||0),agent_access:agentChoice(),provider_price_id:f.get('provider_price_id'),features:String(f.get('features')||'').split(/\n+/).filter(Boolean),is_public:f.get('is_public')==='on',is_active:f.get('is_active')==='on',is_featured:f.get('is_featured')==='on',membership_enabled:f.get('membership_enabled')==='on',membership_rank:Number(f.get('membership_rank')||0),membership_badge:f.get('membership_badge'),membership_benefits:{merch_discount_percent:Number(f.get('merch_discount_percent')||0),early_access_days:Number(f.get('early_access_days')||0),vip_access:f.get('vip_access')==='on',priority_presale:f.get('priority_presale')==='on',member_content:f.get('member_content')==='on',exclusive_downloads:f.get('exclusive_downloads')==='on',member_only_offers:f.get('member_only_offers')==='on'}});await reloadCore();say('Package saved.');renderPackages()}catch(x){$('#packageError').textContent=x.message}};if(id)$('#deletePackage').onclick=async()=>{if(!confirm('Delete this package?'))return;try{await api('packages.php',{action:'delete',id});await reloadCore();renderPackages()}catch(e){alert(e.message)}}}

  async function updateUser(id){const role=$(`[data-user-role="${id}"]`,canvas)?.value||'user',status=$(`[data-user-status="${id}"]`,canvas)?.value||'active',prior=app.users.find(u=>Number(u.id)===Number(id));const confirmAdmin=role==='admin'&&prior?.role!=='admin';if(confirmAdmin&&!confirm('Grant this user full administrator access?')){renderUsers();return}try{await api('users.php',{id:Number(id),role,status,confirm_admin:confirmAdmin});const j=await api('users.php');app.users=j.users||[];say('User access updated.');renderUsers()}catch(e){alert(e.message);const j=await api('users.php');app.users=j.users||[];renderUsers()}}
  function codingModelIds(value){
    return String(value||'').split(/\r\n?|\n/).map(id=>id.trim()).filter(Boolean);
  }
  async function bindAICodingModelCatalog(form,provider,state,allowed){
    const picker=$(`[data-coding-catalog="${provider}"]`,form);
    const add=$(`[data-add-coding-model="${provider}"]`,form);
    const status=$(`#codingCatalogStatus-${provider}`,form);
    const list=form.elements[`coding_models_${provider}`];
    const models=new Map();
    for(const id of [state.model,...codingModelIds(allowed.join('\n'))])if(id)models.set(id,id);
    const render=()=>{
      const selected=picker.value;
      const current=new Set(codingModelIds(list.value));
      const available=[...models].filter(([id])=>!current.has(id));
      picker.replaceChildren(new Option('Choose a model',''),...available.map(([id,label])=>new Option(label,id)));
      picker.value=available.some(([id])=>id===selected)?selected:'';
      picker.disabled=available.length===0;
      add.disabled=!picker.value;
    };
    picker.onchange=()=>{add.disabled=!picker.value;};
    list.addEventListener('input',render);
    add.onclick=()=>{
      const id=picker.value;
      if(!models.has(id)||codingModelIds(list.value).includes(id))return;
      list.value+=(list.value&&!/[\r\n]$/.test(list.value)?'\n':'')+id;
      render();
      status.textContent='Added '+id+'. Save routing to publish your changes.';
    };
    render();
    if(!state.enabled||!state.key_configured){
      status.textContent='Enable the provider and save an API key to load its models.';
      return;
    }
    status.textContent='Loading models from the provider…';
    try{
      const response=await api(`ai-providers.php?coding_catalog=${provider}`);
      if(!form.isConnected)return;
      if(!Array.isArray(response.models))throw new Error('Invalid model list');
      for(const model of response.models){
        const id=model?.id;
        if(typeof id!=='string'||!/^[A-Za-z0-9][A-Za-z0-9._:-]{0,159}$/.test(id))continue;
        const label=model.label;
        models.set(id,typeof label==='string'&&label&&label!==id?`${label} · ${id}`:id);
      }
      render();
      if(status.textContent==='Loading models from the provider…')status.textContent=response.models.length?
        'Models loaded. Choose a model to add it to the list below.':'The provider returned no model IDs. You can enter an ID below.';
    }catch(_){
      if(form.isConnected&&status.textContent==='Loading models from the provider…')
        status.textContent='Could not load this provider’s models. You can enter an ID below.';
    }
  }
  // Keep controls mounted when moving between tasks. Private keys and edits stay in their fields.
  const aiSections=[
    ['providers','Providers','aiConnections','M4 7h16M4 17h16M8 4v6m8 4v6'],
    ['routing','Routing','aiRouting','M5 20V8m0 0L2 11m3-3 3 3m-3 6c8 0 13-4 13-13m-4 4 4-4 4 4'],
    ['models','Coding','aiModels','m12 3 10 5-10 5L2 8zM2 12l10 5 10-5M2 16l10 5 10-5'],
    ['runway','Runway','aiRunway','M3 6h12v12H3zM15 10l6-3v10l-6-3z'],
    ['test','Video test','runwayPersonal','M3 5h18v14H3zM10 9l5 3-5 3z'],
    ['samples','Samples','runwaySamples','M3 8h18v12H3zM6 4h12M8 12h8']
  ];
  function selectAITab(id,focus=false){
    const page=$('#aiProviders',canvas);
    const tab=page&&aiSections.some(([key])=>key===id)&&$(`[data-ai-tab="${id}"]`,page);
    if(!tab)return;
    const previous=page.dataset.tab;
    page.dataset.tab=id;
    for(const [key,,target] of aiSections){
      const selected=key===id,button=$(`[data-ai-tab="${key}"]`,page),panel=$('#'+target,page);
      button.setAttribute('aria-selected',String(selected));
      button.tabIndex=selected?0:-1;
      if(!panel)continue;
      if(!selected&&previous===key){
        panel.dispatchEvent(new Event('ai-panel-hidden'));
        for(const media of $$('video,audio',panel))media.pause();
      }
      panel.setAttribute('role','tabpanel');
      panel.setAttribute('aria-labelledby',button.id);
      panel.hidden=!selected;
    }
    $('#aiRoutingForm',page).hidden=!['routing','models'].includes(id);
    $('#aiVideo',page).hidden=!['runway','test','samples'].includes(id);
    const config=$('#runwayConfiguration',page);
    if(config)config.hidden=id!=='runway';
    if(focus)tab.focus();
    if(id==='test'&&page.openComparison!==undefined&&$('#runwayPersonal',page)){
      const item=page.openComparison;
      delete page.openComparison;
      window.SFRunwayStudio?.openTest(item);
    }
  }
  window.SFProviderTabs={
    async open(id){if(!$('#aiProviders',canvas)&&!(await openView('ai')))return;selectAITab(id,true);},
    sync(root){
      const page=root.closest('#aiProviders');
      if(!page||!root.isConnected)return;
      selectAITab(page.dataset.tab);
    }
  };
  async function openVideoTest(event){
    if(!$('#aiProviders',canvas)&&!(await openView('ai')))return;
    const page=$('#aiProviders',canvas);
    if(!page)return;
    page.openComparison=typeof event.detail?.id==='string'?event.detail.id:'';
    selectAITab('test',true);
    page.scrollIntoView({block:'start'});
  }

  function renderAIProviders(){
    const p=app.ai.providers||{},r=app.ai.routing||{};
    const codingModels=r.coding_models||{};
    const modelIds=id=>Array.isArray(codingModels[id])?codingModels[id]:[];
    const codingProviders=[['openai','OpenAI'],['anthropic','Anthropic / Claude']];
    const catalog=(id,label,models)=>`<div class="ai-coding-catalog">
      <label class="field">${label} model catalog<select data-coding-catalog="${id}" aria-describedby="codingCatalogStatus-${id}" disabled></select></label>
      <button class="secondary" type="button" data-add-coding-model="${id}" disabled>Add model</button>
      <p class="hint" id="codingCatalogStatus-${id}" role="status"></p>
      <label class="field">${label} coding model IDs<textarea name="coding_models_${id}" rows="5" spellcheck="false" autocapitalize="none" aria-describedby="codingModelListHelp">${esc(models)}</textarea></label>
    </div>`;
    const providers={
      openai:['OpenAI / ChatGPT API','Chat and reasoning'],
      anthropic:['Anthropic / Claude','Chat and reasoning'],
      jev:['JEV AI','Intent and tool selection'],
      elevenlabs:['ElevenLabs','Agent speech'],
      runway:['Runway ML','Video generation and narration']
    };
    function card(id){
      const x=app.ai.providers?.[id]||{},[title,copy]=providers[id],video=id==='runway';
      const extra=id==='jev'?`<label class="field">Endpoint URL<input data-ai-endpoint="jev" value="${esc(x.endpoint_url||'')}" placeholder="https://jevai.info/api/jev/run"></label>`:
        id==='elevenlabs'?`<label class="field">Voice ID<input data-ai-voice="elevenlabs" value="${esc(x.voice_id||'')}" placeholder="ElevenLabs voice ID"></label>`:'';
      return `<section class="panel ai-provider-card" data-provider-card="${id}">
        <div class="panel-title"><div><h2>${esc(title)}</h2><p>${esc(copy)}</p></div>
          <span title="${x.updated_at?'Saved '+esc(x.updated_at):'No saved key'}" class="badge ${x.enabled&&x.key_configured?'good':x.key_configured?'':'warn'}">${x.key_configured?esc(x.key_hint||'KEY SAVED'):'NOT CONFIGURED'}</span>
        </div>
        <div class="ai-key-fields">
          <label class="field">${video?'Runway ML ':''}API key<input data-ai-key="${id}" type="password" autocomplete="off" spellcheck="false" autocapitalize="none" placeholder="${x.key_configured?'Enter a replacement key':'Paste API key'}"></label>
          ${video?'':`<label class="field">${id==='anthropic'?'Manual model ID':'Model ID'}<input data-ai-model="${id}" value="${esc(x.model||'')}" placeholder="Optional provider model ID"></label>`}
          ${extra}
          <label class="ai-check"><input type="checkbox" data-ai-enabled="${id}" ${x.enabled?'checked':''}>Enable provider</label>
        </div>
        <div class="actions"><button class="primary" type="button" data-ai-save="${id}">Save ${esc(title)}</button>${x.key_configured?`<button class="danger" type="button" data-ai-clear="${id}">Remove stored key</button>`:''}</div>
      </section>`;
    }
    const tabBar=aiSections.map(([id,title,target,path])=>`<button type="button" id="ai-tab-${id}" role="tab" data-ai-tab="${id}" aria-controls="${target}">
      <svg aria-hidden="true" viewBox="0 0 24 24"><path d="${path}"/></svg>${title}</button>`).join('');
    canvas.innerHTML=head('AGENT RUNTIME','AI Providers','Connect your services, choose models and test video messages.',
      '<button class="secondary" type="button" data-ai-jump="test">Test &amp; compare videos</button>')+`
    <div id="aiProviders">
      <div class="ai-tabs" role="tablist" aria-label="AI provider settings">${tabBar}</div>
      <section id="aiConnections">
        <div class="ai-intro"><p>API keys are encrypted when saved. Leave a key blank to keep it.</p>
          <button type="button" data-ai-jump="runway">Manage Runway key →</button></div>
        <div class="ai-cards">${['openai','anthropic','jev','elevenlabs'].map(card).join('')}</div>
      </section>
      <form id="aiRoutingForm">
        <section id="aiRouting" class="panel">
          <h2>Provider routing</h2>
          <div class="ai-flow"><label class="field">Preferred LLM<select name="preferred_llm"><option value="openai" ${r.preferred_llm==='openai'?'selected':''}>OpenAI / ChatGPT API</option><option value="anthropic" ${r.preferred_llm==='anthropic'?'selected':''}>Anthropic / Claude</option></select></label>
            <label class="ai-check"><input name="fallback_enabled" type="checkbox" ${r.fallback_enabled?'checked':''}>Fall back to the other enabled LLM</label>
            <label class="field">Claude model routing<select name="claude_mode"><option value="auto" ${r.claude_mode!=='manual'?'selected':''}>Automatic · Haiku for chat / Sonnet for complex tasks</option><option value="manual" ${r.claude_mode==='manual'?'selected':''}>Manual · use Anthropic provider ID</option></select></label>
            <label class="field">Claude everyday chat model<select name="claude_fast_model"><option value="claude-haiku-5-5" ${r.claude_fast_model!=='claude-sonnet-5-5'?'selected':''}>Claude Haiku 5.5 · fast / economical</option><option value="claude-sonnet-5-5" ${r.claude_fast_model==='claude-sonnet-5-5'?'selected':''}>Claude Sonnet 5.5</option></select></label>
            <label class="field">Claude Agent Brain / complex model<select name="claude_reasoning_model"><option value="claude-sonnet-5-5" ${r.claude_reasoning_model!=='claude-haiku-5-5'?'selected':''}>Claude Sonnet 5.5 · deeper work</option><option value="claude-haiku-5-5" ${r.claude_reasoning_model==='claude-haiku-5-5'?'selected':''}>Claude Haiku 5.5</option></select></label><p class="hint">Automatic routing selects a Claude model by task. Set a manual model ID under Providers.</p><label class="field">Cognitive router<select name="decision_provider"><option value="none" ${r.decision_provider!=='jev'?'selected':''}>Local policy only</option><option value="jev" ${r.decision_provider==='jev'?'selected':''}>JEV structured router</option></select></label>
            <label class="ai-check"><input name="jev_response_eval" type="checkbox" ${r.jev_response_eval?'checked':''}>JEV post-response grounding evaluation</label>
            <label class="field">Voice provider<select name="voice_provider"><option value="elevenlabs" ${r.voice_provider!=='none'?'selected':''}>ElevenLabs</option><option value="none" ${r.voice_provider==='none'?'selected':''}>No external voice provider</option></select></label></div>
        </section>
        <section id="aiModels" class="panel">
          <h2>Coding model catalog</h2>
          <p class="hint" id="codingModelListHelp">Choose models for the public Coding Agent picker or enter one ID per line. Only enabled providers with a saved key appear. Clear the list to remove a provider’s models.</p>
          <div class="ai-grid">${codingProviders.map(([id,label])=>catalog(id,label,modelIds(id).join('\n'))).join('')}</div>
        </section>
        <div class="actions"><button class="primary" type="submit">Save routing</button><span class="hint">Saves routing and model lists together.</span></div>
      </form>
      <div id="aiVideo">
        <div id="aiRunway" aria-owns="runwayConfiguration">${card('runway')}</div>
        <div id="aiKeyWarning" role="status" hidden>Save the edited Runway key before rendering. <button type="button" data-ai-jump="runway">Review settings →</button></div>
        <section class="panel" id="runwayStudio"><p role="status">Loading video settings…</p></section>
      </div>
    </div>`;
    const page=$('#aiProviders',canvas),form=$('#aiRoutingForm',page);
    const header=page.previousElementSibling;
    header.classList.add('ai-page-header');
    $('[data-ai-jump]',header).onclick=()=>selectAITab('test',true);
    form.onsubmit=saveAIRouting;
    for(const [id] of codingProviders)void bindAICodingModelCatalog(form,id,p[id]||{},modelIds(id));
    page.addEventListener('click',event=>{
      const b=event.target.closest('button');
      if(!b)return;
      if(b.dataset.aiTab||b.dataset.aiJump)selectAITab(b.dataset.aiTab||b.dataset.aiJump,true);
      if(b.dataset.aiSave)void saveAIProvider(b.dataset.aiSave);
      if(b.dataset.aiClear)void clearAIProvider(b.dataset.aiClear);
    });
    $('.ai-tabs',page).addEventListener('keydown',event=>{
      if(event.altKey||event.ctrlKey||event.metaKey)return;
      const count=aiSections.length,index=aiSections.findIndex(([id])=>id===page.dataset.tab);
      const next={ArrowLeft:(index+count-1)%count,ArrowRight:(index+1)%count,Home:0,End:count-1}[event.key];
      if(next===undefined)return;
      event.preventDefault();
      selectAITab(aiSections[next][0],true);
    });
    const warn=()=>{
      const enabled=$('[data-ai-enabled="runway"]',page);
      $('#aiKeyWarning',page).hidden=!$('[data-ai-key="runway"]',page).value&&enabled.checked===enabled.defaultChecked;
    };
    $('#aiRunway',page).addEventListener('input',warn);
    // Refresh only the saved service. Other provider fields, routing and studio jobs remain mounted.
    page.refreshProvider=id=>{
      $(`[data-provider-card="${id}"]`,page).outerHTML=card(id);
      const provider=codingProviders.find(([key])=>key===id);
      if(provider){
        const list=form.elements['coding_models_'+id];
        list.closest('.ai-coding-catalog').outerHTML=catalog(id,provider[1],list.value);
        void bindAICodingModelCatalog(form,id,app.ai.providers[id],modelIds(id));
      }
      if(id==='runway'){
        warn();
        const root=$('#runwayStudio',page);
        const next=root.cloneNode(false);
        next.textContent='Refreshing video settings…';
        root.replaceWith(next);
        window.SFRunwayStudio?.mount(next,api,esc);
      }
    };
    selectAITab('providers');
    window.SFRunwayStudio?.mount($('#runwayStudio',page),api,esc);
  }
  async function saveAIProvider(provider){const key=$(`[data-ai-key="${provider}"]`,canvas)?.value||'',enabled=!!$(`[data-ai-enabled="${provider}"]`,canvas)?.checked,model=$(`[data-ai-model="${provider}"]`,canvas)?.value||'',voice_id=$(`[data-ai-voice="${provider}"]`,canvas)?.value||'',endpoint_url=$(`[data-ai-endpoint="${provider}"]`,canvas)?.value||'';try{const j=await api('ai-providers.php',{action:'save_provider',provider,enabled,api_key:key,model,voice_id,endpoint_url});app.ai=j.state||app.ai;say((app.ai.providers?.[provider]?.label||provider)+' settings saved.');$('#aiProviders',canvas)?.refreshProvider(provider)}catch(e){alert(e.message)}}
  async function clearAIProvider(provider){if(!confirm('Remove the stored API key for this provider?'))return;try{const j=await api('ai-providers.php',{action:'save_provider',provider,enabled:false,clear_key:true,model:$(`[data-ai-model="${provider}"]`,canvas)?.value||'',voice_id:$(`[data-ai-voice="${provider}"]`,canvas)?.value||'',endpoint_url:$(`[data-ai-endpoint="${provider}"]`,canvas)?.value||''});app.ai=j.state||app.ai;say('Stored provider key removed.');$('#aiProviders',canvas)?.refreshProvider(provider)}catch(e){alert(e.message)}}
  async function saveAIRouting(e){
    e.preventDefault();
    const f=new FormData(e.currentTarget);
    const codingModels=provider=>codingModelIds(f.get('coding_models_'+provider));
    try{
      const j=await api('ai-providers.php',{action:'save_routing',preferred_llm:f.get('preferred_llm'),fallback_enabled:f.get('fallback_enabled')==='on',voice_provider:f.get('voice_provider'),decision_provider:f.get('decision_provider'),jev_response_eval:f.get('jev_response_eval')==='on',claude_mode:f.get('claude_mode'),claude_fast_model:f.get('claude_fast_model'),claude_reasoning_model:f.get('claude_reasoning_model'),coding_models:{openai:codingModels('openai'),anthropic:codingModels('anthropic')}});
      app.ai=j.state||app.ai;
      say('AI provider routing updated.');
    }catch(x){alert(x.message)}
  }
  async function renderAgentBrain(filters={}){const q=filters.q||'',phase=filters.phase||'',userId=filters.user_id||0;canvas.innerHTML=head('COGNITIVE ROUTING + AUDIT','Agent Brain','Operational routes and aggregate fan engagement. Private customer conversations stay in each customer Brain.',`<button class="secondary" id="refreshBrain" type="button">Refresh</button><button class="secondary" id="agentProposals" type="button">Agent actions</button>`)+`<section class="panel"><div class="empty">Loading decision ledger…</div></section>`;try{const params=new URLSearchParams({limit:'200'});if(q)params.set('q',q);if(phase)params.set('phase',phase);if(userId)params.set('user_id',String(userId));const j=await api('agent-brain.php?'+params.toString()),st=j.stats||{},rows=j.decisions||[],fan=j.fan_engagements||[];canvas.innerHTML=head('COGNITIVE ROUTING + AUDIT','Agent Brain','Operational routes and aggregate fan engagement. Private customer conversations stay in each customer Brain.',`<button class="secondary" id="refreshBrain" type="button">Refresh</button><button class="secondary" id="agentProposals" type="button">Agent actions</button>`)+`<div class="stats"><div class="stat"><strong>${st.total||0}</strong><span>Decision events</span></div><div class="stat"><strong>${st.jev_routes||0}</strong><span>JEV routes</span></div><div class="stat"><strong>${st.llm_responses||0}</strong><span>LLM responses</span></div><div class="stat"><strong>${st.fan_auto_engagements||0}</strong><span>Fan Agent touches</span></div></div><section class="panel"><div class="form-grid"><label class="field span2">Search<input id="brainSearch" value="${esc(q)}" placeholder="route, action or event phase"></label><label class="field">Phase<select id="brainPhase"><option value="">All phases</option><option value="route" ${phase==='route'?'selected':''}>Route</option><option value="response" ${phase==='response'?'selected':''}>Response</option><option value="response_eval" ${phase==='response_eval'?'selected':''}>Response evaluation</option><option value="fan_engagement" ${phase==='fan_engagement'?'selected':''}>Fan engagement</option></select></label><div class="actions span3"><button class="secondary" id="brainApply" type="button">Apply filters</button></div></div></section><section class="panel"><div class="notice"><strong>Authority model:</strong> JEV selects a structured route. Stonefellow policy maps that route to an allowlisted action, context profile, and confirmation rule. Proactive fan touches use a separate governed local policy with consent/cooldowns and are written here as Agent Brain events.</div>${rows.length?`<table class="data-table brain-table"><thead><tr><th>Time</th><th>User</th><th>Phase</th><th>Route / action</th><th>Context</th><th>LLM?</th><th>Tokens</th><th>Status</th></tr></thead><tbody>${rows.map(r=>`<tr><td>${esc((r.created_at||'').replace('T',' ').slice(0,19))}</td><td>${esc('Customer #'+r.user_id)}</td><td><span class="badge">${esc(r.phase)}</span></td><td><strong>${esc(r.route||'—')}</strong><div class="file-list">${esc(r.action||'none')}</div></td><td>${esc(r.context_profile||'none')}</td><td>${Number(r.needs_llm)?'yes':'no'}${Number(r.requires_confirmation)?'<div class="file-list">confirm</div>':''}</td><td>${Number(r.input_tokens||0)+Number(r.output_tokens||0)}</td><td>${esc(r.provider_status||'—')}</td></tr>`).join('')}</tbody></table>`:'<div class="empty">No decisions match these filters.</div>'}</section><section class="panel"><div class="panel-title"><h2>Fan engagement ledger</h2><p>Automatic and policy-governed fan interactions</p></div>${fan.length?`<table class="data-table"><thead><tr><th>Time</th><th>Fan</th><th>Trigger</th><th>Channel</th><th>Delivery status</th></tr></thead><tbody>${fan.map(x=>`<tr><td>${esc((x.created_at||'').replace('T',' ').slice(0,19))}</td><td>${esc('Customer #'+x.user_id)}</td><td><span class="badge">${esc(x.trigger_type)}</span></td><td>${esc(x.channel)}</td><td>${esc(x.status||'—')}</td></tr>`).join('')}</tbody></table>`:'<div class="empty">No proactive fan engagements yet.</div>'}</section>`;$('#refreshBrain').onclick=()=>renderAgentBrain(filters);$('#agentProposals').onclick=()=>window.SFAgentCampaigns?.showHistory?.().catch(e=>say(e.message));$('#brainApply').onclick=()=>renderAgentBrain({q:$('#brainSearch').value.trim(),phase:$('#brainPhase').value,user_id:userId});}catch(e){canvas.innerHTML=head('AGENT BRAIN','Unavailable',e.message)}}
  function renderCustomerLifecycle(){const e=app.lifecycle.email||{},b=app.lifecycle.billing||{},out=app.lifecycle.outbox||[],hooks=app.lifecycle.webhooks||[];canvas.innerHTML=head('CUSTOMER ACCOUNTS + BILLING','Customer Lifecycle','Email verification, password recovery, recurring billing, receipts, and webhook health.')+`<section class="panel"><div class="panel-title"><h2>Transactional email</h2><p>Verification, password recovery and customer notices</p></div><form id="emailSettingsForm" class="form-grid"><label class="field">Delivery mode<select name="delivery_mode"><option value="log" ${e.delivery_mode!=='php_mail'?'selected':''}>Log only / staging</option><option value="php_mail" ${e.delivery_mode==='php_mail'?'selected':''}>PHP mail()</option></select></label><label class="field">From name<input name="from_name" value="${esc(e.from_name||'Stonefellow')}"></label><label class="field">From email<input name="from_email" type="email" value="${esc(e.from_email||'')}"></label><label class="field">Reply-to<input name="reply_to" type="email" value="${esc(e.reply_to||'')}"></label><label class="field span2">Public base URL<input name="base_url" value="${esc(e.base_url||'')}" placeholder="https://stonefellow.example"></label><div class="actions span3"><button class="primary" type="submit">Save email settings</button><button class="secondary" type="button" id="testEmailButton">Send test email</button></div><p id="emailSettingsStatus" class="status-line span3"></p></form></section><section class="panel"><div class="panel-title"><h2>Recurring billing</h2><p>Stripe Checkout + signed webhook lifecycle</p></div><form id="billingSettingsForm" class="form-grid"><label class="field">Mode<select name="mode"><option value="test" ${b.mode!=='production'?'selected':''}>Test</option><option value="production" ${b.mode==='production'?'selected':''}>Production</option></select></label><label class="field">Provider<select name="provider"><option value="test" ${b.provider!=='stripe'?'selected':''}>Local test</option><option value="stripe" ${b.provider==='stripe'?'selected':''}>Stripe</option></select></label><label class="check-field"><input name="stripe_enabled" type="checkbox" ${b.stripe_enabled?'checked':''}>Enable Stripe recurring billing</label><label class="field span2">Stripe secret key<input name="stripe_secret_key" type="password" autocomplete="off" placeholder="${b.stripe_key_configured?'Stored '+esc(b.stripe_key_hint||''):'sk_...'}"></label><label class="field span2">Webhook signing secret<input name="stripe_webhook_secret" type="password" autocomplete="off" placeholder="${b.stripe_webhook_configured?'Stored '+esc(b.stripe_webhook_hint||''):'whsec_...'}"></label><div class="actions span3"><button class="primary" type="submit">Save billing settings</button></div><div class="notice span3">Webhook endpoint: <strong>/api/billing-webhook.php</strong>. Paid packages also need a Stripe Price ID in Monthly Packages. Existing Stripe subscribers manage upgrades/downgrades/payment method through Stripe's customer portal.</div><p id="billingSettingsStatus" class="status-line span3"></p></form></section><section class="panel"><div class="panel-title"><h2>Email outbox</h2><p>${out.length} recent messages</p></div>${out.length?`<table class="data-table"><thead><tr><th>Time</th><th>Recipient</th><th>Type</th><th>Status</th><th>Subject</th></tr></thead><tbody>${out.slice(0,50).map(x=>`<tr><td>${esc((x.created_at||'').replace('T',' ').slice(0,19))}</td><td>${esc(x.recipient_email)}</td><td>${esc(x.kind)}</td><td><span class="badge ${x.status==='sent'?'good':x.status==='failed'?'warn':''}">${esc(x.status)}</span></td><td>${esc(x.subject)}</td></tr>`).join('')}</tbody></table>`:'<div class="empty">No transactional email yet.</div>'}</section><section class="panel"><div class="panel-title"><h2>Billing webhooks</h2><p>${hooks.length} recent events</p></div>${hooks.length?`<table class="data-table"><thead><tr><th>Time</th><th>Event</th><th>Type</th><th>Status</th></tr></thead><tbody>${hooks.slice(0,50).map(x=>`<tr><td>${esc((x.created_at||'').replace('T',' ').slice(0,19))}</td><td class="mono">${esc(x.event_id)}</td><td>${esc(x.event_type)}</td><td><span class="badge ${x.status==='processed'?'good':x.status==='failed'?'warn':''}">${esc(x.status)}</span></td></tr>`).join('')}</tbody></table>`:'<div class="empty">No billing webhook events yet.</div>'}</section>`;$('#emailSettingsForm').onsubmit=saveCustomerEmailSettings;$('#billingSettingsForm').onsubmit=saveBillingSettings;$('#testEmailButton').onclick=sendTestEmail}
  async function reloadCustomerLifecycle(){const life=await api('customer-lifecycle.php');app.lifecycle={email:life.email||{},billing:life.billing||{},outbox:life.outbox||[],webhooks:life.webhooks||[],billing_audit:life.billing_audit||[]};if(life.csrf)app.csrf=life.csrf;return life}
  async function saveCustomerEmailSettings(e){e.preventDefault();const f=new FormData(e.currentTarget),status=$('#emailSettingsStatus');status.textContent='Saving…';try{await api('customer-lifecycle.php',{action:'save_email',delivery_mode:f.get('delivery_mode'),from_name:f.get('from_name'),from_email:f.get('from_email'),reply_to:f.get('reply_to'),base_url:f.get('base_url')});await reloadCustomerLifecycle();status.textContent='Email lifecycle settings saved.';say(status.textContent)}catch(x){status.textContent=x.message}}
  async function sendTestEmail(){const to=prompt('Send the test message to which email address?');if(!to)return;try{const j=await api('customer-lifecycle.php',{action:'send_test_email',email:to});await reloadCustomerLifecycle();say('Test email '+(j.delivery?.status||'queued')+'.');renderCustomerLifecycle()}catch(e){alert(e.message)}}
  async function saveBillingSettings(e){e.preventDefault();const f=new FormData(e.currentTarget),status=$('#billingSettingsStatus');status.textContent='Saving…';try{await api('customer-lifecycle.php',{action:'save_billing',mode:f.get('mode'),provider:f.get('provider'),stripe_enabled:f.get('stripe_enabled')==='on',stripe_secret_key:f.get('stripe_secret_key'),stripe_webhook_secret:f.get('stripe_webhook_secret')});await reloadCustomerLifecycle();status.textContent='Billing settings saved.';say(status.textContent)}catch(x){status.textContent=x.message}}
  async function notifyUser(userId){const title=prompt('Notification title:','Stonefellow update');if(!title)return;const body=prompt('Notification message:','')??'';try{await api('operations.php',{action:'notify_user',user_id:userId,kind:'admin',title,body,link_url:'?view=account'});say('Notification sent.')}catch(e){alert(e.message)}}
  async function renderAnalytics(userId=0){
    if(!window.StonefellowAdminAnalytics){
      try{await window.SFAdminModules.load('analytics')}
      catch(error){unavailable('Performance Intelligence',error,()=>renderAnalytics(userId));return}
      if(app.view!=='analytics')return;
    }
    const renderer=window.StonefellowAdminAnalytics;
    if(!renderer?.render){canvas.innerHTML=head('AUDIENCE + CONVERSION','Listening & Conversion Analytics','Analytics renderer is unavailable.')+'<div class="empty">Reload the admin application.</div>';return}
    return renderer.render({canvas,head,api,app,esc,money,time,$,$$},userId)
  }
  async function renderOperations(){canvas.innerHTML=head('PRODUCTION HEALTH + AUDIT','Operations','Provider diagnostics, application events, admin audit history, and catalog publishing readiness.',`<button class="secondary" id="refreshOperations" type="button">Refresh</button>`)+`<section class="panel"><div class="empty">Loading operational status…</div></section>`;try{const j=await api('operations.php');app.operations=j;const health=j.health||{},providers=['openai','anthropic','elevenlabs','jev','stripe','email'],validation=j.catalog_validation||{},summary=validation.summary||{},readiness=j.readiness||{},events=j.events||[],audit=j.audit||[];canvas.innerHTML=head('PRODUCTION HEALTH + AUDIT','Operations','Provider diagnostics, application events, admin audit history, and catalog publishing readiness.',`<button class="secondary" id="refreshOperations" type="button">Refresh</button>`)+`<section class="panel"><div class="panel-title"><h2>Provider health</h2><p>Live connectivity tests run only when you click Test</p></div><div class="provider-health-grid">${providers.map(p=>{const h=health[p]||{};return `<div class="provider-health-card"><span class="badge ${h.status==='healthy'?'good':h.status==='error'?'warn':''}">${esc(h.status||'unknown')}</span><strong>${esc(p)}</strong><small>${esc(h.message||'Not tested yet.')}</small><small>${h.checked_at?esc((h.checked_at||'').replace('T',' ').slice(0,19)):'Never tested'}${h.latency_ms?` · ${h.latency_ms}ms`:''}</small><button class="secondary" type="button" data-provider-test="${esc(p)}">Test</button></div>`}).join('')}</div></section><section class="panel"><div class="panel-title"><h2>Runtime readiness</h2><p>Database, storage, backup path and disk</p></div><div class="stats"><div class="stat"><strong>${esc(readiness.database_driver||'—')}</strong><span>Database</span></div><div class="stat"><strong>${readiness.backup_ready?'Ready':'Attention'}</strong><span>Backup path</span></div><div class="stat"><strong>${readiness.app_secret?'Ready':'Missing'}</strong><span>App secret</span></div><div class="stat"><strong>${readiness.disk_free_bytes?Math.round(readiness.disk_free_bytes/1073741824)+' GB':'—'}</strong><span>Disk free</span></div></div>${readiness.storage?`<table class="data-table"><thead><tr><th>Storage</th><th>Exists</th><th>Writable</th></tr></thead><tbody>${Object.entries(readiness.storage).map(([k,v])=>`<tr><td>${esc(k)}</td><td>${v.exists?'yes':'no'}</td><td>${v.writable?'yes':'no'}</td></tr>`).join('')}</tbody></table>`:''}</section><section class="panel"><div class="panel-title"><h2>Catalog publishing readiness</h2><p>${summary.ready||0}/${summary.tracks||0} ready</p></div><div class="stats"><div class="stat"><strong>${summary.ready||0}</strong><span>Ready</span></div><div class="stat"><strong>${summary.warnings||0}</strong><span>Warnings</span></div><div class="stat"><strong>${summary.errors||0}</strong><span>Errors</span></div><div class="stat"><strong>${summary.tracks||0}</strong><span>Total tracks</span></div></div>${(validation.tracks||[]).filter(t=>t.severity!=='ready').length?`<table class="data-table"><thead><tr><th>Track</th><th>Release</th><th>Severity</th><th>Issues</th></tr></thead><tbody>${validation.tracks.filter(t=>t.severity!=='ready').slice(0,100).map(t=>`<tr><td>${esc(t.title)}</td><td>${esc(t.release||'')}</td><td><span class="badge ${t.severity==='error'?'warn':''}">${esc(t.severity)}</span></td><td>${esc((t.issues||[]).join(' · '))}</td></tr>`).join('')}</tbody></table>`:'<div class="notice">Catalog is publish-ready.</div>'}</section><section class="panel"><div class="panel-title"><h2>Application events</h2><p>${events.length} recent</p></div>${events.length?`<table class="data-table"><thead><tr><th>Time</th><th>Severity</th><th>Event</th><th>Message</th></tr></thead><tbody>${events.slice(0,60).map(e=>`<tr><td>${esc((e.created_at||'').replace('T',' ').slice(0,19))}</td><td>${esc(e.severity)}</td><td>${esc(e.event_type)}</td><td>${esc(e.message)}</td></tr>`).join('')}</tbody></table>`:'<div class="empty">No application events.</div>'}</section><section class="panel"><div class="panel-title"><h2>Admin audit</h2><p>${audit.length} recent actions</p></div>${audit.length?`<table class="data-table"><thead><tr><th>Time</th><th>Admin</th><th>Action</th><th>Entity</th></tr></thead><tbody>${audit.slice(0,60).map(e=>`<tr><td>${esc((e.created_at||'').replace('T',' ').slice(0,19))}</td><td>${esc(e.display_name||e.email||'system')}</td><td>${esc(e.action)}</td><td>${esc([e.entity_type,e.entity_id].filter(Boolean).join(' · '))}</td></tr>`).join('')}</tbody></table>`:'<div class="empty">No admin audit entries.</div>'}</section>`;$('#refreshOperations').onclick=renderOperations;$$('[data-provider-test]',canvas).forEach(b=>b.onclick=()=>testProvider(b.dataset.providerTest))}catch(e){canvas.innerHTML=head('PRODUCTION HEALTH + AUDIT','Operations','Provider diagnostics, application events, admin audit history, and catalog publishing readiness.')+`<div class="empty">${esc(e.message)}</div>`}}
  async function testProvider(provider){say('Testing '+provider+'…');try{const j=await api('operations.php',{action:'test_provider',provider});say(`${provider}: ${j.result?.status||'done'}${j.result?.latency_ms?' · '+j.result.latency_ms+'ms':''}`);renderOperations()}catch(e){alert(e.message)}}
  function renderSettings(){const php=app.php||{},site=app.site;canvas.innerHTML=head('SITE + ADMIN OPERATIONS','Settings','Public-site behavior, launch controls, SEO, browser capabilities, and administrative controls.')+`<section class="panel"><div class="panel-title"><h2>Public site controls</h2><p>Splash, announcement, maintenance and metadata</p></div><form id="siteSettingsForm" class="form-grid"><label class="check-field span3"><input name="splash_enabled" type="checkbox" ${site.splash_enabled?'checked':''}> Show the Stonefellow splash page before the public site</label><label class="check-field span3"><input name="artist_homepage_enabled" type="checkbox" ${site.artist_homepage_enabled?'checked':''}> Enable the single-artist Homepage plugin (applies to the existing homepage)</label><label class="field span3">Public landing page template<select name="homepage_template"><option value="classic" ${(site.homepage_template||"classic")==="classic"?"selected":""}>Existing homepage / Agent Home</option><option value="agent_canvas" ${site.homepage_template==="agent_canvas"?"selected":""}>Interactive Agent Canvas · particle orb and lyric capture</option><option value="live_streaming" ${site.homepage_template==="live_streaming"?"selected":""}>Live Streaming · music library and sticky player</option></select><small>Live Streaming opens a music-only home with a persistent player on desktop and mobile.</small></label><label class="check-field span3"><input type="checkbox" name="guest_song_previews" ${site.guest_song_previews?'checked':''}> Limit guests to the first 60 seconds of each song in Live Streaming. Signed-in listeners play full songs.</label><label class="check-field span3"><input name="fan_community_enabled" type="checkbox" ${site.fan_community_enabled?'checked':''}> Enable public Fan Community feed and posting (CRM, newsletter and fan intelligence remain active when off)</label><label class="check-field span3"><input name="lyrics_budget_override" type="checkbox" ${site.lyrics_budget_override?'checked':''}> Override daily lyrics budget</label><p class="hint span3">Allow admins to transcribe full songs beyond the 60-minute limit per 24 hours. Provider charges still apply. Resume paused songs in Catalog.</p><label class="check-field span3"><input name="announcement_enabled" type="checkbox" ${site.announcement_enabled?'checked':''}> Show site announcement banner</label><label class="field span3">Announcement<input name="announcement_text" value="${esc(site.announcement_text||'')}" maxlength="180"></label><label class="check-field span3"><input name="maintenance_enabled" type="checkbox" ${site.maintenance_enabled?'checked':''}> Maintenance mode for public visitors (Administrators bypass)</label><label class="field span3">Maintenance message<textarea name="maintenance_message">${esc(site.maintenance_message||'')}</textarea></label><label class="field span3">SEO title<input name="seo_title" value="${esc(site.seo_title)}" maxlength="180"></label><label class="field span3">SEO description<textarea name="seo_description">${esc(site.seo_description||'')}</textarea></label><label class="field span3">Instagram URL<input name="social_instagram" value="${esc(site.social_instagram||'')}" placeholder="https://..."></label><label class="field span3">YouTube URL<input name="social_youtube" value="${esc(site.social_youtube||'')}" placeholder="https://..."></label><label class="field span3">Bandcamp URL<input name="social_bandcamp" value="${esc(site.social_bandcamp||'')}" placeholder="https://..."></label><label class="field span3">Spotify URL<input name="social_spotify" value="${esc(site.social_spotify||'')}" placeholder="https://..."></label><label class="field span3">Privacy page<textarea name="privacy_text" rows="8">${esc(site.privacy_text||'')}</textarea></label><label class="field span3">Terms page<textarea name="terms_text" rows="8">${esc(site.terms_text||'')}</textarea></label><div class="actions span3"><button class="primary" type="submit">Save public-site settings</button></div><p id="siteSettingsStatus" class="status-line span3"></p></form></section><section class="panel vpc"><p class="hint">Checking VP3…</p></section><section class="panel"><p class="hint">Loading streaming banners…</p></section><section class="panel" id="themePanel"><div class="empty compact">Loading Artist Brand & Visual Theme…</div></section><section class="panel" id="artistHomepagePanel"><div class="empty compact">Loading Artist Homepage…</div></section><section class="panel" id="storytellingPanel"><div class="empty compact">Loading Storytelling…</div></section><section class="panel"><div class="panel-title"><div><h2>Site & artist media</h2><p>Logo, hero/background, artist photos, social-share artwork and app icon.</p></div></div>${window.SFMediaAdmin?.entitySection?.('site','public',{roles:['logo','hero','artist_photo','social_share','app_icon'],publishRoles:['logo','hero','artist_photo','social_share','app_icon']})||'<div class="empty compact">Media module loading…</div>'}</section><section class="panel"><div class="panel-title"><h2>Folder access</h2></div><div class="notice"><strong>Choose folder</strong> works through normal browser directory upload. <strong>Attach & remember folder</strong> uses the File System Access API when supported and stores the permission handle in this browser. Browsers still require you to open Admin and explicitly rescan.</div><p class="status-line">Persistent directory handles: <strong>${'showDirectoryPicker' in window?'supported by this browser':'not supported — use Choose folder'}</strong></p></section><section class="panel"><div class="panel-title"><h2>Server upload limits</h2></div><div class="stats"><div class="stat"><strong>${esc(php.upload_max_filesize||'—')}</strong><span>Single file</span></div><div class="stat"><strong>${esc(php.post_max_size||'—')}</strong><span>POST max</span></div><div class="stat"><strong>${esc(php.max_file_uploads||'—')}</strong><span>PHP file count</span></div><div class="stat"><strong>1</strong><span>Files sent per request</span></div></div></section><section class="panel"><div class="panel-title"><h2>Change my password</h2></div><form id="passwordForm" class="form-grid"><label class="field">Current password<input name="current" type="password" autocomplete="current-password" required></label><label class="field">New password<input name="next" type="password" minlength="10" autocomplete="new-password" required></label><label class="field">Confirm new password<input name="confirm" type="password" minlength="10" autocomplete="new-password" required></label><div class="actions span3"><button class="secondary" type="submit">Change password</button></div><p id="passwordError" class="form-error span3"></p></form></section><section class="panel"><div class="panel-title"><h2>Database upgrade</h2><p>Run ordered schema migrations after uploading a Stonefellow update.</p></div><div class="notice">The database upgrader authenticates an Administrator, creates a pre-upgrade database backup, runs only missing migrations, and verifies the final schema.</div><div class="actions"><a class="secondary" href="../upgrade.php">Open database upgrader</a></div></section><section class="panel"><div class="panel-title"><h2>Admin session</h2></div><div class="actions"><a class="secondary" href="../" target="_blank" rel="noopener">Open public site</a><button class="danger" id="logoutButton" type="button">Log out</button></div></section>`;$('#logoutButton').onclick=()=>{location.href='logout.php'};$('#passwordForm').onsubmit=changePassword;$('#siteSettingsForm').dataset.revision=app.siteRevision;$('#siteSettingsForm').onsubmit=saveSiteSettings;window.SFSettingsTabs?.mount?.(canvas).catch(err=>say('Settings tabs unavailable: '+err.message))}
  async function saveSiteSettings(event){
    event.preventDefault();
    const form=event.currentTarget, button=form.querySelector('[type=submit]'), status=$('#siteSettingsStatus');
    if(button.disabled||!form.dataset.revision||form.dataset.revision!==app.siteRevision)return;
    const fields=new FormData(form), body={action:'save_site',expected_revision:form.dataset.revision};
    for(const field of form.elements){
      if(!field.name)continue;
      body[field.name]=field.type==='checkbox'?field.checked:fields.get(field.name);
    }
    button.disabled=true;
    status.textContent='Saving…';
    try{
      const result=await api('settings.php',body);
      checkSettings(result);
      if(!form.isConnected)return;
      app.site=result.site;
      form.dataset.revision=app.siteRevision=result.revision;
      const homeStatus=app.site.homepage_template==='live_streaming'
        ?'Live Streaming is active. '+(app.site.guest_song_previews?'Guest previews are limited to 60 seconds.':'Guests can play full songs.')
        :'Artist Homepage is '+(app.site.artist_homepage_enabled?'on.':'off; existing Agent Home remains active.');
      status.textContent='Public-site settings saved. '+homeStatus+' Fan Community is '+(app.site.fan_community_enabled?'on.':'off; CRM remains active.')+' Daily lyrics budget override is '+(app.site.lyrics_budget_override?'on.':'off.');
      button.disabled=false;
      say(status.textContent);
    }catch(error){
      if(!form.isConnected)return;
      status.textContent=error.message+' ';
      if(error.status===422){button.disabled=false;return}
      // Unknown results and conflicts require another authoritative read.
      delete form.dataset.revision;
      const reload=document.createElement('button');
      reload.type='button'; reload.className='secondary';reload.textContent='Reload Settings';
      reload.onclick=()=>openView('settings'); status.append(reload);
    }
  }
  async function changePassword(e){e.preventDefault();const f=new FormData(e.currentTarget),err=$('#passwordError');err.textContent='';try{const j=await api('auth.php',{action:'change_password',current_password:f.get('current'),new_password:f.get('next'),confirm:f.get('confirm')});if(j.csrf)app.csrf=j.csrf;e.currentTarget.reset();say('Admin password updated.')}catch(x){err.textContent=x.message}}

  function bindAgent(){
    const form=$('#adminChatForm'),input=$('#adminChatInput'),voice=$('#adminVoiceButton');
    const sendButton=form.querySelector('button[type="submit"]');
    let pending=false,recognition=null,voiceSubmitted=false,conversationOn=false,recognitionActive=false;
    let restartTimer=null,networkFailures=0,voiceGreetingArmed=false,voiceGreetingDelivered=false;
    const updateVoiceButton=()=>{
      voice.classList.toggle('active',conversationOn);
      voice.setAttribute('aria-pressed',String(conversationOn));
      voice.setAttribute('aria-label',conversationOn?'End conversation':'Start conversation');
      voice.title=conversationOn?'Conversation active · click to stop':'Start hands-free conversation';
    };
    const scheduleListen=(delay=320)=>{
      clearTimeout(restartTimer);
      if(!conversationOn||pending||adminSpeechPending||!recognition)return;
      const remain=typeof adminSpeechGuard!=='undefined'?(adminSpeechGuard?.remaining()??0):0;
      restartTimer=setTimeout(startListen,Math.max(delay,Number.isFinite(remain)?remain:450));
    };
    function startListen(){
      if(!conversationOn||pending||adminSpeechPending||recognitionActive||!recognition)return;
      if(typeof adminSpeechGuard!=='undefined'&&adminSpeechGuard?.blocked){scheduleListen(450);return}
      voiceSubmitted=false;
      try{recognition.start()}
      catch(e){if(e.name==='InvalidStateError'){scheduleListen(600);return}stopConversation();$('#adminAgentComposerStatus').textContent='The microphone could not start. Click to retry.'}
    }
    function greetAdminAfterMicrophoneReady(){
      if(!voiceGreetingArmed)return false;
      voiceGreetingArmed=false;
      if(voiceGreetingDelivered||!adminSpeechEnabled||localStorage.getItem('stonefellow.voice.greeting.v1')==='off')return false;
      voiceGreetingDelivered=true;
      const greeting='Hello. Your Admin Agent is ready. What would you like to work on?';
      $('#adminAgentComposerStatus').textContent=greeting;
      try{recognition?.abort()}catch(_){}
      recognitionActive=false;
      // Private Admin replies remain on-device; do not invoke an external TTS provider.
      void speakAdminReply(greeting);
      return true;
    }
    function stopConversation(){
      conversationOn=false;adminConversationEnabled=false;voiceGreetingArmed=false;clearTimeout(restartTimer);
      if(typeof syncAdminMusicDucking==='function')syncAdminMusicDucking();
      try{recognition?.abort()}catch(_){}recognitionActive=false;
      stopAdminSpeech();adminConversationMonitor?.close();updateVoiceButton();agent('idle','Conversation mode is off.');
      $('#adminAgentComposerStatus').textContent='Conversation mode is off.';
    }
    adminConversationResume=()=>{
      if(conversationOn&&!pending&&!adminSpeechPending){agent('listening','I’m listening.');scheduleListen()}
    };
    adminConversationMonitor=window.StonefellowBargeIn?.create(spoken=>{
      if(!conversationOn||!adminSpeechPending)return;
      stopAdminSpeech();
      const request=String(spoken||'').trim();
      if(request&&!/^(?:stop|stop speaking)$/i.test(request))void submit(request);
      else $('#adminAgentComposerStatus').textContent=request?'Agent stopped. Listening.':'Someone spoke, but the words were missed. Please continue.';
    },window,signal=>window.StonefellowBargeIn.verifyAgentSpeech(adminSpeechText,window,signal),
    stage=>handleAdminVoiceActivityProbe(stage),state=>{
      if(conversationOn&&state==='microphone-monitor-unavailable')$('#adminAgentComposerStatus').textContent='Barge-in microphone unavailable. Check permission and retry.';
      if(conversationOn&&state==='microphone-monitor-suspended')$('#adminAgentComposerStatus').textContent='Microphone audio monitor suspended. Click the mic again to retry.';
      if(conversationOn&&state==='speech-recognition-unavailable')$('#adminAgentComposerStatus').textContent='Speech recognition unavailable. Use Stop speaking if you need to interrupt the Agent.';
    },{requireTranscript:true,echoTailMs:320,echoDeadlineMs:930});
    const resize=()=>{input.style.height='auto';input.style.height=Math.min(160,Math.max(44,input.scrollHeight))+'px';};
    const stopSpeech=$('#adminAgentSpeechStop');if(stopSpeech)stopSpeech.onclick=()=>{stopAdminSpeech();$('#adminAgentComposerStatus').textContent='Agent stopped. Conversation remains ready.';};
    input.addEventListener('input',resize);
    input.addEventListener('keydown',e=>{
      if(e.key==='Enter'&&!e.shiftKey&&!e.isComposing){e.preventDefault();if(!pending)form.requestSubmit();}
    });
    async function submit(voiceOverride=null){
      const message=String(voiceOverride??input.value).trim();
      if(!message||pending)return;
      if(!window.SFAdminAgentCanvas?.send){say('Admin Agent unavailable; your draft was preserved.');return;}
      stopAdminSpeech();pending=true;clearTimeout(restartTimer);
      try{recognition?.abort()}catch(_){}recognitionActive=false;
      sendButton.disabled=true;input.readOnly=true;agent('thinking','Working on your request…');
      const status=$('#adminAgentComposerStatus');
      status.textContent='Sending message…';
      form.setAttribute('aria-busy','true');
      try{
        const localMusicReply=typeof adminMusic!=='undefined'?await adminMusic?.handle(message):null;
        const response=typeof localMusicReply==='string'
          ? {text:localMusicReply,local_music:true}
          : await (app.view==='agent-chat'?window.SFAdminAgentCanvas.send(message):window.SFAdminAgentCanvas.send(message,{preserveView:true}));
        if(!response)throw new Error('Agent reply was not confirmed.');
        if(response.local_music){window.SFAdminAgentCanvas?.recordLocalPlayerTurn?.(message,response.text);agent('responding',response.text)}
        // Do not erase a draft typed or dictated during a pending request.
        if(input.value.trim()===message)input.value='';
        resize();status.textContent='Message sent.';
        if(response.text)void speakAdminReply(response.text);
      }catch(err){
        status.textContent='Message could not be sent. Your draft is still here.';
        say('Admin Agent unavailable; message was not confirmed.');
      }finally{
        pending=false;sendButton.disabled=false;if(!adminSpeechActive&&!adminSpeechPending)agent(conversationOn?'listening':'idle');
        input.readOnly=false;form.removeAttribute('aria-busy');
        if(conversationOn&&!adminSpeechPending)scheduleListen();
      }
    }
    form.addEventListener('submit',e=>{e.preventDefault();void submit();});
    const R=window.SpeechRecognition||window.webkitSpeechRecognition;
    if(R){
      recognition=new R();recognition.lang='en-US';recognition.interimResults=true;recognition.continuous=false;
      voice.onclick=()=>{
        if(conversationOn){stopConversation();return}
        if(pending)return;
        stopAdminSpeech();conversationOn=true;adminConversationEnabled=true;voiceGreetingArmed=true;networkFailures=0;updateVoiceButton();if(typeof syncAdminMusicDucking==='function')syncAdminMusicDucking();
        agent('listening','I’m listening.');$('#adminAgentComposerStatus').textContent='Conversation active · speak naturally.';
        void adminConversationMonitor?.prepare();
        startListen();
      };
      recognition.onstart=()=>{
        recognitionActive=true;
        if(!conversationOn||pending||adminSpeechPending||(typeof adminSpeechGuard!=='undefined'&&adminSpeechGuard?.blocked)){try{recognition.abort()}catch(_){}return}
        if(greetAdminAfterMicrophoneReady())return;
        agent('listening','I’m listening.');
      };
      recognition.onresult=e=>{
        if(!conversationOn||pending||adminSpeechPending||(typeof adminSpeechGuard!=='undefined'&&adminSpeechGuard?.blocked)||voiceSubmitted)return;
        let transcript='';let final=false;
        for(let i=0;i<e.results.length;i++){
          transcript+=e.results[i][0].transcript;
          if(e.results[i].isFinal)final=true;
        }
        if(transcript.trim())networkFailures=0;
        input.value=transcript.trim();resize();
        if(final&&transcript.trim()){voiceSubmitted=true;void submit();}
      };
      recognition.onend=()=>{recognitionActive=false;if(conversationOn&&!pending&&!adminSpeechPending)scheduleListen(networkFailures?Math.min(7500,600*2**networkFailures):320)};
      recognition.onerror=e=>{
        recognitionActive=false;
        if(e.error==='not-allowed'||e.error==='service-not-allowed'||e.error==='audio-capture'){
          stopConversation();$('#adminAgentComposerStatus').textContent='Microphone permission or device unavailable. Check browser access.';return;
        }
        if(e.error==='network'){networkFailures=Math.min(5,networkFailures+1);$('#adminAgentComposerStatus').textContent='Speech service interrupted. Retrying…'}
        if(conversationOn&&!pending&&!adminSpeechPending)scheduleListen(e.error==='network'?Math.min(7500,600*2**networkFailures):500);
      };
      updateVoiceButton();
    }else{voice.disabled=true;voice.title='Voice input is not supported by this browser';}
    resize();
  }
  async function adminCommand(raw){const q=String(raw||'').trim().toLowerCase();if(!q)return;if((q.includes('agent action')||q.includes('agent proposal')||q.includes('draft approval'))&&/(show|list|review|open|status)/.test(q)){window.SFAgentCampaigns?.showHistory?.().catch(e=>say(e.message));say('Here are your governed Agent campaign actions and their review states.');return;}if(/\b(?:prepare|draft|create|build)\b.*\b(?:campaign|newsletter|vip offer|free download|discount offer)\b|\b(?:campaign|newsletter)\b.*\b(?:prepare|draft|create|build)\b/.test(q)){await openView('campaigns');setTimeout(()=>window.SFAgentCampaigns?.open?.(q.includes('vip')?'vip':q.includes('download')?'download':q.includes('discount')?'discount':'newsletter'),0);say('I opened an Agent campaign draft for your review. Nothing will be saved or sent without your exact approval.');return;}if(/photo galler|photo archive|visual archive|gallery photo|gallery image/.test(q)){await openView('media');setTimeout(()=>window.SFPhotoGalleriesAdmin?.renderInto?.('photoGalleriesPanel'),0);say('Photo Galleries are inside Media Library. Create the gallery record, reuse managed photos, publish the cover/photos, then publish when readiness is green.');return}if(/missing.*(art|artwork|cover|poster|media)|unused media|broken media|oversized media|media completeness|attach.*(photo|image|artwork|media)|use.*(photo|image|artwork).*for/.test(q)){await openView('media');say('Here is Media Library completeness and usage intelligence. I can show missing artwork, broken or unused assets, and reusable media for releases, shows, campaigns, store products, and the site.');return}if(/media library|media asset|song media|audio upload|artwork upload|photo upload|video upload/.test(q)){await openView('media');say('Here is the Media Library. Upload assets once, inspect extracted metadata, then attach them to songs, releases, shows or campaigns.');return}if(/scan|folder|upload|import/.test(q)){await openView('uploads');say('Attach or rescan a music folder, choose a metadata template, review the detected recordings, then import.');return}if(/distribution|distributor|dsp|spotify|apple music|youtube music|amazon music|bandcamp|release readiness|delivery package|upc|ean|preflight/.test(q)){await openView('distribution');say('Here is Distribution + Publishing for release preflight, identifiers, distributor packages, DSP status and live links.');return}if(/professional inquir|booking inquir|booking request|licensing request|sync request|collaboration request|contact inbox|contact request/.test(q)){await openView('crm');setTimeout(()=>window.SFInquiriesAdmin?.renderInto?.('professionalInquiriesPanel'),0);say('Professional inquiries are inside Fans + CRM, separate from fan marketing consent.');return}if(/press kit|epk|media relations|press contact|journalist|reviewer|radio contact|podcast contact|press outreach|press coverage/.test(q)){await openView('press');say('Here is EPK + Press for electronic press kits, media contacts, governed outreach, coverage, and real EPK engagement.');return}if(/rights|royalt|ownership|split|iswc|pro work|licen[sc]|clearance|ipi|cae|master owner|publishing rights/.test(q)){await openView('rights');say('Here is Rights + Licensing for ownership splits, registrations, licenses and release clearance. Stonefellow does not infer ownership percentages from free-text credits.');return}if(/template|songwriting|metadata default/.test(q)){await openView('templates');say('Metadata templates hold reusable songwriting, rights, PRO, production and release defaults.');return}if(/missing.*isrc|isrc.*missing/.test(q)){app.missingOnly='isrc';await openView('catalog');say('Showing catalog recordings without an ISRC.');return}if(/missing.*writer|writer.*missing/.test(q)){app.missingOnly='writer';await openView('catalog');say('Showing catalog recordings missing writer metadata.');return}if(/songbook|publish.*lyrics|lyrics.*publish|verse|chorus|bridge|lyric annotation|annotate.*lyrics/.test(q)){app.missingOnly='';await openView('catalog');say('Songbook lives inside each Catalog track. Open the recording to edit canonical lyrics, structure verse/chorus/bridge sections, add line annotations, review readiness, and explicitly publish the public Songbook.');return}if(/catalog|song|track/.test(q)){app.missingOnly='';await openView('catalog');say('Here is the master catalog. Click a recording to edit track-specific metadata and its Songbook.');return}if(/knowledge|document|image|folder|reference|notes/.test(q)&&!/scan|upload|import/.test(q)){await openView('knowledge');say('Here is the agent knowledge base. Create folders, upload documents or images, and explicitly choose what the public agent may use.');return}if(/merch|product|inventory|sku|shirt|poster|store item/.test(q)){await openView('products');if(/create|new|add/.test(q))setTimeout(()=>window.SFProductsAdmin?.openProduct?.(''),0);say('Here is Merch + Products. I can help create products, variants, inventory and product media.');return}if(/ticket|rsvp|guest list|check.?in|meet.?greet/.test(q)){await openView('ticketing');say('Here is Tickets + VIP for show offers, reservations, guest lists and check-in.');return}if(/membership|vip|member content|exclusive content|early access|presale/.test(q)){await openView('membership');say('Here is Membership + VIP. Membership benefits extend the existing subscription packages and billing lifecycle.');return}if(/segment|lifecycle|automation|journey|win.?back|fan nurture|audience rule/.test(q)){await openView('automations');say('Here are dynamic fan segments and lifecycle automations. Build reusable audiences, then publish governed journeys with consent-aware actions.');return}if(/campaign|newsletter signup|free download|vip offer|discount offer|fan acquisition|promotion/.test(q)){await openView('campaigns');if(/create|new|build/.test(q))setTimeout(()=>window.SFCampaignAdmin?.openEditor?.(0),0);say('Here is the Campaign Builder. Drag triggers, audience gates, offers, messages and conversion actions onto the canvas.');return}if(/launch plan|release calendar|operating calendar|promotion calendar|milestone|launch readiness|release plan/.test(q)){await openView('calendar');say('Here is the Operating Calendar with source dates, launch milestones, dependencies and readiness.');return}if(/release|album|ep|single|publish|artwork|cover/.test(q)){await openView('releases');say('Here is the release builder and publishing workflow.');return}if(/support case|customer care|shipment|tracking|return|refund|delivery|fulfillment/.test(q)){await openView('fulfillment');say('Here is Fulfillment + Care for shipments, refunds, returns and fan support cases.');return}if(/order|sale/.test(q)){await openView('orders');say('Showing direct-sale orders.');return}if(/pod|record press|pressing|manufactur|vinyl|cassette/.test(q)){await openView('pod');say('Showing physical manufacturing handoffs.');return}if(/user|account|member|administrator/.test(q)){await openView('users');say('Here are Stonefellow user accounts and administrator roles.');return}if(/billing|invoice|receipt|email verification|password reset|webhook/.test(q)){await openView('customer');say('Here are customer lifecycle, transactional email and recurring billing controls.');return}if(/package|plan|subscription|monthly|trial/.test(q)){await openView('packages');say('Here are the public monthly packages and free-trial settings.');return}if(/analytics|listen|audience|plays|streams|revenue|growth|fan value|top supporters|campaign performance|campaign roi|business performance|conversion/.test(q)){await openView('analytics');say('Here is Performance Intelligence across listening, CRM growth, recorded revenue, campaigns, merch, membership, tickets, automations and fan value.');return}if(/health|diagnostic|operations|provider status|audit log/.test(q)){await openView('operations');say('Here are provider diagnostics, operational events, audit history and publishing readiness.');return}if(/brain|decision|cognit|route|agent audit/.test(q)){await openView('brain');say('Here is the Agent Brain decision ledger. It shows JEV routes, Stonefellow actions, context selection and response evaluations.');return}if(/api key|openai|chatgpt|claude|anthropic|elevenlabs|jev|ai provider|llm|voice provider/.test(q)){await openView('ai');say('Here are the server-side AI, JEV cognitive routing and voice provider settings.');return}if(/theme|appearance|visual brand|brand color|site color|typeface|typography|dark mode|light mode|color scheme/.test(q)){await openView('settings');say('Artist Brand & Visual Theme lives in Settings. Build a safe draft, check contrast readiness, preview the real public site, then publish when ready.');return}if(/storytelling|artist story|biography|bio|timeline|milestone|editorial|release story|song story|track story|show story/.test(q)){await openView('settings');say('Artist Story, Editorial & Timeline lives in Settings. Build Stonefellow About copy, editorial essays, release/song/show stories, and historical milestones around the existing catalog.');return}if(/homepage|home page|landing page|splash page|artist homepage/.test(q)){await openView('settings');say('Artist Homepage lives in Settings. You can turn the single-artist homepage plugin on or off, reorder sections, and choose featured music, shows and merch.');return}if(/setting|logout/.test(q)){await openView('settings');say('Here are admin and folder-access settings.');return}await openView('dashboard');say('I can build campaigns, manage releases and artwork, open the knowledge base, scan a music folder, create metadata templates, find missing ISRCs, or show orders and POD handoffs.')}

  window.addEventListener?.('pagehide',()=>adminConversationMonitor?.close());
  startApp();
})();
