'use strict';
const assert=require('node:assert/strict');
const test=require('node:test');
const {readFileSync}=require('node:fs');
const {join}=require('node:path');
const {webcrypto}=require('node:crypto');
const vm=require('node:vm');
const flush=()=>new Promise(resolve=>setImmediate(resolve));
const catalog=['A','B','C'].map(id=>({id,audio:'api/media.php?id='+id,duration:60}));

// Run the real observer, media-session bindings and queue against a local event source.
async function fixture({index=0,mode='hold',repeat='off'}={}){
  const actions={},events=[],holds=[],starts=[];
  const window={SFVP3Music:{supports:()=>false}};
  const context=vm.createContext({window,crypto:webcrypto,performance,AbortController,URL,setTimeout,clearTimeout,
    navigator:{mediaSession:{setActionHandler:(key,fn)=>actions[key]=fn}},
    document:Object.assign(new EventTarget(),{baseURI:'https://studio.invalid/'})});
  for(const file of ['listening-telemetry','player-playback-lifecycle','streaming-player'])
    vm.runInContext(readFileSync(join(__dirname,'../assets/js/'+file+'.js'),'utf8'),context,{filename:file+'.js'});
  window.SFListeningTelemetry.create({
    getOwner:()=>'1',readProtocol:async()=>({ok:true,user_id:1,session_token:'a'.repeat(32),csrf:'fixture',privacy_epoch:0}),
    post:async payload=>{events.push(payload);return {ok:true};}
  });
  const audio=Object.assign(new EventTarget(),{
    paused:true,ended:false,readyState:4,duration:60,currentTime:0,playbackRate:1,
    getAttribute(key){return this[key];},removeAttribute(key){delete this[key];},
    load(){this.ended=false;this.currentTime=0;},
    pause(){if(!this.paused){this.paused=true;this.dispatchEvent(new Event('pause'));}},
    async play(){starts.push(new URL(this.src).searchParams.get('id'));this.paused=false;this.dispatchEvent(new Event('playing'));}
  });
  const player=window.StonefellowStreamingPlayer.create({
    audio,catalog,preview:()=>false,reportHalfway:()=>true,update(){},tick(){},notify(){},
    afterSong(id,signal){
      if(mode==='none')return null;
      if(mode==='error')throw Error('Unavailable');
      return new Promise((resolve,reject)=>holds.push({id,signal,resolve,reject}));
    }
  });
  for(let n=0;n<3&&player.state().repeat!==repeat;n++)player.cycle();
  assert.equal(player.state().repeat,repeat);
  player.start(index);
  await flush();
  Object.assign(audio,{paused:true,ended:true,currentTime:60});
  audio.dispatchEvent(new Event('ended'));
  return {player,audio,actions,events,holds,starts};
}

for(const mode of ['none','error']){
  test('the queue advances immediately when the stage returns '+mode,async()=>{
    const {starts}=await fixture({mode});
    assert.deepEqual(starts,['A','B']);
  });
}
for(const [index,repeat,next] of [[0,'off','B'],[0,'one','A'],[2,'all','A'],[2,'off',null]]){
  test('one hold on '+catalog[index].id+' with repeat '+repeat+' then '+(next||'stop'),async()=>{
    const {audio,events,holds,starts}=await fixture({index,repeat});
    audio.dispatchEvent(new Event('ended'));
    await flush();
    assert.equal(holds.length,1);
    assert.deepEqual(events.map(e=>e.event_type),['start','complete']);
    assert.equal(holds[0].id,events[1].play_id);
    assert.deepEqual(starts,[catalog[index].id]);
    holds[0].resolve();
    await flush();
    assert.deepEqual(starts,next?[catalog[index].id,next]:[catalog[index].id]);
    assert.equal(audio.paused,!next);
  });
}
for(const action of ['next','seek','select','pause']){
  test(action+' cancels the hold and ignores a stale completion',async()=>{
    const {player,actions,holds,starts}=await fixture();
    if(action==='next')actions.nexttrack();
    if(action==='seek')player.seek(12);
    if(action==='select')player.select(catalog,2);
    if(action==='pause')actions.pause();
    assert.ok(holds[0].signal.aborted,action);
    holds[0].resolve();
    await flush();
    assert.deepEqual(starts,action==='next'?['A','B']:action==='select'?['A','C']:['A'],action);
  });
}
test('failed playback resumes once with the latest queue order',async()=>{
  const {player,holds,starts}=await fixture();
  player.remove(1);
  holds[0].reject(Error('Clip unavailable'));
  await flush();
  assert.deepEqual(starts,['A','C']);
});
for(const action of ['finish','next','already paused']){
  test('explicit late message respects '+action,async()=>{
    const {player,audio,actions,events,starts}=await fixture({mode:'none'});
    await flush();
    audio.currentTime=12;
    if(action==='already paused')actions.pause();
    let release,signal;
    player.playMessage(s=>new Promise(resolve=>{release=resolve;signal=s;}));
    assert.equal(audio.paused,true);
    assert.equal(player.state().track.id,'B');
    if(action==='next')actions.nexttrack();
    assert.equal(signal.aborted,action==='next');
    release();
    await flush();
    assert.equal(audio.paused,action==='already paused');
    if(action==='next')assert.deepEqual(starts,['A','B','C']);
    else{
      assert.equal(audio.currentTime,12);
      assert.deepEqual(starts,action==='finish'?['A','B','B']:['A','B']);
      if(action==='finish'){
        assert.deepEqual(events.slice(-2).map(e=>e.event_type),['pause','resume']);
        assert.equal(events.at(-1).play_id,events.at(-2).play_id);
      }
    }
  });
}

// Observe natural end order and play restrictions on both consumers of the shared video helper.
async function clip(surface,format,{denied=false,muted=false,embedded=false,deferFrame=false}={}){
  let video,voice,done=0,result;
  // A browser paint can happen before the decoder has submitted a picture.
  const paints=new Map(),pictures=new Map();
  let id=0;
  function runFrame(queue){
    for(const [key,callback] of [...queue])if(queue.delete(key))callback();
  }
  function paint(){runFrame(paints);}
  async function present(){
    await flush();
    runFrame(pictures);
    paint();paint();
    await flush();
  }
  class Element extends EventTarget {
    constructor(){
      super();
      this.classList=new Set();
      this.classList.remove=this.classList.delete;
      this.classList.contains=this.classList.has;
      this.readyState=4;this.videoWidth=640;
      this.ended=false;this.paused=true;this.currentTime=0;this.plays=0;
    }
    requestVideoFrameCallback(callback){pictures.set(++id,callback);return id;}
    cancelVideoFrameCallback(key){pictures.delete(key);}
    setAttribute(){}
    removeAttribute(key){delete this[key];}
    load(){}
    remove(){}
    pause(){this.paused=true;}
    async play(){
      ++this.plays;
      if(denied&&this===voice&&this.plays===1)throw Object.assign(new Error('Gesture required'),{name:'NotAllowedError'});
      this.paused=false;this.ended=false;
      this.onplaying?.();
    }
    end(){
      if(this.loop){this.currentTime=0;return;}
      this.paused=this.ended=true;
      this.onended?.();
    }
  }
  const window={},frame={append(node){video=node;}};
  const controls={replaceChildren(...buttons){this.buttons=buttons;}};
  const music=Object.assign(new EventTarget(),{volume:.6,muted});
  const document={createElement:()=>new Element()};
  class Audio extends Element {constructor(){super();voice=this;}}
  vm.runInNewContext(readFileSync(join(__dirname,'../assets/js/runway-video.js'),'utf8'),{
    window,document,Audio,
    requestAnimationFrame(callback){paints.set(++id,callback);return id;},
    cancelAnimationFrame(key){paints.delete(key);}
  });
  const job={video:'silent.mp4',audio:embedded?'':'voice.mp3',line:'test line',format,loop:format==='loop',seconds:format==='long'?10:5};
  if(surface==='Listener'){
    result=window.SFRunwayVideo.message(frame,controls,job,music,()=>{++done;result.destroy();});
  }else{
    result=window.SFRunwayVideo.player(frame,controls,job);
    assert.equal(video.plays,0);
    assert.ok(!voice||!voice.plays);
    await result.play(!muted);
  }
  if(deferFrame)await flush();else await present();
  return {video,voice,music,result,paint,present,done:()=>surface==='Listener'?done:!video.classList.has('on')?1:0,
    sound:controls.buttons[surface==='Listener'?1:2],stop:controls.buttons[surface==='Listener'?2:1]};
}

for(const surface of ['Listener','Admin']){
  test(surface+' waits for a picture before narration and after buffering',async()=>{
    const {video,voice,paint,present,result}=await clip(surface,'short',{deferFrame:true});
    paint();paint();
    assert.equal(voice.plays,0);
    await present();
    assert.equal(voice.plays,1);
    voice.currentTime=1;
    video.dispatchEvent(new Event('waiting'));
    paint();paint();
    assert.equal(voice.paused,true);
    await present();
    assert.equal(voice.plays,2);
    assert.equal(voice.currentTime,1);
    video.dispatchEvent(new Event('waiting'));
    result.destroy();
    await present();
    assert.equal(voice.plays,2);
    assert.equal(voice.paused,true);
  });
  for(const format of ['short','long']){
    test(surface+' '+format+' holds the final frame for longer speech and keeps playing after shorter speech',async()=>{
      for(const first of ['voice','video']){
        const movie=await clip(surface,format);
        const last=first==='voice'?'video':'voice';
        assert.equal(movie.video.loop,false);
        movie[first].end();
        assert.equal(movie.done(),0);
        assert.equal(movie[last].paused,false);
        assert.ok(movie.video.classList.has('on'));
        movie[last].end();
        assert.equal(movie.done(),1);
      }
    });
  }
  test(surface+' uses native video looping until the separate narration ends',async()=>{
    const {video,voice,done}=await clip(surface,'loop');
    assert.equal(video.loop,true);
    video.end();video.end();
    assert.equal(done(),0);
    assert.equal(video.plays,1);
    assert.equal(voice.plays,1);
    voice.end();
    assert.equal(done(),1);
    assert.equal(video.paused,true);
    assert.equal(video.loop,false);
  });
  test(surface+' loops only while speech is available and enabled',async()=>{
    for(const options of [{muted:true},{embedded:true},{denied:true}]){
      const {video,done}=await clip(surface,'loop',options);
      assert.equal(video.loop,false);
      assert.equal(video.paused,false);
      video.end();
      assert.equal(done(),1);
    }
  });
  test(surface+' can retry blocked narration, mute it and leave no playing media',async()=>{
    const {video,voice,sound,stop,done,present}=await clip(surface,'loop',{denied:true});
    assert.equal(sound.textContent,'Play with voice');
    sound.onclick();
    await present();
    assert.equal(voice.plays,2);
    assert.equal(video.loop,true);
    assert.equal(sound.textContent,'Mute voice');
    sound.onclick();
    assert.equal(video.loop,false);
    stop.onclick();
    assert.equal(done(),1);
    assert.equal(video.paused,true);
    assert.equal(voice.paused,true);
  });
  test(surface+' cancels during extended speech without a late completion',async()=>{
    const {video,voice,result}=await clip(surface,'long');
    video.end();
    assert.equal(voice.paused,false);
    result.destroy();
    assert.equal(voice.paused,true);
    assert.equal(voice.onended,null);
    assert.equal(video.onended,null);
  });
}

test('a private video choice promotes one real song, preserves the queue and beats repeat once',async()=>{
  const {player,holds,starts}=await fixture({repeat:'one'});
  const {signal,resolve}=holds[0];
  assert.equal(player.chooseNext('A',signal),false);
  assert.equal(player.chooseNext('hidden',signal),false);
  assert.equal(player.chooseNext('B',new AbortController().signal),false);
  assert.equal(player.chooseNext('C',signal),true);
  assert.equal(Array.from(player.state().order,r=>r.id).join(''),'ACB');
  assert.equal(player.state().repeat,'one');
  assert.deepEqual(starts,['A']);
  resolve();
  await flush();
  assert.deepEqual(starts,['A','C']);
  assert.equal(player.chooseNext('B',signal),false);
  assert.equal(player.state().repeat,'one');
});
test('a late choice queues an earlier song without interrupting the current position',async()=>{
  const {player,starts,audio}=await fixture({mode:'none'});
  await flush();
  audio.currentTime=13;
  let release,signal;
  player.playMessage(s=>new Promise(done=>{release=done;signal=s;}));
  assert.ok(player.chooseNext('A',signal));
  assert.equal(Array.from(player.state().order,r=>r.id).join(''),'ABAC');
  release();await flush();
  assert.deepEqual(starts,['A','B','B']);
  assert.equal(audio.currentTime,13);
  player.step(1);await flush();
  assert.equal(starts.at(-1),'A');
  player.step(1);await flush();
  assert.equal(starts.at(-1),'C');
});
test('an intervening manual selection cancels a pending stage handoff',async()=>{
  const {player,holds,starts}=await fixture();
  const {signal,resolve}=holds[0];
  assert.ok(player.chooseNext('C',signal));
  player.select(catalog,1);
  resolve();await flush();
  assert.ok(signal.aborted);
  assert.equal(player.chooseNext('C',signal),false);
  assert.deepEqual(starts,['A','B']);
});
