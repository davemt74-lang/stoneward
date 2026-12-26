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
  // Native looping avoids a pause between passes. Only a separate, audible speech
  // track can drive the loop. Other shots keep their last frame until both tracks end.
  function timing(job,video,voice,finish){
    const separate=!!voice&&voice!==video;
    const loop=job.loop===true||job.format==='loop';
    let narrated=false;
    function speech(enabled){
      narrated=separate&&enabled;
      video.loop=loop&&narrated;
    }
    function complete(){
      if(video.loop?voice.ended:video.ended&&(!narrated||voice.ended))finish();
    }
    video.onended=complete;
    if(separate)voice.onended=complete;
    return {speech,complete};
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
      run++;active=speaking=false;clock.speech(false);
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
        video.classList.add('on');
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
  function message(frame,controls,job,music,finish){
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
    const clock=timing(job,video,voice,finish);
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
    video.onplaying=()=>video.classList.add('on');
    video.onerror=finish;
    if(voice!==video){voice.onerror=fallback;voice.src=job.audio;}
    music.addEventListener('volumechange',followMusic);
    video.src=job.video;
    void start();
    return {destroy(){
      removed=true;attempt++;clock.speech(false);
      music.removeEventListener('volumechange',followMusic);
      for(const media of new Set([video,voice])){
        media.onended=media.onerror=media.onplaying=null;
        media.pause();media.removeAttribute('src');media.load();
      }
    }};
  }
  window.SFRunwayVideo={progress,player,message};
})();
