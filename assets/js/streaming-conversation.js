/* The live conversation belongs to one private video and its existing queue hold. */
(() => {
  'use strict';
  function open({panel,owner,job,send,view,current,song,stop,track,refresh,close,next}){
    const box=document.createElement('section');
    box.className='stage-chat';
    box.setAttribute('aria-label','Song conversation');
    box.innerHTML=`
      <div class="stage-chat-head"><strong>Up next</strong></div>
      <div class="stage-chat-body">
        <div class="stage-chat-log" role="log" aria-label="Conversation"></div>
        <div class="stage-chat-picks" role="group" aria-label="Suggested replies"></div>
        <div class="stage-chat-actions" role="group" aria-label="Song actions"></div>
      </div>
      <div class="stage-chat-progress"></div>
      <div role="status"></div>
      <form>
        <input maxlength="280" autocomplete="off" aria-label="Your reply" placeholder="Write a reply…" enterkeyhint="send">
        <button type="button" class="stage-dictate" aria-label="Dictate reply" title="Dictate reply">${view.icon('lyrics')}</button>
        <button type="submit">Send</button>
      </form>
      <small></small>`;
    const find=selector=>box.querySelector(selector);
    const head=find('.stage-chat-head'),log=find('.stage-chat-log'),body=find('.stage-chat-body');
    const picks=find('.stage-chat-picks'),actions=find('.stage-chat-actions'),meter=find('.stage-chat-progress');
    const status=find('[role=status]'),form=find('form'),input=find('input'),mic=find('.stage-dictate');
    const submit=find('button[type=submit]'),privacy=find('small');
    const sound=panel.querySelector('.stage-mute');
    const Recognition=window.SpeechRecognition||window.webkitSpeechRecognition;
    let dialogue=job.dialogue,busy=false,dictation=null,rendering=false,ready=null,transition,idle;
    head.append(panel.querySelector('.stage-play-song'));
    if(sound)head.append(sound);
    mic.hidden=!Recognition;
    panel.replaceWith(box);
    const eligible=()=>view.owner()===owner&&view.eligible();
    function resetIdle(){
      clearTimeout(idle);
      idle=setTimeout(()=>{if(current())close();},75000);
    }
    function add(text,own=false){
      const row=document.createElement('p');
      if(own)row.className='mine';
      row.textContent=text;
      log.append(row);
    }
    function state(){
      input.disabled=busy||!!dictation;
      submit.disabled=input.disabled||!input.value.trim();
      mic.disabled=busy;
      for(const b of picks.children)b.disabled=input.disabled;
    }
    function show(){
      head.querySelector('strong').textContent='Up next · '+(song()?.title||'Your queue');
      add(dialogue.message);
      picks.replaceChildren();
      actions.replaceChildren();
      for(const choice of dialogue.choices||[]){
        if(choice.id==='play'||dialogue.limit)continue;
        const button=document.createElement('button');
        button.type='button';button.textContent=choice.label;
        button.onclick=()=>answer({choice:choice.id},choice.label);
        picks.append(button);
      }
      for(const action of dialogue.actions||[]){
        const button=view.songAction(action,track);
        if(button)actions.append(button);
      }
      form.hidden=!!dialogue.limit;
      privacy.textContent=dialogue.limit?'Conversation complete.':[
        dialogue.agent?'AI receives song titles and music preferences. Your written reply stays with Stonefellow.':'',
        dialogue.videoReplies?'Answers can shape a video reply.':'',
        Recognition?'Your browser may process dictation online.':''
      ].filter(Boolean).join(' ');
      state();
      body.scrollTop=body.scrollHeight;
    }
    // Never start a late video over a draft, a sheet, a replacement song or another account.
    function cue(){
      clearTimeout(transition);
      if(!ready||!current())return;
      const canStart=()=>current()&&view.available()&&!busy&&!dictation&&!input.value.trim()&&!sound?.isConnected;
      if(!canStart())return;
      transition=setTimeout(()=>{
        if(!canStart())return;
        if(ready.track!==song()?.id){close();return;}
        song(true);
        next(ready.clip);
      },2500);
    }
    function unavailable(){
      if(current())meter.textContent='Video unavailable. Keep talking or play the song.';
    }
    // Only poll an existing reservation. If the listener moves on, the clip can
    // finish in their private library but it can no longer take over playback.
    async function poll(clip,trackId){
      const deadline=Date.now()+180000,id=clip.id;
      let failures=0;
      while(eligible()&&Date.now()<deadline){
        if(!clip||clip.id!==id||['failed','still'].includes(clip.state))break;
        if(clip.state==='ready'){
          if(!clip.bridge||!clip.video)break;
          if(!current()){refresh();return;}
          ready={clip,track:trackId};
          meter.textContent='Your video reply is ready.';
          cue();
          return;
        }
        if(current())window.SFRunwayVideo.progress(meter,clip);
        await new Promise(resolve=>setTimeout(resolve,clip.state==='queued'&&!failures?200:5200));
        if(!eligible())return;
        try{
          clip=(await send({action:'message',owner,id})).job;
          failures=0;
        }catch{if(++failures>=3)break;}
      }
      unavailable();
    }
    async function answer(reply,label){
      if(!current()||busy||dictation||dialogue.limit||!label||!view.available())return;
      busy=true;
      resetIdle();
      state();
      status.textContent='Thinking…';
      const trackId=song()?.id||'';
      try{
        const result=await send({action:'conversation',owner,id:job.id,turn:dialogue.turn,next:trackId,...reply});
        if(!rendering&&result.job?.id&&result.job.id!==job.id){
          rendering=true;
          void poll(result.job,trackId);
        }
        if(!current())return;
        if(!result.dialogue)throw new Error();
        dialogue=result.dialogue;
        status.textContent='';
        if(reply.text)input.value='';
        add(label,true);
        show();
      }catch{
        if(current())status.textContent='Couldn’t get a reply. Try again or play the song.';
      }finally{
        if(current()){
          busy=false;
          state();
          cue();
        }
      }
    }
    form.onsubmit=event=>{
      event.preventDefault();
      const text=input.value.trim();
      void answer({text},text);
    };
    input.oninput=()=>{resetIdle();state();cue();};
    box.addEventListener('click',resetIdle,true);
    // Speech recognition is opt-in and may be unavailable. It only edits the
    // draft. Sending a transcript always takes a separate, deliberate gesture.
    function finishDictation(message){
      dictation=null;
      mic.setAttribute('aria-label','Dictate reply');
      mic.title='Dictate reply';
      mic.removeAttribute('aria-pressed');
      status.textContent=message;
      state();
      cue();
    }
    mic.onclick=()=>{
      if(!current()||!Recognition||busy)return;
      if(dictation){dictation.stop();return;}
      stop();
      try{
        const listener=dictation=new Recognition();
        listener.lang=document.documentElement.lang||navigator.language;
        listener.onresult=event=>{
          if(dictation!==listener||!current())return;
          const line=event.results[0]?.[0]?.transcript||'';
          input.value=(input.value+' '+line).trim().slice(0,input.maxLength);
          finishDictation('Review your reply before sending.');
          input.focus();
        };
        listener.onerror=listener.onend=()=>{
          if(dictation===listener&&current())finishDictation('No speech captured. Type a reply or try again.');
        };
        state();
        status.textContent='Listening… Stop when you’re done.';
        mic.title='Stop dictation';
        mic.setAttribute('aria-label','Stop dictation');
        mic.setAttribute('aria-pressed','true');
        listener.start();
      }catch{finishDictation('Dictation unavailable. Type a reply instead.');}
    };
    show();
    resetIdle();
    head.querySelector('.stage-play-song').focus({preventScroll:true});
    if(box.closest('#hero')&&scrollY>0)window.scrollTo(0,0);
    return {
      cue,pick(choice){void answer({choice:choice.id},choice.label);},
      silent(){sound?.remove();cue();},
      destroy(){
        clearTimeout(idle);clearTimeout(transition);
        const listener=dictation;
        dictation=null;
        listener?.abort();
      }
    };
  }
  window.SFStageConversation={open};
})();
