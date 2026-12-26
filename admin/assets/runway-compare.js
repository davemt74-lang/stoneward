/* One private model picker for AI Providers. Listener generation never enters
 * this comparison flow. No prompts, media or selections persist in storage. */
(() => {
  'use strict';
  const avatar='gwm1_avatars';
  const names={gen4_turbo:'Gen-4 Turbo',seedance2_5_flash:'Seedance 2.5 Flash',seedance2_6:'Seedance 2.6',[avatar]:'GWM-1 Avatar'};
  const pictures=Object.keys(names).filter(k=>k!==avatar);
  const credits=n=>n.toLocaleString()+(n===1?' credit':' credits');
  const active=j=>!['ready','failed'].includes(j.state);
  const playable=url=>{
    try{
      const target=url&&new URL(url,document.baseURI);
      return target?.origin===location.origin?target.href:'';
    }catch{return '';}
  };
  function node(tag,text,css=''){
    const el=document.createElement(tag);
    el.className=css;el.textContent=text;
    return el;
  }
  function quote(item,models,settings){
    const q=item?.quote||{},auto=models.includes(avatar)&&!settings.avatarId;
    const scene=settings.autoScene&&(auto||models.some(k=>k!==avatar))?q.scene||0:0;
    const portrait=settings.autoScene&&auto?q.portrait||0:0;
    const voice=models.length?q.voice||0:0;
    const total=models.reduce((sum,k)=>sum+(q[k]||0),scene+portrait+voice);
    const extras=[voice&&'One voice · '+credits(voice),scene&&'Scene · '+credits(scene),portrait&&'Portrait · '+credits(portrait)];
    return {total,extras:extras.filter(Boolean).join('  /  ')};
  }
  function stills(area,item,data,previous){
    const latest=data.jobs.filter(j=>j.parent===item.id);
    const images=[['Banner',item.poster],['Scene',item.generatedScene||latest.find(j=>j.generatedScene)?.generatedScene],
      ['Portrait',item.generatedPortrait||latest.find(j=>j.generatedPortrait)?.generatedPortrait]];
    const key=JSON.stringify([item.id,images,data.settings.autoScene]);
    if(previous===key)return key;
    const cards=node('div','','rq-stills');
    for(const [label,url] of images){
      const src=playable(url);
      if(!src)continue;
      const figure=node('figure',''),image=new Image(),link=node('a','');
      link.href=src;link.target='_blank';link.rel='noopener noreferrer';
      link.setAttribute('aria-label','View full-size '+label.toLowerCase()+' in a new tab');
      image.alt=label+' reference';
      image.onerror=()=>figure.replaceChildren(node('small',label+' unavailable.'));
      image.src=src;link.append(image);
      figure.append(link,node('figcaption',label));cards.append(figure);
    }
    area.replaceChildren(cards);
    if(item.atmosphere&&data.settings.autoScene)area.append(node('small',item.atmosphere));
    return key;
  }
  function mount(panel,api,hooks){
    const $=key=>panel.querySelector('#rq'+key);
    $('SourcePicker').innerHTML=`
      <label class="field">Test source<select id="rqOriginal"><option value="">Personalized message</option></select></label>
      <button class="secondary" type="button" id="rqSetup">Active models &amp; avatars</button>`;
    $('Models').innerHTML=`
      <div id="rqModelVoice" hidden>
        <p id="rqModelLine"></p><audio id="rqModelAudio" controls preload="none" aria-label="Saved narration"></audio>
      </div>
      <div id="rqModelStills"></div>
      <details id="rqPrompts" hidden><summary>Direction &amp; image prompts</summary><div id="rqPromptText"></div></details>
      <div class="runway-test-heading"><h3>Compare models</h3><small id="rqSetupInfo"></small></div>
      <p class="hint">Select one or more models. Each take uses the same voice recording. These private tests leave automatic listener videos unchanged.</p>
      <div id="rqChoicesModels" role="group" aria-label="Video models">
        ${Object.entries(names).map(([key,name])=>`<label><input type="checkbox" value="${key}" ${key===pictures[0]?'checked':''}>
          <span>${name}<small>${key===avatar?'Lip sync':'Voiceover'}</small></span><strong></strong></label>`).join('')}
      </div>
      <div id="rqEstimate"><strong id="rqTotal"></strong><small id="rqExtras"></small></div>
      <small id="rqModelReason"></small>
      <div class="actions">
        <button id="rqRun" class="primary" type="button" hidden>Generate comparison</button>
        <button id="rqUseModels" class="secondary" type="button" hidden>Review active models</button>
        <button id="rqReload" class="secondary" type="button" hidden>Reload models</button>
      </div>
      <div id="rqModelNote" role="status"></div>
      <div id="rqResults" aria-live="polite"></div>
      <div id="rqPlayback" hidden>
        <div class="runway-test-heading"><h3>Compare takes</h3><button class="secondary" id="rqPlayPair" type="button">Play both · A audio</button></div>
        <div class="rq-pair">${['A','B'].map(k=>`<div><label class="field">${k}<select id="rqTake${k}"></select></label>
          <div class="rq-shot" id="rqShot${k}"></div><div class="actions" id="rqControl${k}"></div></div>`).join('')}</div>
      </div>`;
    // Keep the single-render action adjacent to the picker, before older results.
    $('Results').before(panel.querySelector('#runwayTestActions'));
    const choices=[...$('ChoicesModels').querySelectorAll('input')];
    const checked=()=>choices.filter(c=>c.checked).map(c=>c.value);
    const fresh=()=>!$('Original').value;
    const item=()=>fresh()?data?.draft:data?.items.find(i=>i.id===$('Original').value);
    const players={};
    let data,closed=false,timer,busy=false,seq=0,pendingId='',retry,stillKey='',audioSrc='',lastPoll='';
    const live=()=>!closed&&panel.isConnected;
    const note=(copy,err=false)=>{
      $('ModelNote').textContent=copy;
      $('ModelNote').classList.toggle('is-error',err);
    };
    function matchesDraft(a){
      const job=hooks.job();
      return job&&a&&job.id===a.id&&job.line===a.line&&(job.take||0)===(a.take||0)&&
        (job.revision||0)===(a.revision||0)&&(job.state==='ready'||hooks.verified());
    }
    function update(){
      if(!data||closed)return;
      const a=item(),s=data.settings,job=hooks.job();
      const isFresh=fresh(),draft=isFresh&&job?.state==='draft',valid=a&&(!isFresh||matchesDraft(a));
      panel.querySelector('#runwayFresh').hidden=panel.querySelector('#runwayTestActions').hidden=!isFresh;
      $('Original').disabled=busy;
      $('Setup').disabled=busy;
      $('SetupInfo').textContent=[s.autoScene?'Matching scenes':'Original banner',
        s.avatarId?'Saved ID':!s.autoScene?'Avatar off':a?.autoReady?'Avatar ready':'Automatic avatar'].join(' · ');
      for(const field of choices){
        const amount=valid?a.quote[field.value]:null;
        const available=field.value!==avatar||s.autoScene||s.avatarId;
        field.disabled=busy||!available||amount===0;
        if(!available)field.checked=false;
        field.parentElement.querySelector('strong').textContent=!available||amount===0?'Unavailable':amount?credits(amount):'';
        if(field.value!==avatar){
          const enabled=['cinematic','auto'].includes(s.mode)&&s.activeModels.includes(field.value);
          field.parentElement.querySelector('small').textContent=enabled?'Voiceover · active':'Voiceover';
        }
      }
      const models=checked(),film=models.filter(k=>k!==avatar);
      const baseline=draft&&models.length===1&&models[0]===pictures[0]&&!s.autoScene;
      const {total,extras}=quote(valid?a:null,models,s);
      const activeSource=a&&data.jobs.some(j=>active(j)&&j.parent===a.id);
      panel.dataset.baseRender=String(!!baseline&&!activeSource);
      $('UseModels').hidden=!film.length||!['cinematic','auto'].includes(s.mode)||
        pictures.every(k=>film.includes(k)===s.activeModels.includes(k));
      $('UseModels').disabled=busy;
      $('Total').textContent=valid&&models.length?'Estimated total · '+credits(baseline?job.cost:total):'';
      $('Extras').textContent=valid&&!baseline?extras:'';
      const issue=!valid?(isFresh?'Create or refresh your personalized draft to price each take.':'Select an available recording.'):
        activeSource?'This source is rendering.':hooks.disabled()?'Enable Runway and save your key before rendering.':
        a.reason||(!models.length?'Select one or more models.':!total||a.canRender===false?'Choose a source with available speech.':'');
      $('ModelReason').textContent=baseline&&!activeSource?'':issue||(!a?.quote.voice?'Reuses the saved narration.':'');
      $('Run').hidden=!!baseline||!valid;
      $('Run').textContent=models.length>1?'Generate '+models.length+' takes':'Generate private take';
      $('Run').disabled=busy||!!issue;
    }
    function source(){
      const a=item(),catalog=!fresh(),audio=$('ModelAudio'),url=catalog?playable(a?.audio):'';
      $('ModelVoice').hidden=!catalog||!a;
      if(url!==audioSrc){
        audio.pause();audio.removeAttribute('src');audioSrc=url;
        if(url)audio.src=url;
        audio.load();
      }
      $('ModelLine').textContent=catalog?a?.line||'':'';
      if(a&&(!fresh()||matchesDraft(a))){
        stillKey=stills($('ModelStills'),a,data,stillKey);
        const prompts=[['Video direction',catalog&&a.prompt],['Scene',a.scenePrompt],['Portrait',a.portraitPrompt]].filter(([,v])=>v);
        $('Prompts').hidden=!prompts.length;
        $('PromptText').replaceChildren(...prompts.flatMap(([name,text])=>[node('strong',name),node('p',text)]));
      }else{
        stillKey='';$('ModelStills').replaceChildren();$('PromptText').replaceChildren();$('Prompts').hidden=true;
      }
      update();
    }
    function stop(){
      for(const k of ['A','B']){
        players[k]?.destroy();delete players[k];$('Control'+k).replaceChildren();
      }
      $('Playback').hidden=true;
    }
    function playPair(a,b){
      stop();
      hooks.pause();$('ModelAudio').pause();
      const videos=data.items.filter(i=>playable(i.video)&&(!i.audio||playable(i.audio)));
      for(const k of ['A','B']){
        const select=$('Take'+k),options=videos.filter(i=>k==='A'||i.id!==a);
        select.parentElement.parentElement.hidden=!options.length;
        if(!options.length)continue;
        select.replaceChildren(...options.map(i=>new Option(i.title,i.id)));
        const chosen=options.find(i=>i.id===(k==='A'?a:b))||options[0];
        select.value=chosen.id;
        const controls=$('Control'+k);
        players[k]=window.SFRunwayVideo.player($('Shot'+k),controls,{...chosen,
          leadIn:playable(chosen.leadIn),analysisAudio:playable(chosen.analysisAudio),shots:(chosen.shots||[]).map(playable).filter(Boolean)});
        controls.onpointerdown=controls.onkeydown=()=>players[k==='A'?'B':'A']?.stop();
      }
      $('PlayPair').hidden=!players.B;
      $('Playback').hidden=false;
      $('Playback').scrollIntoView({block:'nearest'});
    }
    for(const k of ['A','B'])$('Take'+k).onchange=()=>playPair($('TakeA').value,$('TakeB').value);
    $('PlayPair').onclick=()=>{players.A?.play(true);players.B?.play(false);};
    function jobs(){
      const groups=new Map(),sections=[];
      for(const job of data.jobs){
        if(!job.group)continue;
        if(!groups.has(job.group))groups.set(job.group,[]);
        groups.get(job.group).push(job);
      }
      const stages={voice:'Shared voice',scene:'Scene image',portrait:'Portrait',casting:'Registering avatar',avatar:'Lip sync',video:'Video'};
      for(const group of groups.values()){
        const section=node('div','','rq-group'),grid=node('div','','rq-takes');
        const title=[...data.items,data.draft].find(i=>i?.id===group[0].parent)?.title||group[0].title;
        section.append(node('h3',title),grid);
        const saved=j=>j.savedId&&data.items.some(i=>i.id===j.savedId);
        for(const job of group){
          const row=node('div','','rq-job');
          row.append(node('strong',names[job.model]),node('small',job.message||(active(job)?
            [stages[job.stage]||job.state,job.progress&&job.progress+'%'].filter(Boolean).join(' · '):job.state)));
          if(active(job)){
            const meter=document.createElement('progress');
            meter.max=100;if(job.progress)meter.value=job.progress;
            meter.setAttribute('aria-label',names[job.model]+' progress');row.append(meter);
          }else if(saved(job)){
            const peer=group.find(j=>j.id!==job.id&&saved(j));
            const button=node('button',peer?'Compare takes':'Play take','secondary');
            button.type='button';button.onclick=()=>playPair(job.savedId,peer?.savedId||job.parent);
            row.append(button);
          }else if(job.state==='failed')row.classList.add('is-error');
          grid.append(row);
        }
        sections.push(section);
      }
      $('Results').replaceChildren(...sections);
    }
    function open(id=''){
      pendingId=id;
      if(!data)return;
      const available=[...$('Original').options].some(o=>o.value===id);
      $('Original').value=available?id:'';
      pendingId='';
      stop();hooks.pause();source();
      note(available?'':'This catalog recording is no longer available.',!available);
    }
    async function refresh(body){
      if(!live()||busy)return;
      const current=++seq;
      clearTimeout(timer);
      if(body?.action==='compare'){busy=true;update();note('Submitting your test…');}
      let delay=0;
      try{
        const result=await api('runway-quality.php',body);
        if(!live()||seq!==current)return;
        data=result.quality;
        if(!data)throw new Error('Unable to refresh models.');
        const existing=$('Original').value;
        const entries=data.items.filter(i=>i.audio&&i.kind!=='avatar');
        $('Original').replaceChildren(new Option('Personalized message',''),...entries.map(i=>new Option('Catalog · '+i.title,i.id)));
        $('Original').value=entries.some(i=>i.id===existing)?existing:'';
        if(pendingId)open(pendingId);
        if(!$('Reload').hidden&&!body)note('');
        $('Reload').hidden=true;
        hooks.syncBudget(data);
        jobs();source();
        if(body?.action==='compare'){
          retry=null;note('Submitted. Completed takes save to your private catalog.');
          $('Results').firstElementChild?.scrollIntoView({block:'nearest'});
        }
      }catch(error){
        if(!live()||seq!==current)return;
        note(error.message||'Reload the video test to check its status.',true);
        $('Reload').hidden=false;delay=16000;
      }finally{
        if(live()&&seq===current){
          busy=false;update();
          const running=data?.jobs.filter(j=>j.group&&active(j))||[];
          const next=running.length&&running[(running.findIndex(j=>j.id===lastPoll)+1)%running.length];
          if(next)timer=setTimeout(()=>{
            lastPoll=next.id;refresh({action:'poll',id:next.id});
          },delay||Math.max(1300,5100/running.length));
        }
      }
    }
    $('Run').onclick=async()=>{
      const a=item(),models=checked();
      if(!a||busy||$('Run').disabled)return;
      const estimate=quote(a,models,data.settings).total;
      const body={action:'compare',id:a.id,models,estimate,confirmed:true};
      if(fresh())Object.assign(body,{draft:true,take:a.take||0,revision:a.revision||0});
      hooks.pause();$('ModelAudio').pause();stop();
      const ok=await window.SFAdminConfirm.ask({title:'Generate private takes?',
        description:models.map(k=>names[k]).join(' · ')+'. Estimated total · '+credits(estimate)+'. '+
          (a.quote.voice?'Generate one shared voice. ':'Use the saved recording. ')+
          'Runway receives the references, direction and speech needed for these takes. I have permission to use this banner, likeness and voice. Results save to my private catalog.',
        actionLabel:$('Run').textContent});
      if(!ok||!live()||$('Run').disabled||$('Run').hidden||a.id!==item()?.id||hooks.disabled())return;
      const key=JSON.stringify(body);
      if(retry?.key!==key)retry={key,token:Array.from(crypto.getRandomValues(new Uint8Array(16)),n=>n.toString(16).padStart(2,'0')).join('')};
      refresh({...body,token:retry.token});
    };
    $('Original').onchange=()=>open($('Original').value);
    $('ChoicesModels').onchange=update;
    const settings=models=>document.dispatchEvent(new CustomEvent('runway-open-quality',{detail:{id:$('Original').value,models}}));
    $('Setup').onclick=()=>settings();
    $('UseModels').onclick=()=>settings(checked().filter(k=>k!==avatar));
    const reload=()=>refresh();
    $('Reload').onclick=reload;
    document.addEventListener('runway-quality-closed',reload);
    function pause(){
      $('ModelAudio').pause();
      for(const player of Object.values(players))player.stop();
    }
    return {open,refresh:reload,update,pause,close(){
      closed=true;clearTimeout(timer);stop();$('ModelAudio').pause();
      document.removeEventListener('runway-quality-closed',reload);
    }};
  }
  window.SFRunwayCompare={mount,names,pictures,avatar,quote,stills};
})();
