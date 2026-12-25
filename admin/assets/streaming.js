(() => {
  'use strict';
  const ctx=()=>window.STONEFELLOW_ADMIN_CONTEXT;
  const esc=v=>ctx().esc(v??'');
  const pick=(key,label,src)=>`<div class="stream-art" data-picture="${key}">
    <img alt="" ${src?'src="../'+esc(src)+'"':'hidden'}>
    <label class="field">${label}<input type="file" accept="image/jpeg,image/png,image/webp"></label>
    <button class="secondary" type="button" data-clear ${src?'':'hidden'}>Remove</button></div>`;
  function releaseForm(rel){
    const form=document.querySelector('#releaseForm'),p=rel.stream_page||{};
    const fields=document.createElement('section');
    fields.className='form-section stream-announcement';
    const zones=[...new Set([p.zone||'America/Phoenix','America/Phoenix','UTC',...(Intl.supportedValuesOf?.('timeZone')||[])])];
    const link=new URL('../',location.href);
    link.searchParams.set('view','release');link.searchParams.set('id',rel.id);
    const announced=rel.state==='scheduled'&&p.enabled;
    fields.innerHTML=`<div class="panel-title"><div><div class="eyebrow">LIVE STREAMING</div><h3>Upcoming release</h3></div>
      ${announced?'<a class="secondary" target="_blank" rel="noopener" href="'+esc(link.href)+'">Open countdown ↗</a>':''}</div>
      <label class="check-field"><input id="streamAnnounce" type="checkbox" ${p.enabled?'checked':''}> Show a public countdown while this release is scheduled</label>
      <div data-options><p class="hint">Set State to Scheduled and choose a release date above. Only this announcement and approved excerpts go live. Publish the release separately when the music is ready.</p>
      <div class="form-grid"><label class="field">Release time<input id="streamTime" type="time" value="${esc(p.time||'00:00')}"></label>
      <label class="field">Time zone<select id="streamZone">${zones.map(z=>' <option>'+esc(z)+'</option>').join('')}</select></label>
      <label class="field">Artist<input id="streamArtist" maxlength="120" value="${esc(p.artist||'Stonefellow')}"></label>
      <label class="field span3">Public message<textarea id="streamNote" maxlength="600" placeholder="Tell listeners about this release">${esc(p.note)}</textarea></label></div>
      <p class="hint">Use public promotional images only. Leave the cover blank to use the release artwork.</p>
      <div class="stream-pictures">${pick('cover','Countdown cover',p.cover)}${pick('profile','Artist profile image',p.profile)}</div>
      <div class="panel-title"><h3>Songs &amp; previews</h3><button class="secondary" type="button" id="streamAddPreview">+ Add song</button></div>
      <p class="hint">List a title on its own, select a listening file from Media Library or upload an MP3 or WAV. Everyone hears up to 60 seconds, including signed-in listeners.</p>
      <div id="streamPreviews"></div>
      <label class="check-field" data-rights><input id="streamRights" type="checkbox"> I authorize public previews of the selected audio and have the necessary rights.</label>
      <div role="status" data-stream-status></div></div>`;
    form.querySelector('.form-section').before(fields);
    const $=sel=>fields.querySelector(sel),status=$('[data-stream-status]'),toggle=$('#streamAnnounce');
    const urls={profile:p.profile||'',cover:p.cover||''};
    let assets=[],pending=0;
    const update=()=>{
      $('[data-options]').hidden=!toggle.checked;
      $('[data-rights]').hidden=![...fields.querySelectorAll('[data-preview-id]')].some(i=>i.value);
    };
    toggle.onchange=update;
    async function upload(input,route,done){
      const file=input.files?.[0];if(!file)return;
      const fd=new FormData();fd.append('file',file,file.name);
      pending++;input.disabled=true;status.textContent='Uploading '+file.name+'…';
      try{const r=await ctx().uploadApi(route,fd);done(r);status.textContent='Uploaded '+file.name+'. Save the release to use it.';}
      catch(e){status.textContent=e.message;}
      finally{pending--;input.disabled=false;input.value='';}
    }
    for(const box of fields.querySelectorAll('[data-picture]')){
      const k=box.dataset.picture,img=box.querySelector('img'),remove=box.querySelector('[data-clear]');
      box.querySelector('input').onchange=e=>upload(e.target,'artwork.php',r=>{
        urls[k]=r.path;img.src='../'+r.path;img.hidden=remove.hidden=false;
      });
      remove.onclick=()=>{urls[k]='';img.removeAttribute('src');img.hidden=remove.hidden=true;};
    }
    function populate(select,id){
      select.replaceChildren(new Option('Title only',''));
      for(const a of assets)select.add(new Option([a.library_title||a.title,a.original_name].filter(Boolean).join(' · '),a.id));
      if(id&&!assets.some(a=>Number(a.id)===Number(id)))select.add(new Option('Saved preview · '+id,id));
      select.value=String(id||'');
    }
    function add(song={}){
      const row=document.createElement('div');row.className='stream-song';
      row.innerHTML=`<label class="field">Song title<input data-preview-title maxlength="180" value="${esc(song.title)}"></label>
      <label class="field">Listening file<select data-preview-id></select></label>
      <label class="field">Upload audio<input type="file" accept=".mp3,.wav,audio/mpeg,audio/wav"></label>
      <button type="button" class="secondary" data-remove>Remove</button>`;
      const select=row.querySelector('select'),title=row.querySelector('[data-preview-title]');
      populate(select,song.asset_id);
      select.onchange=()=>{
        const a=assets.find(a=>Number(a.id)===Number(select.value));
        if(a&&!title.value)title.value=a.library_title||a.title||a.original_name.replace(/\.\w+$/,'');
        $('#streamRights').checked=false;update();
      };
      row.querySelector('[type=file]').onchange=e=>upload(e.target,'media-upload.php',r=>{
        if(r.asset.category!=='audio')throw new Error('Choose an audio file.');
        assets=[r.asset,...assets.filter(a=>a.id!==r.asset.id)];
        populate(select,r.asset.id);select.onchange();
      });
      row.querySelector('[data-remove]').onclick=()=>{row.remove();update();};
      $('#streamPreviews').append(row);update();
    }
    $('#streamAddPreview').onclick=()=>add();
    (p.songs||[]).forEach(add);update();
    let loaded=false;
    async function loadAudio(){
      if(loaded||!toggle.checked)return;loaded=true;
      try{
        const result=await ctx().api('media.php?category=audio');
        assets=result.assets.filter(a=>a.song_role!=='Private master'&&['mp3','wav','wave'].includes(a.extension));
        fields.querySelectorAll('[data-preview-id]').forEach(el=>populate(el,el.value));
      }catch{loaded=false;status.textContent='Library unavailable. You can still upload a listening file.';}
    }
    toggle.addEventListener('change',loadAudio);void loadAudio();
    form.streamPage=()=>{
      if(pending)throw new Error('Wait for the release files to finish uploading.');
      if(!toggle.checked&&!p.enabled&&!p.songs?.length)return {};
      return {enabled:toggle.checked,artist:$('#streamArtist').value,time:$('#streamTime').value,zone:$('#streamZone').value,
        note:$('#streamNote').value,...urls,preview_rights:$('#streamRights').checked,
        songs:[...fields.querySelectorAll('.stream-song')].map(row=>({
          title:row.querySelector('[data-preview-title]').value.trim(),asset_id:Number(row.querySelector('select').value)
        }))};
    };
  }
  async function spotlight(){
    const grid=document.querySelector('.release-grid');if(!grid)return;
    const box=document.createElement('details');box.className='panel stream-spotlight';
    box.innerHTML='<summary>Live Streaming · Featured song and album</summary><div data-slots>Loading…</div>';
    grid.closest('section').before(box);
    const host=box.querySelector('[data-slots]');
    try{
      const d=await ctx().api('streaming.php');
      host.innerHTML='<form class="stream-song"><label class="field">Featured song<select name="track"></select></label><label class="field">Featured album or EP<select name="album"></select></label><button type="submit" class="primary">Save featured music</button></form><p role="status"></p>';
      const form=host.querySelector('form'),note=host.querySelector('[role=status]');
      for(const k of ['track','album']){
        const select=form.elements[k];select.add(new Option('Automatic',''));
        for(const r of d[k+'s'])select.add(new Option(r.title,r.id,false,r.id===d.featured[k]));
      }
      form.onsubmit=async e=>{
        e.preventDefault();const button=form.querySelector('button');button.disabled=true;
        try{await ctx().api('streaming.php',Object.fromEntries(new FormData(form)));note.textContent='Featured music saved.';}
        catch(error){note.textContent=error.message;}finally{button.disabled=false;}
      };
    }catch(e){host.textContent=e.message;}
  }
  window.SFStreamingAdmin={releaseForm,spotlight};
})();
