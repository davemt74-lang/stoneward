/* Private, ephemeral rehearsal. Use only the local simulator endpoint. No player,
 * analytics, remote voices, agent endpoints, browser storage or catalog writes. */
(() => {
  'use strict';
  function mount(root,launch){
    const dialog=document.createElement('dialog');
    dialog.id='rsDialog';dialog.className='rd-popup';dialog.setAttribute('aria-labelledby','rsTitle');
    dialog.innerHTML=`
      <div class="rd-popup-head">
        <div><div class="rd-kicker">Video production &nbsp; / &nbsp; DDD</div><h2 id="rsTitle">Interaction simulator</h2></div>
        <div class="rs-tools"><button id="rsReset">Reset</button><button id="rsClose" aria-label="Close simulator">Close &nbsp; ×</button></div>
      </div>
      <div class="rs-summary"><strong>0 credits</strong><small>Local text rehearsal. No AI calls, media playback or changes to listener accounts.</small></div>
      <p id="rsStatus" role="status"></p>
      <div id="rsBody" hidden>
        <div class="rs-pickers">
          <label>Song ending<select id="rsSong"></select></label>
          <label>Opening script<select id="rsSource"></select></label>
        </div>
        <div class="rs-layout">
          <section class="rs-stage" aria-label="Listener preview">
            <ol id="rsSteps" aria-label="Stage sequence"><li>Message</li><li>Chat</li><li>Video reply</li><li>Song</li></ol>
            <div id="rsTranscript" role="log" aria-label="Conversation" tabindex="0"></div>
            <div id="rsChat">
              <div id="rsChoices" class="rs-tools"></div>
              <form id="rsForm" autocomplete="off">
                <input id="rsText" type="text" maxlength="280" placeholder="Type a listener reply…" aria-label="Listener reply">
                <button id="rsSend">Send</button>
              </form>
            </div>
            <div id="rsActions" aria-label="Simulate listener actions" class="rs-tools"></div>
            <small id="rsFeedback" role="status"></small>
            <div class="rs-player">
              <div><small id="rsQueue"></small><strong id="rsTrack"></strong></div>
              <button id="rsPlay">Play song</button><button id="rsFinish" hidden>Finish song</button>
            </div>
          </section>
          <aside aria-label="Production notes">
            <section><div class="rd-kicker">Listener memory</div><div id="rsMemory"></div><small id="rsHint"></small></section>
            <section><div class="rd-kicker">Video reply</div><p id="rsDraft"></p>
              <details id="rsDetails" hidden>
                <summary>Inspect prompts</summary>
                <small>Writer instructions</small><p id="rsPrompt"></p>
                <small>Artist movement</small><p id="rsMotion"></p>
                <small>Question</small><p id="rsQuestion"></p>
              </details>
              <small id="rsCost"></small><small id="rsMode"></small>
            </section>
            <section><div class="rd-kicker">Message frequency</div><p id="rsCadence"></p>
              <small id="rsForecast"></small><button id="rsSkip">Simulate a skip</button>
            </section>
          </aside>
        </div>
      </div>`;
    root.append(dialog);
    const $=key=>dialog.querySelector('#rs'+key);
    const element=(tag,text)=>{
      const node=document.createElement(tag);node.textContent=text;return node;
    };
    const button=(label,click)=>{
      const node=element('button',label);node.onclick=click;return node;
    };
    let controller,csrf,step,session,playing=false;
    const latest=()=>{$('Transcript').scrollTop=$('Transcript').scrollHeight;};
    // A narrower transcript or a mobile keyboard can wrap the newest response.
    const resize=new ResizeObserver(latest);
    function clear(){
      controller?.abort();controller=csrf=step=session=null;playing=false;resize.disconnect();
      $('Body').hidden=true;$('Text').value='';$('Details').open=false;
      for(const name of ['Song','Source','Transcript','Choices','Actions','Feedback','Track','Memory',
        'Draft','Prompt','Motion','Question','Cost','Mode','Cadence','Forecast','Status'])$(name).replaceChildren();
    }
    function status(message='',error=false){
      $('Status').textContent=message;$('Status').classList.toggle('is-error',error);
    }
    function lock(){
      for(const node of dialog.querySelectorAll('#rsBody :is(input,select,button)')){
        if(node!==$('Play'))node.disabled=!!controller;
      }
      $('Send').disabled=!!controller||!$('Text').value.trim();
    }
    function line(role,text,type){
      const entry=document.createElement('p');entry.className='rs-'+type;
      entry.append(element('small',role),document.createTextNode(text));
      $('Transcript').append(entry);
    }
    const song=id=>Array.from($('Song').options).find(o=>o.value===id)?.textContent;
    const count=n=>n===1?'one song':n+' songs';
    function render(reply,passed){
      const {dialogue:d,draft,first}=step;
      $('Song').value=step.song;$('Source').value=step.source;
      $('Text').value='';$('Feedback').textContent='';
      const phase=playing?3:draft?2:d.turn?1:0;
      [...$('Steps').children].forEach((item,i)=>{
        if(i===phase)item.setAttribute('aria-current','step');else item.removeAttribute('aria-current');
      });
      if(!reply)$('Transcript').replaceChildren();
      if(playing){
        if(passed)line('Message paused','The listener gets a music-only song.','note');
        line('Stage closed','Playing “'+song(step.song)+'”','artist');
      }else if(reply){
        line('Listener',reply,'listener');
        line('Agent',d.message,'agent');
        if(d.ready)line('Video reply · script',first+', '+draft.line,'artist');
      }else{
        line('Opening video · script',first+', '+step.opening,'artist');
        if(!step.opening.endsWith(d.message))line('Agent',d.message,'agent');
      }
      latest();resize.observe($('Transcript'));
      $('Chat').hidden=playing||d.limit;
      $('Choices').replaceChildren(...d.choices.filter(c=>c.id!=='play').map(c=>{
        const b=button(c.label,()=>answer({choice:c.id},c.label));b.dataset.choice=c.id;return b;
      }));
      $('Actions').hidden=playing||!step.actions.length;
      $('Actions').replaceChildren(...step.actions.map(action=>{
        const b=button(action.label,()=>{
          $('Feedback').textContent='Simulated “'+action.label+'” for '+song(step.song)+'. No changes saved.';
        });
        b.dataset.action=action.id;return b;
      }));
      $('Play').hidden=playing;$('Finish').hidden=!playing;
      $('Queue').textContent=playing?'Now playing · simulated':'Up next';
      $('Track').textContent=song(playing?step.song:step.next);
      $('Memory').replaceChildren(...(step.memory.length?step.memory.map(s=>element('span',s)):['No preferences yet']));
      $('Hint').textContent=playing?'Finish the song to test the next decision.':
        d.limit?'Conversation complete. Play song to continue.':
        draft?'One follow-up queued. More replies can refine memory without triggering another video.':
        'Choose a response or type one. Distinct musical details shape the next message.';
      $('Draft').textContent=draft?first+', '+draft.line:playing?'Waiting for the next conversation.':'Waiting for new details.';
      $('Details').open=false;$('Details').hidden=!draft;
      for(const key of ['Prompt','Motion','Question'])$(key).textContent=draft?.[key.toLowerCase()]||'';
      $('Cost').textContent=step.models.join(' · ')+' · up to '+step.estimate+' credits per live reply';
      $('Mode').textContent='Saved settings · '+(!step.automatic?'Automatic messages off':!step.interactions?'Replies off':
        step.videoReplies?'Follow-up video enabled':'Follow-up video off')+'. This preview runs independently.';
      const n=step.adaptive?step.cooldown:0;
      $('Cadence').textContent=!step.adaptive?'Adaptive spacing off':n?'Wait '+count(n)+' before the next message.':'No cooldown.';
      $('Forecast').textContent=step.adaptive?(step.afterSkip?'A skip here would pause messages for '+count(step.afterSkip)+'.':'Two consecutive skips pause messages for two songs.'):'Skips won’t delay the next message.';
      $('Skip').hidden=playing||!!d.turn;
    }
    async function request(body=null,{reply='',playingSong=false,passed=false}={}){
      controller?.abort();
      const current=controller=new AbortController();
      const typed=reply&&$('Form').contains(document.activeElement);
      status(step?'Updating preview…':'Loading simulator…');lock();
      try{
        const options={credentials:'same-origin',cache:'no-store',signal:current.signal};
        if(body)Object.assign(options,{method:'POST',body:JSON.stringify(body),
          headers:{'Content-Type':'application/json','X-CSRF-Token':csrf}});
        const response=await fetch('api/runway-simulator.php',options);
        const data=await response.json();
        if(!dialog.open||current!==controller)return;
        if(!response.ok||!data.ok)throw new Error(data.message||'Check your Admin session and reset the simulator.');
        csrf=data.csrf;step=data.step;playing=playingSong;
        if(!body){
          for(const key of ['Song','Source'])$(key).replaceChildren(...step[key.toLowerCase()+'s'].map(o=>new Option(o.title,o.id)));
        }
        session=body||{song:step.song,source:step.source,turns:[],events:[],memory:[]};
        $('Body').hidden=false;status();render(reply,passed);
      }catch(error){
        if(current!==controller)return;
        if(step){$('Song').value=step.song;$('Source').value=step.source;}
        status(error.message||'Unable to load the simulator. Try Reset.',true);
      }finally{
        if(current===controller){
          controller=null;lock();
          if(typed&&!$('Chat').hidden)$('Text').focus({preventScroll:true});
        }
      }
    }
    function answer(input,reply){
      if(!controller&&!playing&&!step.dialogue.limit)request({...session,turns:[...session.turns,input]},{reply});
    }
    function play(outcome){
      request({song:step.next,source:'continue',turns:[],memory:step.memory,events:[...session.events,outcome].slice(-24)},
        {playingSong:true,passed:outcome==='passed'});
    }
    function restart(){
      request({song:$('Song').value,source:$('Source').value,turns:[],events:[],memory:[]});
    }
    $('Song').onchange=$('Source').onchange=restart;
    $('Play').onclick=()=>play(step.dialogue.turn?'answered':'completed');
    $('Skip').onclick=()=>play('skipped');
    $('Finish').onclick=()=>{
      if(step.adaptive&&step.cooldown>0)play('passed');else request(session);
    };
    $('Text').oninput=lock;
    $('Form').onsubmit=e=>{
      e.preventDefault();const text=$('Text').value.trim();if(text)answer({text},text);
    };
    $('Reset').onclick=()=>{clear();request();};
    $('Close').onclick=()=>dialog.close();
    dialog.onclose=clear;
    launch.onclick=()=>{clear();dialog.showModal();dialog.scrollTop=0;request();};
    return dialog;
  }
  window.SFRunwaySimulator={mount};
})();
