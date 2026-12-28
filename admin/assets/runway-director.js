/* Rehearsals and storyboards use local scoring. Only explicit live controls change production. */
(()=>{
  'use strict';
  let open;
  function mount(host,launch){
    const d=document.createElement('dialog');
    d.id='sdDialog';d.className='rd-popup';d.setAttribute('aria-labelledby','sdTitle');
    d.innerHTML=`
      <header class="rd-popup-head">
        <div><div class="rd-kicker">Video production &nbsp; / &nbsp; DDD</div><h2 id="sdTitle">Smart Video Director</h2></div>
        <button id="sdClose" aria-label="Close director">Close ×</button>
      </header>
      <nav aria-label="Director views"><button data-page="Rehearse">Rehearse</button><button data-page="Storyboard">Storyboard</button><button data-page="Timing">Timing</button><button data-page="Films">Music videos</button><button data-page="Surprises">Surprises</button><button data-page="Review">Live review</button></nav>
      <p id="sdStatus" role="status"></p>
      <section id="sdRehearse">
        <div class="sd-note"><strong>0 credits</strong> Fictional listeners · No provider calls, live history or vouchers
          <button id="sdReset">Reset stories</button></div>
        <div class="sd-selects">
          <label>Listener<select id="sdPersona"><option value="dawn">Alex · acoustic, lyrics</option><option value="echo">Sam · electric, chorus</option><option value="tide">Jo · stories, vocals</option></select></label>
          <label>Song<select id="sdSong"></select></label>
          <label>Listening time<select id="sdTime"><option value="morning">Morning</option><option value="afternoon">Afternoon</option><option value="evening">Evening</option><option value="night">Night</option></select></label>
          <label>Video model<select id="sdModel"></select></label>
        </div>
        <div class="sd-options"><label><input type="checkbox" id="sdListener" checked> Include listener</label>
          <label><input type="checkbox" id="sdFavorite"> Favorite song</label>
          <label>Extra stills <select id="sdRetries"><option>0</option><option selected>1</option><option>2</option></select></label></div>
        <div class="sd-work">
          <div>
            <div class="sd-frame"><img id="sdImage" alt="Reference for visual review"><span id="sdCaption">Reference only</span></div>
            <div class="sd-sources"><select id="sdSource" aria-label="Review image"></select>
              <label class="sd-import">Local still<input type="file" id="sdFile" accept="image/jpeg,image/png,image/webp"></label></div>
            <small>Review a banner, a saved studio still or a file from this device. Local files stay here.</small>
            <h3>Inspect the opening still</h3>
            <small>Mark any problems to rehearse a failed check. No image is generated or analyzed here.</small>
            <div id="sdIssues" class="sd-options"></div>
            <p id="sdGrade"></p>
            <div class="sd-options"><button id="sdApprove" class="sd-primary">Approve rehearsal</button>
              <button id="sdReject">Reject</button><button id="sdRetry" hidden>Retry still</button></div>
          </div>
          <div>
            <div class="rd-kicker" id="sdChapter"></div><h3 id="sdScene"></h3>
            <p id="sdReason"></p>
            <div id="sdPartner"></div>
            <blockquote id="sdVoice"></blockquote>
            <p id="sdQuestion"></p><div id="sdChoices" class="sd-options"></div>
            <p id="sdResult" role="status"></p>
            <details><summary>Image and motion prompts</summary><h4>01 · Opening image</h4><p id="sdStill"></p><h4>02 · Animate the approved image</h4><p id="sdMotion"></p></details>
            <details open><summary>Estimated production cost</summary><div id="sdCosts" class="sd-stats"></div>
              <label>Example writing and review tokens<input id="sdTokens" type="number" min="0" max="1000000" value="0"></label>
              <small id="sdEstimate"></small></details>
          </div>
        </div>
        <div id="sdStory"></div>
      </section>
      <section id="sdStoryboard" hidden>
        <div class="sd-note"><strong>0 credits</strong> Compare fictional listeners · No renders, vouchers or history changes
          <button id="sdBoardReset">Reset decisions</button></div>
        <div class="sb-head">
          <div class="sb-range" role="group" aria-label="Simulation length">
            <button data-days="1">1 day</button><button data-days="7" aria-pressed="true">7 days</button>
            <button data-days="30">30 days</button><button data-days="90">90 days</button>
          </div>
          <span>One simulated video per day</span>
        </div>
        <div class="sd-selects sb-filters">
          <label>Opening song<select id="sdBoardSong"></select></label>
          <label>Compare<select id="sdPair"><option value="dawn,echo">Alex &amp; Sam</option>
            <option value="dawn,tide">Alex &amp; Jo</option><option value="echo,tide">Sam &amp; Jo</option></select></label>
          <label>Video model<select id="sdBoardModel"></select></label>
          <label>Listening time<select id="sdBoardTime"></select></label>
        </div>
        <details class="sb-setup"><summary>Story and cost settings</summary>
          <div class="sd-selects">
            <label>First-day occasion<select id="sdEvent"><option value="auto">Automatic</option><option value="off">No surprises</option>
              <option value="birthday">Birthday dedication</option><option value="revisit">Song rediscovery</option>
              <option value="discovery">Song discovery</option><option value="anniversary">Anniversary</option>
              <option value="album">Album completed</option><option value="return">Welcome back</option>
              <option value="milestone">Listening milestone</option><option value="release">New release</option></select></label>
            <label>Opening song<select id="sdRepeat"><option value="mixed">Days 1, 3, 7 + rotation</option>
              <option value="repeat">Repeat each day</option></select></label>
            <label>Extra stills allowed<select id="sdBoardRetries"><option>0</option><option selected>1</option><option>2</option></select></label>
            <label>Est. tokens per video<input id="sdBoardTokens" type="number" min="0" max="1000000" value="0"></label>
          </div>
          <label class="sd-options"><input id="sdBoardFilm" type="checkbox" checked> Simulate music videos in this storyboard only</label>
          <label class="sd-options"><input id="sdBoardDuo" type="checkbox" checked> Include a fictional listener in scenes</label>
          <small>Use the same songs and times for both listeners. Choices change the next scene. Changing listeners or the opening song clears decisions. Revising an earlier choice resets later decisions for that listener.</small>
        </details>
        <p id="sdBoardStatus" role="status"></p>
        <div id="sdBoardResult" hidden>
          <div class="sb-controls">
            <button id="sdPrevDay" aria-label="Previous day">‹</button>
            <div><div id="sdDate" class="rd-kicker"></div><h3 id="sdTrackLabel"></h3></div>
            <label>Day<select id="sdDay"></select></label>
            <button id="sdNextDay" aria-label="Next day">›</button>
          </div>
          <div id="sdDaystrip" aria-label="Days in this week" role="group"></div>
          <div id="sdPaths"></div>
          <div class="sb-head"><h3 id="sdForecastTitle"></h3><button id="sdNextIssue">Next repeat</button></div>
          <div id="sdForecast"></div>
          <small id="sdMethod"></small>
        </div>
      </section>
      <section id="sdTiming" hidden>
        <h3>When to start production</h3>
        <div class="sd-selects"><label>Song length in seconds<input type="number" id="sdDuration" min="1" max="86400" value="180"></label>
          <label>Example render seconds<input type="number" id="sdExample" min="0" max="900" value="0"></label></div>
        <small>Use zero for observed times. Rehearsing these values won’t change live playback.</small>
        <div id="sdWhen" class="sd-stats"></div><div id="sdBar"><span></span></div>
        <p id="sdWhy"></p><h3>Recent live productions</h3><div id="sdRuns"></div>
      </section>
      <section id="sdFilms" hidden>
        <div class="sd-note"><strong>Live settings</strong> All listeners
          <button id="sdFilmRefresh" type="button">Refresh</button></div>
        <div class="sd-film-setting">
          <div class="sd-film-heading">
            <h3 id="sdFilmTitle">Personalized music videos</h3>
            <button id="sdFilmSwitch" type="button" role="switch" aria-checked="false" aria-labelledby="sdFilmTitle"
              aria-describedby="sdFilmImpact sdFilmCost" disabled hidden><span aria-hidden="true"></span><b>Off</b></button>
          </div>
          <p id="sdFilmStatus" role="status"></p>
          <p id="sdFilmImpact">Repeat listens can unlock three scenes per song. Turning this off stops new scenes and keeps unlocked ones available.</p>
        </div>
        <h3>Listener preferences</h3>
        <p>Music videos are on by default. Listeners can opt out in Account → Video preferences. Saved choices stay in place.</p>
        <p>Reference photos are optional. Listeners can add 1–3 photos and enable their likeness to appear in scenes.</p>
        <h3>When scenes are created</h3>
        <p>Enable personal messages after songs and new footage in Cinematic or Auto. Listeners need history, personalization and story memory.</p>
        <p id="sdFilmCost">Live scenes use the message’s Runway budget. This switch and Storyboard spend no credits.</p>
      </section>
      <section id="sdSurprises" hidden>
        <div class="sd-note"><strong>Live settings</strong> Private bonus for a listening milestone
          <button id="sdGiftRefresh" type="button">Refresh</button></div>
        <p id="sdGiftStatus" role="status"></p>
        <div id="sdGiftSummary" hidden>
          <div class="sb-head"><div><div id="sdGiftState" class="rd-kicker"></div><h3 id="sdGiftName"></h3></div>
            <button id="sdGiftDisable" type="button">Deactivate</button></div>
          <div id="sdGiftStats" class="sd-stats"></div>
          <small>Reservations count against the production cap. Replacing or deactivating a bonus removes access for listeners who received it.</small>
        </div>
        <form id="sdGiftForm" hidden>
          <h3 id="sdGiftHeading">Publish a private bonus</h3>
          <p>Choose an exclusive recording or signed artwork. Uploads are free. Bonuses use the budget for the matching video. They appear only on unsponsored chapters.</p>
          <div class="sd-selects">
            <label>Bonus title<input required id="sdGiftTitle" name="title" type="text" maxlength="100" placeholder="Example – Backstage rehearsal"></label>
            <label>Occasion<select required id="sdGiftEvent" name="occasion"></select></label>
            <label>Maximum listeners<input required name="limit" type="number" min="1" max="10000" step="1" placeholder="1 – 10,000"></label>
            <label>Production cap in Runway credits<input required name="budget" type="number" min="1" max="1000000" step="1" placeholder="1 – 1,000,000"></label>
          </div>
          <label>Artist-approved file<input required name="file" type="file" accept=".mp3,.png,.jpg,.jpeg,audio/mpeg,image/png,image/jpeg"></label>
          <small>Choose one MP3 up to 20 MB or one signed JPEG or PNG up to 6 MB and 16 megapixels.</small>
          <label class="sd-options"><input required name="confirmed" type="checkbox" value="1">I have permission to share this file and authorize Stoneward to grant private access to eligible listeners.</label>
          <button id="sdGiftPublish" type="submit" class="sd-primary">Publish live bonus</button>
        </form>
      </section>
      <section id="sdReview" hidden>
        <h3>Before animating a generated still</h3>
        <p>These settings affect future live cinematic renders. Existing clips, direct banner animations and avatar videos skip this review.</p>
        <p id="sdProviders"></p><label class="sd-options"><input type="checkbox" id="sdGate"> Enable visual review before video submission</label>
        <p>Checks artist and product consistency, anatomy and framing. Listener photos need separate review consent in Account. Without it, private scenes receive technical checks only.</p>
        <label>Maximum additional stills<select id="sdLimit"><option value="0">None · Stop if rejected</option><option value="1">1 retry · up to 2 extra credits</option><option value="2">2 retries · up to 4 extra credits</option></select></label>
        <small>Each retry adds 2 Runway credits plus vision tokens. Incomplete reviews stop the video. Saving this setting doesn’t submit a job.</small>
        <button id="sdSave" class="sd-primary">Save live review settings</button>
        <h3>Recent checks</h3><div id="sdLog"></div>
      </section>`;
    host.append(d);
    const $=key=>d.querySelector('#sd'+key);
    const node=(tag,value)=>{const x=document.createElement(tag);x.textContent=value;return x;};
    const fmt=n=>Number(n).toLocaleString(undefined,{maximumFractionDigits:3});
    const clock=n=>Math.floor(n/60)+':'+String(Math.floor(n%60)).padStart(2,'0');
    const labels={artist:'Artist',anatomy:'Hands & anatomy',framing:'Framing',listener:'Listener',product:'Product'};
    const status=message=>{$('Status').textContent=message;};
    const select=(el,items,key)=>el.replaceChildren(...items.map(item=>new Option(item[key],item.id)));
    const rows=(target,list,empty)=>$(target).replaceChildren(...(list.length?list.map(text=>node('p',text)):[node('small',empty)]));
    const stats=(target,pairs)=>$(target).replaceChildren(...pairs.map(([label,value])=>{
      const cell=document.createElement('div');cell.append(node('small',label),node('strong',value));return cell;
    }));
    let data,config,session=0,sequence=0,paths={},preview,url,attempt=1,prior=[],approved=false,rejected=false;
    const path=()=>paths[$('Persona').value]??=[];
    const errors=()=>Array.from($('Issues').querySelectorAll(':checked'),n=>n.value);
    async function api(name,body){
      const res=await fetch('api/runway-'+name+'.php',{cache:'no-store',credentials:'same-origin',...(body?{
        method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':data.csrf},body:JSON.stringify(body)}:{})});
      const result=await res.json();
      if(!res.ok||!result.ok)throw Error(result.message||'Unable to load this view.');
      return result;
    }
    function page(name){
      d.querySelectorAll('nav button').forEach(b=>{
        const active=b.dataset.page===name;$(b.dataset.page).hidden=!active;b.setAttribute('aria-pressed',String(active));
      });
      status('');d.scrollTop=0;
      if(name==='Storyboard'&&data){
        if(!board){startBoard();void rehearseBoard();}else showDay(day);
        if(!bonus)void bonusRequestFor();
      }
      if(name==='Surprises')void bonusRequestFor();
      if(name==='Films')void musicFilms();
    }
    // Read this site-wide setting independently of fictional listener decisions.
    // If the director reopens during a save, wait for it before reading again.
    const filmSwitch=$('FilmSwitch'),filmStatus=$('FilmStatus'),filmRefresh=$('FilmRefresh');
    let filmSave=null;
    async function musicFilms(enabled){
      if(!d.open||!data||filmRefresh.disabled)return;
      const generation=session,saving=typeof enabled==='boolean';
      filmRefresh.disabled=filmSwitch.disabled=true;
      filmStatus.textContent=saving?'Saving live setting…':'Checking live setting…';
      if(!saving)filmSwitch.hidden=true;
      try{
        if(filmSave)await filmSave.catch(()=>{});
        if(generation!==session||!d.open)return;
        const request=api('music-films',saving?{action:'save',enabled}:{action:'status'});
        if(saving)filmSave=request;
        const result=await request;
        if(generation!==session||!d.open)return;
        if(typeof result.enabled!=='boolean'||(saving&&result.enabled!==enabled))throw Error();
        filmSwitch.setAttribute('aria-checked',String(result.enabled));
        filmSwitch.querySelector('b').textContent=result.enabled?'On':'Off';
        filmSwitch.hidden=filmSwitch.disabled=false;
        filmStatus.textContent=saving?'Saved. Music videos are '+(result.enabled?'on.':'off.'):'';
      }catch{
        if(generation!==session||!d.open)return;
        filmSwitch.hidden=true;
        filmStatus.textContent='Couldn’t confirm the live setting. Refresh to check again.';
      }finally{
        if(saving)filmSave=null;
        if(generation===session)filmRefresh.disabled=false;
      }
    }
    filmRefresh.onclick=()=>musicFilms();
    filmSwitch.onclick=()=>{
      const enable=filmSwitch.getAttribute('aria-checked')!=='true';
      if(enable&&!confirm('Turn on personalized music videos for eligible listeners? New scenes can spend Runway credits within your live budget.'))return;
      void musicFilms(enable);
    };
    // A storyboard is reconstructed from a selected pair and explicit choices.
    // No live listener identifier, photo, job, campaign ID or provider key is submitted.
    let board,days=7,day=1,decisions=[],boardSequence=0;
    const profiles={dawn:'Acoustic · Lyrics',echo:'Electric · Chorus',tide:'Stories · Vocals'};
    const part=(parent,tag,value,style)=>{
      const x=node(tag,value);if(style)x.className=style;parent.append(x);return x;
    };
    let bonus=null,bonusLoading=false,bonusRequest=0;
    function renderBonus(){
      const reward=bonus.reward;
      $('GiftForm').hidden=false;$('GiftSummary').hidden=!reward;
      const current=$('GiftEvent').value;
      $('GiftEvent').replaceChildren(...Object.entries(bonus.occasions).map(([id,label])=>new Option(label,id)));
      if(Object.hasOwn(bonus.occasions,current))$('GiftEvent').value=current;
      $('GiftHeading').textContent=reward?.enabled?'Replace the live bonus':'Publish a private bonus';
      $('GiftPublish').textContent=reward?.enabled?'Replace live bonus':'Publish live bonus';
      if(!reward)return;
      $('GiftDisable').hidden=!reward.enabled;
      $('GiftName').textContent=reward.title;
      $('GiftState').textContent=[reward.enabled?'Active':'Inactive',reward.kind==='audio'?'Exclusive MP3':'Signed artwork',
        bonus.occasions[reward.occasion]].join(' · ');
      stats('GiftStats',[['Listeners issued',fmt(reward.issued)+' / '+fmt(reward.limit)],['Production cap',fmt(reward.budget)],
        ['Spent or reserved',fmt(reward.spent)],['Credits left',fmt(Math.max(0,reward.budget-reward.spent))]]);
    }
    function forecastBonus(path,item){
      const reward=bonus?.reward;
      if(!reward?.enabled||!item.moment)return '';
      const match=x=>x.moment&&(reward.occasion==='any'||x.moment===bonus.occasions[reward.occasion]);
      if(!match(item))return '';
      if(item.partner)return 'Reserved for unsponsored moments';
      if(reward.issued>=reward.limit)return 'Listener limit reached';
      const left=reward.budget-reward.spent;
      if(path.days.some(x=>x.day<item.day&&match(x)&&!x.partner&&x.cost<=left))return 'Already projected for this listener';
      if(item.cost>left)return 'Above the remaining production cap';
      if(path.exceeds&&item.day>=path.exceeds)return 'Above remaining Runway budget';
      return 'Projected bonus · '+reward.title;
    }
    async function bonusRequestFor(action=''){
      if(bonusLoading||!d.open||!data)return;
      const ticket=++bonusRequest;
      const form=$('GiftForm');
      const label=$('GiftStatus');
      let body;
      if(action){
        if(!bonus)return;
        body=action==='publish'?new FormData(form):new FormData();
        if(action==='publish'){
          const file=body.get('file');
          const max=/\.mp3$/i.test(file.name)?20:/\.(?:jpe?g|png)$/i.test(file.name)?6:0;
          if(!max||!file.size||file.size>max*1024*1024){
            label.textContent='Choose an MP3 up to 20 MB or a JPEG or PNG up to 6 MB.';
            label.scrollIntoView({block:'nearest'});return;
          }
        }
        const verb=action==='publish'?'Replacing':'Deactivating';
        if(bonus.reward?.enabled&&!confirm(verb+' this bonus withdraws access for existing recipients. Continue?'))return;
        body.set('action',action);
      }
      bonusLoading=true;
      label.textContent=action?'Saving live settings…':'Checking current bonus…';
      form.inert=true;
      $('GiftRefresh').disabled=$('GiftDisable').disabled=$('GiftPublish').disabled=true;
      try{
        const response=await fetch('api/runway-surprises.php',{cache:'no-store',credentials:'same-origin',
          ...(body?{method:'POST',headers:{'X-CSRF-Token':bonus.csrf},body}:{})});
        const result=await response.json().catch(()=>null);
        if(!response.ok||!result?.ok)throw Error(result?.message||'Unable to check the bonus. Refresh to verify the current setting.');
        if(!d.open||ticket!==bonusRequest)return;
        bonus=result;
        if(action)form.reset();
        renderBonus();
        label.textContent=action==='publish'?'Live bonus published.':action==='disable'?'Bonus deactivated.':bonus.reward?'':'No active bonus.';
        if(board&&!$('Storyboard').hidden)showDay(day);
      }catch(e){
        if(ticket!==bonusRequest)return;
        label.textContent=e.message;
      }finally{
        if(ticket===bonusRequest){
          bonusLoading=false;form.inert=false;
          $('GiftRefresh').disabled=$('GiftDisable').disabled=$('GiftPublish').disabled=false;
          if(action&&!$('Surprises').hidden)label.scrollIntoView({block:'nearest'});
        }
      }
    }
    $('GiftRefresh').onclick=()=>bonusRequestFor();
    $('GiftDisable').onclick=()=>bonusRequestFor('disable');
    $('GiftForm').onsubmit=e=>{e.preventDefault();void bonusRequestFor('publish');};
    function startBoard(){
      ++boardSequence;board=null;decisions=[];day=1;days=7;
      $('BoardResult').hidden=true;$('BoardStatus').textContent='';
      select($('BoardSong'),data.songs,'title');$('BoardSong').value=$('Song').value;
      select($('BoardModel'),data.models,'title');$('BoardModel').value=$('Model').value;
      $('BoardTime').replaceChildren(...Array.from($('Time').options,x=>new Option(x.text,x.value)));
      $('BoardTime').value=$('Time').value;
      $('BoardDuo').checked=$('Listener').checked;$('BoardFilm').checked=true;
      $('BoardRetries').value=$('Retries').value;$('BoardTokens').value=$('Tokens').value;
      $('Pair').value='dawn,echo';$('Event').value='auto';$('Repeat').value='mixed';
    }
    async function rehearseBoard(){
      if(!data||!d.open)return;
      const ticket=++boardSequence;
      $('Storyboard').querySelectorAll('[data-days]').forEach(btn=>btn.setAttribute('aria-pressed',String(+btn.dataset.days===days)));
      $('BoardStatus').textContent='Planning '+days+(days===1?' day…':' days…');
      $('BoardResult').setAttribute('aria-busy','true');
      $('BoardResult').inert=true;
      const request={mode:'storyboard',days,pair:$('Pair').value.split(','),track:$('BoardSong').value,daypart:$('BoardTime').value,
        model:$('BoardModel').value,event:$('Event').value,film:$('BoardFilm').checked,repeat:$('Repeat').value==='repeat',listener:$('BoardDuo').checked,
        tokens:Number($('BoardTokens').value),retries:Number($('BoardRetries').value),choices:decisions.filter(c=>c.day<=days)};
      try{
        const result=await api('director',request);
        if(ticket!==boardSequence||!d.open)return;
        board=result.board;
        $('BoardStatus').textContent='';
        $('Day').replaceChildren(...board.paths[0].days.map(x=>new Option(String(x.day),x.day)));
        $('BoardResult').hidden=false;
        showDay(day);
      }catch(e){
        if(ticket!==boardSequence)return;
        board=null;$('BoardResult').hidden=true;
        $('BoardStatus').textContent=e.message;
        const again=part($('BoardStatus'),'button','Try again');
        again.onclick=rehearseBoard;
      }finally{
        if(ticket===boardSequence){$('BoardResult').removeAttribute('aria-busy');$('BoardResult').inert=false;}
      }
    }
    function decide(persona,choice){
      // A change in one storyline must never drop a decision in the other.
      decisions=decisions.filter(c=>c.persona!==persona||c.day<day);
      if(choice)decisions.push({persona,day,choice});
      void rehearseBoard();
    }
    function storyboardCard(path,item){
      const card=part($('Paths'),'article','','sb-card');
      card.dataset.persona=path.key;
      const title=part(card,'div','','sb-person');
      part(title,'strong',path.name);
      part(title,'span',profiles[path.key]);
      const arc=item.arc;
      part(card,'div',[arc.name,arc.step+' / '+arc.total].join(' · '),'rd-kicker');
      part(card,'h3',item.place);
      part(card,'small',[item.set.visits>1?'Visit '+item.set.visits:'First visit',item.motif,item.set.light].filter(Boolean).join(' · '));
      part(card,'p',arc.goal);
      if(arc.callback)part(card,'small',arc.callback);
      if(item.moment)part(card,'p',item.moment,'sb-event');
      const gift=forecastBonus(path,item);
      if(gift)part(card,'small',gift,'sb-bonus');
      if(item.film){
        const film=part(card,'div','','sb-film'),beat=item.film;
        const strip=part(film,'div','','sb-strip');
        for(let i=1;i<=beat.total;i++)part(strip,'span','',i<=beat.number?'on':'');
        part(film,'small','Music video · '+beat.number+' of '+beat.total+' · '+clock(beat.seconds));
        part(film,'strong',beat.title);
        part(film,'p',beat.detail+' · '+beat.basis);
        part(film,'small',beat.action);
        if(beat.number===beat.total)part(film,'small','Final scene of this sequence');
      }
      if(item.partner){
        const o=item.partner;
        const ad=part(card,'div','','sb-partner');
        if(o.photo){const image=new Image();image.alt=o.product;image.src='../'+o.photo;ad.append(image);}
        const body=part(ad,'div','');
        part(body,'strong',o.brand+' · '+o.product);
        part(body,'small',[o.beat,o.reward?'Voucher · '+o.reward:'Story appearance'].filter(Boolean).join(' · '));
      }
      part(card,'blockquote','“'+item.voice+'”');
      part(card,'p',item.question);
      const actions=part(card,'div','','sd-options');
      actions.setAttribute('role','group');actions.setAttribute('aria-label',path.name+'’s choice');
      item.choices.forEach(c=>{
        const b=part(actions,'button',c.label);
        b.dataset.answer=c.id;b.setAttribute('aria-pressed',String(item.choice===c.id));
        b.onclick=()=>decide(path.key,c.id);
      });
      const result=part(card,'small',(item.manual?'Your decision':'Suggested decision')+' · '+item.choices.find(c=>c.id===item.choice).label);
      if(item.manual)part(result,'button','Restore suggestion','sb-undo').onclick=()=>decide(path.key,null);
      if(item.flags.length)part(card,'small',item.flags.join(' · '),'sb-alert');
      const next=path.days[item.day];
      if(next){
        const go=part(card,'button','Day '+next.day+' · '+next.place+' →','sb-forward');
        go.onclick=()=>{
          showDay(next.day);
          const updated=$('Paths').querySelector('[data-persona="'+path.key+'"]');
          updated.tabIndex=-1;updated.focus({preventScroll:true});updated.scrollIntoView({block:'start'});
        };
      }
      const details=part(card,'details','');
      part(details,'summary','Direction, prompts and cost');
      const notes=[['Continuity',[item.set.detail,item.motif].filter(Boolean).join(' · ')],
        ['Listener memory',item.relationship.join(' · ')],['Collection',item.collectible],
        ['Campaign goal',item.partner?.objective],['Partner fit',item.partner?.why.join(' · ')],['Image prompt',item.image],['Motion prompt',item.motion],
        ['Estimated Runway credits',path.stills+' still + '+path.picture+' video + '+item.speech+' voice = '+item.cost]];
      for(const [heading,text] of notes)if(text){part(details,'h4',heading);part(details,'p',text);}
    }
    function storyboardForecast(path){
      const row=part($('Forecast'),'div','','sb-totals');
      part(row,'strong',path.name);
      for(const [label,value] of [['Runway estimate',fmt(path.total)],['With retries','≤ '+fmt(path.max)],
          ['Token estimate',fmt(path.tokens)],['Placements',path.shows],['Vouchers',path.gifts],['Repeat days',path.repeats]]){
        const cell=part(row,'div','');part(cell,'small',label);part(cell,'strong',value);
      }
      const note=part(row,'small',fmt(path.charge)+' campaign credits · '+path.films+' complete music video'+(path.films===1?'':'s'));
      if(path.exceeds)part(note,'span',' · Above remaining budget from day '+path.exceeds,'sb-alert');
    }
    function showDay(value){
      if(!board)return;
      day=Math.min(Math.max(value,1),board.days);
      $('Day').value=String(day);
      $('Date').textContent='Day '+day+' of '+board.days;
      $('TrackLabel').textContent=board.paths[0].days[day-1].song;
      $('PrevDay').disabled=day===1;$('NextDay').disabled=day===board.days;
      const first=Math.floor((day-1)/7)*7;
      $('Daystrip').replaceChildren();
      $('Daystrip').hidden=board.days===1;
      for(let i=first;i<Math.min(first+7,board.days);i++){
        const pair=board.paths.map(p=>p.days[i]);
        const b=part($('Daystrip'),'button',String(i+1));
        b.dataset.day=i+1;b.setAttribute('aria-pressed',String(day===i+1));
        const labels=[];
        if(pair.some(x=>x.manual))labels.push('Edited');
        if(pair.some(x=>x.flags.length))labels.push('Repeat');
        if(pair.some(x=>x.partner))labels.push('Brand');
        if(pair.some(x=>x.film))labels.push('Film');
        b.title='Day '+(i+1)+' · '+pair[0].song+(labels.length?' · '+labels.join(' · '):'');
        b.setAttribute('aria-label',b.title);
        part(b,'small',labels[0]||'Scene');
        b.onclick=()=>showDay(i+1);
      }
      $('Paths').replaceChildren();$('Forecast').replaceChildren();
      for(const path of board.paths){
        storyboardCard(path,path.days[day-1]);
        storyboardForecast(path);
      }
      $('ForecastTitle').textContent=board.days+'-day forecast';
      $('Method').textContent=(data.active.includes(board.model)?'':'This model is not active. ')+'Each path starts with the same '+fmt(board.limit)+' remaining Runway credits. Forecasts assume a fresh cinematic clip daily, including a still and voice. Music scenes reuse those clips. Campaign credits include estimated tokens. Local dialogue may differ from live takes.';
      $('NextIssue').disabled=!board.paths.some(p=>p.repeats);
    }
    $('PrevDay').onclick=()=>showDay(day-1);
    $('NextDay').onclick=()=>showDay(day+1);
    $('Day').onchange=()=>showDay(+$('Day').value);
    $('NextIssue').onclick=()=>{
      for(let i=day;i<day+board.days;i++){
        if(!board.paths.some(p=>p.days[i%board.days].flags.length))continue;
        showDay(1+i%board.days);
        $('Paths').querySelector('.sb-alert')?.scrollIntoView({block:'center'});
        break;
      }
    };
    $('BoardReset').onclick=()=>{decisions=[];day=1;void rehearseBoard();};
    $('Storyboard').querySelectorAll('[data-days]').forEach(b=>b.onclick=()=>{
      days=Number(b.dataset.days);day=Math.min(day,days);void rehearseBoard();
    });
    for(const k of ['BoardSong','Pair','BoardModel','BoardTime','BoardDuo','BoardFilm','Event','Repeat','BoardRetries','BoardTokens']){
      $(k).onchange=()=>{
        if(k==='Pair'||k==='BoardSong'){decisions=[];day=1;}
        void rehearseBoard();
      };
    }
    function clearFile(){
      if(url)URL.revokeObjectURL(url);
      url=null;$('File').value='';
    }
    function source(){
      clearFile();
      $('Image').src=$('Source').value;
      $('Caption').textContent=$('Source').value.includes('quality-image')?'Saved studio still':'Banner reference';
    }
    function review(result){
      config=result;
      $('Gate').checked=config.frameCheck.enabled;$('Limit').value=String(config.frameCheck.retries);
      $('Providers').textContent=config.providers.length?'Review providers · '+config.providers.join(', '):'Set up OpenAI or Anthropic in AI Providers to enable checks.';
      rows('Log',config.reviews.map(r=>[r.ref,new Date(r.created*1000).toLocaleString(),r.provider,'Attempt '+r.attempt,r.result,...r.issues].join(' · ')),'No live stills have been checked yet.');
    }
    function grading(){
      const g=preview.grade;
      $('Approve').disabled=approved||rejected||g.result!=='approved';
      $('Reject').disabled=approved||rejected;
      $('Retry').disabled=false;
      $('Retry').hidden=!(rejected||g.result==='retry')||attempt>Number($('Retries').value)||approved;
      $('Grade').textContent='Still '+attempt+' · '+(approved?'Approved for this rehearsal':rejected?'Rejected by director':
        g.result==='approved'?'Ready for your decision':(g.result==='retry'?'Revise':'Stop')+' · '+g.issues.map(k=>labels[k]).join(', '));
      $('Choices').querySelectorAll('button').forEach(b=>b.disabled=!approved||path().length>=24);
    }
    function choice(id,label){
      const btn=node('button',label);btn.dataset.choice=id;
      btn.onclick=()=>{
        if(!approved||path().length>=24)return;
        path().push({...step(),choice:id});
        $('Result').textContent=(id==='open'?'Mock gift opened. ':'')+label+' · '+(path().length===24?'Reset to replay.':'Next scene ready.');
        $('Song').value=preview.next;
        $('Favorite').checked=false;
        duration();resetShot();void draw();
      };
      return btn;
    }
    function paint(p){
      preview=p;
      $('Scene').textContent=p.ending.title;
      $('Chapter').textContent='Chapter '+p.notes.chapter+' · '+p.light;
      $('Reason').textContent=[p.notes.creative_goal,'Recurring detail · '+p.notes.recurring_detail,
        p.notes.previous_decision?'Last choice · '+p.notes.previous_decision:'',p.why.join(' / ')].filter(Boolean).join('  ·  ');
      $('Voice').textContent='“'+p.voice+'”';
      $('Still').textContent=p.image;$('Motion').textContent=p.motion;
      $('Partner').replaceChildren();
      if(p.partner){
        const o=p.partner;
        const img=new Image();img.src='../'+o.photo;img.alt=o.product;
        const info=document.createElement('div');info.append(node('b',o.brand+' · '+o.product),node('p',o.reward),
          node('small',[o.mission,...o.decision.why,fmt(o.available)+' credits available'].filter(Boolean).join(' · ')));
        $('Partner').append(img,info);
      }else $('Partner').append(node('small','No eligible offer. The listener gets a music scene.'));
      $('Question').textContent=p.ending.question;
      $('Choices').replaceChildren(...p.ending.choices.map(c=>choice(c.id,c.label)),choice('song','Play song'));
      const q=p.quote;
      stats('Costs',[['Stills',q.image],['Video',q.video],['Voice',q.voice],['Tokens',fmt(q.tokens)]]);
      $('Estimate').textContent=fmt(q.image+q.video+q.voice+q.tokens)+' campaign credits for this take · '+q.maximum+' maximum Runway credits including retries. '+
        (data.active.includes($('Model').value)?'':'This model is not active. ')+(['auto','cinematic'].includes(data.mode)?'':'Live routing is set to avatars.');
      const f=p.forecast;
      stats('When',[['Start',clock(f.start)],['Minimum listen',clock(f.minimum)],['Render',f.estimate?f.estimate+'s':'Learning'],['Buffer left',f.slack===null?'—':Math.round(f.slack)+'s']]);
      $('Bar').firstChild.style.width=100*f.start/f.duration+'%';
      $('Why').textContent=$('Model').selectedOptions[0].text+' · '+(f.adaptive?($('Example').value>0?'Example time':'80th percentile of '+f.count+' recent renders')+
        ' plus a 20s margin. '+(f.slack<0?'Likely late. The queue continues and a play option appears when ready.':'The player still verifies listening time.'):
        'Halfway start until three live renders are available. Tracks under one minute always use halfway.');
      $('Story').replaceChildren(node('h3','Story so far'),...p.timeline.map((item,i)=>node('p',[i+1,item.name,item.place,item.brand,item.choice].filter(Boolean).join(' · '))));
      if(!p.timeline.length)$('Story').append(node('small','Approve the rehearsal and choose an ending to carry a chapter forward.'));
      const checked=errors();
      $('Issues').replaceChildren(...p.axes.map(key=>{
        const label=document.createElement('label'),input=document.createElement('input');
        input.type='checkbox';input.value=key;input.checked=checked.includes(key);label.append(input,' '+labels[key]);return label;
      }));
      grading();
    }
    function step(){return {track:$('Song').value,daypart:$('Time').value,favorite:$('Favorite').checked};}
    function duration(){$('Duration').value=data.songs.find(s=>s.id===$('Song').value)?.duration||180;}
    function resetShot(){
      approved=false;rejected=false;attempt=1;prior=[];$('Issues').replaceChildren();
    }
    async function draw(){
      if(!data||!d.open)return;
      const ticket=++sequence;
      $('Approve').disabled=$('Reject').disabled=$('Retry').disabled=true;
      $('Choices').querySelectorAll('button').forEach(b=>b.disabled=true);
      try{
        const body={...step(),history:path(),persona:$('Persona').value,model:$('Model').value,
          duration:Number($('Duration').value),example:Number($('Example').value),listener:$('Listener').checked,
          issues:errors(),priorIssues:prior,attempt,retries:Number($('Retries').value),tokens:Number($('Tokens').value)};
        const r=await api('director',body);
        if(ticket===sequence&&d.open){paint(r.preview);status('');}
      }catch(e){if(ticket===sequence)status(e.message);}
    }
    function invalidate(){approved=rejected=false;void draw();}
    $('Issues').onchange=invalidate;
    $('Retry').onclick=()=>{attempt++;prior=errors();$('Issues').replaceChildren();invalidate();};
    $('Reject').onclick=()=>{rejected=true;grading();};
    $('Approve').onclick=()=>{approved=true;grading();$('Question').scrollIntoView({block:'nearest'});};
    $('Source').onchange=()=>{source();invalidate();};
    $('File').onchange=()=>{
      const f=$('File').files[0];if(!f)return;
      if(!['image/jpeg','image/webp','image/png'].includes(f.type)||f.size>10000000){status('Choose a JPEG, PNG or WebP up to 10 MB.');return;}
      clearFile();url=URL.createObjectURL(f);$('Image').src=url;$('Caption').textContent='Local still';invalidate();
    };
    $('Image').onerror=()=>{if(d.open)$('Caption').textContent='Image unavailable · choose another still';};
    for(const k of ['Song','Persona','Time','Model','Listener','Favorite','Retries']){
      $(k).onchange=()=>{if(k==='Song')duration();$('Result').textContent='';resetShot();void draw();};
    }
    for(const k of ['Duration','Example','Tokens'])$(k).onchange=()=>{void draw();};
    $('Reset').onclick=()=>{paths={};$('Result').textContent='';resetShot();void draw();};
    $('Save').onclick=async()=>{
      const generation=session;
      $('Save').disabled=true;
      try{
        const r=await api('frame-check',{enabled:$('Gate').checked,retries:Number($('Limit').value)});
        if(generation===session){review(r);status('Live review settings saved.');}
      }catch(e){if(generation===session)status(e.message);}
      finally{$('Save').disabled=false;}
    };
    $('Close').onclick=()=>d.close();
    d.onclose=()=>{
      filmRefresh.disabled=false;filmSwitch.hidden=filmSwitch.disabled=true;filmStatus.textContent='';
      ++bonusRequest;bonus=null;bonusLoading=false;
      $('GiftForm').reset();$('GiftForm').hidden=$('GiftSummary').hidden=true;
      ++sequence;++session;++boardSequence;board=null;decisions=[];clearFile();paths={};data=preview=config=null;$('Image').removeAttribute('src');};
    d.querySelectorAll('nav button').forEach(b=>b.onclick=()=>page(b.dataset.page));
    open=async song=>{
      if(d.open)return;
      d.showModal();const generation=++session;
      const filmsTab=d.querySelector('[data-page="Films"]');
      filmsTab.disabled=true;
      page('Rehearse');status('Loading rehearsal…');
      d.querySelectorAll('section').forEach(s=>s.hidden=true);
      try{
        const [options,settings]=await Promise.all([api('director'),api('frame-check')]);
        if(generation!==session||!d.open)return;
        data=options;filmsTab.disabled=false;select($('Song'),data.songs,'title');
        if(song&&data.songs.some(item=>item.id===song))$('Song').value=song;
        select($('Model'),data.models,'title');$('Model').value=data.model;
        $('Source').replaceChildren(...data.images.map(i=>new Option(i.name,i.url)));
        $('Result').textContent='';$('Tokens').value='0';$('Example').value='0';
        source();resetShot();duration();review(settings);page('Rehearse');
        const records=data.timings;
        rows('Runs',records.slice(0,16).map(t=>[
          t.ref,t.model,t.estimate?'Expected '+t.estimate+'s':'Learning',t.seconds+'s actual',
          t.onTime===null?'Song end unconfirmed':t.onTime?'On time':'Late',
          'Longest step · '+t.bottleneck+' '+fmt(t.elapsed[t.bottleneck])+'s'
        ].join('  /  ')),'No completed live runs yet. Try an example render time above.');
        await draw();
      }catch(e){if(generation===session)status(e.message);}
    };
    launch.onclick=()=>open();
  }
  window.SFVideoDirector={mount,open:song=>open?.(song)};
})();
