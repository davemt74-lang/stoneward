/* One five-second clip. Audio is always opt-in, independent of the music player. */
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
    let run=0,removed=false;
    function stop(){
      run++;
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
      stop();
      const ticket=run;
      try{
        video.muted=!sound||!!voice;
        video.currentTime=0;
        if(voice)voice.currentTime=0;
        const promises=[video.play()];
        if(sound&&voice)promises.push(voice.play());
        await Promise.all(promises);
        if(removed||ticket!==run)return;
        video.classList.add('on');
        replay.textContent='Stop';
        if(sound)listen.textContent='Mute voice';
      }catch(e){
        if(removed||ticket!==run)return;
        stop();
        if(e.name!=='NotAllowedError'&&e.name!=='AbortError')error();
      }
    }
    replay.onclick=()=>video.paused?play(false):stop();
    listen.onclick=()=>{
      if(!video.paused&&(!video.muted||(voice&&!voice.paused))){
        video.muted=true;voice?.pause();listen.textContent='Play with voice';
      }else void play(true);
    };
    video.onended=stop;
    video.onerror=error;
    if(voice)voice.onerror=error;
    return {video,play,stop,destroy(){
      removed=true;stop();video.onerror=video.onended=null;
      video.remove();video.removeAttribute('src');video.load();
      if(voice){voice.onerror=null;voice.removeAttribute('src');voice.load();}
    }};
  }
  window.SFRunwayVideo={progress,player};
})();
