/* Private catalog rehearsal. Keep the actual music player, song boundary and message renderer. */
(() => {
  'use strict';
  function create(job,audio){
    const start=document.getElementById('stageTestStart');
    const status=document.getElementById('stageTestStatus');
    const exit=document.getElementById('stageTestClose');
    const send=type=>parent.postMessage({type},location.origin);
    let player,films,queue,phase='idle',timer;
    function stop(message,button='Replay test'){
      clearTimeout(timer);
      phase='idle';
      player.pause();
      films.reset();
      status.textContent=message;
      start.textContent=button;
      start.hidden=!queue.length;
    }
    function onError(message){
      if(phase==='idle')return;
      if(message==='Tap Play to continue.'){
        if(player.state().index===1){
          clearTimeout(timer);
          phase='blocked';
          start.hidden=false;
          start.textContent='Play next';
          status.textContent='Tap to hear the next song.';
        }else stop('Tap to start with sound.','Start test');
      }else stop(message,'Retry test');
    }
    function guard(){
      clearTimeout(timer);
      timer=setTimeout(()=>stop('Playback stalled. Check this song and try again.','Retry test'),15000);
    }
    function run(){
      if(phase==='blocked'){
        phase='next';
        start.hidden=true;
        guard();
        player.toggle();
        return;
      }
      if(!queue.length||phase!=='idle')return;
      phase='ending';
      start.hidden=true;
      status.textContent='Loading the song ending…';
      guard();
      player.select(queue);
    }
    function interlude(signal){
      if(phase==='next'){stop('Test complete · Next song played');return;}
      if(phase!=='ending'||player.state().index!==0)return;
      clearTimeout(timer);
      phase='video';
      status.textContent='2 of 3 · '+job.title;
      return films.playSaved(job,signal)?.then(()=>{
        if(signal.aborted||phase!=='video')return;
        phase='next';
        status.textContent='Starting the next song…';
        guard();
      });
    }
    function mount(controller,stage){
      player=controller;films=stage;
      const [first,next]=player.state().order;
      queue=first?[first,next||first]:[];
      // All browsing actions are inert in this frame. Keep the hero and the message controls live.
      for(const el of document.querySelectorAll('#rail,#content > .pad,#player,.skip'))el.inert=true;
      document.addEventListener('click',event=>{
        if(event.target.closest('[data-action=stage]')&&films.showing())films.skip();
      });
      start.onclick=run;
      exit.onclick=()=>{
        stop('Test closed');
        if(window===parent)location.replace('admin/');
        else send('stoneward-stage-close');
      };
      document.addEventListener('keydown',event=>{
        if(event.key==='Escape'){event.preventDefault();exit.click();}
      });
      window.addEventListener('pagehide',()=>stop('Test stopped'));
      document.addEventListener('visibilitychange',()=>{
        if(document.hidden&&phase!=='idle')stop('Test stopped while hidden.');
      });
      audio.addEventListener('loadedmetadata',()=>{
        if(phase!=='ending'||player.state().index!==0)return;
        if(!Number.isFinite(audio.duration)||audio.duration<=0){stop('This song has no usable duration.');return;}
        // Use the decoder's exact duration. The catalog value can be rounded or outdated.
        try{player.seek(Math.max(0,audio.duration-4));}
        catch{stop('This song could not seek to the ending.');return;}
        status.textContent='1 of 3 · Song ending';
      });
      audio.addEventListener('playing',()=>{
        if(phase==='next'){
          status.textContent='3 of 3 · '+(next?'Next song':'Only song · Replay');
          guard();
        }
      });
      audio.addEventListener('timeupdate',()=>{
        if(phase==='next'&&player.state().index===1&&audio.currentTime>=5)
          stop(next?'Test complete · Next song played':'Test complete · Only song replayed');
      });
      send('stoneward-stage-ready');
      if(!first){status.textContent='Publish a local song to test playback.';return;}
      if(document.hidden){stop('Ready to preview.','Start test');return;}
      run();
    }
    return {mount,interlude,onError};
  }
  window.SFStageTest={create};
})();
