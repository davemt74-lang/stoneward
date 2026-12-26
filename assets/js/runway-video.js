/* Sample and Admin clips are opt-in. Private messages can take a turn between songs. */
(() => {
  'use strict';
  function progress(host,job){
    let label='Finding a matching clip';
    if(job)label=job.state==='retrying'?'Reconnecting':job.state==='throttled'?'Waiting for Runway':
      job.stage==='writing'?'Writing your message':job.stage==='voice'?'Adding voice':'Creating video';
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
    const loop=job.loop===true||job.format==='loop';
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
      if(loop&&narrated?voice.ended:active.ended&&(!narrated||voice.ended))finish();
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
      if(!narrated||voice.ended){finish();return;}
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
    function advance(){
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
    return {speech,complete,prepare,reset,driver};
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
    let run=0,removed=false,active=false,speaking=false;
    const clock=timing(job,video,voice,stop);
    function stop(){
      run++;active=speaking=false;clock.reset();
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
      removed=true;stop();video.onerror=video.onended=null;
      video.remove();video.removeAttribute('src');video.load();
      if(voice){voice.onerror=voice.onended=null;voice.removeAttribute('src');voice.load();}
    }};
  }
  // Private listener messages have separate video and speech. Never change the music source or
  // use it for narration, since the listening observer measures only the persistent music element.
  function message(frame,controls,job,music,finish,played){
    const video=document.createElement('video');
    video.className='runway-film';
    video.playsInline=true;video.muted=true;video.setAttribute('aria-hidden','true');
    const voice=job.audio?new Audio():video;
    const line=document.createElement('span'),sound=document.createElement('button'),skip=document.createElement('button');
    line.className='runway-line';line.textContent=job.line;
    sound.type=skip.type='button';skip.textContent='Skip video';
    controls.replaceChildren(line,sound,skip);
    frame.append(video);
    let removed=false,attempt=0,quiet=false,blocked=false,override=false;
    const clock=timing(job,video,voice,finish,played);
    function volume(){
      voice.volume=override?(music.volume||1):music.volume;
      voice.muted=quiet||blocked||(!override&&(music.muted||music.volume===0));
      clock.speech(!voice.muted);
      sound.textContent=blocked?'Play with voice':voice.muted?'Unmute voice':'Mute voice';
    }
    function followMusic(){override=false;volume();clock.complete();}
    function fallback(){
      if(removed)return;
      blocked=true;volume();
      if(voice!==video)voice.pause();
      if(video.paused&&!video.ended){
        video.muted=true;
        video.play().catch(()=>{if(!removed)finish();});
      }
      clock.complete();
    }
    async function start(){
      const ticket=++attempt;
      blocked=false;quiet=false;
      try{
        volume();
        if(video.currentTime)video.currentTime=0;
        if(voice!==video&&voice.currentTime)voice.currentTime=0;
        const plays=[video.play()];
        if(voice!==video)plays.push(voice.play());
        await Promise.all(plays);
      }catch(error){
        if(removed||attempt!==ticket)return;
        if(error.name==='NotAllowedError')fallback();
        else finish();
      }
    }
    sound.onclick=()=>{
      // An explicit request for this line must not unmute the next track.
      if((music.muted||music.volume===0)&&voice.muted)override=true;
      if(blocked){void start();return;}
      quiet=!voice.muted;volume();clock.complete();
    };
    skip.onclick=finish;
    video.onplaying=()=>{video.classList.add('on');played?.();clock.prepare();};
    captions(line,job.line,video,voice,clock);
    video.onerror=finish;
    if(voice!==video){voice.onerror=fallback;voice.src=job.audio;}
    music.addEventListener('volumechange',followMusic);
    video.src=job.video;
    void start();
    // Native "ended" events handle normal completion. If one never arrives,
    // monitor the actual foreground stream, not the repeating silent visual.
    return {driver:clock.driver,destroy(){
      removed=true;attempt++;clock.reset();
      music.removeEventListener('volumechange',followMusic);
      for(const media of new Set([video,voice])){
        media.onended=media.onerror=media.onplaying=media.ontimeupdate=null;
        media.pause();media.removeAttribute('src');media.load();
      }
    }};
  }
  window.SFRunwayVideo={progress,player,message};
})();
