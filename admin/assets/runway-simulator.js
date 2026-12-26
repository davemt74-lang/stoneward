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
      <div class="rs-summary"><strong>0 credits</strong><small>Local rehearsal · no provider calls, audio or live changes</small>
        <button id="rsExamples">Use fictional catalog</button></div>
      <p id="rsStatus" role="status"></p>
      <div id="rsBody" hidden>
        <div class="rs-pickers">
          <label>Listening session<select id="rsTheme"></select></label>
          <label>Song ending<select id="rsSong"></select></label>
          <label>Opening script<select id="rsSource"></select></label>
        </div>
        <div class="rs-meta"><small id="rsDescription"></small><small id="rsDemo" hidden>Fictional songs and artist notes</small></div>
        <div id="rsBoard" aria-label="Scene storyboard" role="group"></div>
        <section id="rsFrame" hidden aria-label="Scene direction"></section>
        <div class="rs-layout">
          <section class="rs-stage" aria-label="Listener preview">
            <ol id="rsSteps" aria-label="Stage sequence"><li>Message</li><li>Chat</li><li>Video reply</li><li>Song</li></ol>
            <div id="rsTranscript" role="log" aria-label="Conversation" tabindex="0"></div>
            <div id="rsSongButtons" role="group" aria-label="Simulate a song choice"></div>
            <div id="rsChat">
              <div id="rsChoices" class="rs-tools"></div>
              <form id="rsForm" autocomplete="off">
                <input id="rsText" type="text" maxlength="280" placeholder="Type a listener reply…" aria-label="Listener reply">
                <button id="rsSend">Send</button>
              </form>
            </div>
            <div id="rsActions" aria-label="Simulate listener actions" class="rs-tools"></div>
            <small id="rsFeedback" role="status"></small>
            <div id="rsStory" hidden></div>
            <div id="rsMoment" hidden></div>
            <div id="rsRecommend" hidden>
              <div><small>Suggested next</small><strong id="rsPick"></strong><small id="rsReason"></small></div>
              <button id="rsAccept">Choose song</button>
            </div>
            <div class="rs-player">
              <div><small id="rsQueue"></small><strong id="rsTrack"></strong></div>
              <button id="rsPlay">Play song</button><button id="rsFinish" hidden>Finish song</button>
            </div>
          </section>
          <aside aria-label="Production notes">
            <div class="rs-tabs" role="group" aria-label="Simulation notes">
              <button data-rs-pane="Director" aria-pressed="true">Director</button>
              <button data-rs-pane="Lab" aria-pressed="false">Test lab</button>
              <button data-rs-pane="Profile" aria-pressed="false">Profile</button>
              <button data-rs-pane="Results" aria-pressed="false">Results</button>
            </div>
            <div id="rsDirector">
            <section>
              <div class="rs-decision"><strong id="rsDecision"></strong><small id="rsQuote"></small></div>
              <small id="rsWhy"></small>
              <label class="rs-setting">Render conditions<select id="rsModePick">
                <option value="normal">No matching clip</option>
                <option value="reuse">Matching silent footage</option>
                <option value="blocked">Spending limit reached</option>
              </select></label>
              <small id="rsScene"></small>
            </section>
            <section id="rsPartner" aria-label="Partnership rehearsal">
              <div class="rd-kicker">Partnership rehearsal</div>
              <button id="rsStoryDirector" type="button">Smart Video Director</button>
              <label class="rs-setting">Listening time<select id="rsDaypart">
                <option value="">Now · UTC</option><option value="morning">Morning</option>
                <option value="afternoon">Afternoon</option><option value="evening">Evening</option><option value="night">Night</option>
              </select></label>
              <div id="rsOffer" aria-live="polite"></div>
              <small>Preview only · 0 credits · No voucher issued</small>
            </section>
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
            </div>
            <div id="rsProfile" hidden>
              <section>
                <div class="rd-kicker">Simulated listener</div>
                <p id="rsProfileName"></p>
                <small>Only this rehearsal can use these preferences. Closing or resetting clears them.</small>
                <label class="rs-setting">Preference memory<select id="rsRemember"><option value="yes">Use across songs</option><option value="no">This song only</option></select></label>
                <div id="rsSignals"></div>
                <div class="rs-tools" id="rsChange">
                  <label>Add a preference<select id="rsPreference"></select></label><button id="rsAdd">Add</button>
                </div>
                <small>Editing preferences restarts this conversation.</small>
              </section>
              <section>
                <div class="rd-kicker">Continuity</div>
                <label>Camera and setting<select id="rsContinuity"><option value="yes">Follow the four scenes</option><option value="no">Keep original setting</option></select></label>
                <p id="rsMemoryScene"></p>
                <button id="rsVisit">Simulate a return visit</button>
                <small id="rsVisitInfo"></small>
              </section>
            </div>
            <div id="rsLab" hidden>
              <section>
                <div class="rd-kicker">Conversation memory</div>
                <p id="rsRecall"></p><small id="rsCarry"></small>
              </section>
              <section>
                <div class="rd-kicker">Video follow-up</div>
                <p id="rsChain"></p><small id="rsChainReason"></small><p id="rsBridge"></p>
                <button id="rsPair">Try two replies</button>
                <small>Starts a new conversation with two sample replies on this song.</small>
              </section>
              <section>
                <div class="rd-kicker">Message timing</div>
                <label class="rs-setting">Listening pace<select id="rsPace">
                  <option value="normal">Steady listening</option><option value="rapid">Two quick skips</option>
                  <option value="abandoned">Left a suggestion early</option>
                </select></label>
                <p id="rsTiming"></p><small>Choose Play song and Finish song to test a break in the queue.</small>
              </section>
              <section>
                <div class="rd-kicker">Audience response</div>
                <label class="rs-setting">Evidence<select id="rsAudience">
                  <option value="session">This rehearsal</option><option value="detail">Sample · details win</option>
                  <option value="choice">Sample · choices win</option>
                </select></label>
                <label class="rs-setting">Compare<select id="rsMetric"></select></label>
                <div id="rsEvidence"></div>
                <small>Five completed or skipped videos qualify a pattern. Replies and continued listening improve its score. Sample results stay here.</small>
              </section>
              <section>
                <div class="rd-kicker">Performance variety</div>
                <small>Compare short sample openings for the same portrait. Saved camera and tone choices stay fixed.</small>
                <div id="rsTakes"></div><button id="rsAnother">Another take</button>
              </section>
              <section>
                <div class="rd-kicker">Playback timeline</div>
                <label class="rs-setting">Test outcome<select id="rsPlayback">
                  <option value="completed">Plays to the end</option><option value="blocked">Autoplay blocked</option>
                  <option value="recovered">Tap to recover</option><option value="choice">Song button tapped</option>
                  <option value="skipped">Video skipped</option><option value="failed">Video error</option>
                </select></label>
                <small>Simulated events and timings. See Recent renders for recorded events.</small>
                <ol id="rsTrace"></ol>
              </section>
            </div>
            <div id="rsResults" hidden>
              <div class="rs-tools"><button id="rsWarnings" aria-pressed="false">Try warning examples</button></div>
              <small id="rsSample"></small>
              <div class="rs-report" id="rsReport"></div>
            </div>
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
    let controller,csrf,step,session,playing=false,preferences=[];
    const clock=seconds=>Math.floor(seconds/60)+':'+String(seconds%60).padStart(2,'0');
    const format={render:'New video',reuse:'Reuse footage',chat:'Agent reply',wait:'Hold video',play:'Play song'};
    const panes=[...dialog.querySelectorAll('[data-rs-pane]')];
    function changePane(active){
      for(const b of panes){
        const match=active===b.dataset.rsPane;
        b.setAttribute('aria-pressed',String(match));
        $(b.dataset.rsPane).hidden=!match;
      }
    }
    for(const b of panes)b.onclick=()=>changePane(b.dataset.rsPane);
    const latest=()=>{$('Transcript').scrollTop=$('Transcript').scrollHeight;};
    // A narrower transcript or a mobile keyboard can wrap the newest response.
    const resize=new ResizeObserver(latest);
    function clear(){
      controller?.abort();controller=csrf=step=session=null;playing=false;resize.disconnect();
      preferences=[];changePane('Director');$('Warnings').setAttribute('aria-pressed','false');
      $('Body').hidden=true;$('Daypart').value='';$('Offer').replaceChildren();$('Text').value='';$('Details').open=false;
      for(const name of ['Song','Source','Transcript','SongButtons','Choices','Actions','Feedback','Track','Memory',
        'Draft','Prompt','Motion','Question','Cost','Mode','Cadence','Forecast','Status','Board','Frame','Theme',
        'Report','Story','Moment','Signals','Description','Queue','Pick','Reason','Preference','Sample',
        'Recall','Carry','Chain','ChainReason','Bridge','Timing','Evidence','Metric','Takes','Trace','Decision','Quote','Why','Scene','ProfileName','MemoryScene','VisitInfo'])$(name).replaceChildren();
    }
    function status(message='',error=false){
      $('Status').textContent=message;$('Status').classList.toggle('is-error',error);
    }
    function lock(){
      for(const node of dialog.querySelectorAll('#rsBody :is(input,select,button)')){
        if(node!==$('Play'))node.disabled=!!controller;
      }
      $('Examples').disabled=!!controller||!step||step.plan.empty;
      $('Send').disabled=!!controller||!$('Text').value.trim();
    }
    function line(role,text,type){
      const entry=document.createElement('p');entry.className='rs-'+type;
      entry.append(element('small',role),document.createTextNode(text));
      $('Transcript').append(entry);
    }
    const song=id=>Array.from($('Song').options).find(o=>o.value===id)?.textContent;
    const count=n=>n===1?'one song':n+' songs';
    const available=name=>$(name).value==='yes';
    const active=()=>step.plan;
    function report(){
      const examples=$('Warnings').getAttribute('aria-pressed')==='true';
      $('Warnings').textContent=examples?'Show this session':'Try warning examples';
      $('Sample').textContent=examples?'Example data · deliberately repeated messages and skipped picks':
        'Last 12 simulated plays. Listening time assumes each selected song plays to the end.';
      window.SFRunwayStory.report($('Report'),examples?active().warningDemo:active().insights,true);
    }
    function profile(){
      const p=active();
      $('ProfileName').textContent=step.first+' · '+(p.theme||'Open listening');
      $('Remember').value=p.remember?'yes':'no';
      $('Change').hidden=!p.remember;
      $('Signals').replaceChildren(...step.memory.map(id=>{
        const choice=preferences.find(o=>o.id===id);
        const row=element('div',''),title=element('strong',choice?.label||id);
        const source=step.dialogue.signals.includes(id)?'Current reply':'Remembered';
        title.append(element('small',source+' · '+(choice?.group||'music')));
        const forget=button('Forget',()=>editMemory(step.memory.filter(signal=>signal!==id)));
        forget.setAttribute('aria-label','Forget '+choice?.label);
        row.append(title,forget);return row;
      }));
      if(!step.memory.length)$('Signals').textContent=p.remember?'No preferences saved.':'Nothing will carry over to the next song.';
      $('Continuity').value=p.continuity?'yes':'no';
      $('MemoryScene').textContent=p.continuity?'Scene '+p.chapter+' · '+p.scene.title+' · '+p.scene.motif:'Original reference setting';
      $('VisitInfo').textContent=p.visited?'Resumed with the same song, session and saved preferences.':
        'Leave and come back to the same chapter without saving anything to an account.';
    }
    function displayStory(){
      const p=active(),notes=p.knowledge;
      const story=$('Story');
      story.hidden=playing||session.intent!=='story';story.replaceChildren();
      if(story.hidden)return;
      const labels={recordedAt:'Recorded at',recordedOn:'Recorded on',production:'Production',inspiration:'Inspiration',
        meaning:'Meaning',versions:'Other versions'};
      story.append(element('small',p.demo?'Fictional story':'Artist notes'));
      if(notes.story)story.append(element('p',notes.story));
      for(const [key,detail] of Object.entries(notes.details)){
        if(!labels[key]||detail===notes.story||!detail)continue;
        story.append(element('small',labels[key]),element('p',detail));
      }
      if(!notes.story&&!Object.keys(notes.details).length)
        story.append(element('p','No artist notes for this recording. Publish a note in the song editor or try the fictional catalog.'));
    }
    function songTools(){
      const p=active(),rec=p.recommendation;
      $('Recommend').hidden=playing||!rec;
      $('Pick').textContent=rec?.title||'';
      $('Reason').textContent=rec?.reason||'';
      $('Accept').textContent=p.selected?'Keep original':'Choose song';
      $('Accept').setAttribute('aria-pressed',String(p.selected));
      const cue=playing?p.currentMoment:p.nextMoment;
      $('Moment').hidden=!cue;$('Moment').replaceChildren();
      if(cue){
        const label=element('span',cue.label);
        label.prepend(element('small',playing?'Listening cue':'In the next song'));
        const jump=button('Jump to '+clock(cue.seconds),()=>playing?
          jumpNow(cue):play(step.dialogue.turn?'answered':'completed',true));
        jump.id='rsJump';
        if(playing&&session.jumped)jump.textContent=clock(cue.seconds)+' · Reached';
        $('Moment').append(label,jump);
      }
      if(!playing){
        $('StoryButton')?.remove();
        const b=button('Artist story',()=>request({...session,intent:'story',storySeen:true},{retain:true}));
        b.id='rsStoryButton';$('Actions').append(b);
      }
      displayStory();
    }
    function labChange(changes){
      if(controller)return;
      request({...session,lab:{...active().lab.controls,...changes}},{retain:true,playingSong:playing});
    }
    $('Pace').onchange=e=>labChange({pace:e.target.value});
    $('Audience').onchange=e=>labChange({audience:e.target.value,take:0});
    $('Playback').onchange=e=>labChange({playback:e.target.value});
    $('Another').onclick=()=>labChange({take:(active().lab.controls.take+1)%13});
    $('Pair').onclick=()=>request({...session,source:'question',turns:[{choice:'lyrics'},{choice:'image'}],
      memory:[],events:[],intent:'',jumped:undefined,storySeen:false,lab:{...active().lab.controls,pace:'normal'}});
    function evidence(){
      const {stats}=active().lab;
      const rows=stats.groups.filter(g=>g.type===$('Metric').value).sort((a,b)=>(b.score??-101)-(a.score??-101));
      $('Evidence').replaceChildren(...rows.slice(0,5).map(g=>{
        const row=element('div','');
        row.append(element('strong',g.label+' · '+(g.score===null?'Learning':'Score '+g.score)),
          element('small',g.answered+' replies / '+g.shown+' shown · '+g.accepted+' picks · '+g.retained+' listened 30s+'));
        return row;
      }));
      if(!rows.length)$('Evidence').textContent='Play a simulated song or try a sample audience.';
    }
    $('Metric').onchange=evidence;
    function rehearsal(){
      const {lab,chain,remember,openingDecision,replyDecision}=active(),c=lab.controls;
      $('Pace').value=c.pace;$('Audience').value=c.audience;$('Playback').value=c.playback;
      $('Recall').textContent=(chain.recalled.length?'Recalled · '+chain.recalled.join(', '):'No prior cues')+
        (chain.fresh.length?' / New · '+chain.fresh.join(', '):'');
      $('Carry').textContent=!remember?'Memory is off for the next song.':chain.followup?
        'Next question · '+chain.followup:'Answer in the listener preview, then play a song to carry preferences forward.';
      $('Chain').textContent=Math.min(2,chain.turns)+' of 2 replies with new cues'+(chain.focus?' · '+chain.focus:'');
      $('ChainReason').textContent=chain.reason;
      $('Bridge').textContent=step.draft?format[replyDecision.action]+' · '+(replyDecision.action==='wait'?replyDecision.reason:
        step.first+', '+step.draft.line):'';
      $('Timing').textContent=!lab.adaptive?'Quick-skip spacing requires adaptive timing, interactions and preference memory.':
        format[openingDecision.action]+' · '+openingDecision.reason;
      const selected=$('Metric').value,types=[...new Set(['opening',...lab.stats.groups.map(g=>g.type)])];
      $('Metric').replaceChildren(...types.map(t=>new Option(t[0].toUpperCase()+t.slice(1),t)));
      if(types.includes(selected))$('Metric').value=selected;
      evidence();
      $('Takes').replaceChildren(...lab.takes.map((t,i)=>{
        const row=element('div','');
        row.append(element('strong','Take '+(c.take+1-i)+' · '+t.opening),element('p',step.first+', '+t.line),
          element('small',t.tone+' · '+t.camera+' · '+t.movement));
        return row;
      }));
      $('Another').textContent=c.take===12?'Restart takes':'Another take';
      $('Trace').replaceChildren(...lab.trace.map(e=>{
        const item=element('li',e.label);item.prepend(element('span',(e.ms/1000).toFixed(2)+'s'));return item;
      }));
    }
    let withListener=true,showGift=false;
    function partnership(){
      const offer=$('Offer'),p=step.partner;
      $('Partner').hidden=step.plan.demo;
      $('Daypart').value=step.daypart||'';
      offer.replaceChildren();
      if(!p){offer.textContent='No active match for this song and time.';return;}
      if(/^api\/partner-image\.php\?id=[a-f0-9]{32}$/.test(p.photo)){
        const image=new Image();
        image.alt=p.product;image.src='../'+p.photo;offer.append(image);
      }
      const info=document.createElement('div');
      info.append(element('strong',p.brand+' · '+p.product),element('p',p.reward));
      offer.append(info);
      if(p.mission)offer.append(element('small',p.mission));
      const preview=step.giftPreview;
      if(!preview)return;
      const details=document.createElement('details'),cast=document.createElement('select');
      details.open=showGift;
      details.ontoggle=()=>{if(details.isConnected)showGift=details.open;};
      cast.setAttribute('aria-label','Handoff scene');
      cast.add(new Option('With listener','listener'));
      cast.add(new Option('Toward camera','camera'));
      cast.value=withListener?'listener':'camera';
      const refs=element('small',''),image=element('p',''),motion=element('p','');
      const draw=()=>{
        withListener=cast.value==='listener';
        const shot=preview[cast.value];
        refs.textContent=['Artist banner',withListener?'Simulated listener':'',
          preview.photos+' product photo'+(preview.photos===1?'':'s'),preview.logo?'Logo':''].filter(Boolean).join(' · ');
        image.textContent=shot.image;motion.textContent=shot.motion;
      };
      cast.onchange=draw;draw();
      details.append(element('summary','Preview handoff prompts'),cast,refs,
        element('b','1. Opening image'),image,element('b','2. Motion · '+preview.model),motion,
        element('b','Sample voice'),element('p',preview.voice),
        element('small','Local example using no private photos. Live wording and lighting can vary. Production reserves up to '+preview.production+' credits plus writing.'));
      offer.append(details);
    }
    function notes(){
      const p=active(),{decision,scene}=p;
      $('Theme').value=p.themeId;
      $('Description').textContent=step.themes.find(t=>t.id===p.themeId)?.description||
        'Choose a session or select a frame to inspect the scene direction.';
      $('Demo').hidden=!p.demo;
      $('Examples').textContent=p.demo?(p.empty?'Sample catalog':'Use live catalog'):'Use fictional catalog';
      $('ModePick').value=p.mode;
      $('Decision').textContent=format[decision.action];
      $('Quote').textContent=decision.cost?'Up to '+decision.cost+' credits live':'No render';
      $('Why').textContent=decision.reason;
      $('Scene').textContent=p.continuity?scene.action:'Keep the original setting and reference.';
      window.SFRunwayStory.board($('Board'),$('Frame'),p);
      songTools();profile();report();rehearsal();partnership();
    }
    function editMemory(memory){
      request({...session,source:'continue',turns:[],intent:'',queue:'',memory,remember:available('Remember')},
        {playingSong:playing});
    }
    $('Add').onclick=()=>{
      const choice=preferences.find(c=>c.id===$('Preference').value);
      const result=step.memory.filter(s=>preferences.find(c=>c.id===s)?.group!==choice.group);
      editMemory([...result,choice.id]);
    };
    $('Examples').onclick=()=>{
      changePane('Director');
      request({demo:!active().demo});
    };
    $('Remember').onchange=()=>editMemory([]);
    $('Visit').onclick=()=>request({...session,source:'continue',visited:true,turns:[],intent:'',memory:step.memory,queue:''});
    $('Warnings').onclick=()=>{
      $('Warnings').setAttribute('aria-pressed',String($('Warnings').getAttribute('aria-pressed')!=='true'));report();
    };
    $('Daypart').onchange=()=>request({...session},{retain:true,playingSong:playing});
    $('ModePick').onchange=()=>request({...session,mode:$('ModePick').value},{retain:true,playingSong:playing});
    $('Continuity').onchange=()=>request({...session,continuity:available('Continuity')},{retain:true,playingSong:playing});
    $('Accept').onclick=()=>request({...session,queue:active().selected?'':active().recommendation.id,intent:''},{retain:true});
    function render(reply,passed,retain){
      const {dialogue:d,draft,first}=step;
      $('Song').value=step.song;$('Source').value=step.source;
      $('Text').value='';$('Feedback').textContent='';
      const phase=playing?3:draft?2:d.turn?1:0;
      [...$('Steps').children].forEach((item,i)=>{
        if(i===phase)item.setAttribute('aria-current','step');else item.removeAttribute('aria-current');
      });
      if(!reply&&!retain)$('Transcript').replaceChildren();
      if(retain){
        // Retarget a pending script if the administrator changed the queue.
        const draftRow=$('Transcript').querySelector('[data-draft]');
        if(draft&&draftRow)draftRow.lastChild.textContent=first+', '+draft.line;
      }else if(playing){
        if(passed)line('Message paused','The listener gets a music-only song.','note');
        line('Stage closed','Playing “'+song(step.song)+'”','artist');
        if(session.jumped&&step.plan.currentMoment)line('Jumped to '+clock(step.plan.currentMoment.seconds),step.plan.currentMoment.label,'note');
      }else if(session.turns.length&&!reply){
        line('Opening video · script',first+', '+step.opening,'artist');
        for(const turn of session.turns)line('Listener',turn.text||preferences.find(c=>c.id===turn.choice)?.label||turn.choice,'listener');
        line('Agent',d.message,'agent');
        if(draft){
          line('Video reply · script',first+', '+draft.line,'artist');
          $('Transcript').lastChild.dataset.draft='true';
        }
      }else if(reply){
        line('Listener',reply,'listener');
        line('Agent',d.message,'agent');
        if(d.ready){
          line('Video reply · script',first+', '+draft.line,'artist');
          $('Transcript').lastChild.dataset.draft='true';
        }
      }else{
        if(step.plan.visited)line('Return visit','Welcome back to “'+song(step.song)+'”.','note');
        if(step.plan.followup)line('Listening follow-up',step.plan.followup,'agent');
        line('Opening video · script',first+', '+step.opening,'artist');
        if(!step.opening.toLowerCase().endsWith(d.message.toLowerCase()))line('Agent',d.message,'agent');
      }
      latest();resize.observe($('Transcript'));
      const picks=$('SongButtons');
      picks.hidden=playing||!!d.turn||!step.stageActions?.length;
      picks.replaceChildren(...(picks.hidden?[]:step.stageActions).map(action=>{
        const b=button(action.label,()=>play('answered',false,action));
        b.dataset.track=action.track;
        b.append(element('small',action.title));
        b.title='Simulate playing '+action.title;
        return b;
      }));
      $('Chat').hidden=playing||d.limit;
      $('Choices').replaceChildren(...d.choices.filter(c=>c.id!=='play').map(c=>{
        const b=button(c.label,()=>answer({choice:c.id},c.label));b.dataset.choice=c.id;return b;
      }));
      $('Actions').hidden=playing;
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
        draft?'The script is ready. More replies can refine preferences without a second render.':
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
      notes();
    }
    async function request(body=null,{reply='',playingSong=false,passed=false,retain=false}={}){
      controller?.abort();
      const current=controller=new AbortController();
      const typed=reply&&$('Form').contains(document.activeElement);
      status(step?'Updating preview…':'Loading simulator…');lock();
      try{
        const options={credentials:'same-origin',cache:'no-store',signal:current.signal};
        if(body)Object.assign(options,{method:'POST',body:JSON.stringify({...body,daypart:$('Daypart').value}),
          headers:{'Content-Type':'application/json','X-CSRF-Token':csrf}});
        const response=await fetch('api/runway-simulator.php',options);
        const data=await response.json();
        if(!dialog.open||current!==controller)return;
        if(!response.ok||!data.ok)throw new Error(data.message||'Check your Admin session and reset the simulator.');
        csrf=data.csrf;step=data.step;playing=playingSong;
        if(step.songs){
          preferences=step.preferences;
          $('Theme').replaceChildren(new Option('Open listening',''),...step.themes.map(t=>{
            const option=new Option(t.label+(t.available?'':' · unavailable'),t.id);
            option.disabled=!t.available;return option;
          }));
          $('Preference').replaceChildren(...preferences.map(t=>new Option(t.label,t.id)));
          for(const key of ['Song','Source'])$(key).replaceChildren(...step[key.toLowerCase()+'s'].map(o=>new Option(o.title,o.id)));
        }
        session=step.songs?{song:step.song,source:step.source,turns:[],events:[],memory:[],demo:step.plan.demo}:body;
        $('Body').hidden=false;status();render(reply,passed,retain);
      }catch(error){
        if(current!==controller)return;
        if(step){$('Song').value=step.song;$('Source').value=step.source;notes();}
        status(error.message||'Unable to load the simulator. Try Reset.',true);
      }finally{
        if(current===controller){
          controller=null;lock();
          if(typed&&!$('Chat').hidden)$('Text').focus({preventScroll:true});
        }
      }
    }
    function answer(input,reply){
      if(!controller&&!playing&&!step.dialogue.limit)request({...session,intent:'',turns:[...session.turns,input]},{reply});
    }
    function jumpNow(cue){
      const history=[...(session.history||[])];
      if(history.length){
        const last=history.length-1;
        history[last]=[...history[last]];
        history[last][8]=Math.max(0,active().duration-cue.seconds);
        history[last][12]=true;
      }
      request({...session,history,jumped:cue.seconds},{playingSong:true});
    }
    function play(outcome,jumped=false,action=null){
      const p=active(),turn=step.dialogue;
      const choice=action?(action.id==='play'?'':action.id):turn.signals.at(-1)||'';
      let memory=step.memory;
      if(action&&choice&&p.remember){
        const group=preferences.find(c=>c.id===choice)?.group;
        memory=[...memory.filter(id=>preferences.find(c=>c.id===id)?.group!==group),choice];
      }
      const kind=step.source.length===32?'saved':step.source;
      const seconds=Math.max(0,(action?.duration??p.nextDuration)-(jumped?p.nextMoment?.seconds||0:0));
      const credits=p.openingDecision.cost+(step.draft?p.replyDecision.cost:0);
      const row=[step.song,outcome,turn.turn,choice,kind,!!(action||p.recommendation),!!action||p.selected,p.visited,
        seconds,credits,p.chapter,p.storySeen||!!session.storySeen&&!!p.knowledge.story,jumped,p.lab.marks];
      request({song:action?.track??step.next,source:'continue',turns:[],memory,events:[...session.events,outcome].slice(-24),
        lab:{...p.lab.controls,pace:outcome==='passed'?'normal':p.lab.controls.pace},
        history:[...(session.history||[]),row].slice(-12),demo:p.demo,theme:p.themeId,mode:p.mode,jumped:jumped?p.nextMoment.seconds:undefined,
        chapter:p.chapter%4+1,continuity:p.continuity,remember:p.remember,intent:'song'},
        {playingSong:true,passed:outcome==='passed'});
    }
    function restart(){
      const p=active();
      request({song:$('Song').value,source:$('Source').value,turns:[],events:[],memory:step.memory,
        demo:p.demo,theme:$('Theme').value,chapter:1,mode:p.mode,remember:p.remember,continuity:p.continuity});
    }
    $('Song').onchange=$('Source').onchange=$('Theme').onchange=restart;
    $('Play').onclick=()=>play(step.dialogue.turn?'answered':'completed');
    $('Skip').onclick=()=>play('skipped');
    $('Finish').onclick=()=>{
      if(active().lab.spacing||(step.adaptive&&step.cooldown>0))play('passed');else request({...session,intent:''});
    };
    $('Text').oninput=lock;
    $('Form').onsubmit=e=>{
      e.preventDefault();const text=$('Text').value.trim();if(text)answer({text},text);
    };
    $('Reset').onclick=()=>{clear();request();};
    $('Close').onclick=()=>dialog.close();
    $('StoryDirector').onclick=()=>window.SFVideoDirector?.open(step?.song);
    dialog.onclose=clear;
    launch.onclick=()=>{clear();dialog.showModal();dialog.scrollTop=0;request();};
    return dialog;
  }
  window.SFRunwaySimulator={mount};
})();
