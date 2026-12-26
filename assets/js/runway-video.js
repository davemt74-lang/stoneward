/* Sample and Admin clips are opt-in. Private messages can take a turn between songs. */
(() => {
  'use strict';
  function progress(host,job){
    let label='Finding a matching clip';
    if(job)label=job.state==='retrying'?'Reconnecting':job.state==='throttled'?'Waiting for Runway':
      ({writing:'Writing your message',scene:'Preparing the scene',portrait:'Matching the portrait',
        casting:'Preparing the artist',avatar:'Matching the voice',voice:'Adding voice'})[job.stage]||'Creating video';
    let meter=host.querySelector('progress');
    if(!meter){
      const status=document.createElement('span');
      status.setAttribute('role','status');
      meter=document.createElement('progress');
      meter.max=100;
      host.replaceChildren(status,meter);
    }
    meter.setAttribute('aria-label',label);
    if(job?.progress)meter.value=job.progress;else meter.removeAttribute('value');
    host.firstChild.textContent=label+(job?.progress?' · '+job.progress+'%':'');
  }
  // The voice is the clock for extended messages. Only the silent shots change.
  // Keep a single video element in the layout and prepare at most one extra ahead.
  function timing(job,video,voice,finish,played){
    const separate=!!voice&&voice!==video;
    const loop=separate&&(job.loop===true||job.format==='loop');
    const urls=loop&&separate&&Array.isArray(job.shots)?
      [...new Set(job.shots.filter(url=>typeof url==='string'&&url&&url!==job.video))]:[];
    const loaded=[video];
    let narrated=false,active=video,rotate=urls.length>0;
    function speech(enabled){
      narrated=separate&&enabled;
      active.loop=loop&&narrated&&!rotate;
      if(narrated&&!active.paused)prepare();
    }
    function driver(){
      return narrated&&!voice.ended?voice:active;
    }
    function complete(){
      if(loop&&narrated?voice.ended:active.ended&&(!narrated||voice.ended))finish('completed');
    }
    function show(next){
      if(active===next)return;
      active.pause();
      active.replaceWith(next);
      active=next;
      active.classList.add('on');
    }
    function recover(){
      if(!rotate)return;
      rotate=false;
      if(active===video&&!active.ended){speech(narrated);return;}
      show(video);
      if(!narrated||voice.ended){finish('completed');return;}
      video.loop=true;
      video.currentTime=0;
      video.play().catch(()=>{/* Keep the narration and last visible frame. */});
    }
    function prepare(){
      if(!rotate||!narrated||active!==loaded.at(-1)||loaded.length>urls.length)return;
      const next=document.createElement('video');
      next.className=video.className;
      next.playsInline=true;next.muted=true;next.preload='auto';
      next.setAttribute('aria-hidden','true');
      const index=loaded.length-1;
      next.onplaying=()=>{
        if(next!==active)return;
        played?.(index);
        prepare();
      };
      next.onended=advance;
      next.onerror=()=>{if(active===next)recover();};
      next.src=urls[index];
      loaded.push(next);
    }
    // Prefer the last breath of a shot when the next silent visual is already decoded.
    // Do not cut an embedded speaking face, seek narration or wait for another shot.
    function cut(pauses){
      if(!rotate||!narrated||active.paused||active.ended||!Number.isFinite(active.duration)||
        active.duration-active.currentTime>1.25||voice.duration-voice.currentTime<1.5)return;
      const next=loaded[(loaded.indexOf(active)+1)%loaded.length];
      if(next===active||next.error||next.readyState<2)return;
      if(pauses.some(p=>voice.currentTime>=p.at-.08&&voice.currentTime<=p.until+.08))advance();
    }
    function advance(event){
      if(event&&event.target!==active)return;
      if(!rotate||!narrated||voice.ended){complete();return;}
      prepare();
      const next=loaded[(loaded.indexOf(active)+1)%loaded.length];
      // Browsers can decline preloading. Keep motion on the original if a
      // subsequent shot is unavailable instead of freezing the performance.
      if(next.error||next.readyState<2){recover();return;}
      show(next);
      next.currentTime=0;
      next.play().catch(()=>{if(active===next&&narrated)recover();});
    }
    function reset(){
      speech(false);
      show(video);
      for(const extra of loaded.splice(1)){
        extra.onplaying=extra.onended=extra.onerror=null;
        extra.pause();extra.removeAttribute('src');extra.load();
      }
      rotate=urls.length>0;
    }
    video.onended=advance;
    if(separate)voice.onended=complete;
    return {speech,complete,prepare,reset,driver,cut};
  }
  // Long transcripts would cover the picture and controls on a phone. Use the
  // actual media timeline and phrase boundaries when timed words are unavailable.
  function captions(line,text,video,voice,clock){
    const words=text.split(/\s+/);
    if(words.length<=22&&text.length<=150)return;
    const phrases=[];
    let phrase='';
    for(const [index,word] of words.entries()){
      const previous=phrase;
      if(previous&&(previous.length+word.length>79||previous.length>35&&/[.!?,…]$/u.test(previous))){
        phrases.push({end:index,phrase});phrase='';
      }
      phrase+=phrase?' '+word:word;
    }
    phrases.push({end:words.length,phrase});
    function sync(){
      const stream=clock.driver();
      if(stream===video&&voice!==video&&!voice.muted&&voice.ended)return;
      const at=stream.duration>0?stream.currentTime/stream.duration*words.length:0;
      const part=phrases.find(p=>p.end>at)||phrases.at(-1);
      if(line.textContent!==part.phrase)line.textContent=part.phrase;
    }
    video.ontimeupdate=voice.ontimeupdate=sync;
    sync();
  }
  // The embedded portrait remains the only voice and playback clock. A silent establishing
  // shot covers at most its opening 2.5 seconds. Missing or late footage never blocks speech.
  function portrait(frame,video,job){
    if(job.kind!=='avatar')return;
    video.classList.add('runway-avatar');
    if(!job.leadIn||job.audio)return;
    let intro,timer,started=false;
    const limit=()=>Number.isFinite(video.duration)?Math.min(2.5,video.duration*.42):2.5;
    function remove(){
      clearTimeout(timer);
      if(!intro)return;
      intro.onplaying=intro.onended=intro.onerror=null;
      intro.pause();intro.removeAttribute('src');intro.load();intro.remove();intro=null;
      frame.classList.remove('runway-hybrid');
    }
    function start(){
      if(started||video.currentTime>.6)return;
      started=true;
      const next=intro=document.createElement('video');
      next.className='runway-film runway-intro';next.playsInline=true;
      next.muted=next.defaultMuted=true;next.setAttribute('aria-hidden','true');
      next.onplaying=()=>{
        if(video.currentTime>Math.min(.85,limit()/2)){remove();return;}
        next.classList.add('on');
      };
      next.onended=next.onerror=remove;
      frame.classList.add('runway-hybrid');frame.append(next);
      next.src=job.leadIn;
      next.play().catch(()=>{if(intro===next)remove();});
    }
    function cut(){
      if(!intro||video.currentTime<limit())return;
      if(!intro.classList.contains('on'))return;
      intro.classList.remove('on');
      timer=setTimeout(remove,360);
    }
    function reset(){remove();started=false;}
    video.addEventListener('playing',start);
    video.addEventListener('timeupdate',cut);
    return {reset,destroy(){
      reset();
      video.removeEventListener('playing',start);
      video.removeEventListener('timeupdate',cut);
    }};
  }
  function player(frame,controls,job){
    const video=document.createElement('video'),voice=job.audio?new Audio():null;
    video.className='runway-film';video.playsInline=true;video.muted=true;video.preload='metadata';
    video.setAttribute('aria-hidden','true');
    video.src=job.video;
    if(voice){voice.preload='none';voice.src=job.audio;}
    const line=document.createElement('span'),replay=document.createElement('button'),listen=document.createElement('button');
    line.className='runway-line';line.textContent=job.line;
    replay.type=listen.type='button';
    replay.textContent='Play clip';listen.textContent='Play with voice';
    controls.replaceChildren(line,replay,listen);
    frame.append(video);
    const opening=portrait(frame,video,job);
    let run=0,removed=false,active=false,speaking=false;
    const clock=timing(job,video,voice,stop);
    const mix=window.SFRunwaySpeech?.attach(job,voice||video,line,clock);
    function stop(){
      run++;active=speaking=false;clock.reset();opening?.reset();
      video.pause();voice?.pause();
      video.classList.remove('on');
      replay.textContent='Replay';
      listen.textContent='Play with voice';
    }
    function error(){
      stop();
      if(!removed)controls.textContent='Clip unavailable';
    }
    async function play(sound=false){
      if(removed)return;
      stop();
      const ticket=run;
      try{
        active=true;clock.speech(sound);
        video.muted=!sound||!!voice;
        video.currentTime=0;
        if(voice)voice.currentTime=0;
        const promises=[video.play()];
        if(sound&&voice)promises.push(voice.play());
        await Promise.all(promises);
        if(removed||ticket!==run)return;
        speaking=sound;
        video.classList.add('on');clock.prepare();
        replay.textContent='Stop';
        if(sound)listen.textContent='Mute voice';
      }catch(e){
        if(removed||ticket!==run)return;
        if(sound&&e.name==='NotAllowedError')return play(false);
        stop();
        if(e.name!=='NotAllowedError'&&e.name!=='AbortError')error();
      }
    }
    replay.onclick=()=>active?stop():play(false);
    listen.onclick=()=>{
      if(speaking){
        speaking=false;clock.speech(false);
        video.muted=true;voice?.pause();listen.textContent='Play with voice';
        clock.complete();
      }else void play(true);
    };
    video.onerror=error;
    if(voice)voice.onerror=error;
    return {video,play,stop,destroy(){
      removed=true;opening?.destroy();mix?.destroy();stop();video.onerror=video.onended=null;
      video.remove();video.removeAttribute('src');video.load();
      if(voice){voice.onerror=voice.onended=null;voice.removeAttribute('src');voice.load();}
    }};
  }
  // Embedded avatars and separate clips share the same controls. Never change the music source or
  // use it for narration, since the listening observer measures only the persistent music element.
  function message(frame,controls,job,music,finish,played,icon,settings,note){
    const video=document.createElement('video');
    video.className='runway-film';
    video.playsInline=true;video.defaultMuted=!!job.audio;video.muted=true;video.setAttribute('aria-hidden','true');
    const voice=job.audio?new Audio():video;
    const line=document.createElement('span'),sound=document.createElement('button'),skip=document.createElement('button');
    line.className='runway-line';line.textContent=job.line;
    sound.type=skip.type='button';
    sound.className='stage-mute';
    skip.className='stage-skip';skip.title=skip.textContent='Skip video';
    controls.replaceChildren(line,sound,skip);
    const tools=settings?.(frame,sound,skip);
    frame.append(video);
    const opening=portrait(frame,video,job);
    let removed=false,attempt=0,quiet=false,blocked=false,override=false;
    let waiting=false,retried=false,started=false,interrupted=false;
    const beforeFrame=()=>!video.currentTime&&(!started||video.played?.length===0);
    const clock=timing(job,video,voice,outcome=>{
      if(removed||waiting)return;
      // An aborted load can signal the end at time zero, even before the first frame.
      if(beforeFrame()){recoverPicture();return;}
      finish(outcome);
    },played);
    const mix=window.SFRunwaySpeech?.attach(job,voice,line,clock);
    function volume(){
      const level=override?(music.volume||1):music.volume;
      if(mix)mix.volume(level);else voice.volume=level;
      voice.muted=quiet||blocked||(!override&&(music.muted||music.volume===0));
      clock.speech(!voice.muted);
      sound.title=sound.textContent=waiting?'Play video':blocked?'Play with voice':voice.muted?'Unmute voice':'Mute voice';
      if(blocked)sound.classList.add('stage-resume');
      else sound.classList.remove('stage-resume');
      if(icon&&!blocked)sound.insertAdjacentHTML('afterbegin',icon(voice.muted?'mute':'volume'));
      tools?.sync(blocked);
    }
    function followMusic(){override=false;volume();clock.complete();}
    // Speech is optional. An interrupted or unavailable voice never closes a playable film.
    function fallback(error){
      if(removed||blocked)return;
      note?.(error?.name==='NotAllowedError'?'voiceBlocked':'voiceError');
      blocked=true;volume();
      if(voice!==video)voice.pause();
      clock.complete();
    }
    // Browser policy can also reject a muted picture. Keep the same stage, controls
    // and queue hold available for a real tap, bounded by the stage stall watchdog.
    function recoverPicture(retry=true,reason='interrupted'){
      if(removed||waiting)return;
      interrupted=true;
      note?.(reason);
      // A bad source at startup is worth a manual reload, not an automatic loop.
      if(!retry&&!beforeFrame()){finish('failed');return;}
      ++attempt;
      waiting=!retry||retried;
      if(waiting)note?.('waiting');
      retried=true;blocked=true;
      volume();
      if(voice!==video)voice.pause();
      if(waiting)video.pause();
      else void play(video,attempt);
    }
    async function play(media,ticket){
      try{
        if(media.error)media.load();
        if(media.currentTime||media.ended)media.currentTime=0;
        await media.play();
      }catch(error){
        if(removed||attempt!==ticket||waiting)return;
        if(media!==video){fallback(error);return;}
        const denied=error?.name==='NotAllowedError';
        recoverPicture(media.error?media.error.code<=2:denied||error?.name==='AbortError',
          denied?'blocked':error?.name==='AbortError'?'interrupted':'videoError');
      }
    }
    function start(){
      const ticket=++attempt;
      waiting=retried=started=blocked=quiet=false;
      volume();
      // Start both within this gesture. Handle their rejections independently so a
      // rejected voice cannot cancel the picture or a stale attempt cancel a retry.
      void play(video,ticket);
      if(voice!==video&&ticket===attempt)void play(voice,ticket);
    }
    sound.onclick=()=>{
      // An explicit request for this line must not unmute the next track.
      if(!waiting&&(music.muted||music.volume===0)&&voice.muted)override=true;
      if(blocked){note?.('tap');start();return;}
      quiet=!voice.muted;volume();note?.(voice.muted?'muted':'unmuted');clock.complete();
    };
    skip.onclick=()=>finish('skipped');
    video.onplaying=()=>{
      if(removed||waiting)return;
      started=true;video.classList.add('on');
      note?.('frame');
      if(interrupted)note?.('recovered');
      if(voice===video&&!voice.muted)note?.('voice');
      played?.();clock.prepare();
    };
    video.onpause=()=>{
      if(beforeFrame()&&video.paused&&!video.ended&&!video.error)recoverPicture();
    };
    const advance=video.onended;
    video.onended=event=>{
      if(beforeFrame()){recoverPicture();return;}
      advance(event);
    };
    if(!mix)captions(line,job.line,video,voice,clock);
    video.onerror=()=>recoverPicture(video.error?.code<=2,'videoError');
    if(voice!==video){
      voice.onerror=fallback;
      voice.onplaying=()=>{if(!removed&&!voice.muted)note?.('voice');};
      voice.src=job.audio;
    }
    music.addEventListener('volumechange',followMusic);
    video.src=job.video;
    start();
    // Native "ended" events handle normal completion. If one never arrives,
    // monitor the actual foreground stream, not the repeating silent visual.
    return {driver:clock.driver,waiting:()=>waiting,attempt:()=>attempt,destroy(){
      removed=true;attempt++;tools?.destroy();opening?.destroy();mix?.destroy();clock.reset();
      music.removeEventListener('volumechange',followMusic);
      for(const media of new Set([video,voice])){
        media.onended=media.onerror=media.onplaying=media.onpause=media.ontimeupdate=null;
        media.pause();media.removeAttribute('src');media.load();
      }
    }};
  }
  window.SFRunwayVideo={progress,player,message};
})();
