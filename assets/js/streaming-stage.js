/* The still banner remains the fallback during matching, rendering and playback failures. */
(() => {
  'use strict';
  function create(banners,send,view){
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
    // Only one completed play may hold the queue. An overdue render becomes a manual offer.
    const pending=new Map();
    let turn=null,offer=null,requested='';
    function discard(request){
      clearTimeout(request.timer);
      pending.delete(request.play);
      request.badge.remove();
    }
    function clearOffer(){
      offer?.remove();offer=null;
    }
    function offerMessage(job){
      clearOffer();
      const node=document.createElement('aside');
      node.className='song-message song-offer';
      node.setAttribute('aria-label','Your personal video is ready');
      const play=document.createElement('button'),dismiss=document.createElement('button');
      play.type=dismiss.type='button';
      play.textContent='Play personal video';
      dismiss.textContent='Dismiss';
      play.onclick=()=>{
        if(offer!==node||turn||!view.available())return;
        clearOffer();
        view.playMessage(signal=>begin(null,signal,job));
      };
      dismiss.onclick=clearOffer;
      node.append(play,dismiss);offer=node;
      document.body.append(node);
    }
    function present(hero){
      const node=turn?.node;
      if(!node)return false;
      const target=hero||document.body;
      if(node.parentElement!==target){
        node.classList.toggle('in-stage',!!hero);
        node.classList.toggle('message-stage',!hero);
        target.append(node);
      }
      hero?.classList.add('with-clip','with-message');
      return true;
    }
    function finish(session,keep=false,animate=false){
      if(!session||session!==turn)return;
      turn=null;
      clearTimeout(session.timer);
      session.signal.removeEventListener('abort',session.cancel);
      if(session.request&&!keep)discard(session.request);
      let closed;
      try{
        if(session.node){
          session.player?.destroy();
          session.node.parentElement?.classList.remove('with-clip','with-message');
          session.node.remove();
          banners?.hold(false);
          closed=view.collapse();
        }
      }finally{
        if(animate&&closed)Promise.resolve(closed).then(session.resolve,session.resolve);
        else session.resolve();
      }
    }
    function deliver(session,job){
      if(session!==turn)return;
      if(!view.available()){finish(session);offerMessage(job);return;}
      if(session.request)discard(session.request);
      clearTimeout(session.timer);
      // Network stalls, missing media and browser playback policies must never strand the queue.
      session.timer=setTimeout(()=>finish(session),18000);
      close();
      const node=session.node=document.createElement('aside');
      node.className='song-message';
      node.setAttribute('aria-label','A personal video from Stonefellow');
      const panel=document.createElement('div');
      panel.className='stage-film-controls';
      panel.setAttribute('aria-live','polite');
      node.append(panel);
      banners?.hold(true);
      view.expand();
      present(document.getElementById('hero'));
      session.player=window.SFRunwayVideo.message(node,panel,job,view.audio,()=>finish(session,false,true));
    }
    function begin(request,signal,job){
      clearOffer();
      return new Promise(resolve=>{
        const session=turn={request,signal,resolve};
        session.cancel=()=>finish(session);
        signal.addEventListener('abort',session.cancel,{once:true});
        if(job){
          try{deliver(session,job);}catch{finish(session);}
        }else{
          // Includes the final listening receipt. A slow response must not block the next song.
          session.timer=setTimeout(()=>finish(session,true),3000);
        }
      });
    }
    function afterSong(play,signal){
      clearOffer();
      const request=pending.get(play);
      if(!request||turn||!view.available())return null;
      return begin(request,signal);
    }
    function playSaved(job,signal){
      if(turn||signal.aborted||!view.available())return null;
      return begin(null,signal,job);
    }
    function schedule(request,delay){
      clearTimeout(request.timer);
      request.timer=setTimeout(()=>advance(request),delay);
    }
    function abandon(request){
      discard(request);
      if(turn?.request===request)finish(turn);
    }
    async function advance(request){
      if(pending.get(request.play)!==request||request.busy)return;
      request.busy=true;
      const {play,owner,id,done}=request;
      try{
        const {job}=await send(id?{action:'message',id,owner}:
          {action:'prepare',play,owner,source:request.source,view:request.view});
        if(pending.get(play)!==request)return;
        if(!job.id||['still','failed'].includes(job.state)){abandon(request);return;}
        request.id=job.id;
        if(job.state==='ready'&&request.done){
          discard(request);
          if(turn?.request===request)deliver(turn,job);
          else offerMessage(job);
        }else if(job.state==='waiting'||job.state==='ready'){
          // The server withholds the caption and both private files until completion.
          request.badge.setAttribute('role','status');
          request.badge.textContent='Video ready · Plays after this song';
          if(request.done)schedule(request,done?250:0);
        }else{
          window.SFRunwayVideo.progress(request.badge,job);
          schedule(request,!done&&request.done?0:job.state==='queued'?150:5200);
        }
      }catch{
        // Only poll an existing reservation again. Never retry an ambiguous paid request.
        if(pending.get(play)===request&&request.id&&++request.errors<3)schedule(request,5200);
        else abandon(request);
      }finally{request.busy=false;}
    }
    function listen(event,result,owner){
      if(!owner||result.play_id!==event.play_id)return;
      const play=event.play_id,type=event.event_type;
      const request=pending.get(play);
      const duration=event.duration_seconds;
      if(type==='skip'){
        if(request)abandon(request);
        return;
      }
      if(type==='complete'){
        if(!request)return;
        if(result.state!=='ended'||!duration||result.listened_seconds<duration*.9){abandon(request);return;}
        request.done=true;
        for(const other of pending.values())if(other!==request&&other.done)abandon(other);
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
      finish(turn);clearOffer();close();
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
    document.addEventListener('visibilitychange',()=>{if(document.hidden){active?.player?.stop();finish(turn,!turn?.node);}});
    window.addEventListener('pagehide',reset);
    return {update,visit,listen,present,reset,close,afterSong,playSaved,showing:()=>!!turn?.node,skip:()=>finish(turn)};
  }
  window.SFRunwayStage={create};
})();
