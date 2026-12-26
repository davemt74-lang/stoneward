/* Partnership editing and code verification are authenticated admin actions.
 * The browser cannot grant a voucher or select a listener. */
(() => {
  'use strict';
  const ctx=window.STONEFELLOW_ADMIN_CONTEXT;
  if(!ctx)return;
  const {api,head,esc,canvas}=ctx;
  const request=body=>api('partnerships.php',body);
  const number=n=>Number(n).toLocaleString();
  const photoPath=ref=>ref.startsWith('data:image/')?ref:'../'+ref;
  const image=(ref,alt)=>'<img src="'+esc(photoPath(ref))+'" alt="'+esc(alt)+'" loading="lazy">';
  const dayparts=[['morning','Morning','5am – noon'],['afternoon','Afternoon','Noon – 5pm'],
    ['evening','Evening','5pm – 9pm'],['night','Night','9pm – 5am']];
  let page;
  function notice(host,message,error=false){
    const slot=host.querySelector('[data-partner-status]');
    if(slot){slot.textContent=message;slot.classList.toggle('bad',error);slot.hidden=!message;if(error)slot.scrollIntoView({block:'center'});}
  }
  // Keep the heading directly in the admin canvas so the shared shell
  // recognizes it and leaves the page actions in place.
  function title(root,html){
    const template=document.createElement('template');
    template.innerHTML=html;
    const heading=template.content.firstElementChild;
    heading.classList.add('partner-heading');
    canvas.replaceChildren(heading,root);
    return heading;
  }
  async function render(message=''){
    const root=page=document.createElement('section');
    root.className='partners';
    root.innerHTML='<p role="status">Loading partnerships…</p>';
    canvas.replaceChildren(root);
    let data;
    try{data=await request();}
    catch(e){
      if(root.isConnected){
        root.replaceChildren();
        title(root,head('Commerce & VIP','Partnerships unavailable',e.message,'<button class="secondary">Retry</button>'))
          .querySelector('button').onclick=()=>render();
      }
      return;
    }
    if(!root.isConnected||root!==page)return;
    const {partners,songs,today}=data;
    const labels=new Map(songs.map(s=>[s.id,s.title]));
    const full=p=>p.campaign?.voucherLimit>0&&p.allocated>=p.campaign.voucherLimit;
    const active=partners.filter(p=>p.active&&!full(p)&&p.remaining>0&&(!p.expires||p.expires>=today)).length;
    const total=partners.reduce((n,p)=>n+p.issued,0);
    const card=(p,index)=>{
      const expired=p.expires&&p.expires<today;
      const state=expired?'Expired':!p.active?'Paused':full(p)?'Voucher limit reached':p.spent>=p.budget?'Budget reached':p.remaining<=0?'Fully reserved':'Active';
      const tags=p.anySong?'Any song':p.tracks.map(id=>labels.get(id)||'Unavailable song').join(' · ');
      const audience=[tags,p.genres.join(', '),p.dayparts.map(id=>dayparts.find(row=>row[0]===id)[1]).join(', ')].filter(Boolean);
      if(p.campaign?.appearances>1)audience.push(p.campaign.appearances+' chapters · '+p.campaign.spacingDays+'d apart');
      return '<article class="partner-row" data-partner="'+index+'">'+
        '<div class="partner-goods">'+(p.photos.length?image(p.photos[0],p.product):'<span>No photo</span>')+'</div>'+
        '<div class="partner-info"><div class="partner-brand">'+(p.logo?image(p.logo,''):'')+
          '<strong>'+esc(p.brand)+'</strong><span class="partner-state'+(state==='Active'?' on':state==='Budget reached'?' capped':'')+'">'+state+'</span></div>'+
          '<h3>'+esc(p.reward)+'</h3><p>'+esc(p.product||'No product yet')+(p.expires?' · Ends '+esc(p.expires):'')+'</p>'+
          '<div class="partner-audience">'+audience.map(t=>'<span>'+esc(t)+'</span>').join('')+'</div></div>'+
        '<div class="partner-numbers"><strong>'+number(p.remaining)+' of '+number(p.budget)+' credits left</strong>'+
          '<p>'+number(p.spent)+' charged · '+number(p.held)+' held</p>'+
          '<p>'+number(p.issued)+' issued · '+number(p.redeemed)+' redeemed</p>'+
          (p.campaign?.voucherLimit?'<p>'+number(p.allocated)+' of '+number(p.campaign.voucherLimit)+' vouchers allocated</p>':'')+'</div>'+
        '<div class="partner-actions"><button class="secondary" data-edit>Edit</button>'+
          (!expired?'<button class="secondary" data-toggle>'+(p.active?'Pause':'Activate')+'</button>':'')+'</div></article>';
    };
    const heading=title(root,head('Commerce & VIP','Partnerships','Pair rewards with the songs your listeners play. Each listener can earn one voucher per partnership.',
      '<button class="primary" id="partnerAdd">+ Add new partnership</button>'));
    root.innerHTML='<p role="status" data-partner-status hidden></p>'+
      '<section class="partner-check"><div><h2>Redeem a voucher</h2><p>Enter the listener’s code to verify the offer.</p></div>'+
       '<form id="partnerLookup"><label class="field">Voucher code<input required autocomplete="off" name="code" maxlength="32" placeholder="XXXX-XXXX-XXXX-XXXX"></label>'+
       '<button class="secondary">Look up</button></form><div id="partnerResult" aria-live="polite" hidden></div></section>'+
      '<section class="panel"><div class="panel-title"><h2>Partner offers</h2><p>'+number(active)+' active · '+number(total)+(total===1?' voucher':' vouchers')+' issued</p></div>'+
      '<p>Campaign balances cover Runway credits and the combined input and output tokens for script writing and vision review.</p>'+
      (partners.length?partners.map(card).join(''):'<div class="partner-empty"><h3>No offers yet</h3><p>Add a brand, upload a product photo and choose which songs can deliver its reward.</p></div>')+
      '</section><div id="partnerInsights"></div>';
    notice(root,message);
    heading.querySelector('#partnerAdd').onclick=()=>edit(root,data);
    for(const row of root.querySelectorAll('[data-partner]')){
      const item=partners[Number(row.dataset.partner)];
      row.querySelector('[data-edit]').onclick=()=>edit(root,data,item);
      const toggle=row.querySelector('[data-toggle]');
      if(toggle)toggle.onclick=async()=>{
        if(!item.active&&(!item.product||!item.photos.length)){edit(root,data,item,true);return;}
        toggle.disabled=true;
        try{
          const {id,revision,version}=item;
          await request({action:'toggle',partner:{id,revision,version,active:!item.active}});
          if(root.isConnected)render(item.active?'Partnership paused. Earned vouchers stay valid.':'Partnership activated.');
        }catch(e){notice(root,e.message,true);toggle.disabled=false;}
      };
    }
    bindLookup(root);
    window.SFPartnerInsights?.mount(root.querySelector('#partnerInsights'),partners);
  }

  function bindLookup(root){
    const form=root.querySelector('#partnerLookup'),result=root.querySelector('#partnerResult');
    const entry=form.elements.code,find=form.querySelector('button');
    entry.oninput=()=>{result.hidden=true;result.replaceChildren();};
    form.onsubmit=async e=>{
      e.preventDefault();
      const code=entry.value.trim();
      result.hidden=false;result.textContent='Checking code…';
      find.disabled=entry.disabled=true;
      try{
        const {voucher:v}=await request({action:'lookup',code});
        result.innerHTML='<div><strong>'+esc(v.brand)+' · '+esc(v.reward)+'</strong><p>'+esc(v.product)+' · '+
          (v.status==='redeemed'?'Redeemed '+esc(v.redeemedAt.slice(0,10)):v.status==='expired'?'Expired '+esc(v.expires):
            v.expires?'Valid through '+esc(v.expires)+' UTC':'No expiration')+'</p><p>'+esc(v.instructions)+'</p></div>';
        if(v.status==='available'){
          const confirm=document.createElement('button');
          confirm.className='primary';confirm.textContent='Mark redeemed';
          confirm.onclick=async()=>{
            if(!window.confirm('Redeem this voucher for '+v.reward+'? It cannot be used again.'))return;
            confirm.disabled=find.disabled=entry.disabled=true;
            try{
              await request({action:'redeem',id:v.id,code,confirm:true});
              if(root.isConnected)render('Voucher redeemed for '+v.brand+'.');
            }catch(e){result.textContent=e.message;}
            finally{find.disabled=entry.disabled=false;}
          };
          result.append(confirm);
        }
      }catch(e){result.textContent=e.message;}
      finally{find.disabled=entry.disabled=false;}
    };
  }

  // Normalize orientation and remove embedded photo metadata before uploading.
  async function prepare(file,logo){
    if(!['image/png','image/jpeg','image/webp'].includes(file.type)||file.size>12*1024*1024)
      throw new Error('Choose a JPEG, PNG or WebP image up to 12 MB.');
    const picture=new Image(),url=URL.createObjectURL(file);
    try{
      picture.src=url;await picture.decode();
      const w=picture.naturalWidth,h=picture.naturalHeight;
      if(!w||!h||w*h>50000000)throw new Error('Choose an image smaller than 50 megapixels.');
      const box=document.createElement('canvas');
      const ratio=Math.min(1,(logo?448:1100)/Math.max(w,h));
      box.width=Math.max(1,Math.round(w*ratio));box.height=Math.max(1,Math.round(h*ratio));
      const g=box.getContext('2d');
      if(!logo){g.fillStyle='#fff';g.fillRect(0,0,box.width,box.height);}
      g.drawImage(picture,0,0,box.width,box.height);
      const data=logo?box.toDataURL('image/png'):box.toDataURL('image/jpeg',.9);
      return data.length>1398000&&!logo?box.toDataURL('image/jpeg',.75):data;
    }finally{URL.revokeObjectURL(url);}
  }

  function edit(root,data,previous=null,activate=false){
    const p=previous||{anySong:true,active:false,tracks:[],genres:[],dayparts:[],photos:[],budget:1000};
    const field=(key,label,limit,extra='')=>'<label class="field">'+label+'<input name="'+key+'" maxlength="'+limit+'" value="'+esc(p[key])+'" '+extra+'></label>';
    const area=(key,label,limit,placeholder)=>'<label class="field">'+label+'<textarea name="'+key+'" rows="2" maxlength="'+limit+'" placeholder="'+esc(placeholder)+'">'+esc(p[key])+'</textarea></label>';
    const inputFile=(key,multiple=false)=>'<input id="partner'+key+'" type="file" accept="image/png,image/jpeg,image/webp" '+(multiple?'multiple':'')+' hidden>';
    const story=p.campaign||{appearances:1,spacingDays:1,beats:[],objective:'',voucherLimit:0};
    const photos=[...p.photos];
    let logo=p.logo||'',busy=false;
    const heading=title(root,head('Commerce & VIP',previous?'Edit partnership':'New partnership',
      'Offer details shape the artist’s video and the private voucher delivered during playback.',
      '<button class="secondary" id="partnerBack">← Partnerships</button>'));
    root.innerHTML='<form id="partnerEditor"><div class="partner-split"><section class="partner-fields">'+
      '<h2>Brand & product</h2><div class="partner-brand-form"><div class="partner-logo"></div>'+inputFile('Logo')+
        field('brand','Brand name',48,'required placeholder="Brand name"')+'</div>'+
      area('description','Description',320,'What does this partner offer?')+
      field('product','Product name',60,'placeholder="Name of the item in the video"')+
      '<div><div class="partner-subhead"><strong>Product photos</strong><span id="partnerCount"></span></div>'+
        '<p>Choose up to three photos of the same product. The first is the main video reference.</p>'+
        inputFile('PhotosInput',true)+'<div id="partnerPhotos"></div><p>JPEG, PNG or WebP · 12 MB per image</p></div>'+
      '<h2>Offer & delivery</h2>'+field('reward','Partnership reward',80,'required placeholder="Save 10% or buy one, get one free"')+
      area('mission','Partnership mission',360,'How should the artist introduce the product and invite the listener to use the reward?')+
      '<label class="field">Campaign voucher limit<input type="number" name="voucherLimit" min="1" max="1000000" step="1" placeholder="No limit" value="'+(story.voucherLimit||'')+'"></label>'+
      '<p>Each listener can earn one voucher. The limit includes reserved final videos and issued vouchers.</p>'+
      area('instructions','How to redeem',480,'Show your voucher code at the counter.')+
      field('url','Redemption link · optional',500,'type="url" placeholder="https://"')+
      '<div class="partner-pair">'+field('expires','Valid through · UTC',10,'type="date"')+
         field('budget','Campaign budget · credits',9,'type="number" min="1" max="999999999" step="1" required')+'</div>'+
      '<p id="partnerBudgetHelp">The campaign uses one credit per Runway credit and one per 1,000 combined input and output tokens for script writing and vision review. New renders stop at this limit. This is a local budget, separate from provider billing.</p>'+
      '<p>First-time rewards use new cinematic shots in Auto or Cinematic mode. Each new still, including a quality retry, adds 2 credits. Existing video budgets also apply.</p>'+
      '<h2>Campaign story</h2><div class="partner-pair">'+
        '<label class="field">Appearances per listener<select name="appearances">'+Array.from({length:8},(_,i)=>
          '<option value="'+(i+1)+'" '+(i+1===story.appearances?'selected':'')+'>'+(i?(i+1)+' chapters':'1 · Immediate reward')+'</option>').join('')+'</select></label>'+
        '<label class="field" id="partnerSpacing">Minimum days apart<input name="spacingDays" type="number" min="1" max="90" step="1" value="'+story.spacingDays+'" required></label></div>'+
      '<p id="partnerPacing" role="status"></p><section id="partnerSeries">'+
        '<label class="field">Campaign objective<textarea name="objective" rows="2" maxlength="160" required placeholder="What should the listener discover along the way?">'+esc(story.objective)+'</textarea></label>'+
        '<div id="partnerBeats"></div><p>Every chapter needs an eligible listen, story memory and enough budget for a new render. A skip doubles the wait. Two skips stop this series for that listener.</p>'+
      '</section>'+
      '</section><aside class="partner-target"><section class="partner-preview" aria-label="Voucher preview"></section>'+
      '<section class="partner-fields"><h2>Match listeners</h2>'+
      '<div class="partner-radios"><label><input type="radio" name="target" value="any" '+(p.anySong?'checked':'')+'> Any song</label>'+
      '<label><input type="radio" name="target" value="songs" '+(!p.anySong?'checked':'')+'> Specific songs</label></div>'+
      '<div id="partnerTags"><label class="field">Search songs<input type="search" id="partnerSearch" placeholder="Song title or release"></label>'+
      '<label class="field">Song tags<select id="partnerSong"></select></label><div class="partner-chips"></div></div>'+
      '<div><label class="field">Genres<select id="partnerGenre"></select></label><div id="partnerGenres" class="partner-chips"></div>'+
      '<p>Leave empty for all genres. A song must match at least one selected genre.</p></div>'+
      '<fieldset><legend>Time of day</legend><div class="partner-times">'+dayparts.map(([id,label,hours])=>
        '<label><input type="checkbox" name="daypart" value="'+id+'" '+(p.dayparts.includes(id)?'checked':'')+'><span>'+label+'<small>'+hours+'</small></span></label>').join('')+
        '</div><p>Leave unchecked for any time. Uses the listener’s time zone, or UTC if unset.</p></fieldset>'+
      '<div class="partner-summary" role="status"></div>'+
      '<label class="partner-switch"><input type="checkbox" name="active" '+(p.active||activate?'checked':'')+'> Active partnership</label>'+
      '<p>Activate with a product name and at least one photo. Pausing stops new rewards. Issued vouchers keep the original terms.</p>'+
      '</section></aside></div><p role="alert" data-partner-status hidden></p><div class="partner-save">'+
      '<button type="button" class="secondary" data-cancel>Cancel</button><button class="primary" type="submit">Save partnership</button></div></form>';
    heading.scrollIntoView({block:'start'});
    const one=selector=>root.querySelector(selector),form=one('#partnerEditor'),fields=form.elements;
    const save=one('[type=submit]'),logoInput=one('#partnerLogo'),photoInput=one('#partnerPhotosInput');
    const campaign=seriesEditor(root,form,story);
    const back=()=>render();
    heading.querySelector('#partnerBack').onclick=one('[data-cancel]').onclick=back;
    const preview=()=>{
      one('.partner-preview').innerHTML='<div class="eyebrow">Voucher preview</div><div class="partner-sample">'+
        (photos.length?image(photos[0],fields.product.value||'Product'):'<div class="partner-placeholder" aria-hidden="true">♡</div>')+
        '<div><div class="partner-brand">'+(logo?image(logo,''):'')+'<strong>'+esc(fields.brand.value||'Your brand')+'</strong></div>'+
        '<h3>'+esc(fields.reward.value||'Your reward')+'</h3><p>'+esc(fields.product.value||'Product name')+'</p></div></div>';
    };
    const showMedia=()=>{
      one('.partner-logo').innerHTML='<button class="secondary" type="button" aria-label="'+(logo?'Change logo':'Upload logo')+'">'+(logo?image(logo,'Logo'):'+ Logo')+'</button>'+
        (logo?'<button type="button" class="panel-link" aria-label="Remove logo">Remove</button>':'');
      one('.partner-logo button').onclick=()=>logoInput.click();
      if(logo)one('.partner-logo .panel-link').onclick=()=>{logo='';showMedia();};
      one('#partnerCount').textContent=photos.length+' of 3';
      const list=one('div#partnerPhotos');
      list.innerHTML=photos.map((ref,i)=>'<div>'+image(ref,'Product photo '+(i+1))+
        (i?'<button type="button" data-primary="'+i+'">Make primary</button>':'<strong>Primary</strong>')+
        '<button type="button" data-remove="'+i+'" aria-label="Remove photo '+(i+1)+'">×</button></div>').join('')+
        (photos.length<3?'<button class="secondary" type="button" data-add-photo>+ Add photos</button>':'');
      list.onclick=e=>{
        const btn=e.target.closest('button');
        if(!btn||busy)return;
        if(btn.hasAttribute('data-add-photo')){photoInput.click();return;}
        if(btn.dataset.primary)photos.unshift(...photos.splice(Number(btn.dataset.primary),1));
        else photos.splice(Number(btn.dataset.remove),1);
        showMedia();
      };
      preview();
    };
    for(const picker of [photoInput,logoInput])picker.onchange=async()=>{
      const files=Array.from(picker.files);
      picker.value='';
      if(!files.length||busy)return;
      const isLogo=picker===logoInput;
      if(!isLogo&&files.length+photos.length>3){notice(root,'Choose up to three product photos.',true);return;}
      busy=save.disabled=true;
      try{
        notice(root,'Preparing images…');
        const ready=[];
        for(const file of files)ready.push(await prepare(file,isLogo));
        if(!form.isConnected)return;
        if(isLogo)logo=ready[0];else photos.push(...ready);
        showMedia();notice(root,'');
      }catch(e){if(form.isConnected)notice(root,e.message||'Choose a readable product image.',true);}
      finally{busy=save.disabled=false;}
    };
    showMedia();
    for(const key of ['brand','product','reward'])fields[key].oninput=preview;
    const targeting=filters(root,form,data,p);
    form.onsubmit=async e=>{
      e.preventDefault();
      if(busy)return;
      const selected=targeting();
      if(!selected.anySong&&!selected.tracks.length){notice(root,'Select at least one song or choose Any song.',true);return;}
      if(fields.active.checked&&(!fields.product.value.trim()||!photos.length)){
        notice(root,'An active partnership needs a product name and at least one photo.',true);return;
      }
      const partner={...selected,active:fields.active.checked,photos,budget:Number(fields.budget.value),campaign:campaign()};
      for(const key of ['brand','product','description','reward','mission','instructions','expires','url'])partner[key]=fields[key].value;
      if(logo!==(p.logo||''))partner.logoData=logo;
      if(previous)Object.assign(partner,{id:p.id,revision:p.revision,version:p.version});
      busy=save.disabled=true;save.textContent='Saving…';
      try{
        await request({action:'save',partner});
        if(form.isConnected){await render(partner.active?'Active partnership saved.':'Paused partnership saved.');canvas.querySelector('.partner-heading')?.scrollIntoView({block:'start'});}
      }catch(error){if(form.isConnected)notice(root,error.message,true);}
      finally{busy=save.disabled=false;save.textContent='Save partnership';}
    };
  }

  function seriesEditor(root,form,story){
    const pick=selector=>root.querySelector(selector);
    const {appearances,objective,spacingDays,voucherLimit}=form.elements;
    const beats=[...story.beats],list=pick('#partnerBeats');
    const update=()=>{
      const n=Number(appearances.value);
      pick('#partnerSeries').hidden=pick('#partnerSpacing').hidden=spacingDays.disabled=objective.disabled=n===1;
      pick('#partnerPacing').textContent=n===1?'The first eligible video delivers the voucher.':
        'The first '+(n===2?'chapter introduces the product.':(n-1)+' chapters build the story.')+
        ' Only chapter '+n+' delivers the voucher.';
      const fields=[];
      if(n>1)for(let i=0;i<n;i++){
        const label=document.createElement('label'),input=document.createElement('textarea');
        label.className='field';
        label.textContent='Chapter '+(i+1)+(i===n-1?' · Deliver reward':i?' · Continue':' · Introduce');
        input.rows=2;input.maxLength=180;input.required=true;input.name='chapter'+(i+1);
        input.placeholder=i===n-1?'Connect the earlier moment to the reward.':i?'How does the artist build on the previous scene?':'Where does the listener first see the product?';
        input.value=beats[i]||'';
        input.oninput=()=>{beats[i]=input.value;};
        label.append(input);
        fields.push(label);
      }
      list.replaceChildren(...fields);
    };
    appearances.onchange=update;
    update();
    return ()=>({
      appearances:Number(appearances.value),
      spacingDays:spacingDays.disabled?1:Number(spacingDays.value),
      objective:objective.disabled?'':objective.value,
      beats:Array.from(list.querySelectorAll('textarea'),e=>e.value),
      voucherLimit:Number(voucherLimit.value)
    });
  }

  function filters(root,form,data,p){
    const one=selector=>root.querySelector(selector);
    const selected=new Set(p.tracks),genres=new Set(p.genres);
    const search=one('#partnerSearch'),songs=one('#partnerSong'),genre=one('#partnerGenre');
    const names=new Map(data.songs.map(s=>[s.id,s.title]));
    const values=()=>({
      anySong:form.elements.target.value==='any',
      tracks:form.elements.target.value==='any'?[]:[...selected],genres:[...genres],
      dayparts:[...root.querySelectorAll('[name=daypart]:checked')].map(input=>input.value)
    });
    function chips(node,items,label){
      node.replaceChildren(...[...items].map(id=>{
        const button=document.createElement('button');
        button.textContent=label(id)+' ×';button.type='button';
        button.setAttribute('aria-label','Remove '+label(id));
        button.onclick=()=>{items.delete(id);update();};return button;
      }));
    }
    function update(){
      const current=values();
      one('#partnerTags').hidden=current.anySong;
      const term=search.value.trim().toLowerCase();
      const available=data.songs.filter(s=>!selected.has(s.id)&&(s.title+' '+s.release).toLowerCase().includes(term));
      songs.replaceChildren(new Option(available.length?'Choose a song…':'No matching songs',''),
        ...available.map(s=>new Option(s.title+(s.release?' · '+s.release:''),s.id)));
      genre.replaceChildren(new Option(!data.genres.length?'No catalog genres':genres.size?'Add another genre…':'All genres',''),
        ...data.genres.filter(g=>!genres.has(g)).map(g=>new Option(g,g)));
      chips(one('#partnerTags .partner-chips'),selected,id=>names.get(id)||'Unavailable song');
      chips(one('#partnerGenres'),genres,g=>g);
      const count=data.songs.filter(s=>(current.anySong||selected.has(s.id))&&
        (!genres.size||s.genres.some(g=>[...genres].some(v=>v.toLowerCase()===g.toLowerCase())))).length;
      one('.partner-summary').textContent=count+' matching '+(count===1?'song':'songs')+' · '+
        (current.dayparts.length?current.dayparts.join(', '):'any time');
    }
    search.oninput=update;
    search.onkeydown=e=>{if(e.key==='Enter'){e.preventDefault();if(songs.options.length===2){songs.selectedIndex=1;songs.onchange();}}};
    songs.onchange=()=>{if(songs.value)selected.add(songs.value);search.value='';update();};
    genre.onchange=()=>{if(genre.value)genres.add(genre.value);update();};
    for(const input of root.querySelectorAll('[name=target],[name=daypart]'))input.onchange=update;
    update();return values;
  }
  window.SFPartnerships={render};
})();
