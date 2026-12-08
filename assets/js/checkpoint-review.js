(async()=>{
  'use strict';
  const $=id=>document.getElementById(id),status=$('reviewStatus'),form=$('feedback'),audio=$('reviewAudio'),song=$('song');
  const match=/^#(\d+)\.([a-f0-9]{64})$/.exec(location.hash);
  if(!match){status.textContent='This checkpoint link is incomplete.';return;}
  const credentials={id:Number(match[1]),key:match[2]},controller=new AbortController();
  const request=body=>fetch('api/checkpoint-review.php',{method:'POST',credentials:'omit',referrerPolicy:'no-referrer',
    headers:{'Content-Type':'application/json'},body:JSON.stringify({...credentials,...body}),signal:controller.signal});
  const read=async body=>{const response=await request(body),data=await response.json();if(!response.ok)throw Error(data.message);return data;};
  const provider=window.SFVP3Music.create({audio,resolveSource:async(track,signal)=>{
    const response=await fetch('api/vp3-music-source.php?track_id='+encodeURIComponent(track.id),{signal,credentials:'omit'});
    if(!response.ok)throw Error('Song unavailable');return response.json();
  }});
  window.addEventListener('pagehide',()=>{controller.abort();provider.dispose();audio.pause();},{once:true});
  window.addEventListener('pageshow',e=>{if(e.persisted)location.reload();});
  try{
    const data=await read({});document.querySelector('h1').textContent=data.item.title;
    const response=await fetch('api/site-data.php',{cache:'no-store',credentials:'omit',signal:controller.signal});
    const catalog=(await response.json()).catalog||[];
    const tracks=catalog.filter(t=>(data.tracks.all||data.tracks.ids.includes(t.id))&&SFVP3Music.hasPlayableSource(t));
    for(const t of tracks)song.add(new Option(t.title,t.id));
    $('moment').parentElement.hidden=!tracks.length;
    for(const id of ['trackLabel','playSong','useTime'])$(id).hidden=!tracks.length;
    song.onchange=()=>{provider.stop();audio.pause();audio.removeAttribute('src');audio.load();audio.hidden=true;$('moment').value='0:00';};
    $('playSong').onclick=async()=>{
      const track=tracks.find(t=>t.id===song.value);if(!track)return;
      try{
        if(SFVP3Music.supports(track))await provider.play(track,{position:0,sourceSurface:'canvas'});
        else{provider.stop();audio.src=track.audio;await audio.play();}
        audio.hidden=false;
      }catch(_){status.textContent='Could not start this song.';}
    };
    $('useTime').onclick=()=>{const at=Math.floor(audio.currentTime||0);$('moment').value=Math.floor(at/60)+':'+String(at%60).padStart(2,'0');};
    let nonce=crypto.randomUUID().replaceAll('-','');const submit=form.querySelector('[type=submit]');
    form.onsubmit=async e=>{
      e.preventDefault();if(submit.disabled)return;submit.disabled=true;
      const [min,sec]=$('moment').value.split(':').map(Number);
      try{await read({action:'comment',nonce,text:$('comment').value,track:song.value,seconds:min*60+sec});
        $('comment').value='';nonce=crypto.randomUUID().replaceAll('-','');status.textContent='Feedback saved to this checkpoint.';}
      catch(error){status.textContent=error.message;}finally{submit.disabled=false;}
    };
    if(data.scene.canvas_kind==='space_eq'){
      const canvas=document.createElement('canvas');canvas.setAttribute('aria-label','Space EQ checkpoint preview');canvas.setAttribute('role','img');
      $('visual').append(canvas);const observer=new ResizeObserver(()=>SFPublicAgentCanvas.drawSpacePreview(canvas));
      observer.observe(canvas);controller.signal.addEventListener('abort',()=>observer.disconnect(),{once:true});
    }
    else await SFCanvasGallery.mountGalleryPreview(data,$('visual'),{signal:controller.signal,readAsset:id=>request({asset:id}),caption:'Checkpoint preview'});
    status.textContent='Version #'+credentials.id;form.hidden=false;
  }catch(error){status.textContent=error.message||'Checkpoint unavailable.';}
})();
