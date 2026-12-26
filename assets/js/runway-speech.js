/* The native media element remains the playback clock. Measure a small private voice track
   off the audio output path. Unavailable analysis must never silence the clip or hold a song. */
(() => {
  'use strict';
  const limit=2*1024*1024,step=.02;
  function measure(buffer){
    if(!Number.isFinite(buffer.duration)||buffer.duration<.4||buffer.duration>90)return null;
    const samples=buffer.getChannelData(0),size=Math.round(buffer.sampleRate*step),levels=[];
    let peak=0;
    for(let i=0;i<samples.length;i+=size){
      const end=Math.min(i+size,samples.length);
      let sum=0;
      for(let j=i;j<end;j++)sum+=samples[j]*samples[j];
      const rms=Math.sqrt(sum/(end-i));
      levels.push(rms);
      peak=Math.max(peak,rms);
    }
    if(peak<.004)return null;
    const threshold=Math.max(.003,peak*.075);
    const active=[],pauses=[];
    let energy=0;
    levels.forEach((rms,i)=>{
      if(rms<threshold)return;
      const previous=active.at(-1);
      if(previous!==undefined&&i-previous>=7)
        pauses.push({at:(previous+1+i)*step/2,until:i*step,count:active.length});
      active.push(i);
      energy+=rms*rms;
    });
    if(active.length<10)return null;
    // Trim loud voices toward -18 dBFS RMS. A quiet clip never exceeds the listener's level.
    const gain=Math.min(1,Math.max(.3,.126/Math.sqrt(energy/active.length)));
    return {gain,active,pauses,duration:buffer.duration};
  }

  // Estimate a phrase boundary by syllable weight over *voiced* time, then snap to
  // the nearest breath. Never imply forced word alignment when a recording lacks pauses.
  function cues(text,meter){
    const words=text.trim().split(/\s+/u);
    if(!text||(!meter&&words.length<=22&&text.length<=150)||words.length<=12&&text.length<=72)return [{start:0,text}];
    const parts=[];
    let weight=0,start=0,from=0;
    for(let i=0;i<words.length;i++){
      weight+=Math.min(10,2+Array.from(words[i]).length);
      const phrase=words.slice(from,i+1).join(' ');
      if(i===words.length-1||phrase.length+(words[i+1]?.length||0)>65||
        phrase.length>=22&&/[.!?…,。？！]$/u.test(phrase)){
        parts.push({start,text:phrase});
        start=weight;from=i+1;
      }
    }
    let last=0;
    for(const part of parts.slice(1)){
      const ratio=part.start/weight;
      let at=ratio;
      if(meter){
        const {active,pauses,duration}=meter;
        const index=Math.min(active.length-1,Math.floor(ratio*active.length));
        const nearby=pauses.filter(p=>Math.abs(p.count-index)<=Math.min(50,active.length*.1));
        // Keep text in reading order, even if a pause occurs between several short clauses.
        const chosen=nearby.sort((a,b)=>Math.abs(a.count-index)-Math.abs(b.count-index))[0];
        at=(chosen?chosen.until-.08:active[index]*step)/duration;
        if(at<=last)at=active[index]*step/duration;
      }
      part.start=last=Math.min(1,Math.max(last,at));
    }
    return parts;
  }

  async function read(job,signal){
    if(!window.OfflineAudioContext||navigator.connection?.saveData)return null;
    const path=job.analysisAudio||job.audio||job.video;
    if(!path)return null;
    const url=new URL(path,document.baseURI);
    if(url.origin!==location.origin||!/^https?:$/.test(url.protocol))return null;
    const response=await fetch(url,{signal,cache:'no-store',credentials:'same-origin',redirect:'error',mode:'same-origin'});
    const length=Number(response.headers.get('Content-Length'));
    if(!response.ok||!(length>0&&length<=limit)||!/^audio\/|^video\/mp4/i.test(response.headers.get('Content-Type')||'')){
      await response.body?.cancel();
      return null;
    }
    const bytes=await response.arrayBuffer();
    if(signal.aborted||bytes.byteLength>limit)return null;
    const buffer=await new OfflineAudioContext(1,1,16000).decodeAudioData(bytes);
    return signal.aborted?null:measure(buffer);
  }

  function attach(job,voice,line,clock){
    const cancel=new AbortController();
    let meter=null,parts=cues(job.line||'',null),base=voice.volume,ramp=0;
    function volume(value){
      base=value;
      cancelAnimationFrame(ramp);
      voice.volume=base*(meter?.gain??1);
    }
    function tick(){
      const current=clock.driver();
      if(!current||!current.duration||!Number.isFinite(current.duration))return;
      if(voice!==current&&!voice.muted&&voice.ended)return;
      const elapsed=current.currentTime/current.duration;
      // Muted autoplay fallback may have a shorter picture than the recorded speech.
      const next=parts.findIndex(p=>p.start>elapsed);
      const part=next<0?parts.at(-1):parts[next-1];
      if(part&&line.textContent!==part.text)line.textContent=part.text;
      if(voice===current&&meter?.pauses.length)clock.cut?.(meter.pauses);
    }
    const video=clock.driver();
    async function analyze(){
      try{
        const result=await read(job,cancel.signal);
        if(!result||cancel.signal.aborted)return;
        meter=result;
        parts=cues(job.line||'',meter);
        tick();
        if(meter.gain===1)return;
        const begin=performance.now();
        function fade(now){
          if(cancel.signal.aborted)return;
          const mix=Math.min(1,Math.max(0,(now-begin)/180));
          voice.volume=base*(1+(meter.gain-1)*mix);
          if(mix<1)ramp=requestAnimationFrame(fade);
        }
        ramp=requestAnimationFrame(fade);
      }catch{/* Native playback and the text-only timing estimate remain available. */}
    }
    voice.addEventListener('playing',analyze,{once:true});
    voice.addEventListener('timeupdate',tick);
    if(video!==voice)video.addEventListener('timeupdate',tick);
    if(parts.length>1)line.textContent=parts[0].text;
    return {volume,destroy(){
      cancel.abort();cancelAnimationFrame(ramp);
      voice.removeEventListener('playing',analyze);
      voice.removeEventListener('timeupdate',tick);
      if(video!==voice)video.removeEventListener('timeupdate',tick);
    }};
  }
  window.SFRunwaySpeech={attach};
})();
