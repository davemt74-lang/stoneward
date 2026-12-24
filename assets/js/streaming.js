(() => {
  'use strict';
  const $=s=>document.querySelector(s);
  const data=JSON.parse($('#library').textContent);
  const audio=$('#persistentAudio'), sheet=$('#sheet'), content=$('#content'), search=$('#find');
  const esc=value=>String(value??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const icons={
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
    volume:'M3 9h4l5-4v14l-5-4H3zM16 8q4 4 0 8M19 5q6 7 0 14',
    mute:'M3 9h4l5-4v14l-5-4H3zM17 9l5 6m0-6-5 6',
    expand:'M3 9V3h6M15 3h6v6M21 15v6h-6M9 21H3v-6',close:'M5 5l14 14M5 19 19 5',
    more:'M5 12h.1M12 12h.1M19 12h.1',check:'M4 12l5 5L20 6',
    bars:'M4 16v-4m5 4V5m6 11V8m5 8v-6',list:'M3 5h18M3 11h10M3 17h7M18 13v8m-4-4h8'
  };
  const icon=name=>`<svg aria-hidden="true" viewBox="0 0 24 24" class="i i-${name}"><path d="${icons[name]}"/></svg>`;
  document.querySelectorAll('[data-icon]').forEach(el=>el.innerHTML=icon(el.dataset.icon));
  const button=(action,glyph,label,id='',extra='')=>`<button data-action="${action}" data-id="${esc(id)}" aria-label="${esc(label)}" title="${esc(label)}" ${extra}>${icon(glyph)}</button>`;
  const time=s=>`${Math.floor((s||0)/60)}:${String(Math.floor((s||0)%60)).padStart(2,'0')}`;
  const byId=new Map(data.tracks.map(t=>[t.id,t]));
  const fromIds=ids=>ids.map(id=>byId.get(id)).filter(Boolean);
  const recent=(a,b)=>String(b.date).localeCompare(String(a.date));
  const songs=[...data.tracks].sort(recent);
  const albums=[...data.releases];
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
  const latest=albums.map(a=>byId.get(a.ids.includes(a.featured)?a.featured:a.ids[0])).filter(Boolean);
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
  function readLibrary(){
    local=[];liked=[];
    try {
      const library=JSON.parse(localStorage.getItem(storeKey())||'{}');
      if(Array.isArray(library.lists))local=library.lists.filter(x=>typeof x?.id==='string'&&typeof x.title==='string'&&Array.isArray(x.ids));
      if(Array.isArray(library.likes))liked=library.likes.filter(id=>byId.has(id));
    } catch { notify('Playlists are available for this visit only.'); }
  }
  function saveLibrary(){
    try {localStorage.setItem(storeKey(),JSON.stringify({lists:local,likes:liked}));return true;}
    catch {notify('Storage unavailable. Changes will last for this visit only.');return false;}
  }
  const lists=()=>[...local,...data.artist];
  const player=window.StonefellowStreamingPlayer.create({
    audio,catalog:songs,preview,update:paintPlayer,tick,notify,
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
  const summary=(t,subtitle)=>`<span class="summary"><strong>${esc(t.title)}</strong><small>${esc(subtitle||t.release||'Single')}</small></span>`;
  const like=t=>button('like','heart','Like '+t.title,t.id,`aria-pressed="${liked.includes(t.id)}"`);
  const nav=[['home','Home','home'],['new','New Releases','new'],['albums','Albums','albums'],['songs','Songs','songs'],['liked','Liked Songs','heart']];
  const newList=()=>`<button class="outline" data-action="create">${icon('plus')}Add Playlist</button>`;
  function listTiles(items){
    return items.map(p=>`<button class="list-tile" data-go="list" data-id="${esc(p.id)}">${art(fromIds(p.ids)[0]||p)}${summary(p,p.ids.length+' song'+(p.ids.length===1?'':'s'))}${icon('right')}</button>`).join('');
  }
  function navigation(){
    return `<nav aria-label="Music">${nav.map(([id,title,g])=>`<button data-go="${id}" ${id===page?'aria-current="page"':''}>${icon(g)}${title}</button>`).join('')}</nav>
      <div class="section-title"><button data-go="playlists">Playlists</button>${button('create','plus','New playlist')}</div>
      ${newList()}${listTiles(lists())}`;
  }
  const empty=message=>`<p class="empty">${esc(message)}</p>`;
  function rail(){
    $('#rail').innerHTML=navigation();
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
  function hero(t){
    const active=!!audio.getAttribute('src');
    return `<div class="hero-text"><div class="eyebrow">${icon('bars')}${active?'Currently Listening':'Featured Song'}</div>
      <h1>${esc(t.title)}</h1><p>${esc(t.release||'Single')} &nbsp;·&nbsp; Stonefellow</p>
      <div class="hero-actions">${!active?`<button class="accent" data-action="toggle">${icon('play')}${preview()?'Preview':'Play'}</button>`:''}
      ${like(t)}<button data-action="add" class="${active?'accent':'outline'}" data-id="${esc(t.id)}">${icon('plus')}Add to Playlist</button>
      ${button('more','more','Song options',t.id)}</div></div>`;
  }
  function home(){
    if(data.unavailable)return empty('The music library could not load.')+'<button class="outline" data-action="retry">Try again</button>';
    if(!songs.length)return empty('No songs have been published yet.');
    const discs=recordAlbums.length?recordAlbums:albums;
    return `<div id="hero">${hero(current())}</div><div class="pad">
      ${heading('New Releases',seeAll('new'))}${rows(latest.slice(0,3),'highlights')}
      ${discs.length?heading('Albums',`<div class="arrows">${button('back','left','Scroll albums left')}${button('forward','right','Scroll albums right')}</div>`)+albumTiles(discs,true):''}
      ${heading('Playlists',newList())}<div class="tiles">${listTiles(lists())||empty('Create a playlist to save your favorite songs on this device.')}</div>
      ${heading('Songs',seeAll('songs'))}${rows(songs.slice(0,8))}</div>`;
  }
  function detailPage(){
    const album=page==='album', item=(album?albums:lists()).find(i=>i.id===detail);
    if(!item)return empty('This collection is unavailable.');
    const items=fromIds(item.ids);
    const canEdit=!album&&local.includes(item);
    return `<button class="back" data-go="${album?'albums':'playlists'}">${icon('left')}${album?'Albums':'Playlists'}</button>
      <div class="detail">${art(album?item:items[0]||item)}<div><small>${album?esc(item.type):canEdit?'On this device':'Artist playlist'}</small>
      <h1>${esc(item.title)}</h1><p>${items.length} song${items.length===1?'':'s'}${item.date?' · '+esc(item.date):''}</p>
      <div class="hero-actions">${items.length?`<button class="accent" data-action="all">${icon('play')}Play all</button>`:''}
      ${canEdit?`<button class="outline" data-action="edit">Edit playlist</button>`:''}</div></div></div>${rows(items)}`;
  }
  function listing(){
    if(page==='list'||page==='album')return detailPage();
    if(page==='playlists')return heading('Playlists',newList())+`<div class="tiles">${listTiles(lists())||empty('Create your first playlist on this device.')}</div>`;
    if(page==='albums')return heading('Albums')+(albums.length?albumTiles(recordAlbums.length?recordAlbums:albums):empty('No albums available yet.'));
    if(page==='search'){
      const query=search.value.toLowerCase().trim();
      const matches=t=>t.title.toLowerCase().includes(query);
      const albumsFound=albums.filter(matches), listsFound=lists().filter(matches), found=songs.filter(t=>matches(t)||t.release.toLowerCase().includes(query));
      return heading('Search')+(query?
        ((albumsFound.length?heading('Albums')+albumTiles(albumsFound):'')+
         (listsFound.length?heading('Playlists')+listTiles(listsFound):'')+
         (found.length?heading('Songs')+rows(found):'')||empty('No matches. Try another title.')):empty('Search by song, album or playlist name.'));
    }
    const items=page==='liked'?fromIds(liked):page==='new'?latest:songs;
    return heading(nav.find(n=>n[0]===page)?.[1]||'Songs')+(items.length?rows(items):empty(page==='liked'?'Tap the heart on a song to save it here.':'No songs available yet.'));
  }
  function render(){
    groups=[];rail();
    content.innerHTML=page==='home'?home():`<div class="pad subpage">${listing()}</div>`;
    paintPlayer(player.state());
  }
  function go(key,id='',push=true){
    sheet.close();page=key;detail=id;
    if(page!=='search')search.value='';
    document.body.classList.toggle('searching',page==='search');
    render();window.scrollTo(0,0);
    if(push)history.pushState({page,detail,query:search.value},'',page==='home'?new URL('./',document.baseURI):`#${page}/${encodeURIComponent(detail)}`);
    if(page==='search')search.focus();else $('#music').focus({preventScroll:true});
  }
  function openSheet(kind,title,body){
    modal=kind;
    sheet.dataset.kind=kind;
    sheet.innerHTML=`<div class="sheet-head"><h2 id="sheet-title">${esc(title)}</h2>${button('close','close','Close')}</div>${body}`;
    if(!sheet.open) sheet.showModal();
    sheet.scrollTop=0;
  }
  function options(t){
    if(!t)return;
    selected=t;
    openSheet('more',t.title,`<div class="options">
      <button data-action="add" data-id="${esc(t.id)}">${icon('list')}Add to Playlist</button>
      <button data-action="enqueue">${icon('queue')}Add to queue</button>
      <button data-action="like" data-id="${esc(t.id)}">${icon('heart')}${liked.includes(t.id)?'Remove from liked songs':'Like song'}</button>
      ${t.releaseId?`<button data-go="album" data-id="${esc(t.releaseId)}">${icon('albums')}View album</button>`:''}
      </div>`);
  }
  function playlistForm(t=null,edit=null){
    selected=t;
    const chosen=new Set(edit?edit.ids:t?[t.id]:[]);
    const items=[...new Set([...fromIds([...chosen]),...songs])];
    openSheet('playlist',edit?'Edit Playlist':'Add Playlist',`<form id="playlist" data-edit="${esc(edit?.id)}">
      ${t&&local.length?`<label>Add to<select name="target"><option value="">Create new playlist</option>${local.map(p=>`<option value="${esc(p.id)}">${esc(p.title)}</option>`).join('')}</select></label>`:''}
      <label id="nameField">Playlist name<input autocomplete="off" name="title" value="${esc(edit?.title)}" maxlength="80" placeholder="Playlist name" required></label>
      <p class="note">Saved on this device only</p>
      <div class="section-title"><small>Add songs</small><small id="count"></small></div>
      <div class="pick">${items.map(x=>`<label>${art(x)}${summary(x)}<input type="checkbox" name="songs" value="${esc(x.id)}" ${chosen.has(x.id)?'checked':''}><span>${icon('check')}</span></label>`).join('')}</div>
      <button type="submit" class="accent">${edit?'Save changes':'Create playlist'}</button>
      ${edit?'<button type="button" data-action="delete">Delete playlist</button>':''}</form>`);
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
    form.onsubmit=e=>{
      e.preventDefault();
      const fields=new FormData(form), value=fields.get('target'), ids=fields.getAll('songs');
      let item=edit||local.find(l=>l.id===value);
      if(value&&item){
        item.ids=[...new Set([...item.ids,...ids])];
      }else{
        const title=String(fields.get('title')||'').trim();
        if(!title){form.elements.title.setCustomValidity('Enter a playlist name.');form.reportValidity();return;}
        if(!item){item={id:'mine-'+Date.now()};local.unshift(item);}
        Object.assign(item,{title,ids});
      }
      const saved=saveLibrary();sheet.close();render();
      if(saved)notify(`${item.title} saved`);
    };
  }
  function showQueue(){
    const s=player.state();
    openSheet('queue','Play queue',`<div class="buttons queue-controls">
      ${button('shuffle','shuffle','Shuffle','',`aria-pressed="${s.shuffled}"`)}
      ${button('repeat','repeat','Repeat','',`aria-pressed="${s.repeat!=='off'}"`)}
      <span>Repeat ${s.repeat}</span></div><div class="queue-items">
      ${s.order.map((t,n)=>`<div class="song" ${n===s.index?'aria-current="true"':''}><button class="row-body" data-action="jump" data-index="${n}">${art(t)}${summary(t,n===s.index?'Currently listening':t.release)}</button>${n>s.index?button('remove','close','Remove '+t.title,n):''}</div>`).join('')}</div>`);
    sheet.querySelector('[aria-current]')?.scrollIntoView({block:'nearest'});
  }
  function expanded(){
    const t=current();
    if(!t)return;
    openSheet('expanded','Currently Listening',`${art(t)}${summary(t)}
      <div class="buttons">${like(t)}${button('prev','prev','Previous song')}${button('toggle','play','Play')}${button('next','next','Next song')}${button('add','list','Add to Playlist',t.id)}</div>
      <div class="buttons">${button('shuffle','shuffle','Shuffle')}${button('queue','queue','Open queue')}${button('repeat','repeat','Repeat')}</div>`);
    sheet.dataset.track=t.id;paintPlayer(player.state());
  }
  async function request(body) {
    const response=await fetch('api/auth.php',body?{
      method:'POST',cache:'no-store',headers:{'Content-Type':'application/json','X-CSRF-Token':data.csrf},
      body:JSON.stringify(body)
    }:{cache:'no-store'});
    const result=await response.json();
    if(result.csrf)data.csrf=result.csrf;
    if(!response.ok||!result.ok)throw new Error(result.message||'Please try again.');
    return result;
  }
  function setViewer(user){
    const before=preview();
    data.viewer=user;
    sheet.close(); readLibrary();
    if(page==='list'||page==='liked'){page='home';detail='';}
    render();player.changeAccess(before);
  }
  function auth(mode='login',intro=''){
    const register=mode==='register', reset=mode==='reset';
    const label=register?'Create free account':reset?'Reset password':'Sign in';
    openSheet('auth',label,`<form id="auth">
      ${intro?`<p>${esc(intro)}</p>`:''}
      ${register?'<label>Display name<input name="display_name" autocomplete="name" maxlength="100" required></label>':''}
      <label>Email<input type="email" name="email" required autocomplete="email"></label>
      ${reset?'':`<label>Password<input type="password" name="password" required ${register?'autocomplete="new-password" minlength="10" placeholder="At least 10 characters"':'autocomplete="current-password"'}></label>`}
      ${register?'<label>Confirm password<input type="password" name="confirm" autocomplete="new-password" required></label>':''}
      <p role="alert"></p><button type="submit" class="accent">${label}</button>
      ${mode==='login'?'<button type="button" data-action="register">Create a free account</button><button type="button" data-action="reset">Forgot password?</button>':'<button type="button" data-action="login">Back to sign in</button>'}</form>`);
    const form=$('#auth');
    form.onsubmit=async e=>{
      e.preventDefault();const submit=form.querySelector('[type="submit"]');
      if(submit.disabled)return;
      submit.disabled=true;
      try{
        if(!data.csrf)await request();
        const result=await request({entry:'live_streaming',action:reset?'request_password_reset':mode,...Object.fromEntries(new FormData(form))});
        if(reset){form.querySelector('[role="alert"]').textContent=result.message;return;}
        setViewer(result.user);notify('Signed in');
      }catch(error){
        form.querySelector('[role="alert"]').textContent=error instanceof SyntaxError?'Sign in unavailable. Please try again.':error.message;
        data.csrf=null;
      }finally{submit.disabled=false;}
    };
  }
  function account(){
    if(!data.viewer){auth();return;}
    openSheet('account',data.viewer.display_name,`<div class="options"><button data-go="playlists">${icon('list')}Playlists</button><button data-action="logout">Sign out</button></div>`);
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
    if(sheet.open&&modal==='expanded'&&sheet.dataset.track!==t.id){expanded();return;}
    const key=[t.id,s.preview,s.locked,liked.includes(t.id),!!audio.getAttribute('src')].join(':');
    if(key!==painted || ($('#hero') && !$('#hero').firstChild)){
      painted=key;
      $('#playing').classList.toggle('preview',s.preview);
      $('#playing').innerHTML=`<button data-action="expand" class="row-body" aria-label="Currently Listening · ${esc(t.title)}">${art(t)}${summary(t,s.restricted?'Sign in to play':s.preview?'Preview · '+(s.locked?'Sign in to continue':'60 sec'):t.release)}</button>${like(t)}`;
      if($('#hero'))$('#hero').innerHTML=hero(t);
    }
    document.querySelectorAll('[data-action="toggle"]').forEach(b=>{
      const text=s.playing||s.waiting?'Pause':s.locked?'Sign in':'Play';
      b.setAttribute('aria-label',text);
      b.innerHTML=icon(s.playing||s.waiting?'pause':'play')+(b.closest('#hero')?(s.preview?'Preview':text):'');
    });
    document.querySelectorAll('[data-action="shuffle"]').forEach(b=>b.setAttribute('aria-pressed',s.shuffled));
    document.querySelectorAll('[data-action="repeat"]').forEach(b=>{
      b.setAttribute('aria-pressed',s.repeat!=='off');b.title='Repeat '+s.repeat;
      b.dataset.repeat=s.repeat;
    });
    document.querySelectorAll('[data-song]').forEach(row=>{
      const active=row.dataset.song===t.id&&(s.playing||s.waiting);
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
  sheet.addEventListener('click',e=>{
    if(e.target===sheet){
      const box=sheet.getBoundingClientRect();
      if(e.clientX<box.left || e.clientX>box.right || e.clientY<box.top || e.clientY>box.bottom)sheet.close();
    }
  });
  sheet.addEventListener('close',()=>{if(!sheet.open){modal='';sheet.replaceChildren();}});
  document.addEventListener('click',async e=>{
    const btn=e.target.closest('button');
    if(!btn||btn.disabled)return;
    const {action,go:dest,id='',group,index}=btn.dataset;
    if(dest){go(dest,id);return;}
    switch(action){
      case 'select':{
        const t=groups[group]?.[index];
        if(!t)return;
        if(t===current()&&audio.getAttribute('src')&&!audio.ended&&!player.state().locked)player.toggle();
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
      case 'like':
        liked=liked.includes(id)?liked.filter(x=>x!==id):[id,...liked];
        saveLibrary();
        if(modal==='more')sheet.close();
        if(page==='liked')render();
        document.querySelectorAll('[data-action="like"]').forEach(b=>b.setAttribute('aria-pressed',liked.includes(b.dataset.id)));
        paintPlayer(player.state());break;
      case 'more':options(byId.get(id));break;
      case 'add':playlistForm(byId.get(id));break;
      case 'create':playlistForm();break;
      case 'edit':playlistForm(null,local.find(l=>l.id===detail));break;
      case 'delete':
        openSheet('confirm','Delete playlist?',`<p>This removes the playlist from this device.</p><button class="accent" data-action="confirm">Delete playlist</button>`);break;
      case 'confirm':local=local.filter(l=>l.id!==detail);saveLibrary();go('playlists');break;
      case 'enqueue':sheet.close();player.append(selected);break;
      case 'queue':showQueue();break;
      case 'jump':sheet.close();player.start(Number(index));break;
      case 'remove':player.remove(Number(id));showQueue();break;
      case 'expand':expanded();break;
      case 'close':sheet.close();break;
      case 'search':go(page==='search'?'home':'search');break;
      case 'menu':openSheet('nav','Library',navigation());break;
      case 'back':case 'forward':{
        const strip=$('.strip');
        strip.scrollBy({left:strip.clientWidth*(action==='back'?-1:1),behavior:'smooth'});break;
      }
      case 'account':account();break;
      case 'register':case 'login':case 'reset':auth(action);break;
      case 'logout':
        btn.disabled=true;
        try{await request({action:'logout'});data.csrf=null;setViewer(null);}
        catch{btn.disabled=false;btn.textContent='Could not sign out. Retry';}
        break;
      case 'retry':location.reload();break;
    }
  });
  search.addEventListener('input',()=>{
    if(page!=='search')go('search');
    else render();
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
    const hash=location.hash.slice(1).split('/');
    if(['albums','album','list','playlists','songs','new','liked','search'].includes(hash[0])){
      let id='';try{id=decodeURIComponent(hash[1]||'');}catch{}
      go(hash[0],id,false);return;
    }
    const initial={release:'album',releases:'albums',music:'songs',search:'search',track:'songs'};
    go(initial[data.route.view]||'home',data.route.id,false);
    if(data.route.view==='track'){
      const target=[...document.querySelectorAll('[data-song]')].find(el=>el.dataset.song===data.route.id);
      if(target){target.scrollIntoView({block:'center'});target.querySelector('button').focus();}
    }
  }
  window.addEventListener('popstate',e=>route(e.state));
  async function refreshViewer(){
    if(document.hidden)return;
    try{
      const result=await request();
      if(result.user?.id!=data.viewer?.id)setViewer(result.user);
    }catch{/* Browsing and playback do not depend on an account refresh. */}
  }
  document.addEventListener('visibilitychange',refreshViewer);
  window.addEventListener('pageshow',e=>{if(e.persisted)refreshViewer();});
  readLibrary();route(history.state);player.publish();
  if('serviceWorker' in navigator)navigator.serviceWorker.register('service-worker.js',{updateViaCache:'none'}).catch(()=>{});
})();
