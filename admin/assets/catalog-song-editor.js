/* Catalog editing is scoped to one mounted form. No work runs on publication or playback. */
(() => {
  'use strict';
  const states=new WeakMap();
  const changed=el=>el.dispatchEvent(new Event('input',{bubbles:true}));
  const languages=['Arabic','Bengali','Cantonese','Chinese (Simplified)','Chinese (Traditional)','Czech','Danish',
    'Dutch','English','Finnish','French','German','Greek','Hebrew','Hindi','Hungarian','Indonesian','Italian',
    'Japanese','Korean','Mandarin','Norwegian','Persian','Polish','Portuguese','Portuguese (Brazil)','Punjabi',
    'Romanian','Russian','Spanish','Swedish','Tagalog','Thai','Turkish','Ukrainian','Urdu','Vietnamese'];

  function bindTemplate(form,track,{templates,esc},state){
    const host=form.querySelector('#trackTemplate'),meta=track.metadata||{},current=meta.template;
    const more={artist_display:'Artist display',artist_legal:'Artist legal name',performing_artist:'Performing artist',
      executive_producer:'Executive producer',label:'Label',catalog_number:'Catalog number',release_year:'Release year',
      release_date:'Release date',genre:'Genre',subgenre:'Subgenre',language:'Language'};
    host.innerHTML=`<div class="song-editor-row">
      <label class="field">Metadata template
        <select id="songTemplate"><option value="">${templates.length?'Choose a template':'No templates yet'}</option>
        ${templates.map(t=>`<option value="${esc(t.id)}">${esc(t.name)} · v${Number(t.version)||1}</option>`).join('')}</select>
      </label>
      <label class="field">Apply to<select id="templateMode"><option value="fill">Empty fields only</option>
        <option value="replace">All matching fields</option></select></label>
      <button type="button" id="applyTemplate" class="secondary">Apply template</button>
    </div>
    <p id="templateStatus" role="status">${current?`Saved with ${esc(current.name)} · v${Number(current.version)||1}.`:''}</p>
    <p class="hint">${templates.length?'Review the credits and release details before saving. ISRC, audio, artwork, pricing and publishing stay unchanged.':'Create a template under Music & Media → Metadata Templates.'}</p>
    <details><summary>Artist, release &amp; rights details</summary><div class="form-grid">
      ${Object.entries(more).map(([key,label])=>`<label class="field">${label}<input data-m="${key}" value="${esc(meta[key]||'')}"></label>`).join('')}
      <label class="field span3">Rights notes<textarea data-m="rights_notes">${esc(meta.rights_notes||'')}</textarea></label>
    </div><p id="templateCredits"></p></details>`;
    const select=host.querySelector('#songTemplate'),mode=host.querySelector('#templateMode');
    const apply=host.querySelector('#applyTemplate'),status=host.querySelector('#templateStatus');
    const credits=host.querySelector('#templateCredits');
    const showCredits=values=>{
      credits.textContent=['co_writers','performers'].map(key=>{
        const names=(values[key]||[]).map(row=>row.name).filter(Boolean);
        return names.length?(key==='co_writers'?'Co-writers · ':'Performers · ')+names.join(', '):'';
      }).filter(Boolean).join('   /   ');
    };
    showCredits(meta);
    if(templates.some(t=>t.id===current?.id))select.value=current.id;
    select.disabled=mode.disabled=!templates.length;
    const fields=[...form.querySelectorAll('[data-m]')].filter(input=>input.dataset.m!=='isrc');
    const initial=new Map(fields.map(input=>[input,input.value]));
    // If the administrator switches templates, undo only unedited values from the last preview.
    const copied=new Map();
    const selected=()=>templates.find(t=>t.id===select.value);
    select.onchange=mode.onchange=()=>{
      apply.disabled=!selected();
      status.textContent=selected()?'Apply to preview these defaults on this song.':'Choose a template to apply.';
    };
    apply.disabled=!selected();
    apply.onclick=()=>{
      const template=selected();if(!template)return;
      for(const [input,copy] of copied)if(input.value===copy)input.value=initial.get(input);
      copied.clear();
      const defaults=template.defaults||{},fill=mode.value==='fill';
      for(const input of fields){
        initial.set(input,input.value);
        const value=String(defaults[input.dataset.m]??'').trim();
        if(!value||(fill&&input.value.trim()))continue;
        if(value!==input.value){input.value=value;copied.set(input,input.value);}
      }
      const next={...meta};
      for(const key of ['co_writers','performers']){
        if(defaults[key]?.length&&(!fill||!meta[key]?.length))next[key]=defaults[key];
      }
      showCredits(next);
      state.template={id:template.id,version:template.version,fill_only:fill};
      status.textContent=`${template.name} · ${copied.size} fields updated. Review the values and save the track to keep them.`;
      if(next.co_writers!==meta.co_writers||next.performers!==meta.performers)host.querySelector('details').open=true;
      changed(select);
    };
  }

  // Story notes have a separate publication boundary. Keep drafts out of generic track saves.
  function bindKnowledge(form,track,{api},state){
    const section=document.createElement('details');
    section.id='artistKnowledge';
    section.className='form-section';
    section.innerHTML=`
      <summary><span>Artist knowledge</span><small>Stories &amp; listening moments</small></summary>
      <div id="akBody" hidden>
        <div class="ak-header"><strong id="akStatus"></strong><span id="akPublished"></span></div>
        <p class="hint">These notes save separately from track metadata. Listeners and the AI writer can use only the version you publish here.</p>
        <div class="ak-fields">
          <label class="field ak-wide">Short story<textarea data-fact="story" rows="3" placeholder="What would you tell a listener about this recording?"></textarea></label>
          <label class="field">Inspiration<textarea data-fact="inspiration" rows="3" placeholder="Where did the song start?"></textarea></label>
          <label class="field">Meaning behind the lyrics<textarea data-fact="meaning" rows="3" placeholder="Explain an image or a turning point in your own words."></textarea></label>
          <label class="field">Production notes<textarea data-fact="production" rows="3" placeholder="A performance choice, instrument or studio detail"></textarea></label>
          <label class="field">Alternate versions<textarea data-fact="versions" rows="3" placeholder="How does this take differ from the others?"></textarea></label>
          <label class="field">Recording date<input type="date" data-fact="recordedOn"></label>
          <label class="field">Recording location<input data-fact="recordedAt" placeholder="Studio or city"></label>
        </div>
        <div class="ak-rule">
          <h3>Listening moments</h3>
          <p class="hint">Mark a detail worth hearing and write a question for the listener. Use the playhead or enter minutes and seconds.</p>
          <div class="ak-header"><audio id="akAudio" controls preload="none" aria-label="Preview published listening copy"></audio>
            <button id="akMark" class="secondary" type="button">Mark current time</button>
          </div>
          <div id="akCues"></div>
          <div class="ak-header"><button class="secondary" id="akAdd" type="button">Add moment</button><small id="akLength"></small></div>
        </div>
        <div class="ak-rule">
          <p id="akAvailability" class="hint"></p>
          <label class="ak-consent"><input type="checkbox" id="akApprove"><span>I verified these details and approve sharing them with listeners and the AI writer.</span></label>
          <div class="song-editor-buttons">
            <button type="button" class="secondary" id="akDraft">Save draft</button>
            <button type="button" class="primary" id="akPublish">Publish knowledge</button>
            <button type="button" class="secondary" id="akRevert">Discard edits</button>
            <button type="button" class="danger" id="akWithdraw">Unpublish</button>
          </div>
        </div>
      </div>
      <p id="akMessage" role="status" tabindex="-1"></p>`;
    form.querySelector('#trackLyrics').before(section);
    const $=s=>section.querySelector(s);
    const body=$('#akBody'),message=$('#akMessage'),player=$('#akAudio'),rows=$('#akCues'),approval=$('#akApprove');
    const fields=Array.from(section.querySelectorAll('[data-fact]'));
    const active=()=>form.isConnected&&states.get(form)===state;
    const time=sec=>Math.floor(sec/60)+':'+String(sec%60).padStart(2,'0');
    const endpoint='artist-knowledge.php';
    let data,busy=false,dirty=false;
    function feedback(text,bad=false){
      message.textContent=text;
      message.classList.toggle('ak-error',bad);
    }
    function buttons(){
      $('#akPublish').disabled=!data?.available||!approval.checked;
      $('#akDraft').disabled=$('#akRevert').disabled=!dirty;
      $('#akWithdraw').hidden=!data?.live;
      $('#akWithdraw').disabled=dirty;
      $('#akAdd').disabled=$('#akMark').disabled=!data?.duration||rows.childElementCount>=data?.limits.moments;
      $('#akLength').textContent=data.duration?'Song length '+time(data.duration)+' · '+rows.childElementCount+' of '+data.limits.moments+' moments':'Save the song duration to add a moment.';
      $('#akStatus').textContent=dirty?'Unsaved edits':data.live&&data.current?
        (JSON.stringify(data.draft)===JSON.stringify(data.live)?'Published':'New draft · earlier version live'):
        data.live?'Publication paused':data.updatedAt?'Private draft':'No published notes';
    }
    function changed(){
      dirty=true;approval.checked=false;feedback('');buttons();
    }
    function add(moment){
      const row=document.createElement('div');
      row.className='ak-cue';
      row.innerHTML=`
        <label class="field">Time<input data-time maxlength="7" placeholder="0:00" aria-label="Moment time"></label>
        <label class="field">Listen for<input data-label maxlength="90" placeholder="A double vocal enters"></label>
        <label class="field">Follow-up question<input data-question maxlength="160" placeholder="What changed in that phrase?"></label>
        <div class="ak-controls"><button type="button" class="secondary" data-audition>Preview</button>
        <button type="button" class="secondary" data-remove>Remove</button></div>`;
      row.querySelector('[data-time]').value=moment?time(moment.seconds):'';
      row.querySelector('[data-label]').value=moment?.label||'';
      row.querySelector('[data-question]').value=moment?.question||'';
      row.querySelector('[data-remove]').onclick=()=>{row.remove();changed();};
      const listen=row.querySelector('[data-audition]');
      listen.hidden=!data.audio;
      listen.onclick=async()=>{
        try{
          const at=position(row);
          player.currentTime=at;
          await player.play();
          feedback('');
        }catch(error){feedback(error instanceof RangeError?error.message:'This preview is unavailable. Check the published recording.',true);}
      };
      rows.append(row);
      return row;
    }
    function position(row){
      const field=row.querySelector('[data-time]');
      const match=/^(?:(\d{1,4}):([0-5]\d)|(\d{1,5}))$/.exec(field.value.trim());
      const seconds=match&&(match[3]!==undefined?Number(match[3]):Number(match[1])*60+Number(match[2]));
      if(!match||seconds>=data.duration||(Number.isFinite(player.duration)&&seconds>=player.duration)){
        field.focus();
        throw new RangeError('Use a time inside this recording, for example 0:05 or 5.');
      }
      return seconds;
    }
    function show(next){
      data=next;dirty=false;
      for(const field of fields){
        field.maxLength=data.limits[field.dataset.fact];
        field.value=data.draft[field.dataset.fact]||'';
      }
      rows.replaceChildren();
      for(const cue of data.draft.moments)add(cue);
      player.hidden=$('#akMark').hidden=!data.audio;
      if(data.audio&&player.getAttribute('src')!=='../'+data.audio)player.src='../'+data.audio;
      $('#akPublished').textContent=data.current?'Live since '+new Date(data.approvedAt).toLocaleDateString():'';
      $('#akAvailability').textContent=!data.available?'Publish a playable song and release before sharing artist knowledge.':
        data.live&&!data.current?'The recording changed. Check all notes and timestamps before publishing again.':
        'Leave out private information, links and unverified details. Any edits require fresh approval.';
      approval.disabled=!data.available;
      approval.checked=false;
      body.hidden=false;
      buttons();
    }
    function collect(){
      const result={moments:[]};
      for(const field of fields)if(field.value.trim())result[field.dataset.fact]=field.value.trim();
      for(const row of rows.children)result.moments.push({seconds:position(row),
        label:row.querySelector('[data-label]').value.trim(),question:row.querySelector('[data-question]').value.trim()});
      return result;
    }
    async function update(action){
      if(busy||!active())return;
      if(action==='withdraw'&&!confirm('Remove these notes and moments from future messages? Your saved draft will stay here.'))return;
      try{
        let input;
        if(action)input={id:track.id,revision:data.revision,trackRevision:data.trackRevision,action,
          confirmed:action==='withdraw'||approval.checked,notes:action==='withdraw'?undefined:collect()};
        busy=true;body.inert=true;
        feedback(action?'Saving artist knowledge…':'Loading artist knowledge…');
        const response=await api(endpoint+(action?'':'?id='+encodeURIComponent(track.id)),input);
        if(!active())return;
        show(response.knowledge);
        feedback(({draft:'Private draft saved. Listener messages are unchanged.',publish:'Published for future listener messages.',
          withdraw:'Unpublished. The private draft is still here.'})[action]||'');
      }catch(error){if(active())feedback(error.message,true);}
      finally{busy=false;body.inert=false;}
    }
    section.ontoggle=()=>{
      if(!section.open){player.pause();return;}
      if(!data)void update();
    };
    section.addEventListener('input',event=>{
      if(!data||event.target===player)return;
      if(event.target===approval)buttons();
      else changed();
    });
    section.addEventListener('keydown',event=>{
      if(event.key==='Enter'&&event.target.tagName==='INPUT')event.preventDefault();
    });
    $('#akAdd').onclick=()=>{add().querySelector('[data-time]').focus();changed();};
    $('#akMark').onclick=()=>{
      const seconds=Math.floor(player.currentTime);
      if(seconds>=data.duration){feedback('Choose a point before the song ends.',true);return;}
      player.pause();
      add({seconds}).querySelector('[data-label]').focus();changed();
    };
    $('#akDraft').onclick=()=>update('draft');
    $('#akPublish').onclick=()=>update('publish');
    $('#akWithdraw').onclick=()=>update('withdraw');
    $('#akRevert').onclick=()=>{if(confirm('Discard unsaved changes to artist knowledge?')){show(data);feedback('');}};
    form.addEventListener('submit',event=>{
      if(!dirty&&(!busy||!data))return;
      event.preventDefault();event.stopImmediatePropagation();
      section.open=true;
      feedback(busy?'Wait for the artist knowledge save to finish.':'Save your artist knowledge draft or discard those edits before saving the track.',true);
      message.focus();
    },true);
  }

  function mount(form,track,context){
    const {api,esc,site}=context;
    const state={revision:track.edit_revision,versions:(track.lyrics_translations||[]).map(v=>({...v}))};
    states.set(form,state);
    bindTemplate(form,track,context,state);
    bindKnowledge(form,track,context,state);
    const $=s=>form.querySelector(s);
    const editor=$('#trackLyrics'),lyrics=$('[data-p="lyrics"]'),start=$('#translateLyrics'),pause=$('#pauseLyrics');
    const status=$('#lyricsStatus'),progress=$('#lyricsProgress'),languagesHost=$('#languageEditor');
    const active=()=>form.isConnected&&states.get(form)===state;
    const trackId=String(track.id);
    const canTranscribe=track.public_visible!==false&&!['draft','hidden','archived','deleted','private'].includes(track.state)&&
      /^api\/media\.php\?id=M[A-F0-9]{20}(?:&variant=original)?$/.test(track.audio||'')&&track.audio!==track.private_master_audio;
    if(!canTranscribe){
      start.disabled=true;
      $('#lyricsHelp').textContent='Publish a full MP3 or PCM WAV listening copy from the Media Library to transcribe audio. You can still paste lyrics and translate them.';
    }
    languagesHost.innerHTML=`<h4>Translations</h4>
      <p class="hint">Choose or type a language to translate the words above. Each language stays private until you approve it and publish the original lyrics.</p>
      <div class="song-editor-row">
        <label class="field">Add a language<input id="lyricsLanguage" list="lyricsLanguages" maxlength="60" autocomplete="off" placeholder="Choose or type a language"></label>
        <datalist id="lyricsLanguages">${languages.map(name=>`<option value="${esc(name)}"></option>`).join('')}</datalist>
        <button type="button" id="addLanguage" class="secondary">Translate to language</button>
      </div>
      <p id="languageStatus" role="status"></p>
      <div id="versionEditor" hidden>
        <div class="song-editor-row">
          <label class="field">Saved &amp; draft languages<select id="lyricsVersion"></select></label>
          <button type="button" id="redoLanguage" class="secondary">Translate again</button>
          <button type="button" id="removeLanguage" class="secondary">Remove language</button>
        </div>
        <label class="field"><span id="versionTitle"></span><textarea rows="8" dir="auto" id="translatedText"></textarea></label>
        <label><input type="checkbox" id="publishTranslation"> Approve this translation for Lyrics &amp; Credits</label>
        <p class="hint">Save the track to apply approval. Editing either text resets approval. The original must also be published below.</p>
      </div>`;
    const versions=state.versions,choice=$('#lyricsVersion'),translated=$('#translatedText');
    const approval=$('#publishTranslation');
    const language=$('#lyricsLanguage'),notice=$('#languageStatus');
    function showVersion(index){
      $('#versionEditor').hidden=!versions.length;
      choice.innerHTML=versions.map((row,i)=>`<option value="${i}">${esc(row.language)}</option>`).join('');
      choice.value=String(index);
      const row=versions[index];
      $('#versionTitle').textContent=row?row.language+' lyrics':'';
      translated.value=row?.text||'';
      approval.checked=row?.publish??row?.approved??false;
    }
    showVersion(0);
    choice.onchange=()=>showVersion(Number(choice.value));
    approval.onchange=()=>{versions[Number(choice.value)].publish=approval.checked;};
    translated.oninput=()=>{
      const version=versions[Number(choice.value)];
      version.text=translated.value;
      approval.checked=version.publish=false;
    };
    lyrics.addEventListener('input',()=>{
      approval.checked=false;
      versions.forEach(row=>row.publish=false);
      if(versions.length)notice.textContent='The original changed. Review saved translations before publishing.';
    });
    $('#removeLanguage').onclick=()=>{
      const index=Number(choice.value);
      if(!confirm(`Remove the ${versions[index].language} version when this song is saved?`))return;
      versions.splice(index,1);showVersion(0);changed(choice);notice.textContent='Save the track to confirm removal.';
    };
    function busy(kind){
      if(kind)form.dataset.lyricsBusy=kind;else delete form.dataset.lyricsBusy;
      editor.setAttribute('aria-busy',String(!!kind));
      for(const button of form.querySelectorAll('#trackLyrics button,button[type="submit"]'))button.disabled=!!kind;
      start.disabled=!!kind||!canTranscribe;
      pause.hidden=kind!=='audio';pause.disabled=false;
      language.disabled=choice.disabled=approval.disabled=!!kind;
      translated.readOnly=!!kind;
    }
    async function translate(name,replace=false){
      const original=lyrics.value,clean=name.trim().replace(/ +/g,' ');
      if(!original.trim()){notice.textContent='Transcribe or enter the words as sung first.';lyrics.focus();return;}
      if(!clean){notice.textContent='Choose a language first.';language.focus();return;}
      const existing=versions.findIndex(row=>row.language.toLowerCase()===clean.toLowerCase());
      if(existing>=0){
        showVersion(existing);
        if(!replace){notice.textContent='This language is already on the song. Edit it below or choose Translate again.';return;}
        if(!confirm(`Replace the ${clean} text with a new translation of the original?`))return;
      }
      busy('translation');
      try{
        let index=0,total=1,text='';
        while(index<total&&active()){
          notice.textContent=`Translating into ${clean}… ${index?`Part ${index+1} of ${total}`:''}`;
          const part=await api('song-lyrics-translate.php',{track_id:trackId,lyrics:original,language:clean,index});
          if(!active())return;
          if(lyrics.value!==original)throw new Error('The words changed. Translate again when ready.');
          if(part.index!==index||!Number.isInteger(part.total)||part.total<=index||
             (index&&part.total!==total)||!part.text?.trim())throw new Error('Translation incomplete. No version was replaced.');
          total=part.total;index++;text+=part.text;
        }
        if(!active())return;
        if(new TextEncoder().encode(text).length>42000)throw new Error('That translation exceeds the song text limit. No version was replaced.');
        if(existing<0)versions.push({language:clean,text});else versions[existing].text=text;
        language.value='';showVersion(existing<0?versions.length-1:existing);
        changed(translated);notice.textContent=`${clean} is ready for review. Save the track to keep this version.`;
      }catch(e){notice.textContent=e.message;}
      finally{if(active())busy('');}
    }
    $('#addLanguage').onclick=()=>translate(language.value);
    $('#redoLanguage').onclick=()=>translate(versions[Number(choice.value)].language,true);
    language.onkeydown=e=>{if(e.key==='Enter'){e.preventDefault();translate(language.value);}};

    const post=(action,job)=>api('song-lyrics-import.php',{action,track_id:trackId,job_id:job?.id});
    let durationNote='';
    const show=job=>{
      progress.hidden=false;progress.max=job.total_chunks;progress.value=job.completed_chunks;
      status.textContent=durationNote+`${job.completed_chunks} of ${job.total_chunks} parts complete. `;
      if(job.status==='paused'){
        status.textContent+=job.error_code==='daily_import_budget'&&!site.lyrics_budget_override
          ?'Daily limit reached. Wait for the rolling 24-hour allowance or enable Override daily lyrics budget in Admin → Settings → Public Site.'
          :'Paused. Select Translate Lyrics to resume from the next part.';
      }else if(job.status==='unknown')status.textContent+='Provider outcome unknown. Check usage before requesting another transcription.';
      else if(job.status==='ready')status.textContent+='Select Translate Lyrics to load the complete draft without transcribing again.';
      else if(job.status==='failed')status.textContent+='Check the recording and AI Providers, then select Translate Lyrics to retry.';
      else if(job.status==='stale')status.textContent+='The recording changed. Reopen the song.';
      else if(form.dataset.lyricsBusy)status.textContent+='Keep this editor open to continue.';
      else status.textContent+='Select Translate Lyrics to continue.';
    };
    let started=false,stop=false;
    // A read must never start a paid job or replace a newer response.
    if(canTranscribe)api('song-lyrics-import.php?track_id='+encodeURIComponent(trackId)).then(r=>{
      if(active()&&!started&&r.jobs?.[0])show(r.jobs[0]);
    }).catch(()=>{if(active()&&!started)status.textContent='Select Translate Lyrics to check transcription availability.';});
    pause.onclick=()=>{
      stop=true;pause.disabled=true;status.textContent='Pausing after the current request…';
    };
    start.onclick=async()=>{
      const before=lyrics.value;
      if(before.trim()&&!confirm('Replace the editable words with the full recording’s transcript? The saved song stays unchanged until you save the track.'))return;
      started=true;stop=false;busy('audio');status.textContent='Checking the full recording…';
      try{
        let {job}=await post('prepare');
        durationNote=job.duration_note?job.duration_note+' ':'';
        if(!active())return;
        if(job.status==='paused'&&!stop)({job}=await post('resume',job));
        else if(job.status==='failed'&&!stop)({job}=await post('retry',job));
        if(!active())return;
        show(job);
        while(active()&&job.status==='queued'){
          if(stop){show((await post('pause',job)).job);return;}
          const result=await post('transcribe',job);
          if(!active())return;
          job=result.job;show(job);
          if(!result.advanced&&job.status==='queued'){
            status.textContent+='Another request is active. Select Translate Lyrics to continue later.';return;
          }
        }
        if(job.status!=='ready'){
          if(job.status==='processing')status.textContent+='A part is processing. Select Translate Lyrics again when it finishes.';
          return;
        }
        const draft=await post('draft',job);
        if(!active())return;
        if(lyrics.value!==before){status.textContent='Your edits were kept. Select Translate Lyrics again to load the finished draft.';return;}
        if(!draft.lyrics||draft.total!==job.total_chunks)throw new Error('Incomplete draft. Existing words were kept.');
        if(draft.silent_blocks.length&&!confirm(`No words detected in parts ${draft.silent_blocks.join(', ')} of ${draft.total}. These may be instrumental. Load the draft for review?`))return;
        state.jobId=job.id;lyrics.value=draft.lyrics;changed(lyrics);
        status.textContent=durationNote+`All ${draft.total} parts processed. Review the words and save the track.`;
        if(draft.silent_blocks.length)status.textContent+=` Check parts ${draft.silent_blocks.join(', ')} for missing vocals.`;
      }catch(e){status.textContent=e.message+' Your saved lyrics are unchanged.';}
      finally{if(active())busy('');}
    };
  }

  function collect(form,patch){
    const state=states.get(form);
    if(!state)throw new Error('Reopen this song before saving.');
    // A lyrics-only edit must not turn defaults into commerce changes, flatten
    // a multiline story, regenerate credits, or overwrite unrelated fields.
    for(const input of form.querySelectorAll('[data-p],[data-list],[data-m]')){
      if(input.value!==input.defaultValue)continue;
      if(input.dataset.m)delete patch.metadata[input.dataset.m];
      else delete patch[input.dataset.p||input.dataset.list];
    }
    for(const input of form.querySelectorAll('[data-check-p]')){
      if(input.disabled||input.checked===input.defaultChecked)delete patch[input.dataset.checkP];
    }
    const licenses=form.querySelector('[data-vinyl-packages="track"]');
    if(licenses.value===licenses.defaultValue)delete patch.vinyl_license_packages;
    if(![...form.querySelectorAll('[data-a],[data-archive-list],[data-archive-personnel],[data-archive-media]')]
        .some(el=>el.value!==el.defaultValue))delete patch.archive;
    if(state.template)patch.template=state.template;
    if(!state.template&&!Object.keys(patch.metadata).length)delete patch.metadata;
    patch.lyrics_translations=state.versions;
    return {edit_revision:state.revision,lyrics_job_id:state.jobId};
  }
  window.SFCatalogSongEditor=Object.freeze({mount,collect});
})();
