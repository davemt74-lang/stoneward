/* Voice management is intentionally separate from paid render requests and the copyable DDD report. */
(() => {
  'use strict';
  let cleanup;
  function open(){
    cleanup?.();
    const root=document.getElementById('runwayVoiceStudio');
    if(!root)return;
    root.innerHTML=`
      <section class="rv-bar" aria-labelledby="rvHeading">
        <div class="rv-info"><h2 id="rvHeading">Voiceover</h2><small>Eleven Multilingual v2 · Runway</small></div>
        <div class="rv-controls">
          <select aria-label="Default voice for new renders" id="rvVoice" disabled><option>Loading voices…</option></select>
          <button id="rvUse" disabled>Use voice</button>
          <button id="rvClone" aria-haspopup="dialog" disabled>Clone my voice</button>
        </div>
        <div id="rvNote" role="status"></div><div id="rvMy"></div>
      </section>
      <dialog class="rd-popup" id="runwayCloneVoice" aria-labelledby="rvTitle">
        <form id="rvForm">
          <div><div class="rd-kicker">Runway · Custom voice</div><h2 id="rvTitle">Clone my voice</h2></div>
          <label>Voice name<input id="rvName" type="text" maxlength="64" placeholder="My narration" autocomplete="off" required></label>
          <label>Recording<input id="rvFile" type="file" required accept=".mp3,.wav,.flac,.m4a,.aac" aria-describedby="rvGuide"></label>
          <small id="rvGuide">Use 10 seconds to 5 minutes of just you speaking clearly, without music. Choose MP3 or PCM WAV under 3.7 MB. M4A, AAC and FLAC require server support.</small>
          <audio id="rvAudio" aria-label="Your local recording" controls preload="metadata" hidden></audio>
          <small id="rvLength"></small>
          <label class="rv-agree"><input id="rvConsent" type="checkbox" required><span>This is my own voice. I consent to sending this recording to Runway to create a voice clone.</span></label>
          <small>Runway may charge for creation. Stoneward discards the upload after processing. You choose separately when to use the voice.</small>
          <div id="rvError" role="alert"></div>
          <div class="rv-controls"><button type="button" id="rvCancel">Cancel</button><button type="submit" id="rvCreate" disabled>Create voice</button></div>
        </form>
      </dialog>`;
    const $=part=>root.querySelector('#rv'+part);
    const dialog=root.querySelector('dialog'),select=$('Voice'),audio=$('Audio');
    let data,alive=true,busy=false,timer,url='',valid=false;
    const unsaved=()=>!!document.querySelector('#runwayKeyNotice:not([hidden])');
    function controls(){
      const usable=!!data&&!busy;
      select.disabled=!usable;
      $('Use').disabled=!usable||!select.value||select.value===data?.selected;
      $('Clone').disabled=!usable||!data?.enabled;
      $('Create').disabled=busy||!valid||!$('Name').value.trim()||!$('Consent').checked;
      for(const input of root.querySelectorAll('#rvForm input,#rvCancel,#rvMy button'))
        input.disabled=busy||input.dataset.active==='yes';
    }
    function schedule(){
      clearTimeout(timer);
      if(!alive||dialog.open||busy||!data?.enabled||unsaved())return;
      const pending=data.voices.find(v=>v.status==='PROCESSING');
      if(pending)timer=setTimeout(()=>request('refresh',pending.value),7000);
    }
    function render(result,action){
      const previous=data?.selected,choice=select.value;
      data=result;
      const labels=Object.fromEntries(data.presets.map(v=>[v,v]));
      const presets=document.createElement('optgroup'),mine=document.createElement('optgroup');
      presets.label='ElevenLabs presets';
      mine.label='My voices';
      for(const name of data.presets)presets.append(new Option(name,name));
      const rows=[];
      for(const item of data.voices){
        if(item.status==='READY'){
          mine.append(new Option(item.name,item.value));
          labels[item.value]=item.name+' · My voice';
        }
        const row=document.createElement('div'),info=document.createElement('div');
        row.className='rv-row';
        const label=document.createElement('strong'),status=document.createElement('small');
        label.textContent=item.name;
        status.textContent=item.active?'Default voice':({PROCESSING:'Processing…',READY:'Ready',FAILED:'Creation failed'})[item.status];
        info.append(label,status);
        row.append(info);
        if(item.preview&&item.status==='READY'){
          const player=document.createElement('audio');
          player.src=item.preview;player.preload='none';player.controls=true;
          player.setAttribute('aria-label','Preview '+item.name);
          row.append(player);
        }
        const buttons=document.createElement('div');
        buttons.className='rv-controls';
        for(const name of ['Refresh','Remove']){
          const button=document.createElement('button');
          button.textContent=name;
          if(name==='Remove'&&item.active){
            button.dataset.active='yes';button.title='Select another default voice first.';
          }
          button.onclick=()=>name==='Refresh'?request('refresh',item.value):confirmChange('delete',item.value,item.name);
          buttons.append(button);
        }
        row.append(buttons);rows.push(row);
      }
      select.replaceChildren(presets);
      if(mine.children.length)select.prepend(mine);
      if(!data.selected)select.prepend(new Option('Choose an available voice',''));
      select.value=action!=='select'&&previous===data.selected&&labels[choice]?choice:data.selected;
      $('My').replaceChildren(...rows);
      if(action)document.dispatchEvent(new CustomEvent('runway-voices-changed',{detail:{selected:data.selected,voiceLabels:labels}}));
    }
    async function confirmChange(action,value,name){
      if(!alive||busy||!value)return;
      clearTimeout(timer);
      const remove=action==='delete';
      const confirmed=await window.SFAdminConfirm.ask(remove?{
        title:'Remove this voice?',description:'Permanently delete '+name+' from this Runway project and Stoneward. Saved videos keep their existing audio.',actionLabel:'Remove voice',danger:true
      }:{
        title:'Use your cloned voice?',description:name+' will be the default for new samples, private tests and automatic listener messages when enabled. Existing recordings stay unchanged.',actionLabel:'Use voice'
      });
      if(confirmed&&alive)request(action,value);
      else schedule();
    }
    async function request(action='',value=''){
      if(!alive||busy)return;
      clearTimeout(timer);
      busy=true;controls();
      const note=action==='clone'?$('Error'):$('Note');
      note.textContent=action==='clone'?'Sending your recording to Runway…':'';
      let succeeded=false;
      try{
        const options={cache:'no-store',credentials:'same-origin'};
        if(action){
          if(unsaved())throw new Error('Save changes to your Runway key and settings first.');
          if(!data.csrf)throw new Error('Reopen DDD to refresh your session.');
          const body=new FormData();
          body.set('action',action);
          if(action!=='refresh')body.set('confirmed','1');
          if(action==='clone'){
            body.set('name',$('Name').value.trim());
            body.set('sample',$('File').files[0]);
          }else body.set('value',value);
          Object.assign(options,{method:'POST',headers:{'X-CSRF-Token':data.csrf},body});
        }
        const response=await fetch('api/runway-voices.php',options);
        const result=await response.json();
        if(!alive)return;
        if(!response.ok||!result.ok)throw new Error(result.message||'Could not update voices.');
        render(result,action);
        if(action==='clone')dialog.close();
        $('Note').textContent=({clone:'Voice submitted. Choose it from My voices once ready.',select:'Default voice saved for new renders.',delete:'Voice removed from the Runway project.'})[action]||
          (!result.enabled?'Enable Runway in AI Providers to clone a voice.':!result.selected?'Choose another default for this project.':'');
        succeeded=true;
      }catch(e){
        if(!alive)return;
        note.textContent=(e instanceof TypeError||e instanceof SyntaxError)?
          'Response unavailable. Check your Runway project before trying again.':e.message;
      }finally{
        busy=false;
        if(alive){controls();if(succeeded)schedule();}
      }
    }
    function clearSample(){
      valid=false;
      audio.pause();audio.onloadedmetadata=audio.onerror=null;
      audio.removeAttribute('src');audio.load();audio.hidden=true;
      if(url)URL.revokeObjectURL(url);
      url='';$('Consent').checked=false;$('Length').textContent=$('Error').textContent='';
    }
    $('File').onchange=()=>{
      clearSample();controls();
      const file=$('File').files[0];
      if(!file)return;
      if(!/\.(mp3|wav|aac|m4a|flac)$/i.test(file.name)||!file.size||file.size>3749979){
        $('Error').textContent='Choose a supported recording up to 3.7 MB.';return;
      }
      url=URL.createObjectURL(file);
      audio.onloadedmetadata=()=>{
        if(!url||audio.currentSrc!==url)return;
        valid=Number.isFinite(audio.duration)&&audio.duration>=10&&audio.duration<=300;
        $('Length').textContent=valid?audio.duration.toFixed(1)+' seconds · Local preview':'';
        $('Error').textContent=valid?'':'Choose a recording between 10 seconds and 5 minutes.';
        controls();
      };
      audio.onerror=()=>{
        if(!url)return;
        $('Error').textContent='Cannot preview this file. Try an MP3 or PCM WAV recording.';
        valid=false;controls();
      };
      audio.hidden=false;audio.src=url;
    };
    $('Name').oninput=$('Consent').onchange=select.onchange=controls;
    $('Use').onclick=()=>{
      const item=data.voices.find(v=>v.value===select.value);
      if(item)confirmChange('select',item.value,item.name);
      else request('select',select.value);
    };
    $('Clone').onclick=()=>{
      if(unsaved()){$('Note').textContent='Save changes to your Runway settings before cloning.';return;}
      clearTimeout(timer);dialog.showModal();$('Name').focus();
    };
    $('Cancel').onclick=()=>dialog.close();
    $('Form').onsubmit=event=>{
      event.preventDefault();
      if(!$('Create').disabled&&$('Consent').checked&&valid)request('clone');
    };
    dialog.oncancel=event=>{if(busy)event.preventDefault();};
    dialog.onclose=()=>{clearSample();$('Form').reset();controls();schedule();};
    cleanup=()=>{
      alive=false;clearTimeout(timer);dialog.onclose=null;dialog.close();clearSample();
      for(const player of root.querySelectorAll('audio'))player.pause();
      root.replaceChildren();
    };
    request();
  }
  window.SFRunwayVoices={open,close(){cleanup?.();cleanup=null;}};
})();
