/* Section 91B17I: one authoritative browser playback epoch per user/player action. */
(() => {
  'use strict';
  function create(){
    let epoch=0,claimedEnd=-1,networkRetryEpoch=-1,position=0;
    const events=[];
    return Object.freeze({
      note(event,seconds,track){
        events.push({event,seconds:Number.isFinite(seconds)?Math.round(seconds*10)/10:null,track:track||null,time:new Date().toISOString()});
        if(events.length>32)events.shift();
      },
      events:()=>events.slice(),
      begin(at=0){epoch++;claimedEnd=-1;networkRetryEpoch=-1;position=Number.isFinite(at)?Math.max(0,at):0;return epoch},
      token(){return epoch},
      remember(token,at){if(token===epoch&&Number.isFinite(at)&&at>=0)position=at},
      position(token){return token===epoch?position:0},
      isCurrent(token){return Number.isInteger(token)&&token===epoch},
      claimEnded(token){
        if(token!==epoch||claimedEnd===epoch)return false;
        claimedEnd=epoch;return true;
      },
      allowNetworkRetry(token,errorCode){
        // MediaError 2 is a network interruption. Decode/source errors need inspection.
        if(token!==epoch||errorCode!==2||networkRetryEpoch===epoch)return false;
        networkRetryEpoch=epoch;return true;
      },
      hasRetried(token){return token===epoch&&networkRetryEpoch===epoch}
    });
  }
  /** Resume only after a verified seek. Metadata alone is not proof the offset was restored. */
  function restorePosition({audio,position,isCurrent,onRestored,onFailure,timeoutMs=12000}){
    const target=Number.isFinite(position)?Math.max(0,position):0;
    const events=['loadedmetadata','durationchange','progress','canplay','seeked'];
    let stopped=false,attempting=false,assigned=false,timer=null;
    const cleanup=()=>{
      if(stopped)return;
      stopped=true;clearTimeout(timer);
      for(const name of events)audio.removeEventListener(name,attempt);
    };
    const fail=()=>{cleanup();if(isCurrent())onFailure(target)};
    const atTarget=()=>Number.isFinite(audio.currentTime)&&Math.abs(audio.currentTime-target)<=0.35;
    function attempt(){
      if(stopped||attempting)return;
      if(!isCurrent()){cleanup();return;}
      if(Number(audio.readyState)<1)return;
      attempting=true;
      try{
        if(!assigned){
          // Do not clamp a saved offset to a temporary/short duration and then replay from zero.
          const duration=Number(audio.duration);
          if(Number.isFinite(duration)&&duration>0&&target>=duration)return;
          try{audio.currentTime=target;assigned=true}catch(_){return;}
        }
        // iOS may accept currentTime before the asynchronous seek is complete.
        if(audio.seeking)return;
        if(!atTarget()){assigned=false;return;}
        cleanup();
        if(isCurrent())onRestored(target);
      }finally{attempting=false;}
    }
    for(const name of events)audio.addEventListener(name,attempt);
    timer=setTimeout(()=>{if(!stopped){if(isCurrent())fail();else cleanup()}},timeoutMs);
    // The caller installs listeners before resetting the source, then invokes check when ready.
    return Object.freeze({cancel:cleanup,check:attempt});
  }
  // The browser owns the system controls. All transport commands go back to the
  // page's one player so lock-screen actions share its queue and recovery state.
  function bindMediaSession({audio,getTrack,getActions,getPresentation=track=>track}){
    const session=navigator.mediaSession;
    if(!session||typeof session.setActionHandler!=='function')return ()=>{};
    let displayedTrack=null,displayedCover,displayedAlbum,positionPublished=false;
    const installed=new Map();
    const names=['play','pause','seekto','seekbackward','seekforward','previoustrack','nexttrack'];
    function sync(){
      const track=getTrack();
      const display=track?getPresentation(track):null;
      const changed=track!==displayedTrack||displayedCover!==display?.artwork||displayedAlbum!==display?.release;
      if(changed){
        displayedTrack=track;
        displayedCover=display?.artwork;displayedAlbum=display?.release;
        let metadata=null;
        if(track&&window.MediaMetadata){
          const fields={title:track.title,artist:track.metadata?.performing_artist||track.artist||'Stonefellow',album:display.release||''};
          try{
            const artwork=new URL(display.artwork,document.baseURI);
            if(display.artwork&&['http:','https:'].includes(artwork.protocol))fields.artwork=[{src:artwork.href}];
          }catch(_){}
          try{metadata=new MediaMetadata(fields)}catch(_){}
        }
        try{session.metadata=metadata}catch(_){}
      }
      const actions=track?getActions():{};
      for(const name of names){
        const enabled=typeof actions[name]==='function';
        if(!changed&&installed.get(name)===enabled)continue;
        installed.set(name,enabled);
        try{
          session.setActionHandler(name,enabled?details=>{
            if(track===getTrack())return getActions()[name]?.(details);
          }:null);
        }catch(_){/* Some browsers implement only a subset of the actions. */}
      }
      try{session.playbackState=!track?'none':audio.paused||audio.ended?'paused':'playing'}catch(_){}
      if(typeof session.setPositionState!=='function')return;
      const {duration,currentTime,playbackRate}=audio;
      try{
        if(track&&audio.readyState>=1&&Number.isFinite(duration)&&duration>0&&Number.isFinite(currentTime)&&playbackRate>0){
          session.setPositionState({duration,position:Math.max(0,Math.min(duration,currentTime)),playbackRate});
          positionPublished=true;
        }else if(positionPublished){
          session.setPositionState();positionPublished=false;
        }
      }catch(_){}
    }
    for(const event of ['loadedmetadata','emptied','durationchange','play','playing','pause','ended','seeked','ratechange','waiting']){
      audio.addEventListener(event,sync);
    }
    return sync;
  }
  window.StonefellowPlaybackLifecycle=Object.freeze({create,restorePosition,bindMediaSession});
})();
