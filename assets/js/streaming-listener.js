/* Streaming tabs and private listener panels. No photos, voucher codes or inbox contents in browser storage. */
(() => {
  'use strict';

  // Decode with the browser's camera orientation and send only pixels from a bounded canvas.
  async function portrait(file){
    if(!file.size||file.size>25*1024*1024||!/^(image\/(jpeg|png|webp|heic|heif|avif))$/i.test(file.type))
      throw new Error('Choose a photo under 25 MB. JPEG and PNG work across devices.');
    const url=URL.createObjectURL(file);
    try{
      const image=new Image();
      image.src=url;
      try{await image.decode();}catch{throw new Error('Could not read that photo. Try a JPEG or PNG.');}
      const scale=Math.min(1,1024/Math.max(image.naturalWidth,image.naturalHeight));
      const canvas=document.createElement('canvas');
      canvas.width=Math.round(image.naturalWidth*scale);
      canvas.height=Math.round(image.naturalHeight*scale);
      if(Math.min(canvas.width,canvas.height)<128)throw new Error('Choose a larger portrait with both sides at least 128 pixels.');
      const ctx=canvas.getContext('2d');
      ctx.fillStyle='#fff';ctx.fillRect(0,0,canvas.width,canvas.height);
      ctx.drawImage(image,0,0,canvas.width,canvas.height);
      for(const quality of [.91,.78]){
        const blob=await new Promise(done=>canvas.toBlob(done,'image/jpeg',quality));
        if(blob&&blob.size<=1400000)return blob;
      }
      throw new Error('Could not prepare this image. Try a smaller photo.');
    }finally{URL.revokeObjectURL(url);}
  }

  function create({owner,csrf,byId,icon,esc,json,notify,openSheet,sheet,content,changed,sendStage,preferencesChanged,player,audio,time,art,mountVideos,showStage}){
    const photoAPI='api/streaming-likeness.php',inboxAPI='api/streaming-vouchers.php';
    const tabs=document.createElement('div'),panels={};
    tabs.className='listener-tabs';tabs.setAttribute('role','tablist');tabs.setAttribute('aria-label','Listener');
    function tab(id,glyph,label,controls=id+'-panel'){
      const button=document.createElement('button');
      button.type='button';button.id=id+'-tab';button.dataset.tab=id;
      button.setAttribute('role','tab');button.setAttribute('aria-controls',controls);
      button.innerHTML=icon(glyph)+'<span>'+label+'</span>';
      button.onclick=()=>change(id);
      if(id!=='library'){
        const node=panels[id]=document.createElement('section');
        node.id=controls;node.hidden=true;node.tabIndex=0;
        node.setAttribute('role','tabpanel');node.setAttribute('aria-labelledby',button.id);
      }
      return button;
    }
    const libraryTab=tab('library','list','<span class="tab-prefix">Streaming </span>Library');
    libraryTab.setAttribute('aria-label','Streaming library');
    const inboxTab=tab('inbox','inbox','Inbox','voucher-inbox');
    const ticketsTab=tab('tickets','ticket','Tickets'),merchTab=tab('merch','bag','Merch');
    const videosTab=tab('videos','videos','My Videos');
    const badge=document.createElement('span');
    badge.className='listener-count';badge.hidden=true;inboxTab.append(badge);
    const panel=panels.inbox,videos=panels.videos;
    videos.innerHTML=`
      <div class="section-title"><h2>My Videos</h2>
        <div class="video-tools">
          <button type="button" class="collection-settings" data-action="experience" title="Video preferences" aria-label="Video preferences">${icon('settings')}<span>Video preferences</span></button>
          <button type="button" class="videos-refresh">Refresh</button>
        </div>
      </div>
      <div class="saved-heading"><h3>Saved videos</h3><button type="button" class="browse-stage">${icon('openStage')}Open stage</button></div>
      <div class="saved-videos"></div><section class="my-collection"></section>`;
    const grid=videos.querySelector('.saved-videos');
    videos.querySelector('.videos-refresh').onclick=loadVideos;
    videos.querySelector('.browse-stage').onclick=showStage;
    // Merch and ticketing are optional. Keep the music library usable without them.
    const shop=window.SFStreamingShop?.create?.({panels,json,esc,icon});
    let uid=null,revision=0,ticket=0,selected='library',items=null,problem='',film=false;
    const inboxOpen=()=>!!uid&&owner()===uid&&selected==='inbox';
    const videosOpen=()=>!!uid&&owner()===uid&&film&&selected==='videos';
    function loadVideos(){
      if(!videosOpen())return;
      mountVideos(grid);
      void refreshCollection();
    }
    function reset(){
      mountVideos(null);clearCollection();shop?.reset();++revision;++ticket;
      uid=null;items=null;problem='';selected='library';film=false;
      panel.replaceChildren();badge.hidden=true;badge.textContent='';
      inboxTab.removeAttribute('aria-label');
      if(document.querySelector('#notice .open-inbox'))notify('');
      tabs.remove();tabs.replaceChildren();
      for(const key of ['inbox','videos','tickets','merch'])panels[key].remove();
      delete panels.library;
    }
    function select(id,focus=false){
      if(selected==='videos'&&id!=='videos'){
        mountVideos(null);
        clearCollection();
      }
      selected=id;
      for(const button of tabs.children){
        const on=button.dataset.tab===id;
        button.tabIndex=on?0:-1;button.setAttribute('aria-selected',String(on));
        panels[button.dataset.tab].hidden=!on;
        if(on&&focus)button.focus({preventScroll:true});
      }
    }
    function change(id){
      if(uid!==owner()||!tabs.querySelector('[data-tab="'+id+'"]'))return;
      select(id,true);
      if(id==='inbox')void refresh();
      if(id==='videos')loadVideos();
      if(id==='tickets'||id==='merch')void shop?.show(id);
    }
    function setFilms(enabled){
      if(!uid||uid!==owner()||enabled===film)return;
      film=enabled;
      if(film){
        tabs.append(videosTab);(shop?panels.merch:panels.inbox).after(videos);
        select(selected);
      }else{
        if(selected==='videos')select('library',!sheet.open);
        videosTab.remove();videos.remove();
      }
    }
    tabs.onkeydown=e=>{
      if(!['ArrowRight','ArrowLeft','Home','End'].includes(e.key))return;
      e.preventDefault();
      const order=Array.from(tabs.children,b=>b.dataset.tab);
      const index=order.indexOf(selected)+(e.key==='ArrowRight'?1:-1);
      change(e.key==='Home'?order[0]:e.key==='End'?order.at(-1):order[(index+order.length)%order.length]);
    };

    function mount(){
      const first=owner()!==uid;
      if(first){
        reset();uid=owner();
        tabs.append(libraryTab);
        if(uid)tabs.append(inboxTab);
        if(shop)tabs.append(ticketsTab,merchTab);
      }
      // Keep the hero and the persistent audio element outside all tab panels.
      let libraryPanel=content.querySelector(':scope > .pad');
      if(!libraryPanel){
        libraryPanel=document.createElement('div');
        for(const el of [...content.childNodes])if(el.id!=='hero')libraryPanel.append(el);
        content.append(libraryPanel);
      }
      panels.library=libraryPanel;
      libraryPanel.id='library-panel';libraryPanel.tabIndex=0;
      libraryPanel.setAttribute('role','tabpanel');libraryPanel.setAttribute('aria-labelledby',libraryTab.id);
      libraryPanel.before(tabs);
      for(const b of Array.from(tabs.children).slice(1))content.append(panels[b.dataset.tab]);
      select(selected);
      if(first&&uid){draw();void refresh();}
    }
    const library=()=>select('library');
    const date=(value,utc=false)=>{
      const d=new Date(utc?value+'T00:00:00Z':value);
      return Number.isFinite(d.getTime())?d.toLocaleDateString(undefined,{
        month:'short',day:'numeric',year:'numeric',...(utc?{timeZone:'UTC'}:{})
      }):'';
    };
    const imageURL=src=>typeof src==='string'&&/^api\/partner-(?:image|logo)\.php\?id=[A-Za-z0-9_-]+$/.test(src)?src:'';
    const productShots=item=>Array.isArray(item.photos)?item.photos.filter(imageURL).slice(0,3):[];
    const mark=item=>imageURL(item.logo)?`<img class="voucher-brand-logo" loading="lazy" alt="" src="${esc(item.logo)}">`:'';
    const status=item=>item.status==='available'?(item.unread?'New':'Available'):item.status==='redeemed'?'Redeemed':'Expired';
    const when=item=>item.redeemedAt?'Redeemed '+date(item.redeemedAt):
      item.expires?(item.status==='available'?'Valid through ':'Expired ')+date(item.expires,true)+' UTC':'No expiration';
    function card(item){
      const shot=productShots(item)[0];
      return `<button type="button" class="voucher-card" data-voucher="${esc(item.id)}">
        <span class="voucher-photo">${shot?`<img loading="lazy" alt="${esc(item.product)}" src="${esc(shot)}">`:icon('ticket')}</span>
        <span class="voucher-info">
          <span class="voucher-brand">${mark(item)}${esc(item.brand)}</span>
          <strong>${esc(item.reward)}</strong>
          ${item.product?`<span>${esc(item.product)}</span>`:''}
          <span class="voucher-date">${esc(when(item))}</span>
        </span>
        <span class="voucher-end"><span class="voucher-state ${item.unread?'new':''}">${status(item)}</span>${icon('right')}</span>
      </button>`;
    }
    function draw(){
      const count=items?.filter(t=>t.unread).length||0;
      badge.hidden=!count;badge.textContent=count?String(count):'';
      inboxTab.setAttribute('aria-label',count?'Inbox, '+count+' unread':'Inbox');
      const focus=panel.contains(document.activeElement)?document.activeElement:null;
      const group=(list,title)=>list.length?`<h3>${title} · ${list.length}</h3><div class="voucher-grid">${list.map(card).join('')}</div>`:'';
      panel.innerHTML=`
        <div class="section-title"><h2>Digital vouchers</h2><button class="inbox-refresh" type="button">Refresh</button></div>
        <div role="status">${problem?esc(problem):!items?'Checking your inbox…':''}</div>
        ${items?.length?group(items.filter(t=>t.status==='available'),'Ready to use')+
          group(items.filter(t=>t.status!=='available'),'Past vouchers'):
          items&&!problem?`<div class="inbox-empty">${icon('ticket')}<strong>No vouchers yet</strong>
            <p>When a partner gives you a reward in a video, your voucher will appear here.</p>
            <button class="outline" type="button">Back to music</button></div>`:''}
      `;
      panel.querySelector('.inbox-refresh').onclick=()=>refresh();
      const back=panel.querySelector('.inbox-empty button');
      if(back)back.onclick=()=>change('library');
      for(const button of panel.querySelectorAll('[data-voucher]')){
        button.onclick=()=>details(items.find(t=>t.id===button.dataset.voucher));
        if(focus?.dataset.voucher===button.dataset.voucher)button.focus({preventScroll:true});
      }
      if(focus?.classList.contains('inbox-refresh'))panel.querySelector('.inbox-refresh').focus({preventScroll:true});
    }
    async function refresh(read='',delivery=''){
      if(!uid||owner()!==uid)return;
      if(videosOpen()&&!read&&!delivery)loadVideos();
      const task=++ticket;
      panel.setAttribute('aria-busy','true');
      try{
        const r=read?await json(inboxAPI,{action:'read',owner:uid,id:read}):await json(inboxAPI+'?owner='+uid);
        if(task!==ticket||owner()!==uid)return;
        if(r.owner!==uid||!Array.isArray(r.vouchers))throw new Error('Reopen your inbox.');
        const isNew=delivery&&!items?.some(v=>v.id===delivery)&&r.vouchers.some(v=>v.id===delivery&&v.unread);
        const updated=problem||JSON.stringify(items)!==JSON.stringify(r.vouchers);
        items=r.vouchers;problem='';
        if(updated)draw();
        if(isNew){
          notify('New voucher in your inbox');
          if(!inboxOpen()){
            const button=document.createElement('button');
            button.className='open-inbox';button.textContent='View';
            button.onclick=()=>{
              change('inbox');tabs.scrollIntoView({block:'start'});notify('');
            };
            document.querySelector('#notice').append(button);
          }
        }
      }catch(error){
        if(task!==ticket||owner()!==uid)return;
        if([401,403,409].includes(error.status)){
          setFilms(false);clearCollection();items=null;
          if(sheet.dataset.kind==='voucher')sheet.close();
        }
        problem='Could not refresh your vouchers. Try again.';draw();
      }finally{if(task===ticket)panel.removeAttribute('aria-busy');}
    }
    window.addEventListener('sf-voucher-delivered',event=>{
      const d=event.detail;
      if(d?.owner===uid&&d.voucher?.id)void refresh('',d.voucher.id);
    });

    function details(item){
      if(!item||!uid||owner()!==uid)return;
      let link='';
      try{
        const url=new URL(item.url);
        if(url.protocol==='https:'&&!url.username&&!url.password)link=url.href;
      }catch{/* In-person rewards can be redeemed without a link. */}
      const song=byId.get(item.track);
      const shots=productShots(item);
      const active=item.status==='available';
      openSheet('voucher','Your voucher',`
        <div class="voucher-detail">
          <div class="voucher-brand">${mark(item)}${esc(item.brand)}</div>
          <strong>${esc(item.reward)}</strong>
          ${shots.length?`<div class="voucher-photos">${shots.map(src=>`<img src="${esc(src)}" alt="${esc(item.product)}">`).join('')}</div>`:''}
          ${item.product?`<h3>${esc(item.product)}</h3>`:''}
          ${item.description?`<p>${esc(item.description)}</p>`:''}
          <div class="voucher-meta">${esc(when(item))}</div>
          ${active?`<div class="voucher-stub">
            <small>Voucher code</small><code>${esc(item.code)}</code>
            <button type="button" class="outline">Copy code</button>
            <span role="status"></span>
          </div>
          <h3>How to redeem</h3>
          <p>${esc(item.instructions||'Show this code to '+item.brand+' when you redeem your reward.')}</p>
          ${link?`<a href="${esc(link)}" target="_blank" rel="noopener noreferrer">Visit ${esc(item.brand)} ${icon('right')}</a>`:''}`:''}
          <p class="note">Received ${esc(date(item.issuedAt))}${song?' · '+esc(song.title):''}</p>
        </div>
      `);
      const copy=sheet.querySelector('.voucher-stub button');
      if(copy)copy.onclick=async()=>{
        const node=sheet.querySelector('.voucher-stub [role="status"]');
        try{await navigator.clipboard.writeText(item.code);node.textContent='Code copied.';}
        catch{
          if(!node.isConnected)return;
          const range=document.createRange(),selection=window.getSelection();
          range.selectNodeContents(sheet.querySelector('code'));selection.removeAllRanges();selection.addRange(range);
          node.textContent='Select Copy to copy this code.';
        }
      };
      if(item.unread)void refresh(item.id);
    }

    // A collection is fetched only when My Videos is open. The server checks
    // owner, privacy, the original completed listen and current media access.
    let collection=null,collectionTicket=0,collectError='',stopViewer=null;
    const ink=['#cf9767','#9fc7af','#a6bad2','#e2b76d','#cf8f94'];
    const collectionTitle=item=>item.moment||item.name;
    function dismissViewer(){
      stopViewer?.();stopViewer=null;
      if(sheet.open&&['film','keepsake'].includes(sheet.dataset.kind))sheet.close();
    }
    function clearCollection(){
      ++collectionTicket;collection=null;collectError='';
      dismissViewer();videos.querySelector('.my-collection')?.replaceChildren();
    }
    function filmCard(item){
      const song=byId.get(item.track);
      if(!song||song.teaser||!item.scenes?.length)return '';
      return `<button type="button" class="listener-film" data-film="${esc(item.track)}">
        ${art(song)}<span><small>${item.complete?'Complete film':esc(item.count)+' of '+esc(item.total)+' scenes'}</small>
        <strong>${esc(song.title)}</strong>
        <span class="film-marks">${Array.from({length:item.total},(_,i)=>'<i'+(i<item.count?' class="filled"':'')+'></i>').join('')}</span>
        <span class="film-action">${icon('play')}${item.complete?'Watch film':'Watch preview'}</span></span>
      </button>`;
    }
    function filmHint({film,filmsEnabled,filmAvailable},hasFilms){
      if(film===false)return 'Music films are off in your Video preferences.';
      if(filmsEnabled===false)return hasFilms?'New scenes are paused. You can still watch your films.':'New music films are paused across the site.';
      if(hasFilms)return 'Watch with the original recording. Replaying a film uses no render credits.';
      if(filmAvailable===false)return 'Check your story memory, listening and video preferences to unlock scenes.';
      return 'Your first scene will appear here after an eligible listen. Return to the same song to build its film.';
    }
    function earnedBonus(item){
      const bonus=item?.bonus;
      return bonus&&['audio','art'].includes(bonus.kind)&&/^[a-f0-9]{32}$/.test(item.id)&&
        bonus.url==='api/runway-media.php?bonus=1&id='+item.id?bonus:null;
    }
    function keepsakeCard(item){
      const bonus=earnedBonus(item);
      const song=byId.get(item.track);
      return `<button class="keepsake-card" type="button" data-keepsake="${esc(item.id)}" style="--tint:${ink[item.palette]}">
        <span class="print-frame ${esc(item.type)}">${art(song)}
          <span class="print-number">№ ${esc(String(item.chapter).padStart(2,'0'))}</span>
          <b>${esc(item.place)}</b></span>
        <span class="print-title">${esc(collectionTitle(item))}</span>
        <span class="print-song">${esc(item.title)}</span>
        ${bonus?`<span class="earned-bonus">${bonus.kind==='audio'?icon('songs')+'Exclusive audio':icon('portrait')+'Signed artwork'}</span>`:''}
      </button>`;
    }
    function drawCollection(){
      const host=videos.querySelector('.my-collection');
      if(!host)return;
      const focused=document.activeElement?.dataset||{};
      if(!collection){
        host.innerHTML=`<p class="collection-note" role="status">${esc(collectError||'Checking your collection…')}</p>`;
        return;
      }
      const {films,keepsakes}=collection;
      const cards=films.map(filmCard).join('');
      host.innerHTML=`
        <h3>Music films</h3>
        ${cards?`<div class="listener-films">${cards}</div>`:''}
        <p class="collection-note">${filmHint(collection,!!cards)}</p>
        <h3>Story keepsakes${keepsakes.length?' · '+keepsakes.length:''}</h3>
        ${keepsakes.length?`<div class="keepsake-grid">${keepsakes.map(keepsakeCard).join('')}</div>`:
          '<p class="collection-note">Watch a new personal chapter to collect your first illustrated print.</p>'}
        <p class="collection-note" role="status">${esc(collectError)}</p>`;
      for(const button of host.querySelectorAll('[data-keepsake]')){
        button.onclick=()=>openKeepsake(keepsakes.find(k=>k.id===button.dataset.keepsake));
        if(focused.keepsake===button.dataset.keepsake)button.focus({preventScroll:true});
      }
      for(const button of host.querySelectorAll('[data-film]')){
        button.onclick=()=>openFilm(films.find(f=>f.track===button.dataset.film));
        if(focused.film===button.dataset.film)button.focus({preventScroll:true});
      }
    }
    async function refreshCollection(remove=''){
      if(!videosOpen())return false;
      const task=++collectionTicket,account=uid;
      try{
        const result=await sendStage({owner:account,action:'collection',...(remove?{remove,confirmed:true}:{})});
        if(owner()!==uid||account!==uid||task!==collectionTicket)return false;
        if(result.owner!==uid||!Array.isArray(result.keepsakes)||!Array.isArray(result.films))throw Error();
        if(result.film===false){setFilms(false);return false;}
        const {films,keepsakes,film,filmsEnabled,filmAvailable}=result;
        const active=sheet.querySelector('[data-print-id],[data-film-id]')?.dataset;
        if(active?.printId){
          const item=keepsakes.find(k=>k.id===active.printId);
          if(!item||active.reward!==JSON.stringify(earnedBonus(item)))dismissViewer();
        }
        if(active?.filmId&&!films.some(f=>f.track===active.filmId&&f.scenes.map(s=>s.id).join('.')===active.clips))dismissViewer();
        collectError='';collection={films,keepsakes,film,filmsEnabled,filmAvailable};drawCollection();
        return true;
      }catch{
        if(task===collectionTicket){
          clearCollection();collectError='Collection unavailable. Refresh My Videos to try again.';drawCollection();
        }
        return false;
      }
    }
    function watchViewer(close){
      stopViewer=close;
      const observer=new MutationObserver(()=>{
        if(!sheet.open||!['film','keepsake'].includes(sheet.dataset.kind)){
          observer.disconnect();
          if(stopViewer===close){stopViewer=null;close();}
        }
      });
      observer.observe(sheet,{attributes:true,attributeFilter:['open','data-kind']});
      return ()=>observer.disconnect();
    }

    // A downloadable illustrated print is composed locally. A scene photograph
    // uses one frame from this private video. Other editions use album artwork.
    function openKeepsake(item){
      if(!item||!videosOpen())return;
      const bonus=earnedBonus(item);
      openSheet('keepsake',collectionTitle(item),`
        <div class="keepsake-detail" data-print-id="${esc(item.id)}">
          <canvas width="1080" height="840" role="img" aria-label="${esc(item.name+' · '+item.place+' · '+item.title)}"></canvas>
          <p>${esc(item.name)} · Chapter ${esc(item.chapter)} · ${esc(date(item.received))}</p>
          <p class="note">${item.type==='ticket'?'Collectible artwork only. Cannot be used for admission.':'Only you can see this print in your collection.'}</p>
          ${bonus?`<section class="bonus-detail">
            <small>${bonus.kind==='audio'?'Exclusive recording':'Signed artwork'}</small>
            <strong>${esc(bonus.title)}</strong>
            ${bonus.kind==='audio'?`<button type="button" class="outline play-bonus">${icon('play')}Play recording</button>
              <audio hidden controls preload="none" aria-label="${esc(bonus.title)}"></audio>`:
              `<img alt="${esc(bonus.title)}" src="${esc(bonus.url)}">
              <a href="${esc(bonus.url)}" download>Save artwork</a>`}
            <p class="note">Removing this print also removes access to this bonus.</p>
          </section>`:''}
          <p role="status">Preparing your print…</p>
          <div><button type="button" class="outline remove-print">${icon('trash')}Remove</button>
          <a class="save-print" hidden download="Stonefellow-Chapter-${esc(item.chapter)}.png">Save print</a></div>
        </div>`);
      const container=sheet.querySelector('.keepsake-detail'),canvas=container.querySelector('canvas');
      const download=container.querySelector('.save-print'),remove=container.querySelector('.remove-print');
      container.dataset.reward=JSON.stringify(bonus);
      const recording=container.querySelector('audio'),controller=new AbortController();
      if(recording){
        const playBonus=container.querySelector('.play-bonus');
        const stop=()=>recording.pause();
        const signal=controller.signal;
        playBonus.onclick=()=>{
          if(!videosOpen()||!sheet.open||signal.aborted)return;
          player.pause();
          recording.src=bonus.url;recording.hidden=false;playBonus.hidden=true;
          recording.play().catch(()=>{}); // Native controls remain available to retry.
        };
        recording.addEventListener('play',()=>{
          if(!videosOpen()||!sheet.open||signal.aborted){stop();return;}
          player.pause();
        },{signal});
        recording.addEventListener('error',()=>{
          recording.hidden=true;playBonus.hidden=false;playBonus.textContent='Retry recording';
        },{signal});
        for(const type of ['play','emptied','loadstart'])audio.addEventListener(type,stop,{signal});
      }
      const msg=container.querySelector('[role=status]'),ctx=canvas.getContext('2d');
      const source=item.type==='print'?document.createElement('video'):new Image();
      let url='',finished=false;
      const dispose=watchViewer(()=>{
        dispose();finished=true;clearTimeout(timeout);controller.abort();
        if(recording){recording.pause();recording.removeAttribute('src');recording.load();}
        source.removeAttribute('src');
        if(source.tagName==='VIDEO'){source.pause();source.load();}
        if(url)URL.revokeObjectURL(url);
      });
      remove.onclick=async()=>{
        const prompt=bonus?'Remove this print and lose access to its bonus?':'Remove this print?';
        if(!confirm(prompt+' Your saved video and vouchers will stay available.'))return;
        remove.disabled=true;
        if(await refreshCollection(item.id))notify('Print removed');
        else if(remove.isConnected){remove.disabled=false;msg.textContent='Refresh My Videos to confirm this change.';}
      };
      function paint(image){
        if(finished||!container.isConnected)return;
        finished=true;clearTimeout(timeout);
        const paper='#f2ebd8',dark='#1a1a1b',color=ink[item.palette];
        ctx.fillStyle=paper;ctx.fillRect(0,0,1080,840);
        function label(text,size,x,y,width,serif=false){
          ctx.font=(serif?'normal ':'600 ')+size+'px '+(serif?'Georgia,serif':'system-ui,sans-serif');
          ctx.fillText(text,x,y,width);
        }
        ctx.fillStyle=dark;
        label('STONEFELLOW',40,48,69,690,true);
        label('CHAPTER '+String(item.chapter).padStart(2,'0'),24,795,67,240);
        ctx.fillRect(48,100,984,495);
        ctx.save();
        const {type}=item;
        if(type==='pick'){
          ctx.beginPath();ctx.moveTo(540,566);
          ctx.bezierCurveTo(435,555,178,150,540,130);
          ctx.bezierCurveTo(902,150,645,555,540,566);
          ctx.clip();
        }else if(type==='ticket'){
          ctx.fillStyle=color;ctx.fillRect(866,100,166,495);
          ctx.save();ctx.translate(925,519);ctx.rotate(-Math.PI/2);ctx.fillStyle=dark;
          label('SOUVENIR   /   '+item.chapter,42,0,40,375);ctx.restore();
          ctx.beginPath();ctx.rect(48,100,818,495);ctx.clip();
        }else{ctx.beginPath();ctx.rect(48,100,984,495);ctx.clip();}
        ctx.fillStyle=color;ctx.fillRect(48,100,984,495);
        if(image){
          const width=source.videoWidth||source.naturalWidth,height=source.videoHeight||source.naturalHeight;
          const limit=type==='pick'?430:type==='ticket'?818:984,scale=Math.max(limit/width,495/height);
          ctx.drawImage(source,(type==='ticket'?457:540)-width*scale/2,348-height*scale/2,width*scale,height*scale);
        }else{
          ctx.strokeStyle=dark;ctx.globalAlpha=.34;ctx.lineWidth=4;
          for(let i=1;i<26;i++){ctx.beginPath();ctx.arc(540,348,i*23,0,Math.PI*2);ctx.stroke();}
        }
        ctx.restore();ctx.fillStyle=dark;
        label(item.place,68,48,680,972,true);label(item.title,34,48,733,972);
        ctx.fillRect(48,758,984,2);
        label(item.moment||item.motif,25,48,803,675);label(date(item.received),23,795,804,240);
        if(type==='print'&&!image){msg.textContent='Could not load this scene. Reopen the print to try again.';return;}
        canvas.toBlob(blob=>{
          if(!container.isConnected||!sheet.open)return;
          if(!blob){msg.textContent='Unable to prepare the download.';return;}
          url=URL.createObjectURL(blob);download.href=url;download.hidden=false;msg.textContent='';
        });
      }
      const timeout=setTimeout(()=>paint(false),8000);
      source.onerror=()=>paint(false);
      if(item.type==='print'){
        source.muted=true;source.playsInline=true;source.preload='auto';
        source.onloadeddata=()=>paint(true);
        source.src='api/runway-media.php?library=1&id='+item.id+'#t=0.15';
      }else{
        const cover=byId.get(item.track)?.artwork;
        source.onload=()=>paint(true);
        let local;try{if(cover)local=new URL(cover,document.baseURI);}catch{/* Missing album artwork. */}
        if(local&&local.origin===location.origin){source.crossOrigin='anonymous';source.src=local.href;}
        else paint(false);
      }
    }

    // Only the existing authorized player provides sound. A scene is a silent
    // visual loop aligned to a section of the song, never a new media purchase.
    function openFilm(item){
      if(!videosOpen()||!item?.scenes?.length)return;
      const song=byId.get(item.track);
      if(!song||song.teaser||!item.scenes.every(scene=>
        /^[a-f0-9]{32}$/.test(scene.id)&&scene.video==='api/runway-media.php?library=1&id='+scene.id))return;
      const motion=matchMedia('(prefers-reduced-motion:reduce)');
      let animate=!motion.matches,index=-1,done=false,blocked=false,loading=false;
      const limit=item.complete?1:(item.until??item.count/item.total);
      openSheet('film',song.title,`
        <div class="film-view" data-film-id="${esc(item.track)}" data-clips="${esc(item.scenes.map(s=>s.id).join('.'))}">
          <div class="film-screen">
            <video muted playsinline loop disablepictureinpicture preload="auto" aria-hidden="true"></video>
            <p class="film-cue" aria-live="polite"></p>
          </div>
          <div class="film-controls">
            <button class="film-pause" type="button" aria-label="Pause">${icon('pause')}</button>
            <input type="range" aria-label="Film position" min="0" max="1000" value="0">
            <span class="film-elapsed"></span>
            <button type="button" class="film-motion"></button>
          </div>
          <div class="film-chapters">${item.scenes.map((scene,i)=>`
            <button type="button" data-scene="${i}"><small>Scene ${i+1}</small><span>${esc(scene.title)}</span></button>`).join('')}</div>
          <p class="note film-tip"></p>
          <p role="status"></p>
        </div>`);
      const box=sheet.querySelector('.film-view'),video=box.querySelector('video');
      const cue=box.querySelector('.film-cue'),hint=box.querySelector('.film-tip');
      const position=box.querySelector('input'),toggle=box.querySelector('.film-pause'),status=box.querySelector('[role=status]');
      const elapsed=box.querySelector('.film-elapsed'),movement=box.querySelector('.film-motion');
      const chapters=box.querySelectorAll('[data-scene]');
      const controller=new AbortController(),signal=controller.signal;
      const duration=()=>player.state().duration||song.duration||1;
      const dispose=watchViewer(()=>{
        dispose();controller.abort();video.pause();video.removeAttribute('src');video.load();
      });
      function sync(){
        if(signal.aborted||done||!sheet.open)return;
        if(!videosOpen()||player.state().track?.id!==item.track||audio.ended){
          dismissViewer();return;
        }
        const length=duration(),t=player.state().position;
        if(!item.complete&&t>=length*limit){
          done=true;video.pause();dismissViewer();notify('Preview finished. The song keeps playing.');return;
        }
        // Media decoders round seeks to a sample. Resolve the clicked chapter
        // even when the paused position rounds a fraction below its boundary.
        let next=0;
        item.scenes.forEach((s,i)=>{if(s.at*length<=t+.005)next=i;});
        const scene=item.scenes[next];
        if(index!==next){
          index=next;blocked=false;loading=true;video.pause();video.src=scene.video;
          video.load();cue.textContent=scene.detail||scene.title;
          chapters.forEach((el,k)=>el.setAttribute('aria-current',String(k===index)));
        }
        const playing=player.state().playing;
        if(!playing||!animate||blocked)video.pause();
        if(!blocked&&!loading&&animate&&video.duration>0&&Number.isFinite(video.duration)){
          const end=item.scenes[index+1]?.at??limit;
          const section=Math.max(.2,length*(end-scene.at));
          // Fit the nearest whole number of cycles and resync after a seek or stall.
          const rate=Math.max(.75,Math.min(1.25,Math.round(section/video.duration)*video.duration/section));
          video.playbackRate=Math.min(3,Math.max(.25,audio.playbackRate*rate));
          const offset=Math.max(0,t-scene.at*length)*rate%video.duration;
          if(!video.seeking&&Math.abs(video.currentTime-offset)>.8)video.currentTime=offset;
          if(playing&&video.paused)video.play().catch(error=>{
            if(!signal.aborted&&error.name!=='AbortError'&&index===next&&animate){blocked=true;sync();}
          });
        }
        const label=playing?'Pause':'Play';
        if(toggle.getAttribute('aria-label')!==label){
          toggle.innerHTML=icon(playing?'pause':'play');toggle.setAttribute('aria-label',label);
        }
        movement.textContent=blocked?'Retry video':animate?'Still frames':'Animate';
        status.textContent=blocked?'Video unavailable. Audio continues.':loading?'Loading scene…':'';
        elapsed.textContent=time(t)+' / '+time(length*limit);
        position.value=String(Math.round(1000*t/(length*limit)));
        position.setAttribute('aria-valuetext',elapsed.textContent);
      }
      hint.textContent=item.complete?'Close to keep listening.':'Preview · '+item.count+' of '+item.total+' scenes. The song continues after the preview.';
      position.oninput=()=>{player.seek(Number(position.value)/1000*duration()*limit);sync();};
      for(const chapter of chapters)chapter.onclick=()=>{
        player.seek(item.scenes[Number(chapter.dataset.scene)].at*duration());sync();
      };
      toggle.onclick=()=>{player.toggle();sync();};
      movement.onclick=()=>{
        if(blocked){index=-1;animate=true;}
        else animate=!animate;
        sync();
      };
      video.addEventListener('loadeddata',()=>{loading=false;sync();},{signal});
      video.addEventListener('error',()=>{blocked=true;loading=false;sync();},{signal});
      motion.addEventListener('change',()=>{animate=!motion.matches;sync();},{signal});
      if(!player.startFilm(song.id)){dismissViewer();notify('This film is unavailable.');return;}
      for(const type of ['playing','pause','seeked','timeupdate','ended','loadedmetadata','emptied','ratechange','error'])
        audio.addEventListener(type,sync,{signal});
      sync();
    }

    function experience(){
      if(!uid||uid!==owner())return;
      openSheet('experience','Video preferences',`
        <div class="story-settings">
          <div class="story-fields"></div>
          <p role="status">Loading your preferences…</p>
          <p role="alert"></p>
          <div class="story-footer">
            <button type="button" data-action="account">${icon('left')}Back to account</button>
            <button type="button" class="story-retry" hidden>Try again</button>
          </div>
        </div>`);
      const box=sheet.querySelector('.story-settings'),fields=box.querySelector('.story-fields');
      const status=box.querySelector('[role="status"]'),error=box.querySelector('[role="alert"]');
      const retry=box.querySelector('.story-retry');
      const account=uid,current=revision;
      const connected=()=>box.isConnected&&sheet.open&&revision===current&&owner()===account;
      let busy=false;
      function drawSettings(profile){
        const {enabled,allowed,review,frequency,length,chapters}=profile;
        const recent=enabled&&allowed?profile.recent||[]:[];
        const learned=enabled&&allowed?[...(profile.relationship||[]),...(profile.profile||[])]:[];
        const [month,day]=(profile.birthday||'').split('-');
        fields.innerHTML=`
          <h3>After a song</h3>
          <div class="session-selects">
            <label>Play videos<select name="frequency">
              <option value="auto">Automatic</option><option value="often">More often</option>
              <option value="less">Less often</option><option value="off">Never</option>
            </select></label>
            <label>Length<select name="length">
              <option value="auto">Automatic</option><option value="short">Shorter</option>
              <option value="long">Longer</option>
            </select></label>
          </div>
          ${allowed?'':'<p class="note">Videos need listening history and personalization turned on.</p>'}
          <label class="story-setting"><input type="checkbox" name="enabled" ${enabled?'checked':''} ${allowed?'':'disabled'}>
            <span><strong>Remember my story</strong>Use my listening and choices to continue my storyline across videos. Turning this off clears the story memory.</span></label>
          <label class="story-setting"><input type="checkbox" name="film" aria-labelledby="film-label" aria-describedby="film-info film-availability" ${profile.film?'checked':''} ${allowed?'':'disabled'}>
            <span><strong id="film-label">Make my music films</strong>
              <span id="film-info">On by default. Photos are optional. To appear in your films, add 1–3 photos and enable your likeness in Account.</span>
              <span id="film-availability" aria-live="polite"></span></span></label>
          <label class="story-setting"><input type="checkbox" name="surprises" ${profile.surprises?'checked':''}>
            <span><strong>Include surprise moments</strong>Celebrate listening milestones and special occasions in my story.</span></label>
          <div class="birthday-fields">
            <p class="note">Birthday · optional</p>
            <div class="session-selects">
              <label>Month<select name="month"><option value="">Choose</option>
                ${Array.from({length:12},(_,m)=>`<option value="${String(m+1).padStart(2,'0')}">${esc(new Date(2020,m,1).toLocaleDateString(undefined,{month:'long'}))}</option>`).join('')}</select></label>
              <label>Day<select name="day"><option value="">Choose</option></select></label>
            </div>
          </div>
          <label class="story-setting"><input type="checkbox" name="review" ${review?'checked':''} ${allowed?'':'disabled'}>
            <span><strong>Allow visual quality checks</strong>I allow Stonefellow to send my reference photos and generated stills with my likeness to OpenAI or Anthropic to check the scene before animation. This is optional.</span></label>
          <button type="button" class="accent story-save">Save preferences</button>
          ${allowed&&enabled?`<section class="story-history">
            <div class="story-heading"><h3>My story</h3><small>${esc(chapters)} chapter${chapters===1?'':'s'}</small></div>
            ${learned.length?`<ul>${learned.map(signal=>`<li>${esc(signal)}</li>`).join('')}</ul>`:''}
            ${recent.length?`<ol>${recent.map(entry=>`<li><strong>${esc(entry.title)}</strong>
              ${entry.brand?`<span>${esc(entry.brand)}</span>`:''}
              ${entry.choice?`<span>You chose “${esc(entry.choice)}”</span>`:''}</li>`).join('')}</ol>`:
              '<p class="note">Your recent video chapters will appear here.</p>'}
            <button type="button" class="outline story-reset">Reset story memory</button>
            <p class="note">Reset clears keepsakes and music film progress. Listening history, saved videos and vouchers stay available.</p>
          </section>`:'<p class="note">Story memory is off.</p>'}`;
        const control=name=>fields.querySelector('[name="'+name+'"]');
        control('frequency').value=frequency;
        control('length').value=length;
        function updateControls(){
          const canSave=allowed&&control('enabled').checked;
          control('surprises').disabled=!canSave;
          fields.querySelector('#film-availability').textContent=
            !allowed?'Listening history and personalization are required.':
            !control('film').checked?'Your films stay hidden while this is off.':
            !profile.filmsEnabled?'New scenes are paused across the site. You can still save your preference.':
            !canSave?'Turn on Remember my story to unlock scenes.':
            control('frequency').value==='off'?'Allow videos after songs to unlock scenes.':
            'Eligible listens can add scenes to your private films in My Videos.';
          fields.querySelector('.birthday-fields').hidden=!canSave||!control('surprises').checked;
        }
        for(const key of ['enabled','surprises','film','frequency'])control(key).onchange=updateControls;
        updateControls();
        const monthInput=control('month'),dayInput=control('day');
        monthInput.onchange=()=>{
          const chosen=dayInput.value;
          const days=monthInput.value?new Date(2020,Number(monthInput.value),0).getDate():0;
          dayInput.length=1;
          for(let i=1;i<=days;i++)dayInput.add(new Option(i,String(i).padStart(2,'0')));
          dayInput.disabled=!days;
          dayInput.value=Number(chosen)<=days?chosen:'';
        };
        monthInput.value=month||'';monthInput.onchange();dayInput.value=day||'';
        const save=fields.querySelector('.story-save');
        save.after(status,error);
        save.onclick=()=>{
          if(enabled&&allowed&&!control('enabled').checked&&!confirm('Turn off story memory and clear your chapters, keepsakes and film progress?'))return;
          const remember=allowed&&control('enabled').checked;
          const surprises=remember&&control('surprises').checked;
          if(surprises&&monthInput.value&&!dayInput.value){error.textContent='Choose the day or clear the month.';return;}
          const birthday=surprises&&monthInput.value?monthInput.value+'-'+dayInput.value:'';
          update({preferences:{
            enabled:remember,...(allowed?{film:control('film').checked}:{}),surprises,birthday,review:allowed&&control('review').checked,
            frequency:control('frequency').value,length:control('length').value
          }});
        };
        const reset=fields.querySelector('.story-reset');
        if(reset)reset.onclick=()=>{
          if(confirm('Clear your story, keepsakes and music film progress? Saved videos and vouchers stay available. This cannot be undone.'))update({reset:true});
        };
      }
      async function update(options={}){
        if(!connected()||busy)return;
        busy=true;fields.inert=true;retry.hidden=true;error.textContent='';
        const write=options.reset||options.preferences;
        status.textContent=write?'Saving…':'Loading your preferences…';
        try{
          const result=await sendStage({owner:account,action:'experience',...options});
          if(!result.experience)throw new Error('Unable to load video preferences.');
          if(current===revision&&owner()===account)setFilms(result.experience.film===true);
          if(write&&current===revision&&owner()===account){
            preferencesChanged(result.experience);
            if(options.reset||!result.experience.enabled)clearCollection();
            if(videosOpen())loadVideos();
          }
          if(!connected())return;
          drawSettings(result.experience);
          status.textContent=options.reset?'Your next video starts a new story.':write?'Preferences saved.':'';
        }catch(e){
          if(!connected())return;
          status.textContent='';error.textContent=e.message;
          retry.hidden=!!write;
        }finally{busy=false;fields.inert=false;}
      }
      retry.onclick=()=>update();
      void update();
    }

    function photos(){
      if(!uid||owner()!==uid)return;
      openSheet('likeness','Likeness photos',`
        <div class="photo-settings">
          <p>Add a clear photo of yourself to appear in personal videos. One is enough. Two more angles can help keep your likeness consistent.</p>
          <div class="photo-fields"></div>
          <p role="status">Loading your photos…</p>
          <p role="alert"></p>
          <button type="button" data-action="account">${icon('left')}Back to account</button>
        </div>`);
      const box=sheet.querySelector('.photo-settings'),fields=box.querySelector('.photo-fields');
      const status=box.querySelector('[role="status"]'),error=box.querySelector('[role="alert"]');
      const account=uid,current=revision;
      const connected=()=>box.isConnected&&sheet.open&&current===revision&&owner()===account;
      let profile,busy=false;
      function show(){
        const {enabled,allowed,count,slots}=profile;
        const pictures=[1,2,3].map(n=>{
          const photo=slots.find(s=>s.slot===n);
          const label=photo?'Replace photo '+n:'Add photo '+n;
          return `<div class="likeness-slot">
            <button class="likeness-upload" aria-label="${label}" data-slot="${n}" ${allowed?'':'disabled'}>
              ${photo?`<img src="${esc(photo.url)}" alt="Your photo ${n}">`:icon('plus')}
              <span>${photo?'Replace':'Photo '+n}</span>
            </button>
            ${photo?`<button type="button" class="likeness-delete" data-remove="${n}" aria-label="Delete photo ${n}">${icon('trash')}Delete</button>`:''}
          </div>`;
        }).join('');
        fields.innerHTML=`
          <div class="photo-count"><small>${count} of 3 photos</small><span>${enabled?'Enabled':'Off'}</span></div>
          <input type="file" accept="image/jpeg,image/png,image/webp,image/heic,image/heif,image/avif" hidden>
          <div class="likeness-slots">${pictures}</div>
          ${!allowed?'<p class="note">Turn on listening history and personalization to add photos or use them in videos.</p>':
            enabled?`<p class="note">Runway may use these photos for new private videos, including partner offers.</p>
              <button class="outline photo-permission" type="button">Turn off likeness</button>`:
            `<label class="photo-permission-text"><input type="checkbox" ${count?'':'disabled'}>
              <span>I confirm these are photos of me and allow Stonefellow to send them to Runway for my private videos, including partner offers.</span></label>
              <button type="button" class="accent photo-permission" disabled>Enable likeness</button>`}
          <p class="note">Changing photos or turning off likeness hides earlier videos made with them. Turning it off keeps the photos until you delete them.</p>`;
        const file=fields.querySelector('[type=file]');
        for(const upload of fields.querySelectorAll('[data-slot]'))upload.onclick=()=>{
          file.value='';file.onchange=()=>{
            if(file.files?.length)void update('upload',upload.dataset.slot,file.files[0]);
          };
          file.click();
        };
        for(const remove of fields.querySelectorAll('[data-remove]'))remove.onclick=()=>{
          if(confirm('Delete photo '+remove.dataset.remove+'? Videos made with this set of photos will be hidden.'))
            void update('delete',remove.dataset.remove);
        };
        const toggle=fields.querySelector('.photo-permission'),consent=fields.querySelector('[type=checkbox]');
        if(consent)consent.onchange=()=>{toggle.disabled=!consent.checked;};
        if(toggle)toggle.onclick=()=>{
          if(enabled||consent?.checked)void update('settings');
        };
      }
      async function update(action,slot,file){
        if(!connected()||busy)return;
        busy=true;error.textContent='';
        fields.inert=true;
        status.textContent=action==='upload'?'Preparing photo…':action?'Saving…':'Loading your photos…';
        try{
          let result;
          if(!action)result=await json(photoAPI+'?owner='+account);
          else{
            const body=new FormData();
            body.set('owner',account);body.set('action',action);body.set('revision',profile.revision);
            if(slot)body.set('slot',slot);
            if(file)body.set('file',await portrait(file),'portrait.jpg');
            if(!connected())return;
            if(action==='settings'){
              body.set('enabled',profile.enabled?'0':'1');
              if(!profile.enabled)body.set('consent','1');
            }
            status.textContent=file?'Uploading photo…':'Saving…';
            const response=await fetch(photoAPI,{method:'POST',credentials:'same-origin',cache:'no-store',
              headers:{'X-CSRF-Token':csrf()},body});
            try{result=await response.json();}catch{/* The host may reject oversized uploads before PHP. */}
            if(!response.ok||!result?.ok)throw new Error(result?.message||
                (response.status===413?'The server upload limit is too small for this photo. Try a smaller image.':'Unable to save your changes.'));
            if(current===revision&&owner()===account&&result.owner===account){changed();clearCollection();if(videosOpen())loadVideos();}
          }
          if(!connected()||result.owner!==account)return;
          profile=result.profile;show();
          status.textContent=!action?'':file?'Photo saved.':action==='delete'?'Photo deleted.':
            profile.enabled?'Your likeness is enabled.':'Your likeness is off.';
        }catch(e){
          if(connected()){error.textContent=e.message;status.textContent='';}
        }finally{fields.inert=false;busy=false;}
      }
      void update();
    }
    return {mount,library,reset,photos,experience,refresh,details,setFilms,videosOpen,otherTabOpen:()=>selected!=='library',clearCollection,refreshCollection};
  }
  window.SFStreamingListener={create};
})();
