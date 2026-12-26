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
    start.textContent='Transcribe lyrics';
    $('#lyricsHelp').textContent='New scans use OpenAI and Active Tokens. Vocal focus reduces bass and lifts consonants when available. Completed scans reopen free. Change these settings and rescan selected parts to try again.';
    const scanControls=document.createElement('div');
    scanControls.hidden=!canTranscribe;
    scanControls.innerHTML=`<div class="song-editor-row">
      <label class="field">Recording mix<select id="lyricsMix">
        <option value="focus">Vocal focus</option><option value="original">Original mix</option>
      </select></label>
      <label class="field">Language sung<select id="lyricsSungLanguage">
        <option value="">Detect automatically</option>
        <option value="en">English</option><option value="es">Spanish</option>
        <option value="fr">French</option><option value="pt">Portuguese</option>
        <option value="it">Italian</option><option value="de">German</option>
        <option value="nl">Dutch</option><option value="hi">Hindi</option>
        <option value="ja">Japanese</option><option value="ko">Korean</option><option value="zh">Chinese</option>
      </select></label>
    </div>`;
    $('#lyricsHelp').after(scanControls);
    const mix=$('#lyricsMix'),sung=$('#lyricsSungLanguage');

    if(!canTranscribe){
      start.disabled=true;
      $('#lyricsHelp').textContent='Publish a full MP3 or PCM WAV listening copy from the Media Library to transcribe audio. You can still paste lyrics and translate them.';
    }
    languagesHost.innerHTML=`<h4>Translations</h4>
      <p class="hint">Translate the words in the editor into another language. This uses the text model without scanning the recording. Each translation stays private until you approve it and publish the original lyrics.</p>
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
      language.disabled=choice.disabled=approval.disabled=mix.disabled=sung.disabled=!!kind;
      if(kind)review.querySelector('audio')?.pause();
      translated.readOnly=!!kind;
      review.inert=!!kind;
      if(!kind)updateReview();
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
      }catch(e){notice.textContent='Translation stopped. '+e.message;}
      finally{if(active())busy('');}
    }
    $('#addLanguage').onclick=()=>translate(language.value);
    $('#redoLanguage').onclick=()=>translate(versions[Number(choice.value)].language,true);
    language.onkeydown=e=>{if(e.key==='Enter'){e.preventDefault();translate(language.value);}};

    const review=document.createElement('section');
    review.id='lyricsReview';review.hidden=true;
    review.setAttribute('aria-label','Review transcription');
    status.after(review);
    const post=(action,job,extra)=>api('song-lyrics-import.php',{action,track_id:trackId,job_id:job?.id,...extra});
    const stamp=ms=>Math.floor(ms/60000)+':'+String(Math.floor(ms/1000)%60).padStart(2,'0');
    let durationNote='',started=false,stop=false,updateReview=()=>{},lastLoaded=null;
    const show=job=>{
      progress.hidden=false;progress.max=job.total_chunks;progress.value=job.completed_chunks;
      status.textContent=durationNote+`${job.completed_chunks} of ${job.total_chunks} parts complete. `;
      if(job.status==='paused'){
        status.textContent+=job.error_code==='daily_import_budget'&&!site.lyrics_budget_override
          ?'Daily limit reached. Wait for the rolling 24-hour allowance or enable Override daily lyrics budget in Admin → Settings → Public Site.'
          :'Paused. Select Transcribe lyrics to resume from the next part.';
      }else if(job.status==='unknown')status.textContent+='Provider outcome unknown. Check usage before requesting another transcription.';
      else if(job.status==='ready')status.textContent+='Checking the transcription for missing words…';
      else if(job.status==='failed')status.textContent+='Check the recording and AI Providers, then select Transcribe lyrics to retry.';
      else if(job.status==='stale')status.textContent+='The recording changed. Reopen the song.';
      else if(form.dataset.lyricsBusy)status.textContent+='Keep this editor open to continue.';
      else status.textContent+='Select Transcribe lyrics to continue.';
    };
    // Explain the last attempt without attributing a stale job to a republished recording.
    if(canTranscribe)api('song-lyrics-import.php?track_id='+encodeURIComponent(trackId)).then(r=>{
      if(!active()||started)return;
      const last=r.jobs?.[0];
      if(last)status.textContent=`Last scan for this song · ${last.completed_chunks} of ${last.total_chunks} parts complete. Select Transcribe lyrics to check the current recording.`;
    }).catch(()=>{if(active()&&!started)status.textContent='Select Transcribe lyrics to check transcription availability.';});

    function reviewDraft(job,draft,before,keepEdits){
      if(typeof draft.lyrics!=='string'||draft.total!==job.total_chunks||
          !Array.isArray(draft.sections)||draft.sections.length!==draft.total||
          draft.sections.some((row,i)=>row.part!==i+1||!Number.isFinite(row.start_ms)||!Number.isFinite(row.end_ms)))
        throw new Error('The transcription is missing a section.');
      const sections=draft.sections;
      const missing=sections.filter(row=>row.issue==='empty');
      const sparse=sections.filter(row=>row.issue==='sparse');
      const hasWords=!!draft.lyrics.trim(),partial=!!draft.partial||!!missing.length||!hasWords;
      const fallback=sections.some(row=>row.mix==='fallback');
      const warning=[
        hasWords?(missing.length?'No words detected in parts '+missing.map(row=>row.part).join(', ')+'.':''):'No words were detected in this scan.',
        sparse.length?'Very few words in parts '+sparse.map(row=>row.part).join(', ')+'.':''
      ].filter(Boolean).join(' ');
      const report=durationNote+(draft.total===1?'One part processed. ':`All ${draft.total} parts processed. `)+(warning?warning+' ':'');
      review.innerHTML=`
        <div class="lyric-review-heading">
          <h4>Review transcription</h4><span>${stamp(job.duration_ms)} · ${sections.length} ${sections.length===1?'part':'parts'}</span>
        </div>
        <p class="hint">${sections.filter(row=>row.words>0).length} of ${sections.length} parts contain words. ${warning?'Listen to the highlighted sections. Try setting the language sung and choosing shorter clips. ':''}Only selected parts will be rescanned.</p>
        ${fallback?'<p class="hint">Vocal focus was unavailable for some clips. Those used the original mix. Try a deep rescan or a complete PCM WAV listening copy.</p>':''}
        <div class="song-editor-row"><label class="field">Rescan length
          <select id="lyricsRescanMode"><option value="standard">Standard · up to 24 seconds</option><option value="deep">Deep · up to 13 seconds</option></select>
        </label></div>
        <div class="lyric-review-controls">
          <button type="button" class="secondary" id="lyricsSelectAll">Select all</button>
          <span id="lyricsSelection" role="status"></span>
          <button type="button" class="primary" id="lyricsRescan">Rescan selected</button>
        </div>
        <div class="lyric-review-list" role="group" aria-label="Parts to rescan">
          ${sections.map(row=>{
            const weak=row.issue==='empty'||row.issue==='sparse';
            const count=esc(row.words)+(row.words===1?' word':' words');
            const label=row.issue==='empty'?'No words':row.issue==='sparse'?'Check vocals · '+count:count;
            return `<div class="lyric-review-part${weak?' weak':''}">
              <label><input type="checkbox" name="lyricsPart" value="${row.part}" ${weak?'checked':''}>
                <span>Part ${row.part}</span>
                <time>${stamp(row.start_ms)} – ${stamp(row.end_ms)}</time>
                <span class="lyric-word-count">${label}</span>
                <span class="lyric-source">${row.mix==='focus'?'Vocal focus':row.mix==='fallback'?'Original mix (fallback)':'Original mix'}${row.sung_language?' · '+esc(row.sung_language.toUpperCase()):''}</span>
              </label>
              <button type="button" class="secondary lyric-listen" data-part="${row.part}" aria-label="Listen to original part ${row.part}">Listen</button>
              ${row.text?`<details><summary>Review text</summary><p dir="auto">${esc(row.text)}</p></details>`:''}
            </div>`;
          }).join('')}
        </div>
        <div class="lyric-review-controls">
          ${draft.previous_id?'<button type="button" id="lyricsPrevious" class="secondary">Compare previous text</button>':''}
          <button type="button" id="lyricsUseDraft" class="secondary">${partial?'Use available text':'Use draft'}</button>
          <button type="button" id="lyricsRestore" class="secondary" hidden>Undo load</button>
        </div>`;
      review.hidden=false;
      for(const listen of review.querySelectorAll('.lyric-listen')){
        listen.onclick=()=>{
          if(!active()||!canTranscribe)return;
          review.querySelector('.lyric-audition')?.remove();
          const prior=review.querySelector('audio');
          prior?.pause();prior?.remove();
          const row=sections[Number(listen.dataset.part)-1];
          const audio=document.createElement('audio');
          audio.controls=true;
          audio.setAttribute('aria-label','Original recording, part '+row.part);
          audio.src='../'+track.audio+'#t='+row.start_ms/1000+','+row.end_ms/1000;
          audio.ontimeupdate=()=>{if(!active()||!audio.isConnected||audio.currentTime>=row.end_ms/1000)audio.pause();};
          const sample=document.createElement('button');
          sample.type='button';sample.className='secondary lyric-audition';
          sample.textContent='Preview vocal focus · free';
          sample.onclick=async()=>{
            if(!active()||!audio.isConnected||sample.disabled)return;
            sample.disabled=true;audio.pause();
            sample.textContent='Preparing vocal focus…';
            try{
              const result=await post('audition',job,{part:row.part});
              if(!active()||!sample.isConnected||!audio.isConnected)return;
              if(result.mix!=='focus'||!result.wav){
                sample.textContent='Vocal focus unavailable · original mix only';return;
              }
              sample.textContent='Vocal focus · '+stamp(result.start_ms)+' – '+stamp(result.end_ms);
              audio.setAttribute('aria-label','Vocal focus sample, part '+row.part);
              audio.ontimeupdate=()=>{if(!active()||!audio.isConnected)audio.pause();};
              audio.src='data:audio/wav;base64,'+result.wav;
              audio.play().catch(()=>{if(active()&&audio.isConnected)status.textContent='Press play to check vocal focus.';});
            }catch(e){
              sample.textContent='Try vocal focus again';sample.disabled=false;
              if(active()&&audio.isConnected)status.textContent=e.message;
            }
          };
          listen.parentElement.append(sample,audio);
          audio.play().catch(()=>{if(active()&&audio.isConnected)status.textContent='Press play to check the original audio.';});
        };
      }
      const previous=$('#lyricsPrevious');
      if(previous)previous.onclick=async()=>{
        if(previous.nextElementSibling.matches('pre')){
          previous.nextElementSibling.remove();previous.textContent='Compare previous text';return;
        }
        previous.disabled=true;
        try{
          const old=await post('draft',{id:draft.previous_id});
          if(!active()||!previous.isConnected)return;
          const copy=document.createElement('pre');
          copy.dir='auto';copy.textContent=old.lyrics||'No words in the previous scan.';
          previous.after(copy);previous.textContent='Hide previous text';
        }catch(e){status.textContent=e.message;}
        finally{previous.disabled=false;}
      };
      const mode=$('#lyricsRescanMode');
      const checks=[...review.querySelectorAll('[name=lyricsPart]')];
      const use=$('#lyricsUseDraft'),undo=$('#lyricsRestore'),rescan=$('#lyricsRescan'),selectAll=$('#lyricsSelectAll');
      const selected=()=>checks.filter(box=>box.checked).map(box=>Number(box.value));
      const estimate=()=>{
        let requests=0,ms=0;
        for(const part of selected()){
          const row=sections[part-1];
          const n=mode.value==='deep'?row.deep_requests:row.rescan_requests;
          requests+=n;ms+=row.end_ms-row.start_ms+2000*(n-1);
        }
        return `${requests} OpenAI ${requests===1?'request':'requests'} · about ${stamp(ms)} of audio`;
      };
      updateReview=()=>{
        const count=selected().length;
        $('#lyricsSelection').textContent=`${count} of ${checks.length} selected`+(count?' · '+estimate():'');
        selectAll.textContent=count===checks.length?'Clear all':'Select all';
        rescan.disabled=!count;
        use.disabled=!hasWords;
      };
      review.onchange=updateReview;
      selectAll.onclick=()=>{
        const select=selected().length!==checks.length;
        checks.forEach(box=>box.checked=select);
        updateReview();
      };
      rescan.onclick=()=>{
        const parts=selected();
        if(!parts.length||form.dataset.lyricsBusy)return;
        if(!confirm(`Rescan ${parts.length} selected ${parts.length===1?'part':'parts'}? ${estimate()} including overlap. This uses Active Tokens and may incur additional charges. Your saved lyrics will stay unchanged.`))return;
        void run(job,parts,mode.value==='deep');
      };
      function load(){
        if(!hasWords)return;
        const previous={text:lyrics.value,id:state.jobId};
        state.jobId=job.id;lastLoaded=draft.lyrics;
        if(previous.text!==draft.lyrics){lyrics.value=draft.lyrics;changed(lyrics);}
        use.hidden=true;undo.hidden=previous.text===draft.lyrics;
        undo.onclick=()=>{
          if(lyrics.value!==draft.lyrics&&!confirm('Discard edits since loading this draft and restore the previous words?'))return;
          state.jobId=previous.id;lastLoaded=null;lyrics.value=previous.text;changed(lyrics);
          use.hidden=false;undo.hidden=true;
          status.textContent=report+'Previous words restored.';
        };
        status.textContent=report+(partial?'Available text loaded. Check the highlighted sections before saving.':'Review the words and save the track.');
      }
      use.onclick=()=>{
        if(lyrics.value.trim()&&!confirm('Replace the words in the editor with this draft? The saved song stays unchanged until you save the track.'))return;
        load();
      };
      updateReview();
      // Never replace prior words with a low-density scan. A blank editor may
      // still display a draft when every section has at least some text.
      if(!keepEdits&&lyrics.value===before&&(!partial||(!before.trim()&&hasWords&&!missing.length)))load();
      else status.textContent=report+'The words in the editor were kept. '+(hasWords?'Review the sections before using this draft.':'Select parts to rescan or enter the words manually.');
    }

    async function run(previous,parts,deep=false){
      if(form.dataset.lyricsBusy||!active())return;
      const before=lyrics.value;
      const keepEdits=!!previous&&before!==lyrics.defaultValue&&before!==lastLoaded;
      if(!previous&&before.trim()&&!confirm('Load a complete transcription into the editor? The saved song stays unchanged until you save the track.'))return;
      review.querySelector('audio')?.pause();review.querySelector('.lyric-audition')?.remove();
      started=true;stop=false;busy('audio');progress.hidden=true;
      status.textContent=previous?'Preparing selected audio…':'Checking the full recording…';
      try{
        const options={mix:mix.value,sung_language:sung.value};
        let {job}=previous?await post('rescan',previous,{parts,deep,confirmed:true,...options}):await post('prepare');
        if(!active())return;
        if(job.scan_options){
          options.mix=mix.value=job.scan_options.mix;
          options.sung_language=sung.value=job.scan_options.language;
        }
        if(job.duration_note||!previous)durationNote=job.duration_note?job.duration_note+' ':'';
        review.hidden=true;review.replaceChildren();updateReview=()=>{};
        if(job.status==='paused'&&!stop)({job}=await post('resume',job));
        else if(job.status==='failed'&&!stop)({job}=await post('retry',job));
        if(!active())return;
        show(job);
        while(active()&&job.status==='queued'){
          if(stop){show((await post('pause',job)).job);return;}
          const result=await post('transcribe',job,options);
          if(!active())return;
          job=result.job;show(job);
          if(!result.advanced&&job.status==='queued'){
            status.textContent+='Another request is active. Select Transcribe lyrics to continue later.';return;
          }
        }
        if(job.status!=='ready'){
          if(job.status==='processing')status.textContent+='A part is processing. Select Transcribe lyrics again when it finishes.';
          return;
        }
        const draft=await post('draft',job);
        if(active())reviewDraft(job,draft,before,keepEdits);
      }catch(e){status.textContent=e.message+' Your saved lyrics are unchanged.';}
      finally{if(active())busy('');}
    }
    pause.onclick=()=>{
      stop=true;pause.disabled=true;status.textContent='Pausing after the current request…';
    };
    start.onclick=()=>run();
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
