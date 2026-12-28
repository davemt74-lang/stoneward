/* Automatic messages and private replays share one hold on the song queue. */
(() => {
  'use strict';
  function create(banners,send,view){
    let lastView=null,libraryHost=null,gifts=new Set(),issued=new Set();
    const library=window.SFStageLibrary?.create(send,view,replay,removed);
    function mount(hero){
      libraryHost=hero;
      library?.mount(turn?.node&&!turn.replay?null:hero);
    }
    function refreshLibrary(){
      // Consent and photo revisions invalidate cached frames as well as the server list.
      clearOffer();
      library?.reset();
      if(libraryHost?.isConnected&&!document.hidden)mount(libraryHost);
    }
    function visit(page,id){
      if(page==='album'||page==='track')lastView={page,id};
    }
    // Only one completed play may hold the queue. An overdue render becomes a manual offer.
    const pending=new Map();
    let turn=null,offer=null,requested='',follow=null;
    function clearReply(){
      if(!follow)return;
      clearTimeout(follow.timer);
      follow.node?.remove();
      follow=null;
    }
    // The music resumes independently. A slow acknowledgement cannot resurrect an old card.
    function afterReply(session){
      clearReply();
      const card=follow={id:session.id};
      card.timer=setTimeout(clearReply,30000);
      void session.reply.then(reply=>{
        if(!reply||follow!==card||turn||offer||!view.available()||session.owner!==view.owner())return;
        card.node=view.reply(reply,clearReply);
      }).catch(()=>{if(follow===card)clearReply();});
    }
    function discard(request){
      clearTimeout(request.timer);
      pending.delete(request.play);
      request.badge.remove();
    }
    function clearOffer(){
      offer?.remove();offer=null;
    }
    function offerMessage(job,request){
      clearReply();clearOffer();
      const node=document.createElement('aside');
      node.className='song-message song-offer';
      node.dataset.offerId=job.id;
      node.setAttribute('aria-label','Your personal video is ready');
      const play=document.createElement('button'),dismiss=document.createElement('button');
      play.type=dismiss.type='button';
      play.textContent='Play personal video';
      dismiss.textContent='Dismiss';
      play.onclick=()=>{
        if(offer!==node||turn||!view.available())return;
        clearOffer();
        view.playMessage(signal=>begin(request,signal,job));
      };
      dismiss.onclick=clearOffer;
      node.append(play,dismiss);offer=node;
      document.body.append(node);
      library?.refresh();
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
    function finish(session,keep=false,animate=false,outcome='skipped'){
      if(!session||session!==turn)return;
      // A song tap has its own answer receipt. Never count it as skipping the clip.
      const picked=outcome==='answered';
      if(!picked)session.engage?.(outcome);
      session.chat?.destroy();
      turn=null;
      if((outcome==='completed'||picked)&&session.reply)afterReply(session);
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
          if(!session.replay||picked)closed=view.collapse();
        }
      }finally{
        if(animate&&closed)Promise.resolve(closed).then(session.resolve,session.resolve);
        else session.resolve();
      }
    }
    // Typing keeps the original queue hold while the first voice finishes normally.
    // A replacement clip uses that same hold, so only the final close advances music.
    function ended(session,node,outcome){
      if(session!==turn||session.node!==node||!session.player)return;
      const story=node.querySelector('.stage-story');
      const pause=outcome==='completed'&&!session.reply&&(story||node.querySelector('.stage-reply-open,.stage-song-actions'));
      if(!session.chat&&!pause){finish(session,false,true,outcome);return;}
      clearTimeout(session.timer);
      session.engage?.(outcome);
      session.engage=null;
      session.player.destroy();
      session.player=null;
      node.querySelectorAll('video').forEach(video=>video.remove());
      if(session.chat)session.chat.cue();
      else{
        session.timer=setTimeout(()=>finish(session,false,true,'completed'),2500);
      }
    }
    // Allow the full recording, including natural pauses or a slower speaking voice.
    // A stalled soundtrack cannot keep the queue on a repeating silent shot.
    function watchPlayback(session,node){
      let driver,position,deadline,attempt,waiting,recovered=false;
      function tick(){
        if(session!==turn||session.node!==node||!session.player)return;
        const media=session.player.driver();
        const ticket=session.player.attempt?.(),needsTap=session.player.waiting?.();
        const now=performance.now(),at=media.currentTime;
        // Give an explicit retry a fresh startup window, even at the same timecode.
        if(media!==driver||at!==position||attempt!==ticket||waiting!==needsTap){
          if(attempt!==ticket)recovered=false;
          driver=media;position=at;attempt=ticket;waiting=needsTap;
          const left=(media.duration-at)/(media.playbackRate||1);
          const grace=!waiting&&at>0&&Number.isFinite(left)?Math.min(10,Math.max(0,left)+4):12;
          deadline=now+grace*1000;
        }
        // WebKit can stop a fully buffered silent picture after the shorter voice ends.
        // The player hands control to the picture only once audible speech has finished.
        // Recover that picture once, without seeking the song or the narration.
        else if(!waiting&&media.tagName==='VIDEO'&&!media.loop&&at>0&&!media.seeking){
          if(media.ended){ended(session,node,'completed');return;}
          if(!recovered&&!document.hidden&&media.readyState>=2&&Number.isFinite(media.duration)){
            recovered=true;
            try{
              if(media.paused&&at<media.duration)void media.play().catch(()=>{});
              else media.currentTime=Math.min(media.duration,at+0.01);
            }catch{/* Keep the original stall deadline. */}
          }
        }
        if(now>=deadline){ended(session,node,'stalled');return;}
        session.timer=setTimeout(tick,Math.min(1000,deadline-now));
      }
      tick();
    }
    // Quick answers remain non-blocking. Only an explicit Reply opens a conversation.
    function conversation(session,job,panel,owner){
      if(session.replay||!owner||!job.id||(!job.dialogue&&!job.bridge))return;
      const node=session.node;
      const current=()=>turn===session&&session.node===node&&owner===view.owner()&&!session.signal.aborted;
      const song=ensure=>view.messageSong(session.signal,ensure);
      const play=()=>{
        if(!current())return;
        session.mark?.('song');
        song(true);
        finish(session,false,true);
      };
      const button=document.createElement('button');
      button.type='button';
      button.textContent='Play song';
      button.className='stage-play-song';
      button.onclick=play;
      panel.append(button);
      if(!job.dialogue||!window.SFStageConversation)return;
      const reply=document.createElement('button');
      reply.type='button';
      reply.className='stage-reply-open';
      reply.textContent='Reply';
      const start=choice=>{
        if(!current()||session.chat||!view.available())return;
        session.mark?.('reply');
        if(!session.player)clearTimeout(session.timer);
        const stop=()=>ended(session,node,'skipped');
        session.chat=window.SFStageConversation.open({
          panel,owner,job,send,view,current,song,stop,track:session.request?.track,
          queue:id=>current()&&view.chooseNext(id,session.signal),
          discover:(id,seconds,question)=>{
            if(!current()||!view.discover(id,seconds,session.signal,question))return false;
            finish(session,false,true);return true;
          },
          refresh:()=>library?.refresh(),
          close:()=>finish(session,false,true),
          next:clip=>{
            if(!current()||!view.available())return;
            stop();
            session.chat.destroy();
            session.chat=null;
            session.reply=null;
            node.remove();
            try{deliver(session,clip);}catch{finish(session);}
          }
        });
        session.reply=null;
        if(choice)session.chat.pick(choice);
      };
      // A quick response is already counted. Carry it into the chat as the
      // first turn when the listener chooses to keep talking.
      reply.onclick=()=>start(job.dialogue.choices.find(c=>c.id===session.quickAnswer));
      button.before(reply);
      if(panel.querySelector('.stage-choices'))return;
      const suggestions=document.createElement('div');
      suggestions.className='stage-choices';
      suggestions.setAttribute('role','group');
      suggestions.setAttribute('aria-label','Suggested replies');
      for(const choice of job.dialogue.choices||[]){
        if(choice.id==='play'||job.dialogue.limit)continue;
        const quick=document.createElement('button');
        quick.type='button';quick.textContent=choice.label;
        quick.onclick=()=>start(choice);
        suggestions.append(quick);
      }
      if(suggestions.childElementCount)panel.querySelector('.runway-line').after(suggestions);
    }
    // Resolve the writer's choices against this listener's playable catalog. A library
    // replay may choose the current song again, even when new renders are disabled.
    function songActions(session,job,panel,owner){
      if(!owner||!job.id||!Array.isArray(job.actions))return false;
      const node=session.node,ids=new Set(),group=document.createElement('div');
      group.className='stage-choices stage-song-actions';
      group.setAttribute('role','group');
      group.setAttribute('aria-label','Choose a song to play');
      for(const choice of job.actions){
        const song=view.recording(choice?.track);
        if(!song||song.teaser||song.title!==choice.title||ids.has(song.id)||!choice.id||!choice.label)continue;
        ids.add(song.id);
        const button=document.createElement('button'),label=document.createElement('b'),title=document.createElement('small');
        button.type='button';button.dataset.track=song.id;
        button.title='Play · '+song.title;
        button.setAttribute('aria-label',choice.label+' · '+button.title);
        button.innerHTML=view.icon('play');
        label.textContent=choice.label;title.textContent=song.title;
        button.append(label,title);
        button.onclick=()=>{
          if(turn!==session||session.node!==node||session.chat||owner!==view.owner()||
            session.signal.aborted||!(session.replay?view.canReplay(job):view.available()))return;
          // The queue hold owns the handoff. This promotes the song once without
          // restarting the old track or dropping the rest of the listener's queue.
          if(!view.discover(song.id,0,session.signal)){view.notify('That song is unavailable.');return;}
          if(!session.replay&&job.engagement&&job.interactive&&job.responses){
            session.owner=owner;
            session.mark?.('choice');
            session.reply=send({action:'engage',owner,id:job.id,event:'answered',cta:true,choice:choice.id,track:song.id,trace:session.trace})
              .then(result=>result.accepted?result.reply:null).catch(()=>null);
          }
          // Keep the tap's playback permission on mobile. Neither the receipt nor
          // the closing animation should delay this explicit play request.
          finish(session,false,false,'answered');
        };
        group.append(button);
        if(ids.size===2)break;
      }
      if(!ids.size)return false;
      panel.querySelector('.runway-line').after(group);
      return true;
    }
    // The library sheet ends the current film when opened. Keep these controls
    // with their own clip so opening settings never releases the song queue.
    function playbackSettings(frame,sound,skip){
      const tools=document.createElement('div');
      tools.className='stage-media-tools';
      tools.innerHTML=`<button type="button" class="stage-settings" aria-label="Video settings"
          title="Video settings" aria-haspopup="dialog">${view.icon?.('settings')||'⚙'}</button>
        <dialog class="stage-settings-dialog" aria-label="Video settings">
          <div class="stage-settings-head"><strong>Video settings</strong>
            <button type="button" class="stage-settings-close" aria-label="Close video settings">${view.icon?.('close')||'×'}</button>
          </div>
        </dialog>`;
      const gear=tools.querySelector('.stage-settings'),dialog=tools.querySelector('dialog');
      if(view.icon)skip.insertAdjacentHTML('afterbegin',view.icon('next'));
      dialog.append(sound,skip);
      frame.prepend(tools);
      gear.onclick=()=>dialog.showModal();
      dialog.querySelector('.stage-settings-close').onclick=()=>dialog.close();
      dialog.onkeydown=event=>{
        // Escape belongs to the dialog, including in the DDD rehearsal frame.
        if(event.key==='Escape')event.stopPropagation();
      };
      dialog.onclick=event=>{
        if(event.target!==dialog)return;
        const box=dialog.getBoundingClientRect();
        if(event.clientX<box.left||event.clientX>box.right||event.clientY<box.top||event.clientY>box.bottom)dialog.close();
      };
      dialog.onclose=()=>{
        if(gear.isConnected&&!dialog.open)gear.focus({preventScroll:true});
      };
      return {
        sync(blocked){
          // Keep the one-tap recovery control outside the closed dialog.
          if(blocked&&sound.parentNode===dialog){
            if(document.activeElement===sound)skip.focus({preventScroll:true});
            gear.before(sound);
          }else if(!blocked&&sound.parentNode===tools){
            if(document.activeElement===sound)gear.focus({preventScroll:true});
            skip.before(sound);
          }
        },
        destroy(){
          if(dialog.open)dialog.close();
          tools.remove();
        }
      };
    }
    function interactions(session,job,panel,owner){
      const actions=songActions(session,job,panel,owner);
      if(session.replay||!owner||!job.engagement||!job.id)return;
      let shown=false,answered=false;
      const current=()=>session===turn&&owner===view.owner()&&!session.signal.aborted;
      const post=(event,choice)=>send({action:'engage',owner,id:job.id,event,choice:choice?.id,track:choice?.track,trace:session.trace});
      session.engage=event=>{
        if(owner!==view.owner())return;
        if(event==='shown'){
          if(shown)return;
          shown=true;
          session.mark?.('frame');
        }else if(['failed','stalled','waiting'].includes(event)||(!shown&&event==='skipped')){
          // No impression or skip should be counted when the picture never started.
          if(!session.mark)return;
          session.mark(event==='skipped'?'dismissed':event);
          event='playback';
        }else if(shown&&['completed','skipped'].includes(event))session.mark?.(event);
        else return;
        void post(event).catch(()=>{});
      };
      const options=job.responses;
      if(actions||!options?.choices?.length)return;
      if(job.dialogue?.preferChoices&&options.choices.some(c=>c.track)&&window.SFStageConversation)return;
      const group=document.createElement('div'),label=document.createElement('span');
      group.className='stage-choices';group.setAttribute('role','group');
      group.setAttribute('aria-label',options.label);
      label.textContent=options.label;
      group.append(label);
      for(const choice of options.choices){
        const song=choice.track?view.candidate(choice.track):null;
        if(choice.track&&!song)continue;
        const button=document.createElement('button');
        button.type='button';button.textContent=choice.label;
        if(song){
          button.title='Play next · '+song.title;
          button.setAttribute('aria-label',choice.label+' · '+button.title);
        }
        button.onclick=()=>{
          if(answered||!current()||!view.available())return;
          if(song&&!view.chooseNext(song.id,session.signal))return;
          answered=true;
          group.replaceChildren(label);
          label.textContent=song?'Up next · '+song.title:'You chose '+choice.label;
          const failed=()=>{
            if(current())label.textContent=song?'Queued · Answer not saved':'Answer not saved';
          };
          session.owner=owner;
          session.quickAnswer=choice.id;
          session.mark?.('choice');
          session.reply=post('answered',choice).then(result=>result.accepted?result.reply:failed(),failed);
        };
        group.append(button);
      }
      if(group.childElementCount>1)panel.querySelector('.runway-line').after(group);
    }
    // A chapter decision and the song choice have independent receipts. A
    // slow response must never hold the music queue or act on a new episode.
    function storyEnding(session,job,panel,owner,seen){
      const story=job.story;
      if(!owner||!job.id||!Array.isArray(story?.choices)||!story.choices.length||
        !(session.replay?job.personal===true:session.request?.owner===owner))return;
      const node=session.node;
      const current=()=>turn===session&&session.node===node&&!session.chat&&owner===view.owner()&&
        !session.signal.aborted&&(session.replay?view.canReplay(job):view.available());
      const group=document.createElement('section'),head=document.createElement('small');
      const question=document.createElement('strong'),buttons=document.createElement('div');
      group.className='stage-story';
      head.textContent=story.title||story.place||'';
      question.textContent=story.question||'Where should we go next?';
      buttons.setAttribute('role','group');
      buttons.setAttribute('aria-label',question.textContent);
      group.append(head,question,buttons);
      const choices=new Map();
      let answered=false;
      const sync=()=>{
        for(const [id,button] of choices){
          button.disabled=answered||!seen.has(undefined)||(id==='open'&&!issued.has(job.id));
        }
      };
      for(const choice of story.choices){
        if(!choice?.id||!choice.label||choices.has(choice.id)||choice.id==='play'||choice.id==='open'&&!job.gift)continue;
        const button=document.createElement('button');
        button.type='button';button.dataset.storyChoice=choice.id;
        button.textContent=choice.label;
        button.onclick=async()=>{
          if(button.disabled||answered||!current())return;
          answered=true;sync();
          session.mark?.('choice');
          question.textContent='You chose “'+choice.label+'”';
          try{
            const response=await send({action:'story_choice',owner,id:job.id,choice:choice.id});
            if(!current())return;
            if(!response.accepted){
              question.textContent=response.reply||'This chapter is already closed.';
              return;
            }
            button.setAttribute('aria-pressed','true');
            question.textContent=response.reply||question.textContent;
            if(choice.id==='open'&&response.voucher?.id){
              finish(session,false,false,'answered');
              view.voucher(response.voucher);
            }
            library?.refresh();
          }catch{
            if(!current())return;
            answered=false;sync();
            question.textContent=choice.id==='open'?'Check your inbox for this gift.':'Could not save your choice. Try again.';
          }
        };
        choices.set(choice.id,button);
        buttons.append(button);
        if(choices.size===3)break;
      }
      if(!choices.size)return;
      panel.querySelector('.runway-line').after(group);
      session.syncStory=sync;
      sync();
      // A story without a writer-selected recording still has a real queue exit.
      // Use the same explicit tap path as the conversation's Play song control.
      if(!panel.querySelector('.stage-play-song,.stage-song-actions')&&view.messageSong){
        const play=document.createElement('button');
        play.className='stage-play-song';play.type='button';play.textContent='Play song';
        play.onclick=()=>{
          if(!current())return;
          session.mark?.('song');
          view.messageSong(session.signal,true);
          finish(session,false,false,'answered');
        };
        panel.append(play);
      }
    }
    function watchGift(session,node,video,job,owner,seen){
      // Only listener messages and their private replays qualify. A rehearsal uses
      // playSaved without a listening request, even when a real clip is selected.
      if(!owner||!job.id||job.gift!==true||gifts.has(job.id)||
        !(session.replay?job.personal===true:session.request?.owner===owner))return;
      const receipts=gifts;
      let next=0,watch='',busy=false;
      video.addEventListener('timeupdate',function offerVoucher(){
        if(session!==turn||session.node!==node||!session.player||!node.isConnected||
          session.signal.aborted||owner!==view.owner()||receipts!==gifts||document.hidden||
          !seen.has(undefined)||video.seeking||video.paused||!Number.isFinite(video.duration)||video.duration<=0)return;
        // Count the picture actually played. A seek, elapsed wall time or voice-only
        // playback during a blocked start must never hand out a voucher.
        const ranges=video.played;
        if(!ranges.length||ranges.start(0)>.15||busy)return;
        const elapsed=ranges.end(0);
        const progress=Math.floor(1000*elapsed);
        if(job.handoff&&next<2){
          if(next===1&&elapsed<video.duration*.2)return;
          busy=true;
          void send({action:'gift_watch',id:job.id,owner,step:next,watch,elapsed:progress}).then(data=>{
            if(data?.step===next&&data.watch){watch=data.watch;next++;}
          }).catch(()=>video.removeEventListener('timeupdate',offerVoucher)).finally(()=>{busy=false;});
          return;
        }
        if(elapsed<video.duration*.4)return;
        video.removeEventListener('timeupdate',offerVoucher);
        if(receipts.has(job.id))return;
        receipts.add(job.id);
        const proof=job.handoff?{watch,step:2,elapsed:progress}:{};
        void send({action:'gift',id:job.id,owner,...proof}).then(({voucher})=>{
          if(!voucher?.id){receipts.delete(job.id);return;}
          if(owner===view.owner()&&receipts===gifts){
            issued.add(job.id);
            if(turn?.id===job.id)turn.syncStory?.();
            window.dispatchEvent(new CustomEvent('sf-voucher-delivered',{detail:{owner,voucher}}));
          }
        }).catch(()=>receipts.delete(job.id));
      });
    }
    function deliver(session,job){
      if(session!==turn)return;
      if(session.replay){
        if(!view.canReplay(job)){finish(session);return;}
        session.player?.destroy();
        session.node?.remove();
        library.highlight(job.id);
      }else{
        if(!view.available()){finish(session);if(!job.bridge)offerMessage(job,session.request);return;}
        library?.mount(null);
      }
      if(session.request)discard(session.request);
      clearTimeout(session.timer);
      session.id=job.id;session.syncStory=null;
      const node=session.node=document.createElement('aside');
      node.className='song-message';
      node.setAttribute('aria-label',session.replay?job.title:'A personal video from Stonefellow');
      const panel=document.createElement('div');
      panel.className='stage-film-controls';
      panel.setAttribute('aria-live','polite');
      node.append(panel);
      banners?.hold(true);
      // A tap on a lower thumbnail can place just that row in view in WebKit.
      // Frame the whole stage so the new caption and its choices remain visible.
      if(session.replay||!job.bridge)view.expand();
      present(document.getElementById('hero'));
      const owner=view.owner(),seen=new Set();
      // A fresh clock per live clip, including a follow-up in the same queue hold.
      // Library replays and DDD rehearsals never send production playback timings.
      const started=performance.now();
      const live=session.request&&!session.replay&&owner&&job.engagement&&job.id;
      const trace=session.trace=live?{open:0}:undefined;
      session.mark=live?event=>{
        if(session!==turn||session.node!==node||owner!==view.owner()||event in trace)return;
        trace[event]=Math.min(600000,Math.round(performance.now()-started));
        // A blocked startup may have no frame or terminal receipt until the listener taps.
        if(event==='waiting')session.engage?.('waiting');
      }:undefined;
      session.player=window.SFRunwayVideo.message(node,panel,job,view.audio,outcome=>{
        ended(session,node,outcome);
      },shot=>{
        if(!owner||!job.id||session!==turn||session.node!==node||owner!==view.owner()||seen.has(shot))return;
        // One observation per viewed shot. Never count preloading, buffering or repeat passes.
        seen.add(shot);
        if(shot===undefined){session.engage?.('shown');session.syncStory?.();}
        void send({action:'played',id:job.id,owner,shot}).catch(()=>{});
      },view.icon,playbackSettings,session.mark);
      if(job.sponsored){
        const label=document.createElement('small');
        label.textContent='Sponsored';
        label.style.cssText='position:absolute;top:12px;right:12px;color:white;background:#080a12bb;padding:4px 10px;border-radius:1rem;z-index:2;pointer-events:none';
        node.append(label);
      }
      interactions(session,job,panel,owner);
      conversation(session,job,panel,owner);
      storyEnding(session,job,panel,owner,seen);
      const video=node.querySelector('video');
      watchPlayback(session,node);
      watchGift(session,node,video,job,owner,seen);
      library?.watch(video,job);
      if(session.replay)video.addEventListener('error',()=>{
        // A retryable startup failure is handled in place by the player.
        if(session!==turn||session.node!==node||!video.currentTime||video.error?.code<=2)return;
        view.notify('This video is no longer available.');
        library.refresh();
      },{capture:true});
    }
    function begin(request,signal,job,replay=false){
      clearReply();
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
      clearReply();clearOffer();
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
      if(offer?.dataset.offerId===job.id)clearOffer();
      if(turn){
        try{deliver(turn,job);}catch{finish(turn);}
        return;
      }
      view.playMessage(signal=>begin(null,signal,job,true));
    }
    function removed(id){
      if(follow?.id===id)clearReply();
      if(turn?.id===id)finish(turn);
      gifts.delete(id);issued.delete(id);
      if(offer?.dataset.offerId===id)clearOffer();
      for(const request of pending.values())if(request.id===id)abandon(request);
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
        // Only show a sponsored render once the server has reserved campaign funds.
        if(!id&&!request.badge.isConnected&&!request.done)document.body.append(request.badge);
        request.id=job.id;
        if(job.state==='ready'&&request.done){
          discard(request);
          if(turn?.request===request)deliver(turn,job);
          else offerMessage(job,request);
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
    function listen(event,result,owner,point){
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
      // A held song must never flash a generation meter or submit a paid request.
      if(result.video?.intervalDue===false){requested=play;return;}
      if(request||requested===play||type!=='progress'||result.state!=='playing'||!(duration>0)||
        point?.enabled===false||event.position_seconds<(point?.start??duration*.5)||event.position_seconds>=duration||
        result.listened_seconds<(point?.minimum??duration*.45))return;
      clearReply();
      requested=play;
      const badge=document.createElement('div');
      badge.className='song-message-progress';
      const next={owner,play,track:view.finishedSong?.(),view:lastView,source:banners?.source()||undefined,badge,errors:0};
      pending.set(play,next);
      window.SFRunwayVideo.progress(badge,{stage:'writing'});
      if(!result.video?.awaitFunding)document.body.append(badge);
      void advance(next);
    }
    function cancelAutomatic(){
      clearReply();
      requested='';
      for(const request of pending.values())discard(request);
      clearOffer();
      if(!turn?.replay)finish(turn);
    }
    function reset(){
      lastView=null;libraryHost=null;gifts=new Set();issued=new Set();
      cancelAutomatic();finish(turn);library?.reset();
    }
    document.addEventListener('visibilitychange',()=>{
      if(document.hidden){clearReply();finish(turn,!turn?.node);library?.reset();}
    });
    window.addEventListener('pagehide',reset);
    return {visit,listen,present,mount,reset,refreshLibrary,cancelAutomatic,afterSong,playSaved,
      mountVideos:node=>library?.mountGrid(node),updateVideos:items=>library?.updateGrid(items),
      chatting:()=>!!turn?.chat,resumeChat:()=>turn?.chat?.cue(),
      showing:()=>!!turn?.node,replaying:()=>!!turn?.replay,skip:()=>finish(turn)};
  }
  window.SFRunwayStage={create};
})();
