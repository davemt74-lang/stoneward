/* The still banner remains the fallback during matching, rendering and playback failures. */
(() => {
  'use strict';
  function create(banners,send,view){
    let active=null,timer,lastView=null;
    const library=window.SFStageLibrary?.create(send,view,replay);
    let trackId='',browsing=false;
    function mount(hero){
      if(!hero)browsing=false;
      library?.mount(turn?.node&&!turn.replay?null:hero);
    }
    const motion=matchMedia('(prefers-reduced-motion: reduce)');
    function close(){
      clearTimeout(timer);
      if(!active)return;
      library?.highlight('');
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
          if(session.replay)library.highlight('');
          else closed=view.collapse();
        }
      }finally{
        if(animate&&closed)Promise.resolve(closed).then(session.resolve,session.resolve);
        else session.resolve();
      }
    }
    function deliver(session,job){
      if(session!==turn)return;
      if(session.replay){
        if(!view.canReplay(job)){finish(session);return;}
        session.player?.destroy();
        session.node?.remove();
        library.highlight(job.id);
      }else{
        if(!view.available()){finish(session);offerMessage(job);return;}
        library?.mount(null);
      }
      if(session.request)discard(session.request);
      clearTimeout(session.timer);
      // Network stalls, missing media and browser playback policies must never strand the queue.
      session.timer=setTimeout(()=>finish(session),18000);
      close();
      const node=session.node=document.createElement('aside');
      node.className='song-message';
      node.setAttribute('aria-label',session.replay?job.title:'A personal video from Stonefellow');
      const panel=document.createElement('div');
      panel.className='stage-film-controls';
      panel.setAttribute('aria-live','polite');
      node.append(panel);
      banners?.hold(true);
      if(!session.replay)view.expand();
      present(document.getElementById('hero'));
      session.player=window.SFRunwayVideo.message(node,panel,job,view.audio,()=>{
        if(session.node===node)finish(session,false,true);
      });
      const video=node.querySelector('video');
      library?.watch(video,job);
      if(session.replay)video.addEventListener('error',()=>{
        if(session!==turn||session.node!==node)return;
        view.notify('This video is no longer available.');
        library.refresh();
      },{capture:true,once:true});
    }
    function begin(request,signal,job,replay=false){
      if(!replay)clearOffer();
      return new Promise(resolve=>{
        const session=turn={request,signal,resolve,replay};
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
    // Keep one music pause across thumbnail switches, even when the first clip is still loading.
    function replay(job){
      if(!view.canReplay(job)||turn&&!turn.replay)return;
      if(turn){
        try{deliver(turn,job);}catch{finish(turn);}
        return;
      }
      browsing=true;
      close();
      view.playMessage(signal=>begin(null,signal,job,true));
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
      finish(turn);clearOffer();close();library?.reset();browsing=false;
    }
    function update(hero,track,playing,owner,personalized){
      if(!hero?.classList.contains('stage-open')||!track||track.teaser){close();return;}
      if(trackId!==track.id){trackId=track.id;browsing=false;}
      if(browsing)return;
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
            library?.watch(player.video,job);
            player.video.addEventListener('playing',()=>{
              if(active!==session)return;
              library?.highlight(job.id);
              banners?.hold(true);
            });
            player.video.addEventListener('pause',()=>{
              if(active!==session||!player.video.paused)return;
              library?.highlight('');
              banners?.hold(false);
            });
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
    document.addEventListener('visibilitychange',()=>{if(document.hidden){active?.player?.stop();finish(turn,!turn?.node);library?.reset();}});
    window.addEventListener('pagehide',reset);
    return {update,visit,listen,present,mount,reset,close,afterSong,playSaved,
      showing:()=>!!turn?.node,replaying:()=>!!turn?.replay,skip:()=>finish(turn)};
  }
  window.SFRunwayStage={create};
})();
