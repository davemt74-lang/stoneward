/* Sessions and listening preferences are private to the account.
 * Opening a page never starts playback or enables long-term memory. */
(() => {
  'use strict';
  // Original line art keeps theme cards distinct without another artwork request.
  const symbols={
    acoustic:'M20 13C16 10 11 10 10 16C9 19 5 17 3 22C1 28 8 35 14 33C19 31 17 27 20 26C26 25 26 20 23 16ZM19 14L28 5L29 2L34 2L34 7L31 8L22 17 M9 24L12 27 M18 18a3 3 0 1 0 0 6a3 3 0 1 0 0-6',
    lyrics:'M18 10Q13 5 3 6V28Q13 27 18 31Q23 27 33 28V6Q23 5 18 10V31M7 12L14 14M7 17L14 19M7 22L11 23 M22 14L29 12M22 19L29 17M22 24L26 23',
    night:'M18 3C6 21 26 26 31 18C30 34 9 35 5 22Q1 7 18 3ZM22 9Q26 9 26 4Q26 9 30 9Q26 9 26 14Q26 9 22 9ZM9 24L14 19L18 24L20 22L25 26',
    stories:'M3 30H33M10 30V20L21 10L32 20V30M8 19L21 7L34 19M16 30V22H21V30M25 21H28V24H25Z M6 30V21 M2 21L6 6L9 15M6 6V4 M25 10V6H28V13',
    demos:'M5 6H31Q34 6 34 9V27Q34 30 31 30H5Q2 30 2 27V9Q2 6 5 6Z M11 12H25a4 4 0 0 1 0 8H11a4 4 0 0 1 0-8 M11 12a4 4 0 0 1 0 8M25 12a4 4 0 0 0 0 8 M8 30L11 25H25L28 30',
    rediscover:'M10 5A15 15 0 1 1 3 21M10 5L9 11M10 5L4 4 M18 24C14 21 9 17 12 13Q15 10 18 14Q21 10 24 13C27 17 22 21 18 24Z'
  };
  function create({owner,send,player,esc,art,icon,time,byId,openSheet,sheet,notify,home}){
    let epoch=0,busy=false,reading=0;
    const title=(song)=>esc(song?.title||'');
    const heading='<div class="session-heading"><h1>Listening sessions</h1>'+
      '<button type="button" class="outline" data-action="preferences">'+icon('edit')+'Preferences</button></div>';
    const page=()=>'<section aria-label="Listening sessions" id="listening-sessions">'+heading+
      '<div class="session-body"><p role="status">Loading sessions…</p></div></section>';
    function reset(){
      epoch++;reading++;busy=false;
      player.clearDiscovery();player.endSession();
      if(sheet.open&&['preferences','story'].includes(sheet.dataset.kind))sheet.close();
      const host=document.querySelector('#listening-sessions .session-body');
      if(host){host.replaceChildren();host.onclick=null;}
    }
    async function request(op,values={}){
      const ticket=epoch,account=owner();
      if(!account)throw new Error('Sign in to manage your listening sessions.');
      const result=await send({action:'journey',owner:account,op,...values});
      if(ticket!==epoch||owner()!==account||!result.journey)throw new Error('Account changed.');
      return result.journey;
    }
    // Never show private answers from a previous account while a new read is in flight.
    function tracks(data){
      return data.tracks.map(id=>byId.get(id)).filter(t=>t&&!t.teaser);
    }
    function describe(data){
      if(!data.enabled)return '<p class="empty">Turn on listening history and personalization to use listening sessions.</p>';
      const list=tracks(data),active=data.active;
      let main='';
      if(active){
        const cover=list[0]?art(list[0]):'';
        main=`<section class="session-active" aria-label="Current session">
          ${cover}<div>
          <small>Chapter ${esc(active.chapter)} of 4 · ${esc(active.scene)}</small>
          <h2>${esc(active.label)}</h2>
          <ol aria-label="Next songs">${list.slice(0,3).map((item,i)=>`<li><span>${i?'0'+(i+1):'Next'}</span>${title(item)}</li>`).join('')}</ol>
          ${list.length?'':'<p>There are no available recordings in this session.</p>'}
          <div class="session-controls">
            <button type="button" class="accent" data-session="resume" ${list.length?'':'disabled'}>${icon('play')}Resume session</button>
            <button type="button" class="session-stop" data-session="stop">End session</button>
          </div></div></section>`;
      }
      const themes=data.themes.filter(t=>t.id!==active?.id);
      return main+`<p class="session-note">Choose a theme for your music and the scenes between songs. Starting or resuming replaces your queue. You can resume the session on this account for up to 30 days.</p>
        <div class="session-themes">${themes.map(t=>`
          <article>
          <small>Session ${String(data.themes.indexOf(t)+1).padStart(2,'0')}
          <svg aria-hidden="true" viewBox="0 0 36 36"><path d="${symbols[t.id]||''}"/></svg></small>
          <h2>${esc(t.label)}</h2><p>${esc(t.description)}</p>
          <button type="button" class="outline" data-session="start" data-theme="${esc(t.id)}" aria-label="${esc((t.available?'Start session · ':'Unavailable · ')+t.label)}" ${t.available?'':'disabled'}>
            ${t.available?icon('play')+'Start session':'No matching songs'}
          </button></article>`).join('')}</div>`;
    }
    function show(host,data){
      host.innerHTML=describe(data);
      host.onclick=async event=>{
        const button=event.target.closest('[data-session]');
        if(!button||busy||button.disabled)return;
        const op=button.dataset.session,token=epoch;
        busy=true;button.disabled=true;host.setAttribute('aria-busy','true');
        try{
          const result=op==='resume'?data:await request(op,op==='start'?{theme:button.dataset.theme}:{});
          if(!host.isConnected||epoch!==token)return;
          if(op==='stop'){
            player.endSession();show(host,result);notify('Session ended');
            return;
          }
          const list=tracks(result);
          if(!result.enabled||!list.length||!result.active){
            show(host,result);notify('No songs are available for this session.');return;
          }
          home();
          player.startSession(list);
          notify(result.active.label+' · '+result.active.scene);
        }catch(error){
          if(host.isConnected)notify(error.message);
        }finally{
          if(epoch===token)busy=false;
          button.disabled=false;
          host.removeAttribute('aria-busy');
        }
      };
    }
    async function load(){
      const host=document.querySelector('#listening-sessions .session-body');
      if(!host)return;
      const ticket=++reading;
      try{
        const data=await request('get');
        if(ticket===reading&&host.isConnected)show(host,data);
      }catch{
        if(!host.isConnected||ticket!==reading)return;
        host.innerHTML='<p role="alert">Your sessions couldn’t load.</p><button type="button" class="outline">Try again</button>';
        host.querySelector('button').onclick=load;
      }
    }
    function editor(data){
      const groups=new Map();
      for(const option of data.options){
        if(!groups.has(option.group))groups.set(option.group,[]);
        groups.get(option.group).push(option);
      }
      const learning=(data.learning||[]).map(row=>`<li><b>${esc(row.label)}</b> · ${esc(row.source)}</li>`).join('');
      return `<form id="listening-preferences">
        <p class="note">Choose what you'd like to hear more of. Your choices guide future recommendations on this account.</p>
        ${data.enabled?'':'<p class="note">Listening history and personalization are required to save preferences.</p>'}
        <div class="session-selects">${[...groups].map(([key,options])=>`<label>${esc(key)}
          <select name="preference" ${data.enabled?'':'disabled'}>
           <option value="">No preference</option>
           ${options.map(o=>`<option value="${esc(o.id)}" ${data.preferences.includes(o.id)?'selected':''}>${esc(o.label)}</option>`).join('')}
          </select></label>`).join('')}</div>
        <label class="session-consent"><input type="checkbox" name="memory" ${data.memory?'checked':''} ${data.enabled?'':'disabled'}>Remember my taste for 180 days</label>
        <p class="note">Use what I listen to and my replies to personalize later sessions. Turning this off clears long-term learning. Basic reply cues can still guide messages for 30 days.</p>
        ${learning?`<div class="session-learning"><b>What Stonefellow learned</b><ul>${learning}</ul></div>`:''}
        <p role="alert"></p>
        <button type="submit" class="accent" ${data.enabled?'':'disabled'}>Save preferences</button>
        <button type="button" class="session-forget">${icon('trash')}Forget preferences and end session</button>
      </form>`;
    }
    async function preferences(){
      if(busy)return;
      openSheet('preferences','Listening preferences','<div id="session-editor"><p role="status">Loading preferences…</p></div>');
      const host=sheet.querySelector('#session-editor');
      const current=()=>sheet.open&&host.isConnected;
      let data;
      try{data=await request('get');}catch{
        if(!current())return;
        host.innerHTML='<p role="alert">Your preferences couldn’t load.</p><button type="button" class="outline">Try again</button>';
        host.querySelector('button').onclick=preferences;
        return;
      }
      if(!current())return;
      host.innerHTML=editor(data);
      const form=host.querySelector('form');
      async function save(clear){
        if(!current()||busy)return;
        if(clear&&!confirm('Forget listening preferences, clear remembered cues and end your session?'))return;
        const ticket=epoch;
        busy=true;
        const controls=[...form.elements].filter(e=>!e.disabled);
        const selections=new FormData(form);
        controls.forEach(e=>e.disabled=true);
        try{
          const result=await request(clear?'clear':'save',clear?{}:{
            memory:selections.has('memory'),preferences:selections.getAll('preference').filter(Boolean)
          });
          if(clear){player.clearDiscovery();player.endSession();}
          if(current())sheet.close();
          const sessions=document.querySelector('#listening-sessions .session-body');
          if(sessions){reading++;show(sessions,result);}
          notify(clear?'Listening preferences cleared':'Listening preferences saved');
        }catch(error){
          if(current())form.querySelector('[role="alert"]').textContent=error.message;
        }finally{
          if(ticket===epoch)busy=false;
          controls.forEach(e=>e.disabled=false);
        }
      }
      form.onsubmit=e=>{e.preventDefault();void save(false);};
      form.querySelector('.session-forget').onclick=()=>save(true);
    }
    function story(song,knowledge,onJump){
      const labels={inspiration:'Inspiration',meaning:'Meaning',production:'In the studio',versions:'Other versions',
        recordedOn:'Recording date',recordedAt:'Recording location'};
      const details=Object.entries(knowledge.details||{}).filter(([k,v])=>labels[k]&&v&&v!==knowledge.story);
      const moments=(knowledge.moments||[]).filter(m=>m.label&&Number.isFinite(m.seconds)&&m.seconds>=0&&m.seconds<song.duration);
      openSheet('story','Behind the song',`<article class="session-story">
        <header>${art(song)}<strong>${title(song)}</strong></header>
        ${knowledge.story?`<p>${esc(knowledge.story)}</p>`:''}
        ${details.map(([k,v])=>`<h3>${labels[k]}</h3><p>${esc(v)}</p>`).join('')}
        ${moments.length?'<h3>Listen again</h3>':''}
        ${moments.map((m,i)=>`<button type="button" data-moment="${i}">${icon('play')}<b>${time(m.seconds)}</b><span>${esc(m.label)}</span></button>`).join('')}
        </article>`);
      for(const b of sheet.querySelectorAll('[data-moment]'))b.onclick=()=>{
        sheet.close();
        onJump(moments[+b.dataset.moment]);
      };
    }
    function moment(song,question){
      if(document.querySelector('.stage-reply'))return;
      const card=document.createElement('aside');
      card.className='stage-reply stage-discovery';
      card.setAttribute('aria-label','Listening question');
      card.setAttribute('aria-live','polite');
      card.innerHTML=`<button type="button" class="dismiss" aria-label="Dismiss question">${icon('close')}</button>
        <strong>${title(song)}</strong><p>${esc(question)}</p>`;
      document.body.append(card);
      const close=()=>{clearTimeout(timer);card.remove();};
      const timer=setTimeout(close,20000);
      card.querySelector('button').onclick=close;
      return close;
    }
    return {page,reset,load,preferences,story,moment};
  }
  window.SFListeningJourney={create};
})();
