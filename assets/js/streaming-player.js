/* One queue and one media element for browsing, playlist dialogs and the lock screen. */
(() => {
  'use strict';
  function create({audio, catalog, preview:needsPreview, update, tick, notify, signIn, reportHalfway, afterSong,localInterlude,onMoment}) {
    const lifecycle = window.StonefellowPlaybackLifecycle.create();
    const provider = window.SFVP3Music;
    let order = [...catalog], original = [...catalog], index = 0;
    let shuffled = false, repeat = 'off', locked = false, resumeAt = 0, waiting = false;
    let restore = null, networkRetry = false, vp3 = null, wantsPlay = false;
    let station=null, priorControls=null, sessionControls=null;
    let filmReplay=false;
    const filmPlays=new Set();
    let completedPlay='',interlude=null,nextPick=null;
    let mark=null,dismissMoment=null;
    const track = () => order[index];
    const preview = () => !track()?.teaser && needsPreview();
    // Hosted guest playback receives a short VP3 rendition, never the full local file.
    const hosted = () => track()?.vp3_hosted === true;
    const external = () => !hosted() && (!!track()?.audio_source || !localSource(track()?.audio));
    const position = () => locked ? resumeAt : restore ? resumeAt : audio.currentTime || 0;
    const duration = () => {
      const actual = Number.isFinite(audio.duration) && audio.duration > 0 ? audio.duration : track()?.duration || 0;
      return preview() && actual >= 59.8 ? 60 : actual;
    };
    // Install the shared observer before the queue advances on 'ended'.
    window.SFListeningTelemetry?.observeMain(audio,{
      getTrack:()=>track()?.teaser?null:track(), getContext:()=>({app:true}), method:'main',
      // Bind credit-free replays to the exact local playback, even if the film
      // window closes, a consent epoch rolls over or telemetry arrives late.
      getProviderPlay:()=>vp3?.matches(track())?vp3.state()?.play_id:null,
      onBegin(id){
        if(!filmReplay)return;
        filmPlays.add(id);
        if(filmPlays.size>256)filmPlays.delete(filmPlays.values().next().value);
      },
      reportHalfway:(play,seconds)=>!filmPlays.has(play)&&!preview()&&!track()?.teaser&&reportHalfway?.(play,seconds),
      onComplete:id=>{completedPlay=id;},
      details:()=>({surface:filmReplay?'film':station?'radio':'streaming',release_id:track()?.releaseId||''}),
      isRecovering:()=>!!restore||!!vp3?.isRenewing(),
      canComplete:()=>!track()?.teaser && !(preview() && (track()?.duration>60 || audio.currentTime>=59.8)) &&
        duration()>0 && audio.currentTime>=duration()-2
    });
    function localSource(value) {
      if (!value) return false;
      try {
        const url = new URL(value, document.baseURI);
        return ['api/media.php','api/streaming-file.php'].some(path => {
          const base = new URL(path, document.baseURI);
          return base.origin === url.origin && base.pathname === url.pathname;
        });
      } catch { return false; }
    }
    function source() {
      if (hosted() || track()?.audio_source || !track()?.audio) throw new Error('Unavailable recording');
      const url = new URL(track().audio, document.baseURI);
      if (!['http:', 'https:'].includes(url.protocol)) throw new Error('Unsupported audio');
      if (!track().teaser && localSource(url)) url.searchParams.set('listen',preview() ? 'preview' : 'full');
      return url.href;
    }
    function state() {
      return {track:track(), order, index, station, shuffled, repeat, locked, waiting, playing:!audio.paused && !audio.ended && !locked,
        preview:preview(), restricted:preview() && external(), position:position(), duration:duration()};
    }
    const sync = localInterlude?()=>{}:window.StonefellowPlaybackLifecycle.bindMediaSession({
      audio, getTrack:track, getActions:() => ({
        play:() => play(), pause, seekto:d => seek(d.seekTime),
        seekbackward:d => seek(position() - (d.seekOffset || 10)),
        seekforward:d => seek(position() + (d.seekOffset || 10)),
        previoustrack:() => step(-1), nexttrack:() => step(1)
      })
    });
    function publish() { sync(); update(state()); tick(state()); }
    // A manual transport action always takes priority over a deferred end-of-song continuation.
    function interrupt(){
      const pending=interlude;
      interlude=null;
      pending?.abort();
    }
    function hold(show,done){
      const token=lifecycle.token();
      const pending=interlude=new AbortController();
      function finish(){
        if(interlude!==pending||!lifecycle.isCurrent(token))return;
        interlude=null;
        // A timestamp belongs to one recording. Recheck the queue after the
        // stage closes so a manual change cannot seek a different song.
        const pick=pending.discovery;
        if(pick&&order[pick.index]===pick.song)start(pick.index,pick.seconds,pick.question);
        else done(pending);
      }
      let wait;
      try{wait=show(pending.signal);}catch{pending.abort();}
      if(wait)Promise.resolve(wait).then(finish,finish);
      else finish();
    }
    // A late message plays only when explicitly requested. Preserve the new song's position.
    function playMessage(show){
      const resume=!audio.paused&&!audio.ended;
      if(resume)pause();else interrupt();
      hold(show,pending=>{
        if(pending.playSong&&audio.ended)continueQueue(pending);
        else if(resume||pending.playSong)void play();
      });
    }
    function cancel(recovering = false) {
      interrupt();
      completedPlay='';
      restore?.cancel(); restore=null; waiting=false;
      // Network recovery shares the active grant and playback intention.
      // A real pause, track change or sign-out still cancels both.
      if (!recovering) vp3?.cancelPending();
      return lifecycle.begin(position());
    }
    function pause() {
      if (restore) resumeAt = position();
      wantsPlay = false;
      cancel(); audio.pause(); publish();
    }
    function unload() {
      cancel(); vp3?.stop(); audio.pause();
      audio.removeAttribute('src'); audio.removeAttribute('crossorigin'); audio.load();
    }
    function cutoff(at=60) {
      if (locked) return;
      wantsPlay=false; locked=true; resumeAt=at;
      cancel(); audio.pause();
      // A decoder may report a slightly longer duration than the final complete MP3 frame.
      if (at>0 && audio.currentTime>at) audio.currentTime=at;
      publish(); signIn(at>0);
    }
    function clearDiscovery(){
      mark=null;dismissMoment?.();dismissMoment=null;
    }
    // Check the continuous range actually played from the artist's cue. Buffering,
    // pausing and moving the playhead do not count as time spent listening.
    function checkMoment(ended=false){
      if(!mark||mark.song!==track()||restore||audio.seeking||audio.error||locked||preview())return;
      const ranges=audio.played;
      for(let i=0;i<ranges.length;i++){
        const begin=ranges.start(i),end=ranges.end(i);
        if(begin>mark.seconds+.25||end<=mark.seconds)continue;
        if(end-Math.max(begin,mark.seconds)<5&&!(ended&&end>=duration()-.25))continue;
        const cue=mark;
        clearDiscovery();
        dismissMoment=onMoment?.(cue.song,cue.question);
        return;
      }
    }
    function seek(seconds) {
      if (!track() || !Number.isFinite(seconds) || locked) return;
      clearDiscovery();interrupt();
      const at = Math.max(0, Math.min(duration(),seconds));
      if (preview() && at>=60) { cutoff(); return; }
      if (restore || !audio.getAttribute('src')) {
        if (restore) { cancel(); play(at); }
        else { resumeAt=at; tick({...state(),position:at}); }
        return;
      }
      audio.currentTime=at;
      lifecycle.remember(lifecycle.token(),at);
      sync();
    }
    function fail(message) {
      wantsPlay=false; waiting=false; audio.pause(); publish(); notify(message);
    }
    function vp3Player() {
      return vp3 ||= provider.create({
        audio, isActive:() => provider.supports(track()) && (!preview() || hosted()),
        qualityEndpoint:'api/vp3-stream-observation.php',
        resolveSource:async (song,signal) => {
          const response = await fetch('api/vp3-music-source.php?'+new URLSearchParams({track_id:song.id}),{signal,cache:'no-store',headers:song.vp3_hosted?{'X-Stream-Quality':'1'}:{}});
          const result = await provider.readResponse(response);
          if (song.vp3_hosted && result.source?.mode !== (preview() ? 'preview' : 'full'))
            throw new Error('Playback permission changed');
          return result;
        },
        recoveryUrl:(track_id,digest,recording)=>new URL('api/vp3-recovery.php?'+new URLSearchParams({track_id,digest,recording}),document.baseURI).href,
        isLooping:() => repeat==='one',
        onError:error => {
          if (!provider.supports(track())) return;
          if (error.retryable===false) fail('This recording is unavailable. Tap Play to check access again.');
          else if (vp3?.state()?.confirmation_required) fail(error.retryAt ? error.message : 'Connection interrupted. Tap Play to retry.');
        }
      });
    }
    async function play(at=null, retry=false) {
      if (!track()) return;
      if (preview() && locked) { signIn(resumeAt>0); return; }
      if (preview() && external()) { cutoff(0); return; }
      if (!retry) networkRetry=false;
      const same = !!audio.getAttribute('src') && !audio.error && !audio.ended;
      const target = at ?? (resumeAt || (same ? position() : 0));
      if (preview() && target>=60) { cutoff(); return; }
      locked=false; wantsPlay=true;
      const token=cancel(retry && provider.supports(track()));
      const current = () => lifecycle.isCurrent(token) && wantsPlay;
      waiting=true; resumeAt=target;
      lifecycle.remember(token,target);
      try {
        if (provider.supports(track())) {
          publish();
          const player=vp3Player();
          if (retry) await player.recover(target);
          else await player.play(track(),{position:target,restart:target===0 && !player.state()?.confirmation_required,
            reauthorize:player.state()?.terminal === true, isCurrent:current});
        } else {
          const url=source();
          const reload=retry || !same || audio.src!==url;
          if (reload) {
            audio.pause(); audio.src=url; audio.load();
          }
          if (target>0 && (reload || Math.abs(audio.currentTime-target)>.25)) {
            restore=window.StonefellowPlaybackLifecycle.restorePosition({
              audio,position:target,isCurrent:current,
              onRestored:()=>{ restore=null; resumeAt=0; void play(); },
              onFailure:()=>{ restore=null; fail('Could not restore your position. Tap Play to retry.'); }
            });
            publish(); restore.check(); return;
          }
          resumeAt=0;
          if (at===0 && !reload) audio.currentTime=0;
          await audio.play();
        }
        if (current()) { waiting=false; resumeAt=0; publish(); }
      } catch (error) {
        if (!current()) return;
        if (error.retryAt) { fail(error.message); return; }
        if (error.retryable===false) { fail('This recording is unavailable. Tap Play to check access again.'); return; }
        if (audio.error?.code===2 && !networkRetry) { recover(); return; }
        fail(error.name==='NotAllowedError'?'Tap Play to continue.':'Could not play this song. Tap Play to retry.');
      }
    }
    function recover() {
      if (!wantsPlay || locked) return;
      if (networkRetry) { fail('Connection interrupted. Tap Play to retry.'); return; }
      networkRetry=true;
      void play(Math.max(position(), lifecycle.position(lifecycle.token())),true);
    }
    function start(i,at=0,question='',film=false) {
      if (!order[i]) return;
      filmReplay=film;
      // Let a question at the very end remain readable over a natural handoff.
      if(!audio.ended||question)clearDiscovery();
      mark=question&&onMoment?{song:order[i],seconds:at,question}:null;
      window.SFListeningTelemetry?.prepareMain({app:true},{trackId:order[i].id,restart:true,startAt:at});
      unload(); index=i; locked=false; resumeAt=0;nextPick=null;
      if(station && index===order.length-1)refill();
      publish(); void play(at);
    }
    function randomize(rows) {
      const copy=[...rows];
      for (let i=copy.length-1;i>0;i--) {
        const j=Math.floor(Math.random()*(i+1));
        [copy[i],copy[j]]=[copy[j],copy[i]];
      }
      return copy;
    }
    // Replenish synchronously on the last song so Next also works from the lock screen.
    // Keep a short back stack and only one future rotation, even across hours of playback.
    function refill() {
      const tail=order.slice(Math.max(0,index-5),index+1);
      const more=station.mix(tail);
      index=tail.length-1;
      original=tail.concat(more);
      order=[...original];
      if(shuffled)shuffleFuture();
    }
    function shuffleFuture() {
      const next=randomize(order.slice(index+1));
      if(next.length>1 && next[0].id===track().id)next.push(next.shift());
      order=order.slice(0,index+1).concat(next);
    }
    function tune(channel,rows) {
      if(rows.length<2)return;
      if(sessionControls)endSession();
      const same=rows[0].id===track()?.id && !audio.ended && !!audio.getAttribute('src');
      if(!station)priorControls={shuffled,repeat};
      station=channel;shuffled=false;repeat='off';
      order=[...rows];original=[...rows];index=0;
      if(same){
        publish();
        if(audio.paused&&!waiting)void play();
      }else start(0);
    }
    // Discard all past and planned personalized choices as soon as consent is removed.
    function clearRadioHistory() {
      if(!station)return;
      const song=track();
      order=[song,...station.mix([song]).filter(t=>t.id!==song.id)];
      index=0;original=[...order];
      if(shuffled)shuffleFuture();
      publish();
    }
    function leaveRadio(stop=false) {
      if(!station)return;
      const song=track();
      station=null;
      ({shuffled,repeat}=priorControls);priorControls=null;
      original=[...catalog];
      order=shuffled?[song,...randomize(catalog.filter(t=>t.id!==song.id))]:[...original];
      index=order.findIndex(t=>t.id===song.id);
      if(stop)pause();else publish();
    }
    // Ranked sessions, like radio, start in listening order. Preserve the
    // previous shuffle and repeat controls when the listener leaves the mix.
    function startSession(rows) {
      if(!rows.length||preview())return;
      if(station)leaveRadio();
      sessionControls??={shuffled,repeat};
      shuffled=false;repeat='off';
      original=[...rows];order=[...rows];
      start(0);
    }
    function endSession() {
      if(!sessionControls)return;
      const song=track();
      ({shuffled,repeat}=sessionControls);sessionControls=null;
      original=[...catalog];nextPick=null;
      order=shuffled?[song,...randomize(catalog.filter(t=>t.id!==song.id))]:[...original];
      index=order.indexOf(song);
      publish();
    }
    function startFilm(id) {
      const song=catalog.find(row=>row.id===id&&!row.teaser);
      if(!song||needsPreview())return false;
      if(station)leaveRadio();
      if(sessionControls)endSession();
      let at=id===track()?.id?index:order.findIndex(row=>row.id===id);
      if(at<0){
        // A film outside the active playlist must not discard the rest of its queue.
        at=index+1;
        original.splice(original.indexOf(track())+1,0,song);
        order.splice(at,0,song);
      }
      start(at,0,'',true);
      return true;
    }
    function select(rows,i=0,at=0) {
      if (!rows[i]) return;
      if(station)leaveRadio();
      if(sessionControls)endSession();
      original=[...rows];
      order=shuffled ? [rows[i],...randomize(rows.filter((_,n)=>n!==i))] : [...rows];
      start(shuffled?0:i,at);
    }
    function step(delta) {
      if (!order.length) return;
      if (delta<0 && !locked && position()>3) { seek(0); return; }
      if(station&&delta<0&&index===0){seek(0);return;}
      if(station&&delta>0&&index===order.length-1)refill();
      start((index+delta+order.length)%order.length);
    }
    function shuffle() {
      const song=track();
      if (!song) return;
      shuffled=!shuffled;
      if(station){
        if(shuffled){original=[...order];shuffleFuture();}
        else{
          // Only put unplayed records back in station order.
          const rest=order.slice(index+1);
          const counts=new Map();
          for(const row of rest)counts.set(row,(counts.get(row)||0)+1);
          order=order.slice(0,index+1).concat(original.filter(row=>{
            if(!counts.get(row))return false;
            counts.set(row,counts.get(row)-1);return true;
          }));
          original=[...order];
        }
        publish();return;
      }
      order=shuffled?[song,...randomize(order.filter((_,i)=>i!==index))]:[...original];
      index=order.indexOf(song); publish();
    }
    function cycle() {
      repeat=station?(repeat==='off'?'one':'off'):({off:'all',all:'one',one:'off'})[repeat]; publish();
      notify({off:'Repeat off',all:'Repeat queue',one:'Repeat song'}[repeat]);
    }
    function append(song) {
      if (!song) return;
      order.push(song);original.push(song);publish();notify('Added to queue');
    }
    // A response may promote one upcoming song, or insert a published song into a short playlist.
    // Keep every other entry (including intentional repeats), the current position and shuffle state.
    function chooseNext(id,signal) {
      if(!interlude||interlude.signal!==signal||signal.aborted||preview()||!track()||id===track().id)return false;
      const song=catalog.find(row=>row.id===id&&!row.teaser);
      if(!song)return false;
      const promote=(rows,at,selected)=>{
        const result=rows.slice(),found=result.findIndex((row,n)=>n>at&&row.id===id);
        result.splice(at+1,0,found<0?selected:result.splice(found,1)[0]);
        return result;
      };
      const upcoming=order.findIndex((row,n)=>n>index&&row.id===id);
      order=promote(order,index,song);
      if(!shuffled)original=order.slice();
      else if(upcoming<0)original.splice(original.indexOf(track())+1,0,song);
      nextPick={from:track(),to:order[index+1]};
      publish();
      return true;
    }
    function discover(id,seconds,signal,question) {
      if(!interlude||interlude.signal!==signal||signal.aborted||preview()||!track())return false;
      const song=id===track().id?track():catalog.find(row=>row.id===id);
      if(!song||song.teaser||!Number.isFinite(seconds)||seconds<0||
        (seconds>0&&(!song.duration||seconds>=song.duration)))return false;
      if(song!==track()&&!chooseNext(id,signal))return false;
      interlude.discovery={index:song===track()?index:index+1,song:song===track()?song:order[index+1],seconds,question};
      return true;
    }
    // A late, manually opened message resumes the current song. At a natural ending,
    // follow the same repeat/queue rules as continueQueue. An explicit Play song
    // can supply a new track at the end of a playlist without enabling repeat.
    function messageSong(signal,ensure=false) {
      if(interlude?.signal!==signal||signal.aborted||!track()||preview())return null;
      if(ensure)interlude.playSong=true;
      if(!audio.ended)return track();
      if(nextPick?.from===track()&&nextPick.to===order[index+1])return nextPick.to;
      if(repeat==='one')return track();
      if(order[index+1])return order[index+1];
      if(repeat==='all')return order[0];
      const fallback=catalog.find(row=>row.id!==track().id&&!row.teaser);
      if(ensure){
        if(fallback)chooseNext(fallback.id,signal);
        else interlude.replayLast=true;
      }
      return fallback||track();
    }
    function remove(i) {
      if (i<=index || !order[i]) return;
      const [song]=order.splice(i,1);
      original.splice(shuffled?original.lastIndexOf(song):i,1);publish();
    }
    // Called after changing the authenticated viewer. Always discard the old decoder on a policy change.
    function changeAccess(before) {
      clearDiscovery();interrupt();
      if (!track() || track().teaser || before===preview()) return;
      const at=resumeAt || audio.currentTime || 0;
      const resume=locked || wantsPlay || !audio.paused;
      const hadSource=!!audio.getAttribute('src') || resume;
      unload(); wantsPlay=false; locked=false; resumeAt=0;
      if (preview() && hadSource && (external()||at>=60)) { cutoff(external()?0:60); return; }
      resumeAt=at;publish();
      if (resume) void play(at);
    }
    audio.addEventListener('timeupdate',()=>{
      if (preview() && audio.currentTime>=60 && !locked) { cutoff(); return; }
      if (waiting && wantsPlay && !restore && !locked && !audio.paused && !audio.seeking &&
          !audio.error && audio.readyState>=2 && audio.currentTime>resumeAt+.01) {
        // WebKit sometimes resumes playback without resolving play() or firing playing again.
        waiting=false;resumeAt=0;publish();
      }
      if (!restore && !locked && !audio.seeking && !audio.error) lifecycle.remember(lifecycle.token(),audio.currentTime);
      checkMoment();
      tick(state());
    });
    audio.addEventListener('seeking',()=>{
      if (locked && audio.currentTime>60) audio.currentTime=60;
      else if (preview() && audio.currentTime>=60) cutoff();
    });
    audio.addEventListener('error',()=>{
      if (!track() || !audio.error || !audio.getAttribute('src') || !wantsPlay || locked) return;
      if (audio.error.code===2 || (audio.error.code===4 && provider.supports(track()))) recover();
      else if (!provider.supports(track())) {
        if (preview()) cutoff(0);
        else fail('This recording is unavailable. Try another song.');
      }
    });
    function continueQueue({replayLast=false}={}){
      if(!audio.ended||locked||!track())return;
      if(station && index===order.length-1 && repeat!=='one')refill();
      if(nextPick?.from===track()&&nextPick.to===order[index+1])start(index+1);
      else if (repeat==='one') start(index);
      else if (index+1<order.length) start(index+1);
      else if (repeat==='all') start(0);
      else if(replayLast)start(index);
      else { wantsPlay=false; publish(); }
    }
    audio.addEventListener('ended',()=>{
      const playId=completedPlay;
      completedPlay='';
      if (!audio.ended || locked || !track() || !lifecycle.claimEnded(lifecycle.token())) return;
      if (preview() && (audio.currentTime>=59.8 || (track().duration>60 && audio.currentTime>=59))) { cutoff(); return; }
      checkMoment(true);
      // A private rehearsal can supply a local interlude without creating a listening receipt.
      const show=playId&&!filmPlays.has(playId)&&afterSong?signal=>afterSong(playId,signal):localInterlude;
      if(show&&!preview()&&!track().teaser){
        wantsPlay=false;waiting=false;
        hold(show,continueQueue);
      }else continueQueue();
    });
    audio.addEventListener('playing',()=>{
      if(!audio.ended)interrupt();
      if (locked || (preview() && (external() || audio.currentTime>=60))) { audio.pause();return; }
      wantsPlay=true;waiting=false;publish();
    });
    for (const event of ['pause','loadedmetadata','durationchange','seeked']) audio.addEventListener(event,publish);
    function hostingChanged(changed) {
      if (!changed.has(track()?.id)) return;
      const at=position();
      unload(); wantsPlay=false; locked=false; resumeAt=at;
      publish();
    }
    return {state,hostingChanged,startFilm,isFilmPlay:id=>filmPlays.has(id),select,startSession,endSession,discover,clearDiscovery,tune,leaveRadio,clearRadioHistory,step,start,append,remove,shuffle,cycle,seek,changeAccess,publish,playMessage,chooseNext,messageSong,pause,
      toggle:()=>audio.paused && !waiting ? play() : pause()};
  }
  window.StonefellowStreamingPlayer={create};
})();
