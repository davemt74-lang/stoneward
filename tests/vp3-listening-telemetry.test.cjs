'use strict';
const assert=require('node:assert/strict'),test=require('node:test'),vm=require('node:vm'),{webcrypto}=require('node:crypto');
const source=require('node:fs').readFileSync(require('node:path').join(__dirname,'../assets/js/listening-telemetry.js'),'utf8');
const tick=()=>new Promise(resolve=>setImmediate(resolve));
const ref='2ed40dcd-30da-4196-a912-671e0c78e098';
const storage=()=>({data:null,getItem(){return this.data;},setItem(_,value){this.data=value;},removeItem(){this.data=null;}});
function page(store,{user=1,enabled=true,epoch=0,drop=false}={}){
  const window={sessionStorage:store},sent=[];
  vm.runInNewContext(source,{window,crypto:webcrypto,AbortController,DOMException,setTimeout,clearTimeout});
  let now=0;
  const manager=window.SFListeningTelemetry.create({now:()=>now,getOwner:()=>user,readProtocol:async()=>({
    ok:true,user_id:user,history_enabled:enabled,csrf:'confidential',session_token:'a'.repeat(32),privacy_epoch:epoch
  }),post:async (body,csrf,signal,retry)=>{sent.push({...body,retry});if(drop&&body.event_type==='complete')return new Promise((_,reject)=>signal.addEventListener('abort',()=>reject(Error('aborted'))));return {ok:true};}});
  const audio=new EventTarget();
  Object.assign(audio,{paused:false,currentTime:0,duration:20,playbackRate:1});
  window.SFListeningTelemetry.observeMain(audio,{getTrack:()=>({id:'private-title'}),getProviderPlay:()=>ref});
  const emit=type=>audio.dispatchEvent(new Event(type));
  async function play(){
    emit('playing');await tick();
    now=10000;audio.currentTime=10;emit('timeupdate');await tick();
    emit('waiting');emit('playing');await tick();
    now=20000;audio.currentTime=20;audio.ended=true;emit('ended');await tick();
    assert.equal(sent.filter(row=>row.action==='begin').length,1);
    assert.ok(sent.every(row=>row.play_id===ref.replaceAll('-','')));
  }
  return {sent,play,manager};
}
test('reload retries the same final event without creating a new start',async()=>{
  const store=storage(),first=page(store,{drop:true});await first.play();
  assert.ok(store.data&&!/private-title|confidential|session_token|csrf|provider_api/.test(store.data));
  first.manager.destroy();
  const second=page(store);await tick();
  assert.equal(second.sent.length,1);assert.equal(second.sent[0].retry,true);
  assert.equal(second.sent[0].event_id,first.sent.at(-1).event_id);
  assert.equal(store.data,null);
  second.manager.destroy();
});
test('disabled history and guests never retain events',async()=>{
  for(const opts of [{user:0},{enabled:false}]){
    const store=storage(),first=page(store,{drop:true,...opts});await first.play();
    assert.equal(store.data,null);first.manager.destroy();
  }
});
test('privacy, account or expiry changes discard unresolved events',async()=>{
  for(const opts of [{user:2},{enabled:false},{epoch:1},{expired:true}]){
    const store=storage(),first=page(store,{drop:true});await first.play();first.manager.destroy();
    if(opts.expired){const rows=JSON.parse(store.data);rows[0].expires=1;store.data=JSON.stringify(rows);}
    const other=page(store,opts);await tick();
    assert.equal(other.sent.length,0);assert.equal(store.data,null);other.manager.destroy();
  }
});
