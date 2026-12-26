/* Signed-in listening canvas. No photos, voucher codes or inbox contents in browser storage. */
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

  function create({owner,csrf,byId,icon,esc,json,notify,openSheet,sheet,content,changed,sendStage,preferencesChanged}){
    const photoAPI='api/streaming-likeness.php',inboxAPI='api/streaming-vouchers.php';
    const tabs=document.createElement('div'),panel=document.createElement('section');
    tabs.className='listener-tabs';tabs.setAttribute('role','tablist');tabs.setAttribute('aria-label','Listener');
    tabs.innerHTML=`
      <button id="library-tab" type="button" role="tab" aria-controls="library-panel">${icon('list')}Streaming library</button>
      <button id="inbox-tab" type="button" role="tab" aria-controls="voucher-inbox">${icon('inbox')}Inbox<span class="listener-count" hidden></span></button>`;
    const [libraryTab,inboxTab]=tabs.querySelectorAll('button');
    const badge=tabs.querySelector('.listener-count');
    panel.id='voucher-inbox';panel.setAttribute('role','tabpanel');
    panel.setAttribute('aria-labelledby',inboxTab.id);panel.tabIndex=0;
    let uid=0,revision=0,ticket=0,selected=false,libraryPanel,items=null,problem='';
    const inboxOpen=()=>!!owner()&&owner()===uid&&selected;
    function reset(){
      ++revision;++ticket;uid=0;items=null;problem='';selected=false;
      libraryPanel=null;panel.replaceChildren();badge.hidden=true;badge.textContent='';
      inboxTab.removeAttribute('aria-label');
      if(document.querySelector('#notice .open-inbox'))notify('');
      tabs.remove();panel.remove();
    }
    function select(inbox,focus=false){
      selected=inbox;
      for(const tab of [libraryTab,inboxTab]){
        const on=(tab===inboxTab)===inbox;
        tab.tabIndex=on?0:-1;tab.setAttribute('aria-selected',String(on));
      }
      if(libraryPanel)libraryPanel.hidden=inbox;
      panel.hidden=!inbox;
      if(focus)(inbox?inboxTab:libraryTab).focus({preventScroll:true});
    }
    function change(inbox){
      if(!uid||uid!==owner())return;
      select(inbox,true);
      if(inbox)void refresh();
    }
    libraryTab.onclick=()=>change(false);
    inboxTab.onclick=()=>change(true);
    tabs.onkeydown=e=>{
      if(!['ArrowRight','ArrowLeft','Home','End'].includes(e.key))return;
      e.preventDefault();
      change(e.key==='Home'?false:e.key==='End'?true:!selected);
    };

    function mount(){
      if(!owner())return;
      const first=owner()!==uid;
      if(first){reset();uid=owner();}
      // The stage and player remain mounted as the panels switch.
      libraryPanel=content.querySelector(':scope > .pad');
      if(!libraryPanel){
        libraryPanel=document.createElement('div');
        for(const el of [...content.childNodes])if(el.id!=='hero')libraryPanel.append(el);
        content.append(libraryPanel);
      }
      libraryPanel.id='library-panel';libraryPanel.tabIndex=0;
      libraryPanel.setAttribute('role','tabpanel');libraryPanel.setAttribute('aria-labelledby',libraryTab.id);
      libraryPanel.before(tabs);libraryPanel.after(panel);
      select(selected);
      if(first){draw();void refresh();}
    }
    const library=()=>select(false);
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
          items&&!problem?`<div class="inbox-empty">${icon('ticket')}<strong>Your inbox is empty</strong>
            <p>When a partner gives you a reward in a video, your voucher will appear here.</p>
            <button class="outline" type="button">Back to music</button></div>`:''}`;
      panel.querySelector('.inbox-refresh').onclick=()=>refresh();
      const back=panel.querySelector('.inbox-empty button');
      if(back)back.onclick=()=>change(false);
      for(const button of panel.querySelectorAll('[data-voucher]')){
        button.onclick=()=>details(items.find(t=>t.id===button.dataset.voucher));
        if(focus?.dataset.voucher===button.dataset.voucher)button.focus({preventScroll:true});
      }
      if(focus?.classList.contains('inbox-refresh'))panel.querySelector('.inbox-refresh').focus({preventScroll:true});
    }
    async function refresh(read='',delivery=''){
      if(!uid||owner()!==uid)return;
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
              change(true);tabs.scrollIntoView({block:'start'});notify('');
            };
            document.querySelector('#notice').append(button);
          }
        }
      }catch(error){
        if(task!==ticket||owner()!==uid)return;
        if([401,403,409].includes(error.status)){
          items=null;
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
        const learned=enabled&&allowed?profile.profile||[]:[];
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
            <p class="note">This keeps your listening history, saved videos and vouchers.</p>
          </section>`:'<p class="note">Story memory is off.</p>'}`;
        const control=name=>fields.querySelector('[name="'+name+'"]');
        control('frequency').value=frequency;
        control('length').value=length;
        const save=fields.querySelector('.story-save');
        save.after(status,error);
        save.onclick=()=>{
          if(enabled&&allowed&&!control('enabled').checked&&!confirm('Turn off story memory and clear your previous chapters?'))return;
          update({preferences:{
            enabled:allowed&&control('enabled').checked,review:allowed&&control('review').checked,
            frequency:control('frequency').value,length:control('length').value
          }});
        };
        const reset=fields.querySelector('.story-reset');
        if(reset)reset.onclick=()=>{
          if(confirm('Clear your story memory and start a new storyline? This cannot be undone.'))update({reset:true});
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
          if(write&&current===revision&&owner()===account)preferencesChanged(result.experience);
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
            if(current===revision&&owner()===account&&result.owner===account)changed();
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
    return {mount,library,reset,photos,experience,refresh,details,inboxOpen};
  }
  window.SFStreamingListener={create};
})();
