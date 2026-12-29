(() => {
  'use strict';
  const $=s=>document.querySelector(s);
  const data=JSON.parse($('#library').textContent);
  const audio=$('#persistentAudio'), sheet=$('#sheet'), content=$('#content'), search=$('#find');
  // An interrupted installation must never select a different audio source.
  if(!window.StonefellowStreamingPlayer?.create || !window.StonefellowPlaybackLifecycle?.create ||
      !window.SFVP3Music?.create || !window.SFVP3Music?.supports){
    content.innerHTML='<div class="pad" role="alert"><p>The music player could not load.</p><button class="accent" type="button">Reload player</button></div>';
    content.querySelector('button').onclick=()=>location.reload();
    $('#player').hidden=true;
    return;
  }
  const rehearsal=data.stageTest?window.SFStageTest.create(data.stageTest,audio):null;
  const esc=value=>String(value??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const icons={
    portrait:'M3 8V4a1 1 0 0 1 1-1h4m8 0h4a1 1 0 0 1 1 1v4m0 8v4a1 1 0 0 1-1 1h-4M8 21H4a1 1 0 0 1-1-1v-4M15 9a3 3 0 1 1-6 0 3 3 0 1 1 6 0M6.5 18c1.5-5 9.5-5 11 0',
    inbox:'M2 13 6 4h12l4 9v6a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1v-6h6l1.5 3h5l1.5-3h6',
    bag:'M4 7h16l1 14H3L4 7Zm4 2V6a4 4 0 1 1 8 0v3',
    videos:'M3 5h18v14H3zM10 9l5 3-5 3z',
    launch:'M14 4h6v6m0-6L9 15M10 5H4v15h15v-6',
    ticket:'M3 5h18v5a2 2 0 0 0 0 4v5H3v-5a2 2 0 0 0 0-4V5ZM15 5v2m0 4v2m0 4v2',
    sessions:'M3 7h18v14H3zM3 7V3h18v4M8 3l-2 4M14 3l-2 4M20 3l-2 4M10 11l5 3-5 3z',
    radio:'M14.5 12a2.5 2.5 0 1 1-5 0 2.5 2.5 0 1 1 5 0M7.4 7.4a6.5 6.5 0 0 0 0 9.2M16.6 7.4a6.5 6.5 0 0 1 0 9.2M4.5 4.5a10.6 10.6 0 0 0 0 15M19.5 4.5a10.6 10.6 0 0 1 0 15',
    lyrics:'M9 5a3 3 0 1 1 6 0v6a3 3 0 1 1-6 0V5ZM5 10v1a7 7 0 1 0 14 0v-1M12 18v4m-4 0h8',
    agent:'M12 2c0 6 4 10 10 10-6 0-10 4-10 10 0-6-4-10-10-10 6 0 10-4 10-10ZM4 2v4M2 4h4M20 18v4M18 20h4',
    sun:'M16.5 12a4.5 4.5 0 1 1-9 0 4.5 4.5 0 1 1 9 0M12 2v2M12 20v2M2 12h2M20 12h2M5 5l1.5 1.5m11 11L19 19M5 19l1.5-1.5m11-11L19 5',
    moon:'M21 13a9 9 0 1 1-10-10 7 7 0 0 0 10 10z',
    share:'M12 15V2m-5 5 5-5 5 5M5 10H3v11h18V10h-2',
    clock:'M22 12a10 10 0 1 1-20 0 10 10 0 1 1 20 0M12 6v6l4 2',
    home:'M3 10l9-7 9 7v11h-6v-7H9v7H3z',
    new:'M12 2v20M2 12h20M5 5l14 14M5 19L19 5M9 12l3-3 3 3-3 3z',
    albums:'M22 12a10 10 0 1 1-20 0 10 10 0 1 1 20 0M15 12a3 3 0 1 1-6 0 3 3 0 1 1 6 0',
    songs:'M9 17V6l12-3v12M9 17a3.5 3 0 1 1-7 0 3.5 3 0 1 1 7 0M21 15a3.5 3 0 1 1-7 0 3.5 3 0 1 1 7 0M9 10l12-3',
    heart:'M12 21 3.4 12.2C-2 6.5 6.1-1 12 5.8 18-1 26 6.5 20.6 12.2z',
    plus:'M12 4v16M4 12h16', right:'M9 5l7 7-7 7',left:'M15 5l-7 7 7 7',
    menu:'M3 6h18M3 12h18M3 18h18',search:'M17 10a7 7 0 1 1-14 0 7 7 0 1 1 14 0M15 15l6 6',
    play:'M6 3l14 9-14 9z',pause:'M6 4h3v16H6zM15 4h3v16h-3z',
    prev:'M5 4v16M19 4 7 12l12 8z',next:'M19 4v16M5 4l12 8-12 8z',
    repeat:'M4 12V9a3 3 0 0 1 3-3h13l-3-3m3 3-3 3M20 12v3a3 3 0 0 1-3 3H4l3 3m-3-3 3-3',
    shuffle:'M3 6h2c6 0 8 12 14 12h2l-3-3m3 3-3 3M3 18h2c2 0 4-2 5-4M14 10c2-3 3-4 5-4h2l-3-3m3 3-3 3',
    queue:'M2 5h16M2 10h11M2 15h7M18 18v-8l4-1M18 18a3 3 0 1 1-6 0 3 3 0 1 1 6 0',
    settings:'M10 2h4l.6 2.6 1.5.7 2.3-1.4 2.8 2.8-1.4 2.3.6 1.4L23 11v3l-2.6.6-.7 1.5 1.4 2.2-2.8 2.8-2.3-1.4-1.5.6L14 23h-4l-.6-2.7-1.5-.6-2.3 1.4-2.8-2.8 1.4-2.2-.6-1.5L1 14v-3l2.6-.6.6-1.4-1.4-2.3 2.8-2.8 2.3 1.4 1.5-.7ZM15.5 12.5a3.5 3.5 0 1 1-7 0 3.5 3.5 0 1 1 7 0',
    volume:'M3 9h4l5-4v14l-5-4H3zM16 8q4 4 0 8M19 5q6 7 0 14',
    mute:'M3 9h4l5-4v14l-5-4H3zM17 9l5 6m0-6-5 6',
    expand:'M3 9V3h6M15 3h6v6M21 15v6h-6M9 21H3v-6',close:'M5 5l14 14M5 19 19 5',
    openStage:'M15 3h6v6m0-6-7 7M9 21H3v-6m0 6 7-7',
    closeStage:'M21 3l-7 7m0-6v6h6M3 21l7-7m0 6v-6H4',
    edit:'M15 5l4 4M4 20l4-1L21 6l-3-3L5 16z',
    pricing:'M2 6a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2zM2 9h20M6 15h4',
    trash:'M3 6h18M9 6V3h6v3M6 6l1 15h10l1-15M10 10v7m4-7v7',
    more:'M5 12h.1M12 12h.1M19 12h.1',check:'M4 12l5 5L20 6',
    bars:'M4 16v-4m5 4V5m6 11V8m5 8v-6',list:'M3 5h18M3 11h10M3 17h7M18 13v8m-4-4h8'
  };
  const icon=name=>`<svg aria-hidden="true" width="21" height="21" fill="none" stroke="currentColor" viewBox="0 0 24 24" class="i i-${name}"><path d="${icons[name]}"/></svg>`;
  document.querySelectorAll('[data-icon]').forEach(el=>el.innerHTML=icon(el.dataset.icon));
  const button=(action,glyph,label,id='',extra='')=>`<button data-action="${action}" data-id="${esc(id)}" aria-label="${esc(label)}" title="${esc(label)}" ${extra}>${icon(glyph)}</button>`;
  const time=s=>`${Math.floor((s||0)/60)}:${String(Math.floor((s||0)%60)).padStart(2,'0')}`;
  const byId=new Map(data.tracks.map(t=>[t.id,t]));
  const fromIds=ids=>ids.map(id=>byId.get(id)).filter(Boolean);
  const recent=(a,b)=>String(b.date).localeCompare(String(a.date));
  const songs=[...data.tracks].sort(recent);
  const albums=[...data.releases];
  // Keep explicit front covers separate from artwork borrowed for an empty album tile.
  const covers=new Map(albums.map(a=>[a.id,a.artwork]));
  function onAlbum(t,a){
    if(!t||!covers.has(a.id)||t.releaseId===a.id)return t;
    return {...t,releaseId:a.id,release:a.title,artwork:t.songArtwork||covers.get(a.id)||'',date:a.date||t.date};
  }
  for(const t of songs) {
    if(!t.releaseId && t.release){
      const id='legacy:'+t.release;
      let a=albums.find(a=>a.id===id);
      if(!a){a={id,title:t.release,date:t.date,artwork:t.artwork,type:'album',ids:[]};albums.push(a);}
      a.ids.push(t.id); t.releaseId=id;
    }
  }
  albums.sort(recent);
  for(const album of albums) album.artwork ||= fromIds(album.ids).find(t=>t.artwork)?.artwork || '';
  const recordAlbums=albums.filter(a=>a.type.toLowerCase()!=='single');
  const latest=albums.map(a=>onAlbum(byId.get(a.ids.includes(a.featured)?a.featured:a.ids[0]),a)).filter(Boolean);
  for(const t of songs)if(!t.releaseId && !latest.includes(t))latest.push(t);
  latest.sort(recent);
  for(const t of songs)if(latest.length<3&&!latest.includes(t))latest.push(t);
  const preview=()=>data.previews&&!data.viewer;
  let local=[], liked=[], page='home', detail='', groups=[], modal='', selected=null, timer;
  function notify(message) {
    clearTimeout(timer); $('#notice').textContent=message;
    timer=setTimeout(()=>$('#notice').textContent='',3800);
  }
  const storeKey=()=>`stonefellow:stream:1:${data.viewer?.id||'guest'}`;
  const libraryURL='api/streaming-library.php';
  const owner=()=>Number(data.viewer?.id||0);
  const first=byId.get(data.featured.track);
  const banners=window.SFStreamBanners?.create(data.banners,icon);
  let book=null,shared=null,loadingList=false,epoch=0,reading=0,device=null,likedAlbums=[];
  let pending=0,refreshTimer,libraryRequest=null,lastViewerExtras=0;
  const lists=()=>[...local,...data.artist];
  function readLibrary(){
    clearTimeout(refreshTimer);libraryRequest=null;lastViewerExtras=0;
    book=null;device=null;local=[];liked=[];likedAlbums=[];shared=null;epoch++;reading++;
    try{
      const saved=JSON.parse(localStorage.getItem(storeKey())||'{}');
      const items=(Array.isArray(saved.lists)?saved.lists:[]).filter(x=>typeof x?.id==='string'&&typeof x.title==='string'&&Array.isArray(x.ids));
      const ids=Array.isArray(saved.likes)?saved.likes.filter(id=>byId.has(id)):[];
      if(!owner()){local=items;liked=ids;likedAlbums=Array.isArray(saved.albums)?saved.albums:[];}
      else if(items.length||ids.length)device={lists:items,likes:ids};
    }catch{notify('Saved playlists on this device could not be read.');}
  }
  function saveLibrary(){
    if(owner())return false;
    try{localStorage.setItem(storeKey(),JSON.stringify({lists:local,likes:liked,albums:likedAlbums}));return true;}
    catch{notify('Storage unavailable. Changes will last for this visit only.');return false;}
  }
  function deleteDeviceList(item){
    // Only remove this list from the latest device library. Another tab can add lists or likes.
    let raw;
    try{raw=localStorage.getItem(storeKey());}
    catch{
      local=local.filter(p=>p.id!==item.id);
      notify('Storage unavailable. Changes will last for this visit only.');
      return false;
    }
    if(raw){
      const saved=JSON.parse(raw);
      const current=saved?.lists?.find(p=>p.id===item.id);
      if(current&&JSON.stringify(current)!==JSON.stringify(item)){
        readLibrary();
        throw Object.assign(new Error('This playlist changed in another tab. Review it before deleting.'),{status:409});
      }
      if(current){
        saved.lists=saved.lists.filter(p=>p.id!==item.id);
        try{localStorage.setItem(storeKey(),JSON.stringify(saved));}
        catch{throw new Error('Could not delete the playlist from this device. Try again.');}
      }
    }
    local=local.filter(p=>p.id!==item.id);
    return true;
  }
  async function json(url,body,csrf=data.csrf,signal){
    const response=await fetch(url,{cache:'no-store',credentials:'same-origin',signal,
      ...(body?{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
        keepalive:!!signal,body:JSON.stringify(body)}:{})});
    let result;try{result=await response.json();}catch{}
    if(!response.ok||!result?.ok)throw Object.assign(new Error(result?.message||'Service unavailable. Please try again.'),{status:response.status,payload:result});
    return result;
  }
  function updateAgent(allowed){
    if(!owner()||data.viewer.agentAccess===!!allowed)return;
    data.viewer.agentAccess=!!allowed;
    if(!allowed)document.querySelector('.stage-reply a')?.remove();
    rail();
    if(sheet.open&&modal==='nav')openSheet('nav','Library',navigation());
  }
  function repaintLibrary(){
    // Refresh the account rail independently of an open form, search, or countdown.
    if(page==='home'&&films?.showing()){rail();paintLikes();return;}
    if(!sheet.open&&['home','history','playlists','liked','list','search'].includes(page))render();
    else{rail();paintPlayer(player.state());paintLikes();}
  }
  function paintLikes(){
    document.querySelectorAll('[data-action="like"],[data-action="like-album"]').forEach(b=>{
      const ids=b.dataset.action==='like'?liked:likedAlbums;
      b.setAttribute('aria-pressed',ids.includes(b.dataset.id));
    });
  }
  // Share an outstanding snapshot only while its owner and mutation ticket are current.
  function syncLibrary(older=false){
    if(!older && libraryRequest?.ticket===reading && libraryRequest.owner===owner())return libraryRequest.promise;
    const promise=loadLibrary(older);
    if(!older){
      const entry=libraryRequest={ticket:reading,owner:owner(),promise};
      promise.finally(()=>{if(libraryRequest===entry)libraryRequest=null;});
    }
    return promise;
  }
  async function loadLibrary(older){
    if(!owner()||pending||older&&!book?.before)return;
    const ticket=++reading;
    try{
      const r=await json(libraryURL+(older?'?before='+book.before:''));
      if(ticket!==reading||r.owner!==owner())return;
      if(older&&r.historyEnabled)r.history=[...book.history,...r.history];
      const priorTaste=radioTaste();
      if(!older){local=r.lists;liked=r.likes;likedAlbums=r.albums;}
      // The stage can open while the first privacy snapshot is still on the wire.
      // Invalidate earlier video reads if that snapshot denies personalization.
      const revalidateVideos=!book||eligibleListener();
      data.csrf=r.csrf;book=r;
      if(revalidateVideos&&!eligibleListener()){films?.reset();journey?.reset();listener?.clearCollection();}
      if(!older)listener?.setFilms(r.film===true);
      if(page==='sessions'&&eligibleListener()!==revalidateVideos)void journey?.load();
      if(lineup.length&&JSON.stringify(priorTaste)!==JSON.stringify(radioTaste()))lineup=[];
      if(priorTaste&&!radioTaste()&&player.state().station)player.clearRadioHistory();
      updateAgent(r.agentAccess);
      repaintLibrary();
    }catch(error){
      if(ticket===reading)notify('Library sync unavailable. Reload to retry.');
    }
  }
  async function mutate(body,url=libraryURL){
    const currentEpoch=epoch;
    pending++;reading++;
    try{
      const result=await json(url,{...body,owner:owner()});
      if(currentEpoch!==epoch)throw new Error('Your account changed. Please retry.');
      return result;
    }finally{pending--;}
  }
  async function saveList(action,old,fields={}){
    const {playlist}=await mutate({action,id:old?.id,revision:old?.revision,...fields});
    local=local.filter(x=>x.id!==old?.id);
    if(playlist)local.unshift(playlist);
    return playlist;
  }
  async function importDevice(){
    if(!book||!device||pending)return;
    const saved=device;
    for(const id of new Set(saved.likes)){
      if(!liked.includes(id)){await mutate({action:'favorite',id,favorite:true});liked.unshift(id);}
    }
    for(const x of saved.lists){
      const ids=[...new Set(x.ids)];
      if(ids.some(id=>!byId.has(id)))throw new Error('A device playlist has unavailable songs. The original is still on this device.');
      if(!local.some(p=>p.title===x.title&&JSON.stringify(ids)===JSON.stringify(p.ids)))
        await saveList('create',null,{title:x.title,ids});
    }
    if(device===saved){localStorage.removeItem(storeKey());device=null;sheet.close();render();notify('Device library saved to your account.');}
  }
  async function fetchShared(id){
    const ticket=epoch;
    loadingList=true;shared=null;
    try{
      const r=await json(libraryURL+'?public_id='+encodeURIComponent(id.slice(5)));
      if(ticket===epoch&&detail===id)shared=r.playlist;
    }catch{/* An unpublished or private link shows the same unavailable state. */}
    finally{
      if(ticket===epoch&&page==='list'&&detail===id){loadingList=false;render();}
    }
  }
  const eligibleListener=()=>!!(owner()&&book?.owner===owner()&&book.historyEnabled&&book.personalizationEnabled);
  let checkedPlay='',forecast=null,videosPaused=false;
  const songMessages=()=>!!data.songMessages&&!videosPaused&&eligibleListener();
  function checkpoint(play,duration){
    if(videosPaused||!eligibleListener())return false;
    if(forecast?.play===play&&forecast.owner===owner()&&forecast.point)return forecast.point;
    return {start:duration*.5,minimum:duration*.45,enabled:true};
  }
  function forecastVideo(payload,point,account){
    forecast=null;
    if(!point)return;
    const {start,minimum,enabled}=point,duration=payload.duration_seconds;
    if(typeof enabled!=='boolean')return;
    if(!enabled)point={start:duration*.5,minimum:duration*.45,enabled};
    else if(!Number.isFinite(start)||start<=0||start>=duration||!Number.isFinite(minimum)||minimum<=0||minimum>start)return;
    forecast={play:payload.play_id,owner:account,point};
  }
  window.SFListeningTelemetry?.create({
    getOwner:()=>String(owner()||''),
    readProtocol:signal=>json('api/listening.php?protocol=2',null,null,signal),
    post:async(payload,csrf,signal,receiptRetry=false)=>{
      // A prior page's receipt cannot trigger a new song message.
      if(receiptRetry)return json('api/listening.php',payload,csrf,signal);
      const listener=owner();
      const film=player.isFilmPlay(payload.play_id);
      const point=!film&&checkpoint(payload.play_id,payload.duration_seconds);
      const check=point&&payload.play_id!==checkedPlay&&payload.event_type==='progress'&&
        payload.duration_seconds>0&&payload.position_seconds>=point.start&&payload.elapsed_played_seconds>=point.minimum;
      const result=await json('api/listening.php',check?{...payload,check_song_message:true}:payload,csrf,signal);
      if(payload.action==='begin'&&result.play_id===payload.play_id&&listener===owner()&&!signal.aborted&&eligibleListener())
        forecastVideo(payload,result.schedule,listener);
      if(check&&listener===owner()&&!signal.aborted&&result.video&&result.listened_seconds>=point.minimum){
        checkedPlay=payload.play_id;
        const wasAutomatic=data.songMessages;
        data.songMessages=result.video.songMessages;
        if(wasAutomatic&&!data.songMessages)films?.cancelAutomatic();
      }
      // Never delay the playback observer or its queue on a video request.
      if(!film&&listener===owner()&&songMessages()&&!signal.aborted)films?.listen(payload,result,listener,point);
      if(owner()&&!document.hidden&&['start','resume','pause','complete','skip'].includes(payload.event_type)){
        // Keep listening receipts independent of the library UI. Pause/resume does
        // not add a new Home tile. History still needs the updated position.
        if(page==='history'||!['pause','resume'].includes(payload.event_type)){
          clearTimeout(refreshTimer);
          const startedBy=owner();
          refreshTimer=setTimeout(()=>{
            if(owner()!==startedBy||document.hidden)return;
            if(page==='history'&&!book?.before||page==='radio'||page==='home')void syncLibrary();
          },450);
        }
      }
      return result;
    }
  });
  const player=window.StonefellowStreamingPlayer.create({
    audio,reportHalfway:checkpoint,catalog:first?[first,...songs.filter(t=>t!==first)]:songs,preview,update:paintPlayer,tick,
    notify:rehearsal?.onError||notify,
    localInterlude:rehearsal?.interlude,
    afterSong:(play,signal)=>songMessages()?films?.afterSong(play,signal):null,
    onMoment:(song,question)=>{
      if(songMessages()&&!films?.showing())return journey?.moment(song,question);
    },
    signIn:clip=>{
      // A preview can finish while the listener is typing. Keep their form intact.
      if(sheet.open&&modal==='auth')return;
      if(sheet.open&&modal==='playlist'){
        sheet.addEventListener('close',()=>{
          if(player.state().locked&&preview())auth('login','Sign in to continue listening.');
        },{once:true});
        return;
      }
      auth('login',clip?'Sign in or create a free account to continue from 1:00.':'Sign in or create a free account to play this recording.');
    }
  });
  const current=()=>player.state().track;
  function art(item){
    let src='';
    try{
      const url=new URL(item?.artwork,document.baseURI);
      if(item?.artwork&&['http:','https:'].includes(url.protocol))src=url.href;
    }catch{}
    const seed=[...String(item?.title||'')].reduce((a,c)=>a+c.charCodeAt(0),0)%5;
    return `<span class="art art-${seed}">${src?`<img alt="" loading="lazy" src="${esc(src)}">`:''}</span>`;
  }
  document.addEventListener('error',e=>{if(e.target instanceof HTMLImageElement)e.target.remove();},true);
  // The header image may already have failed before deferred scripts ran.
  const logo=$('.brand img');
  function displayLogo(){
    if(!logo.naturalWidth){logo.remove();return;}
    // Blend padded white-on-black wordmarks into both palettes. Leave other artwork intact.
    if(logo.naturalWidth<2*logo.naturalHeight)return;
    try{
      const sample=document.createElement('canvas');
      const width=120,height=40;
      sample.width=width;sample.height=height;
      const ctx=sample.getContext('2d');
      ctx.drawImage(logo,0,0,width,height);
      const pixels=ctx.getImageData(0,0,width,height).data;
      const margin=pixels.length/5; // Only trim if the top and bottom fifths are solid black.
      let ink=0,firstColumn=width;
      for(let i=0;i<pixels.length;i+=4){
        const r=pixels[i],g=pixels[i+1],b=pixels[i+2];
        if(pixels[i+3]!==255||Math.max(r,g,b)-Math.min(r,g,b)>6)return;
        if(r>20&&(i<margin||i>=pixels.length-margin))return;
        if(r>150){ink++;firstColumn=Math.min(firstColumn,(i/4)%width);}
      }
      if(ink>12){
        const brand=logo.closest('.brand');
        brand.classList.add('mono-wordmark');
        // Match the visible first letter to the navigation icons, even with a padded image.
        brand.style.setProperty('--logo-padding',Math.min(10,100*firstColumn/width)+'%');
      }
    }catch{ /* If sampling is unavailable, show the original image. */ }
  }
  if(logo?.complete)displayLogo();
  else logo?.addEventListener('load',displayLogo,{once:true});
  const summary=(t,subtitle)=>`<span class="summary"><strong>${esc(t.title)}</strong><small>${esc(subtitle||t.release||'Single')}</small></span>`;
  const like=t=>t.teaser?'':button('like','heart','Like '+t.title,t.id,`aria-pressed="${liked.includes(t.id)}"`);
  const nav=[['home','Home','home'],['radio','Stonefellow Radio','radio'],['new','New Releases','new'],['albums','Albums','albums'],['songs','Songs','songs'],['liked','Favorites','heart']];
  if(data.upcoming.length)nav.splice(2,0,['upcoming','Upcoming','clock']);
  const newList=()=>button('create','plus','New playlist');
  const plansLink=()=>`<a class="plans-link" href="?view=plans" data-go="plans" ${page==='plans'?'aria-current="page"':''}>${icon('pricing')}Pricing &amp; Plans</a>`;
  const playlistMenu=p=>button('playlist-options','more','Options for playlist '+p.title,p.id,'aria-haspopup="dialog"');
  const findPlaylist=id=>lists().find(p=>p.id===id)||(shared?.id===id?shared:null);
  function listTiles(items){
    return items.map(p=>`<div class="playlist-row">
      <button class="list-tile" data-go="list" data-id="${esc(p.id)}">${art(fromIds(p.ids)[0]||p)}${summary(p,p.ids.length+' song'+(p.ids.length===1?'':'s'))}</button>
      ${playlistMenu(p)}</div>`).join('');
  }
  const openEdition='<a class="edition-link" href="vp3-player.php" rel="noreferrer" data-open-vp3>'+icon('bars')+'Open .vp3</a>';
  function navigation(){
    const agentLink=owner()&&data.viewer.agentAccess?'<a class="agent-link" href="?view=agent">'+icon('agent')+'Agent</a>':'';
    const navigationItems=[...nav];
    if(owner()&&journey)navigationItems.splice(2,0,['sessions','Listening sessions','sessions']);
    return `<nav aria-label="Music">${[...navigationItems,...(owner()?[['history','Listening History','clock']]:[])].map(([id,title,g])=>`<button data-go="${id}" ${id===page?'aria-current="page"':''}>${icon(g)}${title}</button>`).join('')}${openEdition}${agentLink}${plansLink()}</nav>
      <div class="section-title"><button data-go="playlists">Playlists</button>${newList()}</div>
      ${device?'<button class="outline" data-action="import-device">Import device library</button>':''}${listTiles(lists())}`;
  }
  const empty=message=>`<p class="empty">${esc(message)}</p>`;
  // Keep focused and pressed controls connected when a library refresh changes nothing.
  let railMarkup,playlistMarkup;
  function rail(){
    const markup=navigation();
    if(markup!==railMarkup){
      $('#rail').innerHTML=markup;
      railMarkup=markup;
    }
    if(rehearsal)return;
    $('#profile').innerHTML=data.viewer?`<span class="initial">${esc((data.viewer.display_name||'S').slice(0,1))}</span><span>${esc(data.viewer.display_name)}</span>`:'Sign in';
    $('#profile').setAttribute('aria-label',data.viewer?'Account':'Sign in');
  }
  function rows(items,mode=''){
    const group=groups.push(items)-1;
    return `<div class="song-list ${mode}">${items.map((t,n)=>`<div class="song" data-song="${esc(t.id)}">
      <button class="row-body" data-action="select" data-group="${group}" data-index="${n}" aria-label="Play ${esc(t.title)}">${art(t)}${summary(t)}</button>
      ${mode?'':`<span class="length">${t.duration?time(t.duration):''}</span>${like(t)}${button('more','more','Options for '+t.title,t.id)}`}
      <button class="row-play" data-action="select" data-group="${group}" data-index="${n}" aria-label="Play ${esc(t.title)}">${icon('play')}</button>
    </div>`).join('')}</div>`;
  }
  function albumTiles(items,rail=false){
    return `<div class="albums ${rail?'strip':''}">${items.map(a=>`<button data-go="album" data-id="${esc(a.id)}">${art(a)}<span>${esc(a.title)}</span></button>`).join('')}</div>`;
  }
  const heading=(title,actions='')=>`<div class="section-title"><h2>${esc(title)}</h2>${actions}</div>`;
  const seeAll=key=>`<button class="see" data-go="${key}">View all ${icon('right')}</button>`;
  function shareButton(kind,id){
    return `<button class="outline" data-action="share" data-kind="${kind}" data-id="${esc(id)}">${icon('share')}Share</button>`;
  }
  function link(kind,id){
    const url=new URL('./',document.baseURI);
    url.searchParams.set('view',kind==='playlist'?'music':kind);
    url.searchParams.set(kind==='playlist'?'playlist':'id',id);
    return url.href;
  }
  async function share(kind,id){
    const url=link(kind,id);
    try{
      if(navigator.share){await navigator.share({title:'Stonefellow',url});return;}
    }catch(error){if(error.name==='AbortError')return;}
    try{await navigator.clipboard.writeText(url);sheet.close();notify('Link copied');}
    catch{
      openSheet('link','Copy link',`<input aria-label="Link" value="${esc(url)}" readonly>`);
      sheet.querySelector('input').select();
    }
  }
  function historyPanel(full){
    if(!owner())return full?empty('Sign in to see your listening history.')+'<button data-action="login" class="accent">Sign in</button>':'';
    if(!book)return full?empty('Loading listening history…'):'';
    const vp3='<a class="see" href="vp3-connections.php" target="_blank" rel="noopener noreferrer">VP3 Connections</a>';
    if(!book.historyEnabled)return full?empty('Listening history is off in your privacy settings.')+vp3:'';
    const played=fromIds([...new Set(book.history.map(x=>x.track))]);
    const resume=book.resume.filter(r=>byId.has(r.track));
    const label={start:'Played',resume:'Resumed',pause:'Paused',complete:'Finished'};
    const cards=resume.slice(0,full?50:3).map(r=>{
      const song=byId.get(r.track);
      return `<button class="list-tile" data-action="resume" data-id="${esc(song.id)}" data-at="${Number(r.position)}">
        ${art(song)}${summary(song,'Resume at '+time(r.position))}${icon('play')}</button>`;
    }).join('');
    const top=cards?heading('Continue listening',full?'':seeAll('history'))+`<div class="tiles">${cards}</div>`:'';
    if(!full)return top+(played.length?heading('Recently played',seeAll('history'))+rows(played.slice(0,4)):'');
    return top+heading('Listening history',played.length?'<button class="see" data-action="clear-history">Clear history</button>':'')+vp3+
      (book.history.map(h=>{
        const t=byId.get(h.track);
        if(!t)return '';
        return `<div class="song history-item"><button data-action="resume" data-at="0" data-id="${esc(t.id)}" class="row-body">
          ${art(t)}${summary(t,(label[h.event]||'Played')+' · '+time(h.position)+' · '+new Date(h.at).toLocaleString())}</button>
          ${button('more','more','Options for '+t.title,t.id)}</div>`;
      }).join('')||empty('No listening history yet.'))+(book.before?'<button class="outline" data-action="older">Earlier plays</button>':'');
  }
  const startTime=Date.now();
  const releaseDate=a=>new Date(a.instant*1000).toLocaleString(undefined,{month:'long',day:'numeric',year:'numeric',hour:'numeric',minute:'2-digit',timeZoneName:'short'});
  const counter=(a,small=false)=>`<div class="countdown${small?' short':''}" data-instant="${a.instant}" role="timer"></div>`;
  function updateClocks(){
    const now=data.serverTime+Math.floor((Date.now()-startTime)/1000);
    for(const clock of document.querySelectorAll('[data-instant]')){
      const n=Number(clock.dataset.instant)-now;
      const compact=clock.classList.contains('short');
      if(n<=0){
        if(clock.dataset.done)continue;
        clock.dataset.done='1';
        clock.textContent='Awaiting publication';
        if(!compact)clock.insertAdjacentHTML('beforeend',`<a href="${esc(link('release',detail))}">Check availability</a>`);
        continue;
      }
      const units=[Math.floor(n/86400),Math.floor(n/3600)%24,Math.floor(n/60)%60,n%60];
      const labels=compact?['d','h','m','s']:['Days','Hours','Min','Sec'];
      if(!clock.children.length)clock.innerHTML=labels.map(label=>`<span><b></b>${label}</span>`).join('');
      units.forEach((v,i)=>{const el=clock.children[i].firstChild,s=String(v).padStart(2,'0');if(el.textContent!==s)el.textContent=s;});
    }
  }
  function announcements(items){
    if(!items.length)return '';
    return `<div class="premieres">${items.map(a=>`<button data-go="album" data-id="${esc(a.id)}">
      ${art(a)}<span><small>${esc(a.type)} · ${esc(new Date(a.instant*1000).toLocaleDateString(undefined,{month:'short',day:'numeric'}))}</small>
      <strong>${esc(a.title)}</strong>${counter(a,true)}</span>${icon('right')}</button>`).join('')}</div>`;
  }
  function releasePage(a){
    let playable=0;
    const clips=a.songs.filter(s=>s.audio).map((s,i)=>({...s,id:'teaser:'+a.id+':'+i,teaser:true,release:a.title,artwork:a.artwork}));
    const group=groups.push(clips)-1;
    return `<button class="back" data-go="upcoming">${icon('left')}Upcoming releases</button>
      <section class="premiere">
        ${art(a)}
        <div class="release-copy">
          <div class="artist-photo">${a.profile?art({artwork:a.profile}):''}${esc(a.artist)}</div>
          <div class="eyebrow">Upcoming ${esc(a.type)}</div><h1>${esc(a.title)}</h1>
          <time datetime="${new Date(a.instant*1000).toISOString()}">${esc(releaseDate(a))}</time>
          ${counter(a)}${a.note?`<p>${esc(a.note)}</p>`:''}
          <div class="hero-actions">${clips.length?`<button class="accent" data-action="select" data-group="${group}" data-index="0" data-lead-clip="${esc(clips[0].id)}">${icon('play')}Play preview</button>`:''}
          ${shareButton('release',a.id)}</div>
        </div>
      </section>
      <div class="release-bottom">
        <div>${a.songs.length?heading(a.songs.length===1?'Song':'Tracklist'):''}
        ${a.songs.map((s,n)=>{
          const i=s.audio?playable++:-1;
          return `<div class="teaser"><small>${String(n+1).padStart(2,'0')}</small><strong>${esc(s.title)}</strong>
            ${i<0?'<small>Coming soon</small>':`<button data-action="select" data-group="${group}" data-index="${i}" data-teaser="${esc(clips[i].id)}" aria-label="Preview ${esc(s.title)}">${icon('play')}Preview</button>`}</div>`;
        }).join('')}</div>
        <form id="release-signup" data-release="${esc(a.id)}">
          <h2>Stay in the loop</h2>
          <p>Get release news from ${esc(a.artist)} by email.</p>
          <div><input type="email" name="email" required autocomplete="email" placeholder="Email address" aria-label="Email address">
          <button class="accent">Sign up</button></div>
          <label><input name="consent" type="checkbox" required>Subscribe me to the Stonefellow newsletter. I can unsubscribe anytime.</label>
          <input name="website" tabindex="-1" autocomplete="off" hidden><p role="status"></p>
        </form>
      </div>`;
  }
  content.addEventListener('submit',async e=>{
    const form=e.target;
    if(form.id!=='release-signup')return;
    e.preventDefault();
    const submit=form.querySelector('button'),status=form.querySelector('[role=status]');
    if(submit.disabled)return;
    submit.disabled=true;status.textContent='Signing up…';
    try{
      const result=await json('api/newsletter.php',{action:'signup',release_id:form.dataset.release,
        email:form.elements.email.value,website:form.elements.website.value,consent:form.elements.consent.checked});
      status.textContent=result.message||'Thank you for signing up.';
      form.reset();form.querySelector('div').hidden=true;form.querySelector('label').hidden=true;
    }catch(error){status.textContent=error.message;submit.disabled=false;}
  });
  function trackPage(){
    const t=byId.get(detail);
    if(!t)return empty('This song is unavailable.');
    return `<button class="back" data-go="songs">${icon('left')}Songs</button>
      <div class="detail">${art(t)}<div><small>Stonefellow · Song</small><h1>${esc(t.title)}</h1>
        <p>${esc(t.release||'Single')}</p><div class="hero-actions">
        <button class="accent" data-action="all">${icon('play')}${preview()?'Preview':'Play'}</button>${like(t)}
        <button class="outline" data-action="add" data-id="${esc(t.id)}">${icon('plus')}Add to Playlist</button>${shareButton('track',t.id)}
        ${t.releaseId?`<button class="outline" data-go="album" data-id="${esc(t.releaseId)}">View release</button>`:''}
        </div></div></div>${rows([t])}`;
  }
  // Only the first desktop wheel gesture belongs to the stage.
  // A manual choice wins for the rest of this visit to Home.
  const desktop=matchMedia('(min-width:971px)');
  const reduceMotion=matchMedia('(prefers-reduced-motion:reduce)');
  const touchPointer=matchMedia('(pointer:coarse)');
  let stageOpen=false,stageManual=false,lastStageY=0,openingGesture=null;
  let priorScroll=0;
  async function sendStage(body){
    if(!data.csrf)await request();
    if(!owner()||owner()!==body.owner)throw new Error('Account changed');
    const result=await json('api/streaming-stage.php',body);
    if((body.action==='played'||body.action==='delete')&&owner()===body.owner&&listener?.videosOpen()){
      if(body.action==='played')films?.updateVideos(result.items);
      void listener.refreshCollection();
    }
    return result;
  }
  const journey=window.SFListeningJourney?.create({owner,send:sendStage,player,esc,art,icon,time,byId,openSheet,sheet,notify,
    home:()=>go('home')});
  const films=window.SFRunwayStage?.create(banners,sendStage,{
    audio,playMessage:player.playMessage,owner,icon,notify,
    voucher:item=>listener?.details(item),
    candidate:id=>id!==current()?.id?byId.get(id):null,
    chooseNext:player.chooseNext,messageSong:player.messageSong,
    discover:player.discover,story:journey?.story,time,
    recording:id=>byId.get(id),
    finishedSong:()=>byId.get(current()?.id),
    eligible:songMessages,
    songAction(action,song){
      if(!song||song.teaser||!byId.has(song.id))return;
      const control=document.createElement('button');
      control.type='button';
      control.textContent=action.label;
      control.dataset.id=song.id;
      switch(action.id){
        case 'lyrics':control.dataset.action='lyrics';break;
        case 'playlist':control.dataset.action='add';break;
        case 'favorite':
          control.dataset.action='like';
          control.setAttribute('aria-pressed',String(liked.includes(song.id)));
          break;
        case 'album':
          if(!song.releaseId||!albums.some(item=>item.id===song.releaseId))return;
          control.dataset.go='album';control.dataset.id=song.releaseId;
          break;
        default:return;
      }
      return control;
    },
    reply(reply,dismiss){
      const song=byId.get(reply.track);
      if(!song||song.teaser||!songMessages())return;
      player.clearDiscovery();
      const card=document.createElement('aside');
      card.className='stage-reply';
      card.setAttribute('aria-label','After your video');
      card.setAttribute('aria-live','polite');
      const agent=data.viewer.agentAccess&&/^[a-f0-9]{32}$/.test(reply.ticket||'')?
        `<a target="_blank" rel="noopener noreferrer" href="?view=agent#video-reply=${reply.ticket}"
            aria-label="Ask Agent, review a draft in a new tab" title="Review an editable draft in a new tab">Ask Agent ↗︎</a>`:'';
      card.innerHTML=`<button type="button" class="dismiss" aria-label="Dismiss follow-up">${icon('close')}</button>
        <strong>${esc(song.title)}</strong><p>${esc(reply.message)}</p>
        <div><button type="button" data-action="lyrics" data-id="${esc(song.id)}">Lyrics &amp; credits</button>${agent}</div>`;
      card.addEventListener('click',event=>{
        if(event.target.closest('button'))dismiss();
        if(event.target.closest('a'))setTimeout(dismiss,0);
      });
      document.body.append(card);
      return card;
    },
    canReplay:job=>job.personal===true&&owner()&&stageOpen&&!document.hidden&&!sheet.open,
    openReplay(){
      if(!listener?.videosOpen()||sheet.open||document.hidden)return false;
      if(films.showing()&&!films.replaying()){notify('Finish the current video first.');return false;}
      showStage();
      return true;
    },
    clipSettings(job,poster,edit){
      const title=job.title||'Personal video';
      openSheet('clip-settings','Video settings',`
        <div class="clip-options">
          <div class="clip-detail">
            <img alt="" src="${esc(poster)}">
            <div><strong>${esc(title)}</strong><small>Only you${job.saved?' · SAVED':''}</small></div>
          </div>
          <button type="button" data-save-clip="${esc(job.id)}" aria-pressed="${!!job.saved}">
            ${icon('heart')}${job.saved?'Unsave video':'Save video'}
          </button>
          <p class="note">${job.saved?'Unsaving keeps the video on your stage.':
            $('#videos-tab')?'Add this video to My Videos.':'Turn on “Make my music films” in Video preferences to see your saved videos in My Videos.'}</p>
          <button type="button" data-delete-clip="${esc(job.id)}" aria-label="Delete video · ${esc(title)}">${icon('trash')}Delete video</button>
          <p role="alert"></p>
        </div>`);
      const box=sheet.querySelector('.clip-options');
      const respond=message=>{
        if(!box.isConnected||!sheet.open)return false;
        if(!message){sheet.close();return true;}
        box.querySelector('[role=alert]').textContent=message;
      };
      async function change(action){
        const buttons=box.querySelectorAll('button');
        for(const button of buttons)button.disabled=true;
        box.setAttribute('aria-busy','true');
        try{await edit(action,respond);}
        finally{
          box.removeAttribute('aria-busy');
          for(const button of buttons)button.disabled=false;
        }
      }
      box.querySelector('[data-save-clip]').onclick=()=>change('save_video');
      box.querySelector('[data-delete-clip]').onclick=()=>change('delete');
    },
    available:()=>(!!rehearsal||songMessages())&&!document.hidden&&!sheet.open,
    expand(){
      if(!$('#hero'))return;
      priorScroll=scrollY;
      setStage(true);
      if(priorScroll>1)window.scrollTo(0,0);
    },
    collapse(){
      const hero=$('#hero');
      if(!hero)return;
      setStage(false);
      if(priorScroll>1&&scrollY<=1){
        lastStageY=priorScroll;
        window.scrollTo(0,priorScroll);
      }
      priorScroll=0;
      const closing=hero.getAnimations?.().find(a=>a.transitionProperty==='min-height');
      if(closing)return Promise.race([closing.finished.catch(()=>{}),new Promise(resolve=>setTimeout(resolve,750))]);
    }
  });
  const listener=window.SFStreamingListener?.create({
    owner,csrf:()=>data.csrf,byId,icon,esc,json,notify,openSheet,sheet,content,
    sendStage,player,audio,time,art,changed:()=>films?.refreshLibrary(),
    mountVideos:node=>films?.mountVideos(node),showStage,
    preferencesChanged:settings=>{
      ++reading; // A library request started before this save has an older film preference.
      videosPaused=settings.frequency==='off';
      if(videosPaused)films?.cancelAutomatic();
      films?.refreshLibrary();
    }
  });
  function updateFilm(){
    if(!films)return;
    const hero=$('#hero');
    // Existing private videos stay playable independently of the new-render switch.
    films.mount(stageOpen&&owner()&&!document.hidden?hero:null);
    films.present(hero);
  }
  const stageLabel=()=>stageOpen?icon('closeStage')+'Close stage':icon('openStage')+'Open stage';
  function setStage(open){
    if(stageOpen===open)return;
    stageOpen=open;
    if(!open)openingGesture=null;
    const hero=$('#hero');
    if(!hero){films?.mount(null);return;}
    hero.classList.toggle('stage-open',open);
    updateFilm();
    const toggle=hero.querySelector('[data-action=stage]');
    if(rehearsal)toggle.inert=!open;
    toggle.setAttribute('aria-expanded',String(open));
    toggle.innerHTML=stageLabel();
  }
  function resetStage(){
    if(films?.replaying())films.skip();
    stageManual=false;
    lastStageY=0;
    setStage(false);
  }
  function showStage(){
    if(!$('#hero'))go('home');
    stageManual=true;
    setStage(true);
    window.scrollTo(0,0);
  }
  function autoStage(){
    return !rehearsal&&!listener?.otherTabOpen()&&page==='home'&&!films?.showing()&&!stageManual&&desktop.matches&&!touchPointer.matches&&!reduceMotion.matches&&!sheet.open;
  }
  function stageWheel(e){
    if(!autoStage()||scrollY>1||e.defaultPrevented||!e.cancelable||e.ctrlKey||e.metaKey||e.shiftKey||
       Math.abs(e.deltaY)<=Math.abs(e.deltaX)||e.target.closest?.('input,textarea,select,[contenteditable]'))return;
    const hero=$('#hero');
    if(!hero)return;
    const rail=e.target.closest?.('#rail');
    if(rail&&(e.deltaY>0?rail.scrollTop+rail.clientHeight<rail.scrollHeight:rail.scrollTop>0))return;
    if(e.deltaY<0){
      if(stageOpen)setStage(false);
      return;
    }
    // Trackpad momentum can outlast the height transition. Finish just
    // this short burst, then release the catalog even on a continuous scroll.
    const now=performance.now();
    // A slow banner paint can leave the next input queued for hundreds of
    // milliseconds. Measure idle time up to arrival, not handler execution.
    const arrival=e.timeStamp>0&&e.timeStamp<=now?e.timeStamp:now;
    const small=e.deltaMode===0&&e.deltaY<=280;
    if(!stageOpen)openingGesture=small?{first:now,last:now}:null;
    else{
      // WebKit can space consecutive ticks of a single swipe more than
      // 300 ms apart while scaling the artwork. Always release a new large
      // movement after the transition, and bound even continuous momentum.
      const continuing=small&&openingGesture&&arrival-openingGesture.last<=400&&arrival-openingGesture.first<=1100;
      const changing=hero.getAnimations?.().some(a=>a.transitionProperty==='min-height'&&a.playState==='running');
      if(!changing&&!continuing){openingGesture=null;return;}
      if(openingGesture)openingGesture.last=now;
    }
    e.preventDefault();
    setStage(true);
  }
  function scrollStage(){
    const y=window.scrollY,previous=lastStageY;
    lastStageY=y;
    if(!autoStage())return;
    if(y<=1&&previous>1)setStage(false);
    // Keyboard and scrollbar movement keep the browser's native scrolling.
    else if(y>=6&&previous<6&&y<innerHeight/2&&$('#hero'))setStage(true);
  }
  window.addEventListener('wheel',stageWheel,{passive:false});
  window.addEventListener('scroll',scrollStage,{passive:true});
  desktop.addEventListener?.('change',resetStage);
  touchPointer.addEventListener?.('change',resetStage);
  reduceMotion.addEventListener?.('change',resetStage);
  function hero(t){
    const toggle=`<button type="button" class="stage-toggle" data-action="stage" aria-controls="hero" aria-expanded="${stageOpen}">${stageLabel()}</button>`;
    if(t.teaser)return `<div class="hero-text"><div class="eyebrow">${icon('bars')}Release preview</div>
      <h1>${esc(t.title)}</h1><p>${esc(t.release)}</p>
      <div class="hero-actions"><button class="accent" data-action="toggle">Play</button>${toggle}
      <button class="outline" data-go="upcoming">Upcoming releases</button></div></div>`;
    const active=!!audio.getAttribute('src');
    return `<div class="hero-text"><div class="eyebrow">${icon('bars')}${active?'Currently Listening':'Featured Song'}</div>
      <h1>${esc(t.title)}</h1><p>${esc(t.release||'Single')} &nbsp;·&nbsp; Stonefellow</p>
      <div class="hero-actions"><button class="accent" data-action="toggle">${icon('play')}${preview()?'Preview':'Play'}</button>${toggle}
      ${like(t)}<button data-action="add" class="${active?'accent':'outline'}" data-id="${esc(t.id)}" aria-label="Add to Playlist" title="Add to Playlist">${icon('plus')}<span>Add to Playlist</span></button>
      ${button('more','more','Song options',t.id)}</div></div>`;
  }
  function home(){
    if(data.unavailable)return empty('The music library could not load.')+'<button class="outline" data-action="retry">Try again</button>';
    const upcoming=data.upcoming.length?heading('Upcoming releases',seeAll('upcoming'))+announcements(data.upcoming.slice(0,2)):'';
    if(!songs.length)return upcoming?`<div class="pad">${upcoming}</div>`:empty('No songs have been published yet.');
    const pin=albums.find(a=>a.id===data.featured.album);
    const discs=recordAlbums.length?recordAlbums:albums;
    return `<div id="hero" class="${stageOpen?'stage-open':''}">${hero(current())}</div><div class="pad">
      ${upcoming}
      ${pin?`<button data-go="album" data-id="${esc(pin.id)}" class="featured-album">${art(pin)}<span><small>Featured ${esc(pin.type)}</small><strong>${esc(pin.title)}</strong></span>${icon('right')}</button>`:''}
      ${heading('New Releases',seeAll('new'))}${rows(latest.slice(0,3),'highlights')}
      ${discs.length?heading('Albums',`<div class="arrows">${button('back','left','Scroll albums left')}${button('forward','right','Scroll albums right')}</div>`)+albumTiles(discs,true):''}
      ${historyPanel(false)}
      ${heading('Playlists',newList())}<div class="tiles">${listTiles(lists())||empty('Create a playlist to save your favorite songs.')}</div>
      ${heading('Songs',seeAll('songs'))}${rows(songs.slice(0,8))}</div>`;
  }
  function detailPage(){
    const album=page==='album',upcoming=album&&data.upcoming.find(a=>a.id===detail);
    if(upcoming)return releasePage(upcoming);
    const item=album?albums.find(i=>i.id===detail):findPlaylist(detail);
    if(!item&&!album&&loadingList)return empty('Opening playlist…');
    if(!item)return empty('This collection is unavailable.');
    const items=fromIds(item.ids).map(t=>album?onAlbum(t,item):t);
    const canEdit=!album&&local.includes(item);
    const privateList=canEdit&&item.visibility!=='public';
    const label=album?item.type:canEdit?(owner()?privateList?'Private playlist':'Public playlist':'On this device'):item===shared?'Shared playlist':'Artist playlist';
    return `<button class="back" data-go="${album?'albums':'playlists'}">${icon('left')}${album?'Albums':'Playlists'}</button>
      <div class="detail">${art(album?item:items[0]||item)}<div><small>${esc(label)}</small>
      <h1>${esc(item.title)}</h1><p>${items.length} song${items.length===1?'':'s'}${item.date?' · '+esc(item.date):''}</p>
      <div class="hero-actions">${items.length?`<button class="accent" data-action="all">${icon('play')}Play all</button>`:''}
      ${canEdit&&item.canEdit!==false?`<button class="outline" data-action="edit" data-id="${esc(item.id)}">Edit playlist</button>`:''}
      ${album&&data.releases.includes(item)?button('like-album','heart','Like '+item.title,item.id,`aria-pressed="${likedAlbums.includes(item.id)}"`):''}
      ${album&&data.releases.includes(item)&&item.type==='album'&&!String(item.id).startsWith('vp3-album-')?`<button class="outline" type="button" data-action="vinyl-request" data-id="${esc(item.id)}">Vinyl request</button>`:''}
      ${!privateList?shareButton(album?'release':'playlist',item.id):''}
      ${canEdit&&owner()?`<button class="outline" data-action="visibility">${privateList?'Make public':'Make private'}</button>`:''}
      ${album?'':playlistMenu(item)}</div></div></div>${rows(items)}`;
  }
  const pricing=window.SFStreamingPlans?.create({json,request,owner,auth,icon,esc,refreshViewer,updateAgent});
  function radioTaste(){
    if(!owner()||book?.owner!==owner()||!book.personalizationEnabled||!book.historyEnabled)return null;
    return {played:[...new Set(book.history.map(h=>h.track))],favorites:liked};
  }
  const radio=window.SFStreamRadio?.create(songs,radioTaste);
  let stationKey='mix',lineup=[],radioMarkup='';
  function radioPage(){
    if(!radio)return heading('Stonefellow Radio')+empty('Radio could not load. Reload the page to try again.');
    if(songs.length<2)return heading('Stonefellow Radio')+empty('Radio needs at least two available songs.');
    const channel=radio.station(stationKey);
    const option=(key,label)=>`<option value="${esc(key)}" ${channel.key===key?'selected':''}>${esc(label)}</option>`;
    const section=(field,title)=>{
      const options=radio.tags.filter(tag=>tag.field===field).map(tag=>option(tag.key,tag.label)).join('');
      return options?`<optgroup label="${title}">${options}</optgroup>`:'';
    };
    radioMarkup='';
    return `<section class="radio-head">
      <h1>Stonefellow Radio</h1>
      <label for="station">Station</label>
      <select id="station">${option('mix','Artist mix')}
      ${channel.key.startsWith('song:')?option(channel.key,channel.label):''}
      ${section('genres','Genre')}${section('moods','Mood')}</select>
      </section><section id="radio-stage" aria-label="Radio station"></section>`;
  }
  function paintRadio(s){
    const stage=$('#radio-stage');
    if(!stage)return;
    const live=s.station;
    const channel=live||radio.station(stationKey);
    if(!live&&!lineup.length)lineup=channel.mix();
    const t=live?s.track:lineup[0];
    const upcoming=live?s.order.slice(s.index+1,s.index+6):lineup.slice(1,6);
    const prefs=radioTaste();
    const personalized=prefs&&(prefs.played.length||prefs.favorites.length);
    const key=JSON.stringify([!!live,channel.key,t.id,upcoming.map(x=>x.id),!!personalized,preview()]);
    if(radioMarkup===key)return;
    radioMarkup=key;
    const description=channel.anchor?'Inspired by '+channel.anchor.title:
      channel.key!=='mix'?channel.label+' · '+channel.pool.length+' songs':
      personalized?'Tuned to your favorites and listening history':'A continuous mix from the Stonefellow catalog';
    const controls=live?`<button class="accent" data-action="toggle"></button>
      <button class="outline" data-action="next">${icon('next')}Next</button>
      <button class="outline" data-action="stop-radio">Stop radio</button>`:
      `<button class="accent" data-action="play-radio">${icon('play')}${preview()?'Preview radio':'Play radio'}</button>
      <button class="outline" data-action="refresh-radio">${icon('shuffle')}New mix</button>`;
    groups=[];
    stage.innerHTML=`<div class="radio-feature">
      <div class="radio-cover">${art(t)}</div>
      <div class="radio-caption">
        <div class="eyebrow">${icon('radio')}${live?'On radio':'First up'}</div>
        <h2>${esc(t.title)}</h2><div class="radio-album">${esc(t.release||'Single')}</div>
        <div class="hero-actions">${controls}${button('more','more','Song options',t.id)}</div>
        <p>${esc(description)}${preview()?' · 60-second previews':''}</p>
      </div>
    </div>
    ${heading('Up next',live?'<button class="see" data-action="queue">Open queue '+icon('right')+'</button>':'')}
    ${upcoming.length?rows(upcoming):empty('More music will be added as you listen.')}`;
  }
  function startRadio(channel,rows){
    if(rows.length<2){notify('Radio needs at least two available songs.');return;}
    stationKey=channel.key;
    lineup=rows;
    sheet.close();
    if(page!=='radio')go('radio');
    else if($('#station')?.value!==stationKey)render();
    lineup=[];
    player.tune(channel,rows);
  }
  content.addEventListener('change',e=>{
    if(e.target.id!=='station')return;
    const channel=radio.station(e.target.value);
    stationKey=channel.key;
    lineup=channel.mix();
    if(player.state().station)startRadio(channel,lineup);
    else paintPlayer(player.state());
  });

  function listing(){
    if(page==='sessions'){
      if(!owner())return empty('Sign in for listening sessions.')+'<button class="accent" data-action="login">Sign in</button>';
      return journey?.page()||empty('Listening sessions are unavailable.');
    }
    if(page==='radio')return radioPage();
    if(page==='plans'&&!pricing)return empty('Pricing is unavailable. Reload the page to try again.');
    if(page==='plans')return '<section id="pricing" aria-label="Pricing and plans"><p role="status">Loading plans…</p></section>';
    if(page==='track')return trackPage();
    if(page==='upcoming')return heading('Upcoming releases')+(announcements(data.upcoming)||empty('No releases announced yet.'));
    if(page==='history')return historyPanel(true);
    if(page==='list'||page==='album')return detailPage();
    if(page==='playlists')return heading('Playlists',newList())+`<div class="tiles">${listTiles(lists())||empty('Create your first playlist.')}</div>`;
    if(page==='albums')return heading('Albums')+(albums.length?albumTiles(recordAlbums.length?recordAlbums:albums):empty('No albums available yet.'));
    if(page==='search'){
      const query=search.value.toLowerCase().trim();
      const matches=t=>t.title.toLowerCase().includes(query);
      const albumsFound=albums.filter(matches), listsFound=lists().filter(matches), found=songs.filter(t=>matches(t)||t.release.toLowerCase().includes(query));
      return heading('Search')+(query?
        (announcements(data.upcoming.filter(matches))+(albumsFound.length?heading('Albums')+albumTiles(albumsFound):'')+
         (listsFound.length?heading('Playlists')+listTiles(listsFound):'')+
         (found.length?heading('Songs')+rows(found):'')||empty('No matches. Try another title.')):empty('Search by song, album or playlist name.'));
    }
    const items=page==='liked'?fromIds(liked):page==='new'?latest:songs;
    const savedAlbums=page==='liked'?albums.filter(a=>likedAlbums.includes(a.id)):[];
    return heading(page==='liked'?'Liked songs':nav.find(n=>n[0]===page)?.[1]||'Songs')+(items.length?rows(items):empty(page==='liked'?'Tap the heart on a song to save it here.':'No songs available yet.'))+
      (savedAlbums.length?heading('Liked releases')+albumTiles(savedAlbums):'');
  }
  function render(){
    groups=[];rail();
    const markup=page==='home'?home():`<div class="pad subpage">${listing()}</div>`;
    const playlistView=page==='list'||page==='playlists';
    if(playlistView&&markup===playlistMarkup)paintLikes();
    else{
      // A history refresh can rebuild the music panel while a listener is
      // using the tab row or browsing a show. Keep their keyboard position.
      const focused=document.activeElement;
      content.innerHTML=markup;
      listener?.mount();
      if(focused?.isConnected&&content.contains(focused)&&focused!==document.activeElement)
        focused.focus({preventScroll:true});
    }
    playlistMarkup=playlistView?markup:null;
    if(page==='sessions'&&owner())void journey?.load();
    if(page==='plans')void pricing?.show($('#pricing'),detail);
    if(page!=='home'||!$('#hero'))banners?.detach();
    updateClocks();paintPlayer(player.state());
  }
  function go(key,id='',push=true){
    films?.skip();
    resetStage();
    if(owner()&&book?.historyEnabled&&book.personalizationEnabled)films?.visit(key,id);
    sheet.close();listener?.library();page=key;detail=id;
    loadingList=false;shared=null;
    if(key==='list'&&/^user-\d+$/.test(id)&&!local.some(p=>p.id===id))void fetchShared(id);
    if(push&&owner()&&['history','home','liked','playlists','list','radio'].includes(key))void syncLibrary();
    if(page!=='search')search.value='';
    document.body.classList.toggle('searching',page==='search');
    if(push)history.pushState({page,detail,query:search.value},'',page==='home'?new URL('./',document.baseURI):
      page==='plans'?new URL('?view=plans'+(detail?'&plan='+encodeURIComponent(detail):''),document.baseURI):page==='album'?link('release',detail):page==='track'?link('track',detail):new URL(`./#${page}/${encodeURIComponent(detail)}`,document.baseURI));
    render();window.scrollTo(0,0);
    if(page==='search')search.focus();else $('#music').focus({preventScroll:true});
  }
  function openSheet(kind,title,body){
    if(kind!=='clip-settings'&&films?.showing()&&!(films.chatting()&&['lyrics','playlist','story'].includes(kind)))films.skip();
    modal=kind;
    sheet.dataset.kind=kind;
    sheet.innerHTML=`<div class="sheet-head"><h2 id="sheet-title">${esc(title)}</h2>${button('close','close','Close')}</div>${body}`;
    if(!sheet.open)sheet.showModal();
    else sheet.querySelector('.sheet-head button').focus();
    sheet.scrollTop=0;
  }
  // An open player panel follows the queue. A song menu stays on the requested recording.
  async function showLyrics(t,follow){
    if(!t||t.teaser)return;
    openSheet('lyrics','Lyrics & Credits',`<div class="lyric-song">${art(t)}${summary(t)}
      ${follow?`<div class="buttons">${button('prev','prev','Previous song')}${button('toggle','play','Play')}${button('next','next','Next song')}</div>`:''}
      </div><div id="lyric-body"><p role="status">Loading lyrics…</p></div>`);
    sheet.dataset.track=t.id;
    sheet.dataset.follow=String(follow);
    const host=$('#lyric-body');
    if(follow)paintPlayer(player.state());
    try{
      const info=await json('api/streaming-lyrics.php?'+new URLSearchParams({track_id:t.id}));
      // A closed sheet or a newer song may have replaced this request while it was in flight.
      if(!host.isConnected||info.track_id!==t.id)return;
      const translations=info.translations;
      let language=info.language;
      if(translations.length){
        try{language=new Intl.DisplayNames(['en'],{type:'language'}).of(language);}
        catch{/* Older browsers still show the published language code. */}
      }
      const choices=translations.length?`<label class="lyrics-language">Language
        <select id="lyric-language"><option value="">Original · ${esc(language)}</option>
        ${translations.map((v,i)=>`<option value="${i}">${esc(v.language)}</option>`).join('')}</select></label>`:'';
      const original=info.sections.map(item=>`<section><h3>${esc(item.label)}</h3><div dir="auto">${esc(item.text)}</div></section>`).join('');
      host.innerHTML=`${choices}<div class="lyric-copy" aria-live="polite"></div>
        <section class="song-credits"><h3>Credits</h3>${info.credits.length?
          `<ul>${info.credits.map(line=>`<li>${esc(line)}</li>`).join('')}</ul>`:
          '<p>Credits haven’t been published yet.</p>'}</section>`;
      const copy=host.querySelector('.lyric-copy');
      const show=(choice='')=>{
        copy.innerHTML=choice===''?original||'<p>Lyrics haven’t been published yet.</p>':
          `<section><h3>${esc(translations[choice].language)}</h3><div dir="auto">${esc(translations[choice].text)}</div></section>`;
      };
      show();
      if(choices)host.querySelector('select').onchange=e=>show(e.target.value);
    }catch(error){
      if(!host.isConnected)return;
      host.innerHTML='<p role="alert">Couldn’t load lyrics and credits.</p><button class="outline">Try again</button>';
      host.querySelector('button').onclick=()=>showLyrics(t,follow);
    }
  }

  function options(t){
    if(!t)return;
    selected=t;
    openSheet('more',t.title,`<div class="options">
      ${radio&&songs.length>1?`<button data-action="song-radio" data-id="${esc(t.id)}">${icon('radio')}Start radio from this song</button>`:''}
      <button data-action="lyrics" data-id="${esc(t.id)}">${icon('lyrics')}Lyrics &amp; Credits</button>
      <button data-action="add" data-id="${esc(t.id)}">${icon('list')}Add to Playlist</button>
      <button data-action="share" data-kind="track" data-id="${esc(t.id)}">${icon('share')}Share song</button>
      <button data-action="enqueue">${icon('queue')}Add to queue</button>
      <button data-action="like" data-id="${esc(t.id)}">${icon('heart')}${liked.includes(t.id)?'Remove from liked songs':'Like song'}</button>
      ${t.releaseId?`<button data-go="album" data-id="${esc(t.releaseId)}">${icon('albums')}View album</button>`:''}
      </div>`);
  }
  function deleteButton(item){
    return `<button type="button" data-action="delete" data-id="${esc(item.id)}" data-revision="${esc(item.revision)}">${icon('trash')}Delete playlist</button>`;
  }
  function playlistOptions(item){
    if(!item)return;
    const owned=local.includes(item),id=esc(item.id);
    openSheet('playlist-options',item.title,`<div class="options">
      <button data-go="list" data-id="${id}">${icon('list')}View playlist</button>
      ${fromIds(item.ids).length?`<button data-action="play-list" data-id="${id}">${icon('play')}Play all</button>`:''}
      ${owned&&item.canEdit!==false?`<button data-action="edit" data-id="${id}">${icon('edit')}Edit playlist</button>`:''}
      ${!owned||item.visibility==='public'?`<button data-action="share" data-kind="playlist" data-id="${id}">${icon('share')}Share playlist</button>`:''}
      ${owned?deleteButton(item):''}</div>`);
  }
  function confirmDelete(item,revision){
    if(!item||revision!==(item.revision||'')){
      sheet.close();repaintLibrary();notify('This playlist changed. Open it again to review.');return;
    }
    const scope=owner()?'your account':'this device';
    openSheet('confirm','Delete playlist?',`<p>Remove “${esc(item.title)}” from ${scope}? The songs will stay in the catalog.${item.visibility==='public'?' Shared links will stop working.':''}</p>
      <p role="alert"></p><div class="confirm-actions">
      <button type="button" data-action="close">Cancel</button>
      <button type="button" class="accent" data-action="confirm">Delete playlist</button></div>`);
    const confirm=$('#sheet [data-action=confirm]');
    $('#sheet .confirm-actions [data-action=close]').focus();
    // Keep the exact selection and revision, even if the sidebar refreshes during confirmation.
    confirm.onclick=async()=>{
      if(confirm.disabled||!confirm.isConnected)return;
      if(pending){$('#sheet [role=alert]').textContent='Wait for your library to finish saving, then try again.';return;}
      confirm.disabled=true;
      try{
        let saved=true;
        if(owner())await saveList('delete',item);
        else saved=deleteDeviceList(item);
        if(confirm.isConnected)sheet.close();
        if(page==='list'&&detail===item.id)go('playlists');
        else repaintLibrary();
        if(saved)notify(`Deleted “${item.title}”`);
      }catch(error){
        if(error.status===409){
          if(confirm.isConnected)sheet.close();
          if(owner())void syncLibrary();else repaintLibrary();
          notify(error.message);
        }else if(confirm.isConnected){
          $('#sheet [role=alert]').textContent=error.message;
          confirm.disabled=false;
        }else notify(error.message);
      }
    };
  }
  function playlistForm(t=null,edit=null){
    if(owner()&&!book){notify('Loading your library. Try again in a moment.');void syncLibrary();return;}
    selected=t;
    const chosen=new Set(edit?edit.ids:t?[t.id]:[]);
    const items=[...new Set([...fromIds([...chosen]),...songs])];
    openSheet('playlist',edit?'Edit Playlist':'Add Playlist',`<form id="playlist" data-edit="${esc(edit?.id)}">
      ${t&&local.length?`<label>Add to<select name="target"><option value="">Create new playlist</option>${local.map(p=>`<option value="${esc(p.id)}">${esc(p.title)}</option>`).join('')}</select></label>`:''}
      <label id="nameField">Playlist name<input autocomplete="off" name="title" value="${esc(edit?.title)}" maxlength="120" placeholder="Playlist name" required></label>
      <p class="note">${owner()?(edit?.visibility==='public'?'Anyone with the link can see changes.':'Saved to your account'):'Saved on this device only'}</p>
      <p role="alert"></p>
      <div class="section-title"><small>Add songs</small><small id="count"></small></div>
      <div class="pick">${items.map(x=>`<label>${art(x)}${summary(x)}<input type="checkbox" name="songs" value="${esc(x.id)}" ${chosen.has(x.id)?'checked':''}><span>${icon('check')}</span></label>`).join('')}</div>
      <button type="submit" class="accent">${edit?'Save changes':'Create playlist'}</button>
      ${edit?deleteButton(edit):''}</form>`);
    const form=$('#playlist');
    function recount() {
      $('#count').textContent=form.querySelectorAll('input:checked').length+' selected';
      const existing=!!form.elements.target?.value;
      $('#nameField').hidden=existing;form.elements.title.disabled=existing;
      if(!edit)form.querySelector('[type="submit"]').textContent=existing?'Add to playlist':'Create playlist';
    }
    // WebKit drops the first tap if blur rewrites the button between pointerdown and click.
    form.onchange=e=>{
      if(e.target.name==='songs'||e.target.name==='target')recount();
    };
    recount();
    form.elements.title.oninput=()=>form.elements.title.setCustomValidity('');
    form.onsubmit=async e=>{
      e.preventDefault();
      const fields=new FormData(form), value=fields.get('target'), ids=fields.getAll('songs');
      let item=edit||local.find(l=>l.id===value);
      const title=value&&item?item.title:String(fields.get('title')||'').trim();
      if(!title){form.elements.title.setCustomValidity('Enter a playlist name.');form.reportValidity();return;}
      const changes={title,ids:value&&item?[...new Set([...item.ids,...ids])]:ids};
      const submit=form.querySelector('[type=submit]');
      if(submit.disabled)return;
      submit.disabled=true;
      try{
        let saved;
        if(owner()){
          await saveList(item?'edit':'create',item,changes);saved=true;
        }else{
          if(!item){item={id:'mine-'+Date.now()};local.unshift(item);}
          Object.assign(item,changes);saved=saveLibrary();
        }
        if(form.isConnected)sheet.close();
        repaintLibrary();
        if(saved)notify(`${title} saved`);
      }catch(error){form.querySelector('[role=alert]').textContent=error.message;}
      finally{submit.disabled=false;}
    };
  }
  let queueOrder,queueIndex;
  function showQueue(){
    const s=player.state();
    queueOrder=s.order;
    queueIndex=s.index;
    openSheet('queue','Play queue',`${s.station?'<button class="back" data-go="radio">'+icon('radio')+'Stonefellow Radio · '+esc(s.station.label)+'</button>':''}<div class="buttons queue-controls">
      ${button('shuffle','shuffle','Shuffle','',`aria-pressed="${s.shuffled}"`)}
      ${button('repeat','repeat','Repeat','',`aria-pressed="${s.repeat!=='off'}"`)}
      <span>Repeat ${s.repeat}</span>${openEdition}</div><div class="queue-items">
      ${s.order.map((t,n)=>`<div class="song" ${n===s.index?'aria-current="true"':''}><button class="row-body" data-action="jump" data-index="${n}">${art(t)}${summary(t,n===s.index?'Currently listening':t.release)}</button>${n>s.index?button('remove','close','Remove '+t.title,n):''}</div>`).join('')}</div>`);
    sheet.querySelector('[aria-current]')?.scrollIntoView({block:'nearest'});
  }
  function expanded(){
    const t=current();
    if(!t)return;
    openSheet('expanded','Currently Listening',`${art(t)}${summary(t)}
      <div class="buttons">${like(t)}${button('prev','prev','Previous song')}${button('toggle','play','Play')}${button('next','next','Next song')}${t.teaser?'':button('add','list','Add to Playlist',t.id)}</div>
      <div class="buttons">${t.teaser?'':button('lyrics','lyrics','Lyrics & Credits')}${button('shuffle','shuffle','Shuffle')}${button('queue','queue','Open queue')}${button('repeat','repeat','Repeat')}</div>`);
    sheet.dataset.track=t.id;paintPlayer(player.state());
  }
  async function request(body) {
    // Only a missing or explicitly expired token requires a preparatory read.
    // A failed attempt never resubmits credentials automatically.
    if(body&&!data.csrf){
      const current=await request();
      if(Number(current.user?.id||0)!==owner()){
        data.csrf=null;
        throw new Error('Your account changed in another tab. Reload before trying again.');
      }
    }
    const viewerEpoch=epoch;
    const response=await fetch(body||!owner()?'api/auth.php':'api/auth.php?entry=agent',body?{
      method:'POST',cache:'no-store',headers:{'Content-Type':'application/json','X-CSRF-Token':data.csrf},
      body:JSON.stringify(body)
    }:{cache:'no-store'});
    const result=await response.json().catch(()=>null);
    if(!body&&viewerEpoch!==epoch)throw new Error('Account changed. Please try again.');
    if(typeof result?.ok!=='boolean'){
      // A request reference can help the site owner locate a denied request.
      // Never log credentials, form fields, the response body or session data.
      if(response.status===403){
        const ray=response.headers.get('cf-ray')||'';
        const trace=/^[a-f0-9]{12,32}(-[a-z]{3})?$/i.test(ray)?' · Ray ID '+ray:'';
        console.warn('Stoneward · '+(body?'POST':'GET')+' /api/auth.php · HTTP 403 · '+new Date().toISOString()+trace);
      }
      throw new Error(response.status===403
        ?'The server denied this account request (HTTP 403). Please try again.'
        :'The account service is unavailable. Please try again.');
    }
    if(!response.ok||!result.ok){
      if(result.error==='csrf_failed'&&viewerEpoch===epoch)data.csrf=null;
      throw new Error(result.message||'Please try again.');
    }
    if(!body&&(!result.csrf||typeof result.authenticated!=='boolean'||result.authenticated!==!!result.user?.id)){
      throw new Error('Could not verify the account. Please try again.');
    }
    if(result.csrf)data.csrf=result.csrf;
    return result;
  }
  function setViewer(user){
    films?.reset();journey?.reset();
    const before=preview();
    if(owner()&&player.state().station)player.leaveRadio();
    lineup=[];
    if(owner())stationKey='mix';
    forecast=null;videosPaused=false;listener?.reset();playlistMarkup=null;
    data.viewer=user;
    window.SFListeningTelemetry?.setOwner();
    sheet.close(); readLibrary();
    if(page==='list'||page==='liked'||page==='history'){page='home';detail='';}
    render();player.changeAccess(before);void syncLibrary();
  }
  function appearanceControls(){
    const mode=document.documentElement.dataset.streamMode;
    return `<div class="appearance-row"><span>Appearance</span>
      <div class="appearance" role="group" aria-label="Appearance">
        <button type="button" data-mode="day" aria-label="Day mode" aria-pressed="${mode==='day'}">${icon('sun')}Day</button>
        <button type="button" data-mode="night" aria-label="Night mode" aria-pressed="${mode==='night'}">${icon('moon')}Night</button>
      </div></div>`;
  }
  function auth(mode='login',intro='',plan=null){
    const register=mode==='register', reset=mode==='reset';
    const label=register?(plan?'Create account':'Create free account'):reset?'Reset password':'Sign in';
    if(plan)intro=pricing.intro(plan);
    openSheet('auth',label,`${appearanceControls()}<form id="auth">
      ${intro?`<p>${esc(intro)}</p>`:''}
      ${register?'<label>Display name<input name="display_name" autocomplete="name" maxlength="100" required></label>':''}
      <label>Email<input type="email" name="email" required autocomplete="email"></label>
      ${reset?'':`<label>Password<input type="password" name="password" required ${register?'autocomplete="new-password" minlength="10" placeholder="At least 10 characters"':'autocomplete="current-password"'}></label>`}
      ${register?'<label>Confirm password<input type="password" name="confirm" autocomplete="new-password" required></label>':''}
      <p role="alert"></p><button type="submit" class="accent">${label}</button>
      ${mode==='login'?'<button type="button" data-action="register">Create a free account</button><button type="button" data-action="reset">Forgot password?</button>':'<button type="button" data-action="login">Back to sign in</button>'}</form>
      ${plan?'':plansLink()}`);
    const form=$('#auth');
    for(const button of form.querySelectorAll('[data-action]')){
      button.onclick=e=>{e.stopPropagation();auth(button.dataset.action,'',plan);};
    }
    form.onsubmit=async e=>{
      e.preventDefault();const submit=form.querySelector('[type="submit"]');
      if(submit.disabled)return;
      submit.disabled=true;
      try{
        const entry=plan&&register?{entry:'streaming_plans',plan_id:plan.id,monthly_price_cents:plan.monthly_price_cents}:{entry:'live_streaming'};
        const result=await request({...entry,action:reset?'request_password_reset':mode,...Object.fromEntries(new FormData(form))});
        if(reset){form.querySelector('[role="alert"]').textContent=result.message;return;}
        if(plan&&register)pricing.delivery(result.user.id,result.verification_status);
        setViewer(result.user);notify(register?'Account created':'Signed in');
      }catch(error){
        form.querySelector('[role="alert"]').textContent=error.message;
      }finally{submit.disabled=false;}
    };
  }
  async function pronunciation(){
    const uid=owner();
    if(!uid)return;
    openSheet('pronunciation','Name pronunciation',`<form id="nameReading" autocomplete="off">
      <label>How should the artist say your first name?
        <input maxlength="32" spellcheck="false" autocapitalize="off" placeholder="Example · Ah-ree" disabled>
      </label>
      <p class="note">Runway receives this spelling for new personal video messages when it fits the speech budget. Your display name stays the same. Save an empty field to clear it.</p>
      <p role="status">Loading…</p>
      <button class="accent" type="submit" disabled>Save pronunciation</button>
      <button type="button" data-action="account">Back to account</button>
    </form>`);
    const form=$('#nameReading'),field=form.querySelector('input');
    const status=form.querySelector('[role=status]'),save=form.querySelector('[type=submit]');
    async function update(value){
      save.disabled=field.disabled=true;
      if(value!==undefined)status.textContent='Saving…';
      try{
        if(!data.csrf)await request();
        if(owner()!==uid||!form.isConnected)return;
        const result=await json('api/streaming-stage.php',{owner:uid,action:'pronunciation',value});
        if(owner()!==uid||!form.isConnected)return;
        field.value=result.value;
        field.placeholder=result.first||'Account name unavailable';
        if(!result.first){status.textContent='Set a first name in your account to use this setting.';return;}
        status.textContent=value===undefined?'':result.value?'Pronunciation saved.':'Using your account name.';
      }catch(error){
        status.textContent=error.message;
        if(value===undefined)return;
      }
      save.disabled=field.disabled=false;
    }
    form.onsubmit=e=>{e.preventDefault();if(!save.disabled)void update(field.value.trim());};
    await update();
  }
  function account(){
    if(!data.viewer){auth('login','',pricing?.selection());return;}
    const draft=data.viewer.agentAccess?' Ask Agent opens a draft for you to review before sending.':'';
    const videos=songMessages()?'<p class="note">Personal videos use your listening activity and profile preferences. Your replies can guide messages for 30 days. You can choose to remember your taste for 180 days in Listening preferences.'+draft+' Runway receives your first name for the voiceover. Turning off listening history or personalization disables these messages.</p>':'';
    const photos=listener?`<button data-action="likeness">${icon('portrait')}Likeness photos</button>`:'';
    const experience=listener?`<button data-action="experience">${icon('agent')}Video preferences</button>`:'';
    const memory=journey?`<button data-action="preferences">${icon('sessions')}Listening preferences</button>`:'';
    openSheet('account',data.viewer.display_name,`${appearanceControls()}${videos}<div class="options">${photos}${experience}${memory}<a class="plans-link" href="vp3-connections.php" target="_blank" rel="noopener noreferrer">${icon('launch')}VP3 Connections</a><button data-action="pronunciation">${icon('lyrics')}Name pronunciation</button>${plansLink()}<button data-go="playlists">${icon('list')}Playlists</button><button data-go="history">${icon('clock')}Listening history</button><button data-action="logout">Sign out</button></div>`);
  }
  function tick(s){
    const seek=$('#seek'),max=s.duration||1;
    $('#duration').textContent=time(s.duration);$('#position').textContent=time(s.position);
    seek.max=max;seek.value=Math.min(s.position,max);
    seek.style.setProperty('--pct',Math.min(100,s.position/max*100)+'%');
    seek.setAttribute('aria-valuetext',time(s.position)+' of '+time(s.duration));
    seek.disabled=!s.track||s.locked;
  }
  let painted='';
  function paintPlayer(s){
    const t=s.track;
    if(!t){$('#player').querySelectorAll('button,input').forEach(b=>b.disabled=true);$('#playing').textContent='No song selected';return;}
    if($('#play').disabled)$('#player').querySelectorAll('button,input').forEach(b=>b.disabled=false);
    $('#player [data-action=lyrics]').hidden=!!t.teaser;
    if(page==='radio'&&radio)paintRadio(s);
    if(sheet.open&&modal==='queue'&&(queueOrder!==s.order||queueIndex!==s.index))showQueue();
    const radioLink=$('#rail [data-go=radio]');
    if(radioLink)radioLink.classList.toggle('tuned',!!s.station);
    if(sheet.open&&modal==='lyrics'&&sheet.dataset.follow==='true'&&sheet.dataset.track!==t.id){
      if(t.teaser)sheet.close();else void showLyrics(t,true);
    }
    if(sheet.open&&modal==='expanded'&&sheet.dataset.track!==t.id){expanded();return;}
    const key=[t.id,t.releaseId,t.artwork,s.preview,s.locked,liked.includes(t.id),!!audio.getAttribute('src')].join(':');
    if(key!==painted || ($('#hero') && !$('#hero').firstChild)){
      painted=key;
      $('#playing').classList.toggle('preview',s.preview);
      $('#playing').innerHTML=`<button data-action="expand" class="row-body" aria-label="Currently Listening · ${esc(t.title)}">${art(t)}${summary(t,t.teaser?'Release preview':s.restricted?'Sign in to play':s.preview?'Preview · '+(s.locked?'Sign in to continue':'60 sec'):t.release)}</button>${like(t)}`;
      if($('#hero')&&!films?.showing()){
        $('#hero').innerHTML=hero(t);
        if(rehearsal)for(const button of document.querySelectorAll('#hero .hero-actions button'))button.inert=true;
      }
    }
    if(banners&&$('#hero')){
      const history=book?.historyEnabled&&book.personalizationEnabled&&book.owner===owner()
        ?[...new Set(book.history.map(h=>h.track))].slice(0,5):[];
      banners.update($('#hero'),t.id,!!audio.getAttribute('src')||s.playing||s.waiting,history,owner());
    }
    updateFilm();
    document.querySelectorAll('[data-action="toggle"]').forEach(b=>{
      const text=s.playing||s.waiting?'Pause':s.locked?'Sign in':'Play';
      const label=b.closest('#hero')&&s.preview&&text==='Play'?'Preview':text;
      b.setAttribute('aria-label',label);
      b.innerHTML=icon(s.playing||s.waiting?'pause':'play')+(b.closest('#hero,#radio-stage')?label:'');
    });
    document.querySelectorAll('[data-action="shuffle"]').forEach(b=>b.setAttribute('aria-pressed',s.shuffled));
    document.querySelectorAll('[data-action="repeat"]').forEach(b=>{
      b.setAttribute('aria-pressed',s.repeat!=='off');b.title='Repeat '+s.repeat;
      b.dataset.repeat=s.repeat;
    });
    const lead=$('[data-lead-clip]');
    if(lead){
      const active=lead.dataset.leadClip===t.id&&(s.playing||s.waiting);
      lead.innerHTML=icon(active?'pause':'play')+(active?'Pause preview':'Play preview');
    }
    document.querySelectorAll('[data-teaser]').forEach(b=>{
      const active=b.dataset.teaser===t.id&&(s.playing||s.waiting);
      b.innerHTML=icon(active?'pause':'play')+(active?'Pause':'Preview');
      b.setAttribute('aria-pressed',active);
    });
    document.querySelectorAll('[data-song]').forEach(row=>{
      const active=page!=='radio'&&row.dataset.song===t.id&&(s.playing||s.waiting);
      row.classList.toggle('active',active);
      const control=row.querySelector('.row-play');
      if(control.dataset.active!==String(active)){
        control.dataset.active=String(active);
        control.innerHTML=icon(active?'pause':'play');
        const label=(active?'Pause ':'Play ')+byId.get(row.dataset.song).title;
        control.setAttribute('aria-label',label);row.querySelector('.row-body').setAttribute('aria-label',label);
      }
    });
  }
  // Leave account sync, navigation, library edits and normal playback controls outside the test frame.
  if(rehearsal){
    render();
    player.publish();
    rehearsal.mount(player,films);
    return;
  }
  sheet.addEventListener('click',e=>{
    if(e.target===sheet){
      const box=sheet.getBoundingClientRect();
      if(e.clientX<box.left || e.clientX>box.right || e.clientY<box.top || e.clientY>box.bottom)sheet.close();
    }
  });
  sheet.addEventListener('close',()=>{if(!sheet.open){modal='';sheet.replaceChildren();films?.resumeChat();}});
  document.addEventListener('click',async e=>{
    // The browser follows a plain link. No public track, cookies for a
    // second origin or listening position are passed to the file reader.
    if(e.target.closest('a[data-open-vp3]')){player.pause();return;}
    const btn=e.target.closest('button,a[data-go]');
    if(!btn||btn.disabled)return;
    if(btn.tagName==='A'){
      if(e.metaKey||e.ctrlKey||e.shiftKey||e.altKey||e.button!==0)return;
      e.preventDefault();
    }
    const {action,go:dest,id='',group,index}=btn.dataset;
    if(dest){go(dest,id);return;}
    try{switch(action){
      case 'unsubscribe':
        btn.disabled=true;
        try{
          const result=await json('api/newsletter.php',{action:'unsubscribe',token:unsubscribeToken});
          unsubscribeToken='';sheet.close();notify(result.message);
        }catch(error){$('#sheet [role=alert]').textContent=error.message;btn.disabled=false;}
        break;
      case 'resume':if(byId.has(id))player.select([byId.get(id)],0,Number(btn.dataset.at));break;
      case 'share':await share(btn.dataset.kind,id);break;
      case 'older':await syncLibrary(true);break;
      case 'clear-history':
        if(confirm('Clear your listening history and saved positions across all devices?')){
          await mutate({action:'clear_all'},'api/listening-history.php');
          films?.reset();journey?.reset();listener?.clearCollection();window.SFListeningTelemetry?.privacyChanged();await syncLibrary();
        }
        break;
      case 'import-device':
        if(confirm('Add your saved playlists and likes from this account on this device to your account library?'))await importDevice();
        break;
      case 'visibility':{
        const item=local.find(l=>l.id===detail);
        if(!item||pending)return;
        const makePublic=item.visibility!=='public';
        if(confirm(makePublic?'Make this playlist public? Anyone with its link can see its name, description and songs.':'Make this playlist private? Shared links will stop working.')){
          await saveList('visibility',item,{visibility:makePublic?'public':'private',confirmed:true});
          repaintLibrary();notify(makePublic?'Public playlist. Tap Share for a link.':'Playlist is private');
        }
        break;
      }
      case 'lyrics':void showLyrics(id?byId.get(id):current(),!id);break;
      case 'song-radio':{
        const channel=radio.station('song:'+id);
        startRadio(channel,channel.mix());break;
      }
      case 'play-radio':startRadio(radio.station(stationKey),lineup);break;
      case 'refresh-radio':
        lineup=radio.station(stationKey).mix(lineup.slice(0,1));paintPlayer(player.state());break;
      case 'stop-radio':player.leaveRadio(true);break;
      case 'select':{
        if(page==='radio'){
          if(player.state().station)player.start(player.state().index+1+Number(index));
          else{
            const picked=lineup[1+Number(index)];
            startRadio(radio.station(stationKey),[picked,...lineup.filter(t=>t!==picked)]);
          }
          break;
        }
        const t=groups[group]?.[index];
        if(!t)return;
        if(t.id===current()?.id&&audio.getAttribute('src')&&!audio.ended&&!player.state().locked)player.toggle();
        else player.select(groups[group],Number(index));
        break;
      }
      case 'all':player.select(groups[0]||[]);break;
      case 'toggle':player.toggle();break;
      case 'prev':player.step(-1);break;
      case 'next':player.step(1);break;
      case 'shuffle':case 'repeat':
        if(action==='shuffle')player.shuffle();else player.cycle();
        if(sheet.open&&modal==='queue')showQueue();
        break;
      case 'mute':
        audio.muted=!audio.muted;
        btn.innerHTML=icon(audio.muted?'mute':'volume');
        btn.setAttribute('aria-label',audio.muted?'Unmute':'Mute');
        break;
      case 'vinyl-request': {
        const album=data.releases.find(a=>a.id===id&&a.type==='album');
        if(!album)return;
        const viewer=owner();
        if(!viewer){auth('login','Sign in to request an album on vinyl.');break;}
        if(!data.csrf&&Number((await request()).user?.id)!==viewer)throw new Error('Your account changed. Please reload.');
        const {request:entry,new_id}=await json('api/vinyl-requests.php',{action:'review',release_id:id});
        if(viewer!==owner())return;
        openSheet('vinyl-request',album.title,`<p>${entry?(entry.status==='accepted'?'You are on the vinyl waitlist.':'Your vinyl request is pending review.'):'Let the artist know you want this album on vinyl.'} No order, payment or pressing is reserved.</p><button type="button" class="primary" id="vinylRequestConfirm">${entry?'Withdraw request':'Request vinyl'}</button>`);
        const submit=sheet.querySelector('#vinylRequestConfirm');
        submit.onclick=async()=>{
          if(submit.disabled||!submit.isConnected||viewer!==owner())return;
          submit.disabled=true;
          try{
            await json('api/vinyl-requests.php',{action:entry?'withdraw':'request',release_id:id,id:entry?.id||new_id,revision:entry?.revision||0,confirmed:true});
            if(viewer!==owner())return;
            if(submit.isConnected)sheet.close();
            notify(entry?'Vinyl request withdrawn.':'Vinyl request saved.');
          }catch(error){submit.disabled=false;notify(error.message);}
        };
        break;
      }
      case 'like-album':
        if(!data.releases.some(a=>a.id===id)||pending)return;
        if(owner())await mutate({action:'favorite',type:'release',id,favorite:!likedAlbums.includes(id)});
        likedAlbums=likedAlbums.includes(id)?likedAlbums.filter(x=>x!==id):[id,...likedAlbums];
        if(!owner())saveLibrary();
        paintLikes();break;
      case 'like':
        if(!byId.has(id)||pending)return;
        if(owner())await mutate({action:'favorite',id,favorite:!liked.includes(id)});
        liked=liked.includes(id)?liked.filter(x=>x!==id):[id,...liked];
        if(!owner())saveLibrary();
        if(modal==='more')sheet.close();
        if(page==='liked')render();
        paintLikes();
        paintPlayer(player.state());break;
      case 'more':options(byId.get(id));break;
      case 'add':playlistForm(byId.get(id));break;
      case 'create':playlistForm();break;
      case 'playlist-options':playlistOptions(findPlaylist(id));break;
      case 'play-list':{
        const item=findPlaylist(id);
        if(item){sheet.close();player.select(fromIds(item.ids));}
        break;
      }
      case 'edit':{
        const item=local.find(p=>p.id===id);
        if(item&&item.canEdit!==false)playlistForm(null,item);
        break;
      }
      case 'delete':confirmDelete(local.find(p=>p.id===id),btn.dataset.revision);break;
      case 'enqueue':sheet.close();player.append(selected);break;
      case 'queue':showQueue();break;
      case 'jump':sheet.close();player.start(Number(index));break;
      case 'remove':player.remove(Number(id));showQueue();break;
      case 'expand':expanded();break;
      case 'stage':
        stageManual=true;
        if(films?.showing()){films.skip();setStage(false);break;}
        setStage(!stageOpen);
        break;
      case 'close':sheet.close();break;
      case 'search':go(page==='search'?'home':'search');break;
      case 'menu':openSheet('nav','Library',navigation());break;
      case 'back':case 'forward':{
        const strip=$('.strip');
        strip.scrollBy({left:strip.clientWidth*(action==='back'?-1:1),behavior:'smooth'});break;
      }
      case 'account':account();break;
      case 'likeness':listener?.photos();break;
      case 'experience':listener?.experience();break;
      case 'preferences':void journey?.preferences();break;
      case 'pronunciation':await pronunciation();break;
      case 'login':auth('login');break;
      case 'logout':
        btn.disabled=true;
        try{await request({action:'logout'});data.csrf=null;setViewer(null);}
        catch{btn.disabled=false;btn.textContent='Could not sign out. Retry';}
        break;
      case 'retry':location.reload();break;
    }}catch(error){
      if(sheet.open)sheet.close();
      notify(error.message);
      if(error.status===409)void syncLibrary();
    }
  });
  search.addEventListener('input',()=>{
    if(page!=='search')go('search');
    else{listener?.library();render();}
    history.replaceState({page,detail,query:search.value},'');
  });
  search.addEventListener('keydown',e=>{if(e.key==='Escape'){e.preventDefault();go('home');}});
  $('#seek').oninput=e=>player.seek(+e.target.value);
  $('#volume').oninput=e=>{
    audio.volume=Number(e.target.value);audio.muted=false;
    e.target.style.setProperty('--pct',audio.volume*100+'%');
    const b=$('[data-action="mute"]');b.innerHTML=icon('volume');b.setAttribute('aria-label','Mute');
  };
  document.addEventListener('keydown',e=>{
    if(sheet.open||e.target.closest('button,input,textarea,select,a')||e.metaKey||e.ctrlKey||e.altKey)return;
    if(e.code==='Space'){e.preventDefault();if(!e.repeat)player.toggle();}
    if(e.key==='/'){e.preventDefault();go('search');}
  });
  function route(state) {
    if(state?.page){search.value=state.query||'';go(state.page,state.detail,false);return;}
    const query=new URLSearchParams(location.search);
    if(query.get('view')==='plans'){go('plans',query.get('plan')||'',false);return;}
    const hash=location.hash.slice(1).split('/');
    if(['sessions','radio','albums','album','list','playlists','songs','new','liked','search','upcoming','history','track'].includes(hash[0])){
      let id='';try{id=decodeURIComponent(hash[1]||'');}catch{}
      go(hash[0],id,false);return;
    }
    const initial={release:'album',releases:'albums',music:'songs',search:'search',track:'track',playlist:'list'};
    go(initial[data.route.view]||'home',data.route.id,false);
  }
  window.addEventListener('popstate',e=>route(e.state));
  let checkingViewer=false;
  async function refreshViewer(){
    // A restored tab can emit pageshow and visibilitychange together.
    if(document.hidden||checkingViewer)return;
    checkingViewer=true;
    try{
      const update=window.SFVP3Music?.refreshHosted?.(data.tracks);
      if(update)void update.then(changed=>player.hostingChanged(changed)).catch(()=>{});
      const result=await request();
      if(result.user?.id!=data.viewer?.id)setViewer(result.user);
      else{
        if(page==='plans'&&!sheet.open)pricing?.refresh();
        if(owner()){
          // Several restore/focus events can follow one return from another tab.
          // Authentication and hosted source validation above remain unconditional.
          if(typeof result.agentAccess==='boolean')updateAgent(result.agentAccess);
          // Revalidate privacy on return. Coalesce only optional inbox refreshes.
          void syncLibrary();
          if(Date.now()-lastViewerExtras>=3000){lastViewerExtras=Date.now();listener?.refresh();}
        }
      }
      if(page==='list'&&shared)void fetchShared(detail);
      if(stageOpen)updateFilm();
    }catch{/* Browsing and playback do not depend on an account refresh. */}
    finally{checkingViewer=false;}
  }
  document.addEventListener('visibilitychange',refreshViewer);
  window.addEventListener('pageshow',e=>{if(e.persisted)refreshViewer();});
  readLibrary();route(history.state);player.publish();void syncLibrary();
  let unsubscribeToken=new URL(location.href).searchParams.get('unsubscribe');
  if(unsubscribeToken){
    history.replaceState({page,detail},'',new URL('./',document.baseURI));
    openSheet('unsubscribe','Stonefellow newsletter','<p>Stop receiving Stonefellow newsletter emails?</p><p role="alert"></p><button class="accent" data-action="unsubscribe">Unsubscribe</button>');
  }
  if(data.upcoming.length)setInterval(updateClocks,1000);
  if('serviceWorker' in navigator)navigator.serviceWorker.register('service-worker.js',{updateViaCache:'none'}).catch(()=>{});
})();
