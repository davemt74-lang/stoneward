(() => {
  'use strict';
  const endpoint='streaming-banners.php';
  const imageURL=(a,size='thumb')=>'../api/media.php?id='+encodeURIComponent(a.uuid)+'&variant='+size;
  function unique(tags){
    const found=new Set();
    return tags.map(s=>s.trim()).filter(s=>{
      const key=s.toLowerCase();
      if(!key||found.has(key))return false;
      found.add(key);return true;
    });
  }
  function requestId(){
    const b=crypto.getRandomValues(new Uint8Array(16));
    b[6]=(b[6]&15)|64;b[8]=(b[8]&63)|128;
    return Array.from(b,x=>x.toString(16).padStart(2,'0')).join('').replace(/^(.{8})(.{4})(.{4})(.{4})(.+)$/,'$1-$2-$3-$4-$5');
  }

  async function mount(root){
    const {api,uploadApi,esc}=window.STONEFELLOW_ADMIN_CONTEXT;
    const $=q=>root.querySelector(q);
    let settings,model;
    try{({settings,model}=await api(endpoint));}
    catch(error){
      root.innerHTML=`<p role="alert">${esc(error.message)}</p><button type="button" class="secondary">Retry</button>`;
      $('button').onclick=()=>mount(root);return;
    }
    let {images}=settings;
    let index=0,busy=false,dirty=false,refs=[],generated=null,previewPhone=false;
    const active=()=>images.filter(a=>a.enabled);
    const current=()=>images[index];
    const status=message=>{$('#bannerStatus').textContent=message;};
    // Keep feedback beside the control being used, including on a phone.
    function feedback(selector){
      const note=$('#bannerStatus');
      if(note)$(selector).after(note);
    }
    root.innerHTML=`<div class="sb-admin">
      <div class="sb-row sb-lead"><div><div class="eyebrow">Live Streaming</div>
        <h2>Streaming banners</h2></div><span id="bannerState"></span></div>
      <p class="hint">Set the image behind the featured song. Wide photos work best with the subject on the right.</p>
      <fieldset id="bannerWork">
        <div class="sb-row sb-tools">
          <button type="button" class="primary" id="uploadBanner">Upload images</button>
          <input hidden type="file" id="bannerFiles" accept="image/jpeg,image/png,image/webp" multiple>
          <button type="button" class="secondary" id="browseBanners">Choose from Media Library</button>
          <button type="button" class="secondary" id="createBanner" aria-expanded="false" aria-controls="bannerStudio">Generate with AI</button>
        </div>
        <div id="bannerStudio" hidden>
          <div class="sb-row sb-between"><h3>Create a banner</h3><button type="button" class="secondary" id="closeStudio">Close</button></div>
          <label class="field">Describe your banner<textarea id="bannerPrompt" rows="3" maxlength="1800" placeholder="A dusty desert highway at dusk, warm light on distant mountains"></textarea></label>
          <div class="sb-row"><button type="button" class="secondary" id="bannerRefs">Choose reference images</button>
            <span class="hint">Optional · Up to 4 images, 10 MB each and 12 MB total</span></div>
          <div id="bannerRefList" class="sb-row"></div>
          <label class="sb-check" id="bannerConsentRow" hidden><input type="checkbox" id="bannerConsent">I have permission to send these images to OpenAI for this request.</label>
          <div class="sb-row"><label class="field">Quality<select id="bannerQuality"><option value="low">Low</option><option value="medium" selected>Medium</option><option value="high">High</option></select></label>
            <span class="hint">${esc(model)} · 1536 × 1024 · Private preview</span>
            <button type="button" class="primary" id="generateBanner">Review paid request</button></div>
          <div id="bannerOutput" hidden><img alt="Generated banner preview">
            <div class="sb-row"><button type="button" id="acceptBanner" class="primary">Approve and add to banners</button>
            <button type="button" id="skipBanner" class="secondary">Keep in Image Studio</button></div></div>
          <p id="bannerStudioStatus" class="hint" role="status"></p>
        </div>
        <div class="sb-preview" id="bannerPreview">
          <img alt=""><div><small>Featured song</small><strong>Stonefellow</strong></div>
        </div>
        <div class="sb-row sb-between sb-caption">
          <span id="bannerLabel"></span>
          <div class="sb-row" role="group" aria-label="Banner preview size">
            <button type="button" class="secondary" id="bannerWide" aria-pressed="true">Desktop</button>
            <button type="button" class="secondary" id="bannerPhone" aria-pressed="false">Mobile</button>
          </div>
        </div>
        <div id="bannerStrip" role="group" aria-label="Banner images"></div>
        <div id="bannerEditor">
          <div class="sb-row sb-between">
            <label class="sb-check"><input type="checkbox" id="enableBanner">Show on streaming home</label>
            <div class="sb-row"><button type="button" class="secondary" id="bannerLeft">Move earlier</button>
              <button type="button" class="secondary" id="bannerRight">Move later</button>
              <button type="button" class="secondary" id="removeBanner">Remove</button></div>
          </div>
          <label class="sb-row" for="bannerFocus">Vertical crop
            <input type="range" id="bannerFocus" min="0" max="100" step="1"><output id="focusValue"></output>
          </label>
          <div class="sb-row sb-between"><label for="bannerTags">Matching keywords</label>
            <button type="button" class="secondary" id="analyzeBanner">Analyze image</button></div>
          <textarea id="bannerTags" rows="2" placeholder="Desert, warm, reflective, acoustic, folk"></textarea>
          <p class="hint" id="bannerTagHelp">Separate keywords with commas. Review the suggested words before saving.</p>
          <div id="bannerTagList" class="sb-row"></div>
        </div>
        <div class="sb-options">
          <label class="sb-check"><input id="bannerMatch" type="checkbox">Match images to the music</label>
          <p class="hint">The current song takes priority. Matching uses moods, genres, descriptions and up to five recent plays when the listener allows both history and personalization.</p>
          <div class="sb-row" id="bannerInterval"><label for="bannerSeconds">Change image every</label>
            <input type="number" min="5" max="60" step="1" id="bannerSeconds"> seconds</div>
          <p id="bannerMode" class="hint"></p>
        </div>
        <div class="sb-row"><button type="button" class="primary" id="saveBanners">Save banner settings</button>
          <button type="button" class="secondary" id="resetBanners">Discard changes</button></div>
        <p class="hint">Uploads stay in the Media Library. Saving makes enabled images public. Removing a banner keeps the original file.</p>
      </fieldset>
      <p id="bannerStatus" role="status" aria-live="polite"></p>
      <dialog id="bannerPicker" aria-labelledby="bannerPickerTitle">
        <div class="sb-row sb-between"><h3 id="bannerPickerTitle"></h3><button type="button" class="secondary" id="cancelPick">Cancel</button></div>
        <input type="search" id="bannerSearch" placeholder="Find a Media Library image" aria-label="Search Media Library images" autocomplete="off">
        <div id="bannerChoices"></div>
        <div class="sb-row sb-between"><span role="status" id="pickCount"></span><button type="button" id="acceptPick" class="primary"></button></div>
      </dialog>
    </div>`;

    function info(){
      const count=active().length;
      $('#bannerInterval').hidden=count<2;
      $('#bannerMode').textContent=count<1?'The default sunset is shown.':count===1?
        'One image stays fixed. No rotation or slider controls.':'Images rotate on reload and during listening. Listeners can pause or change the image.';
      $('#bannerState').textContent=(dirty?'Unsaved changes · ':'')+count+' enabled';
      $('#saveBanners').disabled=$('#resetBanners').disabled=!dirty;
    }
    function change(){dirty=true;info();}
    function drawTags(){
      $('#bannerTagList').innerHTML=current().keywords.map((k,i)=>`<button type="button" data-tag="${i}" aria-label="Remove ${esc(k)}">${esc(k)} ×</button>`).join('');
      $('#bannerTagHelp').textContent=current().keywords.length+' of 40 keywords. Separate with commas or select a keyword to remove it.';
    }
    function draw(){
      const selected=current();
      if(!selected)feedback('#bannerWork');
      $('#bannerEditor').hidden=!selected;
      $('#bannerLabel').textContent=selected?(index+1)+' / '+images.length+'   ·   '+selected.title:'Default sunset · Add an image to replace it';
      const img=$('#bannerPreview img');
      img.src=selected?imageURL(selected,'large'):'../assets/images/streaming-sunset.webp';
      img.style.objectPosition='center '+(selected?.focus??67)+'%';
      $('#bannerStrip').innerHTML=images.map((a,n)=>`<button type="button" data-pick="${n}" aria-pressed="${n===index}" aria-label="${esc(a.title)}${a.enabled?'':' (hidden)'}">
        <img alt="" loading="lazy" src="${imageURL(a)}"><span>${a.enabled?n+1:'Hidden'}</span></button>`).join('');
      if(selected){
        $('#enableBanner').checked=selected.enabled;
        $('#bannerLeft').disabled=index===0;
        $('#bannerRight').disabled=index===images.length-1;
        $('#bannerFocus').value=selected.focus;
        $('#focusValue').textContent=selected.focus+'%';
        $('#bannerTags').value=selected.keywords.join(', ');
        drawTags();
      }
      info();
    }
    function add(rows){
      const fresh=rows.filter(a=>!images.some(x=>x.id===Number(a.id)));
      if(images.length+fresh.length>settings.limit)throw new Error('Use up to '+settings.limit+' images. Remove one before adding another.');
      if(fresh.length){
        index=images.length;
        images.push(...fresh.map(a=>({id:Number(a.id),uuid:a.uuid,title:a.title||a.original_name,enabled:true,focus:50,keywords:[]})));
        change();draw();
      }
      return fresh.length;
    }
    async function work(message,fn,target=$('#bannerStatus')){
      if(busy)return;
      busy=true;$('#bannerWork').disabled=true;
      target.textContent=message;
      try{await fn();}
      catch(error){target.textContent=error.message;}
      finally{busy=false;$('#bannerWork').disabled=false;}
    }
    $('#bannerWide').onclick=$('#bannerPhone').onclick=event=>{
      previewPhone=event.currentTarget.id==='bannerPhone';
      $('#bannerPreview').classList.toggle('phone',previewPhone);
      $('#bannerWide').setAttribute('aria-pressed',String(!previewPhone));
      $('#bannerPhone').setAttribute('aria-pressed',String(previewPhone));
    };
    $('#bannerStrip').onclick=e=>{
      const el=e.target.closest('[data-pick]');if(!el)return;
      index=Number(el.dataset.pick);draw();$('#bannerStrip [aria-pressed=true]').focus();status('');
    };
    $('#bannerFocus').oninput=e=>{
      current().focus=Number(e.target.value);
      $('#focusValue').textContent=e.target.value+'%';
      $('#bannerPreview img').style.objectPosition='center '+e.target.value+'%';change();
    };
    $('#bannerTags').oninput=e=>{
      current().keywords=unique(e.target.value.split(/[,\n]/));drawTags();change();
    };
    $('#bannerTagList').onclick=e=>{
      const el=e.target.closest('[data-tag]');if(!el)return;
      current().keywords.splice(Number(el.dataset.tag),1);
      $('#bannerTags').value=current().keywords.join(', ');drawTags();change();
    };
    $('#enableBanner').onchange=e=>{current().enabled=e.target.checked;change();draw();};
    function move(delta){
      const next=index+delta;
      [images[index],images[next]]=[images[next],images[index]];
      index=next;change();draw();
    }
    $('#bannerLeft').onclick=()=>move(-1);
    $('#bannerRight').onclick=()=>move(1);
    $('#removeBanner').onclick=()=>{
      images.splice(index,1);index=Math.max(0,Math.min(index,images.length-1));change();draw();
      status('Removed from this selection. Save to update the public page.');
    };
    $('#uploadBanner').onclick=()=>{feedback('.sb-tools');$('#bannerFiles').click();};
    $('#bannerFiles').onchange=event=>{
      const files=Array.from(event.target.files);event.target.value='';
      if(!files.length)return;
      feedback('.sb-tools');
      void work('Uploading…',async()=>{
        if(files.length+images.length>settings.limit)throw new Error('Select up to '+(settings.limit-images.length)+' more images.');
        let count=0;const errors=[];
        for(const file of files){
          try{
            if(!['image/jpeg','image/webp','image/png'].includes(file.type))throw new Error('Choose a JPEG, WebP or PNG.');
            status('Uploading '+file.name+'…');
            const form=new FormData();form.append('file',file);
            const r=await uploadApi('media-upload.php',form);
            count+=add([r.asset]);
          }catch(e){errors.push(file.name+' · '+e.message);}
        }
        status(count+' added. '+(errors.join(' ')||(count?'Save to publish.':'These images are already in your selection.')));
      });
    };
    $('#analyzeBanner').onclick=()=>{
      const a=current();
      feedback('#bannerTagList');
      if(a.keywords.length>=40){status('Remove a keyword to make room for suggestions.');return;}
      void work('Looking for saved analysis…',async()=>{
        let analysis=(await api('media.php?asset_id='+a.id)).asset.image_analysis;
        const reuse=analysis?.tags?.length&&confirm('Use the existing image analysis without a new AI request? Cancel to review a new request.');
        if(!reuse){
          if(!confirm('Send this image to your configured vision model for mood and genre keywords? Provider charges may apply.')){
            status('No new analysis requested.');return;
          }
          status('Analyzing '+a.title+'…');
          analysis=(await api('media.php',{action:'analyze_image',purpose:'streaming_banner',id:a.id,
            request_id:requestId().replaceAll('-','')})).analysis;
        }
        if(!analysis?.tags)throw new Error('No suggestions are available yet. Try again or enter your own keywords.');
        const words=unique([...a.keywords,...analysis.tags,...analysis.objects,...analysis.colors]
          .flatMap(tag=>tag.split(/[,\n]/))).filter(word=>new TextEncoder().encode(word).length<=100);
        if(!words.length)throw new Error('No keywords found. Enter your own matching terms.');
        a.keywords=words.slice(0,40);
        $('#bannerTags').value=a.keywords.join(', ');drawTags();change();
        status('Review the keywords, then save banner settings. The Media Library analysis stays private.');
      });
    };
    function picker(reference){
      const dialog=$('#bannerPicker'),search=$('#bannerSearch'),grid=$('#bannerChoices'),accept=$('#acceptPick');
      const picked=new Map((reference?refs:[]).map(a=>[a.id,a]));
      const limit=reference?4:settings.limit-images.length;
      let pending=0,list=[],timer;
      $('#bannerPickerTitle').textContent=reference?'Choose reference images':'Add from Media Library';
      accept.textContent=reference?'Use selected references':'Add banners';
      search.value='';
      const summary=()=>{
        const bytes=Array.from(picked.values()).reduce((sum,a)=>sum+a.bytes,0);
        $('#pickCount').textContent=picked.size+' of '+limit+' selected'+(reference?' · '+(bytes/1048576).toFixed(1)+' / 12 MB':'');
        accept.disabled=picked.size>limit||(reference?bytes>12*1048576:!picked.size);
        for(const b of grid.querySelectorAll('button')){
          const id=Number(b.dataset.asset),selected=picked.has(id);
          b.setAttribute('aria-pressed',String(selected));
          b.disabled=!!b.dataset.blocked||(!selected&&picked.size>=limit);
        }
      };
      const load=async()=>{
        const ticket=++pending;
        grid.textContent='Loading images…';
        try{
          const result=await api(endpoint+'?library=1&q='+encodeURIComponent(search.value.trim()));
          if(ticket!==pending||!dialog.open)return;
          list=result.images;
          grid.innerHTML=list.map(a=>{
            const blocked=reference?(a.bytes>10485760||a.bytes<200?'Outside size limit':''):
              (images.some(row=>row.id===a.id)?'Already added':'');
            return `<button type="button" data-asset="${a.id}" data-blocked="${blocked}">
              <img loading="lazy" alt="" src="${imageURL(a)}"><span>${esc(a.title)}</span>
              <small>${blocked||a.width+' × '+a.height}</small></button>`;
          }).join('')||'No matching images. Upload a JPEG, PNG or WebP to the Media Library.';
          summary();
        }catch(e){if(ticket===pending)grid.textContent=e.message;}
      };
      grid.onclick=e=>{
        const b=e.target.closest('button');if(!b)return;
        const id=Number(b.dataset.asset);
        if(picked.has(id))picked.delete(id);else picked.set(id,list.find(a=>a.id===id));
        summary();
      };
      search.oninput=()=>{clearTimeout(timer);timer=setTimeout(load,220);};
      $('#cancelPick').onclick=()=>dialog.close();
      dialog.onclose=()=>{clearTimeout(timer);pending++;grid.replaceChildren();};
      accept.onclick=()=>{
        const selected=Array.from(picked.values());dialog.close();
        if(reference){refs=selected;drawRefs();}
        else{add(selected);status('Review your selection and save to publish.');}
      };
      dialog.showModal();search.focus();summary();void load();
    }
    $('#browseBanners').onclick=()=>{feedback('.sb-tools');picker(false);};
    $('#bannerRefs').onclick=()=>picker(true);
    function drawRefs(){
      $('#bannerRefList').innerHTML=refs.map((a,n)=>`<button type="button" class="secondary" data-ref="${n}" aria-label="Remove reference ${esc(a.title)}">
        <img alt="" src="${imageURL(a)}">${esc(a.title)} ×</button>`).join('');
      $('#bannerConsentRow').hidden=!refs.length;$('#bannerConsent').checked=false;
    }
    $('#bannerRefList').onclick=e=>{
      const b=e.target.closest('[data-ref]');if(!b)return;
      refs.splice(Number(b.dataset.ref),1);drawRefs();
    };
    $('#createBanner').onclick=$('#closeStudio').onclick=()=>{
      const section=$('#bannerStudio');section.hidden=!section.hidden;
      $('#createBanner').setAttribute('aria-expanded',String(!section.hidden));
      if(!section.hidden)$('#bannerPrompt').focus();else $('#createBanner').focus();
    };
    function review(result){
      generated=result;
      $('#bannerOutput').hidden=!result;
      $('#generateBanner').disabled=!!result;
      if(result)$('#bannerOutput img').src=imageURL({uuid:result.asset_uuid},'large');
    }
    const studioStatus=$('#bannerStudioStatus');
    $('#generateBanner').onclick=()=>{
      const text=$('#bannerPrompt').value.trim().replace(/\s+/g,' '),quality=$('#bannerQuality').value;
      if(text.length<8){studioStatus.textContent='Describe the scene you want to generate.';$('#bannerPrompt').focus();return;}
      if(refs.length&&!$('#bannerConsent').checked){studioStatus.textContent='Confirm permission to use the references.';return;}
      const prompt=text+' — Landscape music banner. Keep key subjects on the right within the central horizontal band for a wide crop. Leave calm, darker space on the left for a title overlay. No lettering, logos or borders.';
      const summary=refs.length?refs.map(r=>r.title).join(', '):'No references';
      if(!confirm(`Send this prompt and ${refs.length} reference image(s) to OpenAI for one paid generation?\n\n${prompt}\n\n${summary}\n${model} · 1536 × 1024 · ${quality} · opaque`))return;
      void work('Saving the approved brief…',async()=>{
        const result=await api('image-generation.php',{action:'save_draft',prompt,quality,background:'opaque',size:'1536x1024',
          request_key:requestId(),reference_asset_ids:refs.map(a=>a.id),reference_consent:$('#bannerConsent').checked});
        const {id}=result.job;
        if(result.job.model!==model||result.job.prompt!==prompt)throw new Error('The model or prompt changed. Review the draft in AI Image Studio.');
        await api('image-generation.php',{action:'approve_prompt',id,confirmed:true});
        studioStatus.textContent='Generating your private preview. Job #'+id+' is also available in AI Image Studio.';
        try{
          const output=await api('image-generation.php',{action:'generate',id,confirmed:true});
          review({...output.result,job:id});
          studioStatus.textContent='Inspect this private preview before adding it to your banners.';
        }catch(e){throw new Error(e.message+' Check job #'+id+' in AI Image Studio before requesting another image.');}
      },studioStatus);
    };
    $('#skipBanner').onclick=()=>{review(null);studioStatus.textContent='Private preview kept in AI Image Studio.';};
    $('#acceptBanner').onclick=()=>{
      if(!generated||!$('#bannerOutput img').naturalWidth){studioStatus.textContent='Wait for the image to load so you can review it.';return;}
      if(images.length>=settings.limit){studioStatus.textContent='Remove a banner to make room first.';return;}
      void work('Approving image…',async()=>{
        await api('image-generation.php',{action:'approve_asset',id:generated.job,confirmed:true});
        add([{id:generated.asset_id,uuid:generated.asset_uuid,title:'AI Image Studio · Job #'+generated.job}]);
        review(null);feedback('.sb-tools');$('#bannerStudio').hidden=true;$('#createBanner').setAttribute('aria-expanded','false');
        studioStatus.textContent='';status('Image approved. Save banner settings to publish.');
      },studioStatus);
    };
    $('#bannerSeconds').value=settings.seconds;$('#bannerMatch').checked=settings.match;
    $('#bannerSeconds').oninput=$('#bannerMatch').onchange=change;
    $('#resetBanners').onclick=()=>{
      if(confirm('Reload saved banners and discard edits? Uploaded files stay in the Media Library.'))void mount(root);
    };
    $('#saveBanners').onclick=()=>{
      feedback('#bannerWork');
      const seconds=active().length<2?settings.seconds:Number($('#bannerSeconds').value);
      if(!Number.isInteger(seconds)||seconds<5||seconds>60){status('Set the interval from 5 to 60 seconds.');$('#bannerSeconds').focus();return;}
      if(images.some(a=>a.keywords.length>40)){status('Use up to 40 keywords per image.');return;}
      if(!confirm(active().length?'Show '+active().length+' enabled banner image(s) publicly on Live Streaming?':'Return to the default streaming banner?'))return;
      void work('Saving…',async()=>{
        const result=await api(endpoint,{action:'save',confirmed:true,revision:settings.revision,seconds,match:$('#bannerMatch').checked,
          images:images.map(({id,uuid,enabled,focus,keywords})=>({id,uuid,enabled,focus,keywords}))});
        settings=result.settings;images=settings.images;dirty=false;$('#bannerSeconds').value=settings.seconds;draw();
        status('Banner settings saved. Reload Live Streaming to see your changes.');
      });
    };
    draw();
  }
  window.SFStreamingBannersAdmin={mount};
})();
