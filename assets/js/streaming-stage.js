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
    // A song's video job outlives a banner change and the transition to the next track.
    // A new play may start before the completed song's video has finished rendering.
    const pending=new Map();
    let letter=null,requested='';
    function discard(request){
      clearTimeout(request.timer);
      pending.delete(request.play);
      request.badge?.remove();
    }
    function dismiss(){
      if(!letter)return;
      letter.player.destroy();
      letter.node.parentElement?.classList.remove('with-clip');
      letter.node.remove();
      letter=null;
      banners?.hold(false);
    }
    function present(hero){
      if(!letter)return false;
      const box=hero?.getBoundingClientRect();
      const onStage=hero?.classList.contains('stage-open')&&box.bottom>100&&box.top<innerHeight;
      const target=onStage?hero:document.body;
      if(onStage)close();
      if(letter.node.parentElement!==target){
        letter.node.parentElement?.classList.remove('with-clip');
        letter.node.classList.toggle('in-stage',!!onStage);
        target.append(letter.node);
        banners?.hold(!!onStage);
      }
      if(onStage)hero.classList.add('with-clip');
      return true;
    }
    function deliver(job){
      dismiss();close();
      const node=document.createElement('aside');
      node.className='song-message';
      node.setAttribute('aria-label','A personal video from Stonefellow');
      const panel=document.createElement('div');
      panel.className='stage-film-controls';
      panel.setAttribute('aria-live','polite');
      node.append(panel);
      const player=window.SFRunwayVideo.player(node,panel,job);
      const done=document.createElement('button');
      done.type='button';done.textContent='Dismiss';done.onclick=dismiss;
      panel.append(done);
      letter={node,player};
      present(document.getElementById('hero'));
      if(!motion.matches&&!document.hidden)void player.play();
    }
    function schedule(request,delay){
      clearTimeout(request.timer);
      request.timer=setTimeout(()=>advance(request),delay);
    }
    async function advance(request){
      if(!pending.has(request.play)||request.busy)return;
      request.busy=true;
      const {play,owner,id}=request;
      try{
        const {job}=await send(id?{action:'message',id,owner}:
          {action:'prepare',play,owner,source:request.source,view:request.view});
        if(pending.get(play)!==request)return;
        if(!job.id||['still','failed'].includes(job.state)){discard(request);return;}
        request.id=job.id;
        if(job.state==='ready'&&request.done){
          discard(request);
          deliver(job);
        }else if(job.state==='waiting'||job.state==='ready'){
          // The server withholds the caption and both private files until completion.
          request.badge.remove();
          if(request.done)schedule(request,250);
        }else{
          window.SFRunwayVideo.progress(request.badge,job);
          schedule(request,job.state==='queued'?150:5200);
        }
      }catch{
        // Only poll an existing reservation again. Never retry an ambiguous paid request.
        if(pending.get(play)===request&&request.id&&++request.errors<3)schedule(request,5200);
        else discard(request);
      }finally{request.busy=false;}
    }
    function listen(event,result,owner){
      if(!owner||result.play_id!==event.play_id)return;
      const play=event.play_id,type=event.event_type;
      const request=pending.get(play);
      const duration=event.duration_seconds;
      if(type==='skip'){
        if(request)discard(request);
        return;
      }
      if(type==='complete'){
        if(!request)return;
        if(result.state!=='ended'||!duration||result.listened_seconds<duration*.9){discard(request);return;}
        request.done=true;
        for(const other of pending.values())if(other!==request&&other.done)discard(other);
        if(!request.busy)schedule(request,0);
        return;
      }
      if(request||requested===play||type!=='progress'||result.state!=='playing'||!(duration>0)||
        event.position_seconds<duration*.5||event.position_seconds>=duration||result.listened_seconds<duration*.45)return;
      requested=play;
      const badge=document.createElement('div');
      badge.className='song-message-progress';
      const next={owner,play,view:lastView,source:banners?.source()||undefined,badge,errors:0};
      pending.set(play,next);
      window.SFRunwayVideo.progress(badge,{stage:'writing'});
      document.body.append(badge);
      void advance(next);
    }

    function reset(){
      lastView=null;requested='';
      for(const request of pending.values())discard(request);
      dismiss();close();
    }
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
    document.addEventListener('visibilitychange',()=>{if(document.hidden){active?.player?.stop();letter?.player.stop();}});
    window.addEventListener('pagehide',reset);
    return {update,visit,listen,present,reset,close};
  }
  window.SFRunwayStage={create};
})();
