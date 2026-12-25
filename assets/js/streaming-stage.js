/* The still banner remains the fallback during matching, rendering and playback failures. */
(() => {
  'use strict';
  function create(banners,send){
    let active=null,timer,lastView=null;
    const motion=matchMedia('(prefers-reduced-motion: reduce)');
    function close(){
      clearTimeout(timer);
      if(!active)return;
      active.player?.destroy();active.panel.remove();
      active.hero.classList.remove('with-clip');
      active=null;banners?.hold(false);
    }
    function visit(page,id){
      if(page==='album'||page==='track')lastView={page,id};
    }
    function reset(){lastView=null;close();}
    function update(hero,track,playing,owner,personalized){
      if(!hero?.classList.contains('stage-open')||!track||track.teaser){close();return;}
      const source=banners?banners.source():'default';
      if(!source){close();return;}
      const key=JSON.stringify([owner,source,track.id,playing,personalized]);
      if(active?.key===key){
        if(!active.panel.isConnected){
          active.hero=hero;
          if(active.player)hero.append(active.player.video);
          hero.append(active.panel);hero.classList.toggle('with-clip',!active.panel.hidden);
        }
        return;
      }
      close();
      const panel=document.createElement('div');
      panel.className='stage-film-controls';
      const session={key,hero,panel};
      active=session;
      banners?.hold(true);
      hero.classList.add('with-clip');
      hero.append(panel);
      window.SFRunwayVideo.progress(panel);
      const query={action:'match',owner,source,track:track.id,playing,view:personalized?lastView:null};
      function fallback(){
        if(active!==session)return;
        panel.hidden=true;
        session.hero.classList.remove('with-clip');
        banners?.hold(false);
      }
      async function step(body){
        if(active!==session)return;
        try{
          const {job}=await send(body);
          if(active!==session)return;
          if(job.state==='still'||job.state==='failed'){fallback();return;}
          if(job.state==='ready'){
            const player=window.SFRunwayVideo.player(session.hero,panel,job);
            session.player=player;
            player.video.addEventListener('ended',()=>banners?.hold(false));
            player.video.addEventListener('play',()=>banners?.hold(true));
            player.video.addEventListener('pause',()=>banners?.hold(false));
            const bounds=session.hero.getBoundingClientRect();
            if(!motion.matches&&!document.hidden&&bounds.bottom>100&&bounds.top<innerHeight)void player.play();
            else banners?.hold(false);
            return;
          }
          window.SFRunwayVideo.progress(panel,job);
          timer=setTimeout(()=>step({action:'poll',owner,id:job.id}),job.state==='queued'?150:5200);
        }catch{fallback();}
      }
      // Ignore fast scroll-throughs and transient song or account changes.
      timer=setTimeout(()=>{
        if(session.hero.getBoundingClientRect().bottom<80){fallback();return;}
        void step(query);
      },650);
    }
    document.addEventListener('visibilitychange',()=>{if(document.hidden)active?.player?.stop();});
    window.addEventListener('pagehide',()=>active?.player?.stop());
    return {update,visit,reset,close};
  }
  window.SFRunwayStage={create};
})();
