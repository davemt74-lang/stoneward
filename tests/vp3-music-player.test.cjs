'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { webcrypto } = require('node:crypto');
const music = require('../assets/js/vp3-music-player.js');
const ids = { installation_id:'11111111-1111-4111-8111-111111111111',site_id:'22222222-2222-4222-8222-222222222222',recording_id:'33333333-3333-4333-8333-333333333333' };
const track = { id:'vp3-song', title:'Imported song', audio_source:{kind:'vp3',...ids} };
const tick = async () => { for(let i=0;i<12;i++) await new Promise(resolve=>setImmediate(resolve)); };
class Media extends EventTarget {
  constructor(){super();this.paused=true;this.ended=false;this.seeking=false;this.duration=180;this.currentTime=0;this.playbackRate=1;this.volume=1;this.muted=false;this.loop=false;this.readyState=4;this.error=null;this.src='';this.plays=0;this.loads=0;}
  getAttribute(name){return name==='src'?this.src:null;}
  removeAttribute(name){if(name==='src')this.src='';}
  emit(name){this.dispatchEvent(new Event(name));}
  load(){this.loads++;this.error=null;this.emit('emptied');this.emit('loadedmetadata');}
  pause(){if(!this.paused){this.paused=true;this.emit('pause');}}
  async play(){this.plays++;if(this.blocked)throw Object.assign(Error('blocked'),{name:'NotAllowedError'});this.paused=false;this.ended=false;this.emit('play');this.emit('playing');}
  seek(value){this.seeking=true;this.currentTime=value;this.emit('seeking');this.seeking=false;this.emit('seeked');}
}
function fixture(options={}){
  const audio=options.audio || new Media(),calls=[],receipts=new Map(),sessions=new Map(),timers=new Map(),errors=[];
  let now=1000,wall=1700000000000,timerId=0,ticket=0,mode={};
  const setTimeout=(fn,ms)=>{const id=++timerId;timers.set(id,{fn,ms});if(ms<=1000)queueMicrotask(()=>{if(timers.delete(id))fn();});return id;};
  const clearTimeout=id=>timers.delete(id);
  const media=()=>({url:'https://vp3.example.test/api/music-provider-media-v1.php?ticket=mpd1.test'+(++ticket),ticket_expires_ms:wall+300000,mime:'audio/mpeg',byte_size:12000,etag:'"sha256-'+('a'.repeat(64))+'"'});
  function response(p,b){return {ok:true,protocol:music.protocol,session_id:p.id,play_id:p.play_id,site_id:ids.site_id,recording_id:ids.recording_id,
    asset_id:'44444444-4444-4444-8444-444444444444',identity:{provider_id:ids.installation_id},accepted_seq:p.seq,accepted_played_ms:p.played,...b};}
  const fetch=async(url,init)=>{
    const b=JSON.parse(init.body);calls.push({url,init,body:b});
    if(b.receipt)throw new TypeError('quality reporting blocked');
    if(mode.hold&&b.action===mode.hold.action){
      const held=mode.hold;mode.hold=null;
      await (held.honorAbort?Promise.race([held.promise,new Promise((_,reject)=>init.signal.addEventListener('abort',()=>reject(Object.assign(Error('aborted'),{name:'AbortError'})),{once:true}))]):held.promise);
    }
    if(mode.opaque===true||mode.opaque===b.action)throw new TypeError('opaque network or CORS denial');
    if(mode.outage===b.action)return {ok:false,status:503,json:async()=>({ok:false,protocol:music.protocol,code:'temporarily_unavailable',retryable:true})};
    if(mode.revoked)return {ok:false,status:404,json:async()=>({ok:false,protocol:music.protocol,code:'unavailable',retryable:false})};
    let result;
    if(b.action==='playback.begin'){
      if(!sessions.has(b.play_id))sessions.set(b.play_id,{id:webcrypto.randomUUID(),play_id:b.play_id,seq:0,played:0,key:b.playback_key});
      const p=sessions.get(b.play_id),key='begin:'+b.play_id;
      if(!receipts.has(key))receipts.set(key,response(p,{media:media()}));result=receipts.get(key);
    }else{
      const p=[...sessions.values()].find(p=>p.id===b.session_id);assert.ok(p,'known session');assert.equal(init.headers.Authorization,'Bearer '+p.key);
      const key=b.event_id||b.request_id;
      if(receipts.has(key))result=receipts.get(key);
      else if(b.action==='playback.events'){
        assert.equal(b.seq,p.seq+1,'strict consecutive event sequence');p.seq=b.seq;p.played=b.cumulative_played_ms;
        result=response(p);receipts.set(key,result);
      }else{result=response(p,{request_id:b.request_id,media:media()});receipts.set(key,result);}
    }
    if(mode.badMedia&&result.media)result={...result,media:{...result.media,...mode.badMedia}};
    if(mode.badReceipt)result={...result,...mode.badReceipt};
    if(mode.lose===b.action){mode.lose=null;if(mode.loseAdvance){now+=mode.loseAdvance;wall+=mode.loseAdvance;mode.loseAdvance=0;}throw new TypeError('network response lost');}
    if(mode.loseAlways===b.action)throw new TypeError('committed response repeatedly lost');
    return {ok:true,status:200,json:async()=>result};
  };
  const controller=music.create({audio,resolveSource:async()=>({ok:true,source:{kind:'vp3',...ids,provider_api:'https://vp3.example.test/api/music-provider-v1.php'}}),fetch,crypto:webcrypto,
    now:()=>now,wallNow:()=>wall,setTimeout,clearTimeout,onError:error=>errors.push(error),sourceUrl:()=> 'https://artist.example.test/music.php?private-token=discard#discard',...options});
  return {audio,controller,calls,sessions,timers,errors,mode,advance(ms,seconds=ms/1000){now+=ms;wall+=ms;if(!audio.paused)audio.currentTime+=seconds;audio.emit('timeupdate');},setWall(value){wall=value;},get wall(){return wall;},events(){return calls.filter(x=>x.body.action==='playback.events');},begins(){return calls.filter(x=>x.body.action==='playback.begin');}};
}
test('only explicit stable VP3 references select the provider transport',()=>{
  assert.equal(music.supports(track),true);assert.equal(music.supports({id:'local',audio:'assets/music.mp3'}),false);
  assert.equal(music.supports({...track,audio_source:{...track.audio_source,recording_id:'../../../private'}}),false);
  assert.equal(music.hasPlayableSource({audio:'assets/local.mp3'}),true);
  assert.equal(music.hasPlayableSource({audio:'assets/private.mp3',audio_publishing_mode:'vp3_stream_only'}),false);
  assert.equal(music.hasPlayableSource({audio:'assets/private.mp3',audio_source:{kind:'vp3'}}),false);
  assert.equal(music.safeSourcePage('https://artist.example.test/music.php?token=secret#private'),'https://artist.example.test/music.php');
  assert.equal(music.safeSourcePage('https://artist.example.test/account/private-id'),'');
  assert.equal(music.safeSourcePage('https://secret@artist.example.test/music.php'),'');
  assert.equal(music.safeSourcePage('https://artist.example.test/track/public-song'),'https://artist.example.test/track/public-song');
  assert.equal(music.safeSourcePage('https://artist.example.test/release/public-release'),'https://artist.example.test/release/public-release');
  assert.equal(music.safeSourcePage('https://artist.example.test/stonefellow-v120.php'),'https://artist.example.test/stonefellow-v120.php');
});
test('source pages retain only bounded real public routes and the actual artist origin',()=>{
  const origin='https://artist.example.test';
  for(const path of ['/track/vp3-123_ABC','/track/song/','/release/album-2026','/release/album/', '/stonefellow-v120.php']) {
    assert.equal(music.safeSourcePage(origin+path+'?token=PRIVATE#PRIVATE',origin),origin+path);
  }
  for(const path of ['/account/private','/track/','/release/', '/track/'+ 'a'.repeat(161),'/track/song/secret',
    '/track/song?bad=space value','/track/a.b','/track/%73ong','/track/a%2fb','/track/a%5cb','/private/../music',
    '/track/%2e%2e/music','/track/..','/track/../music','/track/./song','/track//song','//music',
    '/track/\\song','/track/song\n','/track/song\t','/stonefellow-v120.php/private']) {
    assert.equal(music.safeSourcePage(origin+path,origin),'',path);
  }
  for(const url of ['https://foreign.example.test/track/song','https://user:password@artist.example.test/track/song',
    'http://artist.example.test/track/song','https://artist.example.test:8443/track/song','/track/song']) {
    assert.equal(music.safeSourcePage(url,origin),'',url);
  }
  assert.equal(music.safeSourcePage(origin+'/track/'+ 'a'.repeat(160),origin),origin+'/track/'+ 'a'.repeat(160));
});
test('the exact sanitized public source is frozen through begin retry and renewal',async()=>{
  let url='https://artist.example.test/track/public-song?private=secret#secret';
  const f=fixture({sourceUrl:()=>url});f.mode.lose='playback.begin';
  await f.controller.play(track);await tick();
  assert.equal(f.begins().length,2);assert.deepEqual(f.begins()[0].body,f.begins()[1].body);
  assert.equal(f.begins()[0].body.source_url,'https://artist.example.test/track/public-song');
  url='https://artist.example.test/release/new-page';await f.controller.renew();await tick();
  assert.equal(f.begins().length,2,'navigation and URL renewal do not begin another play');
  assert.equal(f.begins()[0].body.source_url,'https://artist.example.test/track/public-song');
  f.controller.dispose();
});
test('begin allocates no listening; actual first resume is zero and transport omits site identity credentials',async()=>{
  const f=fixture();await f.controller.play(track,{position:0});await tick();
  assert.equal(f.sessions.size,1);const begin=f.begins()[0];assert.equal(begin.body.position_ms,0);
  assert.equal(begin.body.source_url,'https://artist.example.test/music.php');
  assert.match(begin.body.playback_key,/^mps1_[a-f0-9]{64}$/);assert.equal(begin.init.headers.Authorization,undefined);
  assert.equal(f.events()[0].body.event_type,'resume');assert.equal(f.events()[0].body.cumulative_played_ms,0);
  for(const call of f.calls){assert.equal(call.init.credentials,'omit');assert.equal(call.init.mode,'cors');assert.equal(call.init.referrerPolicy,'no-referrer');assert.equal(call.init.redirect,'error');assert.equal(new URL(call.url).searchParams.get('site_id'),ids.site_id);assert.equal(Object.keys(call.body).some(k=>/user|customer|email|cookie|account/.test(k)),false);}
  assert.equal(JSON.stringify(f.controller.state()).includes('mps1_'),false);assert.equal(JSON.stringify(f.controller.state()).includes('mpd1.'),false);f.controller.dispose();
});
test('pause, seek, buffering and implausible movement cannot manufacture listening',async()=>{
  const f=fixture();await f.controller.play(track,{position:0});f.advance(2000);f.controller.flush();await tick();assert.equal(f.controller.state().accepted_played_ms,2000);
  f.controller.pause();f.advance(10000);f.audio.seek(40);await f.controller.play(track,{position:40});f.advance(1500);f.controller.flush();await tick();
  assert.equal(f.sessions.size,1);assert.equal(f.controller.state().accepted_played_ms,3500);
  f.audio.emit('waiting');f.advance(10000,0);f.audio.emit('playing');f.advance(500,50);f.controller.flush();await tick();
  assert.equal(f.controller.state().accepted_played_ms,3500);assert.ok(f.events().some(e=>e.body.event_type==='seek'));assert.ok(f.events().some(e=>e.body.observation_partial));f.controller.dispose();
});
test('a lost begin acknowledgement replays the frozen request rather than a new play',async()=>{
  const f=fixture();f.mode.lose='playback.begin';await f.controller.play(track,{position:3});await tick();
  assert.equal(f.begins().length,2);assert.equal(f.sessions.size,1);assert.equal(f.begins()[0].init.body,f.begins()[1].init.body);
  assert.equal(f.events()[0].body.cumulative_played_ms,0);f.controller.dispose();
});
test('a lost event acknowledgement preserves event id, sequence, body and one accepted interval',async()=>{
  const f=fixture();await f.controller.play(track);await tick();f.mode.lose='playback.events';f.advance(2500);f.controller.flush();await tick();
  const heartbeat=f.events().filter(x=>x.body.event_type==='heartbeat');assert.equal(heartbeat.length,2);assert.equal(heartbeat[0].init.body,heartbeat[1].init.body);
  assert.equal(f.controller.state().accepted_played_ms,2500);assert.equal(f.controller.state().accepted_seq,2);f.controller.dispose();
});
test('blocked autoplay keeps one pending grant and records nothing until actual play',async()=>{
  const f=fixture();f.audio.blocked=true;await assert.rejects(f.controller.play(track),{name:'NotAllowedError'});await tick();
  const before=f.controller.state();assert.equal(f.events().length,0);assert.equal(before.state,'pending');assert.equal(before.accepted_played_ms,0);
  f.audio.blocked=false;await f.controller.play(track);await tick();assert.equal(f.begins().length,1);assert.equal(f.controller.state().session_id,before.session_id);assert.equal(f.events()[0].body.cumulative_played_ms,0);f.controller.dispose();
});
test('renewal continues the same asset, session, position and counters without allocating a play',async()=>{
  const f=fixture();await f.controller.play(track);f.advance(12500);f.controller.flush();await tick();
  const before=f.controller.state(),old=f.audio.src;f.mode.lose='playback.renew';await f.controller.renew();await tick();
  const after=f.controller.state();assert.equal(after.session_id,before.session_id);assert.equal(after.play_id,before.play_id);assert.equal(after.asset_id,before.asset_id);
  assert.equal(after.accepted_played_ms,before.accepted_played_ms);assert.equal(f.audio.currentTime,12.5);assert.equal(f.audio.paused,false);assert.notEqual(f.audio.src,old);
  assert.equal(f.begins().length,1);const renews=f.calls.filter(x=>x.body.action==='playback.renew');assert.equal(renews.length,2);assert.equal(renews[0].init.body,renews[1].init.body);f.controller.dispose();
});
test('a VP3 resume at its paused sample keeps the loaded decoder and session',async()=>{
  const f=fixture();
  await f.controller.play(track);f.advance(12000);f.controller.pause();await tick();
  let position=f.audio.currentTime,writes=0;
  Object.defineProperty(f.audio,'currentTime',{get:()=>position,set:value=>{writes++;position=value}});
  const loads=f.audio.loads;
  await f.controller.play(track,{position});await tick();
  assert.equal(writes,0);assert.equal(f.audio.loads,loads);assert.equal(f.begins().length,1);
  assert.equal(f.audio.paused,false);assert.equal(position,12);f.controller.dispose();
});
test('renewing a paused session cannot resume it',async()=>{
  const f=fixture();await f.controller.play(track);f.advance(3000);f.controller.pause();await tick();const plays=f.audio.plays;
  await f.controller.renew();await tick();assert.equal(f.audio.paused,true);assert.equal(f.audio.plays,plays);assert.equal(f.audio.currentTime,3);assert.equal(f.sessions.size,1);f.controller.dispose();
});
test('pause during an unabortable begin response prevents playback and reuses the pending grant',async()=>{
  const f=fixture();let release;f.mode.hold={action:'playback.begin',promise:new Promise(resolve=>release=resolve)};
  const attempt=f.controller.play(track);await tick();f.controller.pause();release();await assert.rejects(attempt,{name:'AbortError'});await tick();
  assert.equal(f.audio.paused,true);assert.equal(f.events().length,0);await f.controller.play(track);await tick();assert.equal(f.sessions.size,1);assert.equal(f.begins().length,1);f.controller.dispose();
});
test('pause during renewal wins over a late renewal response',async()=>{
  const f=fixture();await f.controller.play(track);f.advance(4000);let release;f.mode.hold={action:'playback.renew',promise:new Promise(resolve=>release=resolve)};
  const attempt=f.controller.renew();await tick();f.controller.pause();const plays=f.audio.plays;release();await attempt;await tick();assert.equal(f.audio.paused,true);assert.equal(f.audio.plays,plays);f.controller.dispose();
});
test('revocation is terminal and cannot silently allocate a replacement play',async()=>{
  const f=fixture();await f.controller.play(track);await tick();f.mode.revoked=true;await assert.rejects(f.controller.renew());await tick();
  assert.equal(f.audio.paused,true);assert.equal(f.controller.state().terminal,true);assert.equal(f.errors.length,1);
  await assert.rejects(f.controller.play(track));assert.equal(f.begins().length,1);
  await f.audio.play();assert.equal(f.audio.paused,true,'a late native play cannot restart buffered terminal media');f.controller.dispose();
});
test('a different asset or foreign media URL is rejected before assigning it to audio',async()=>{
  for(const badMedia of [{url:'https://foreign.example.test/api/music-provider-media-v1.php?ticket=mpd1.stolen'},{url:'https://vp3.example.test/private/master.wav?ticket=mpd1.stolen'},{etag:'not-pinned'}]){
    const f=fixture();f.mode.badMedia=badMedia;await assert.rejects(f.controller.play(track));assert.equal(f.audio.src,'');assert.equal(f.events().length,0);f.controller.dispose();
  }
  const f=fixture();await f.controller.play(track);const old=f.audio.src;f.mode.badReceipt={asset_id:'55555555-5555-4555-8555-555555555555'};await assert.rejects(f.controller.renew());assert.equal(f.audio.src,old);assert.equal(f.controller.state().terminal,true);f.controller.dispose();
});
test('source resolver identity mismatch cannot begin playback',async()=>{
  const f=fixture({resolveSource:async()=>({source:{kind:'vp3',...ids,site_id:'55555555-5555-4555-8555-555555555555',provider_api:'https://vp3.example.test/api/music-provider-v1.php'}})});
  await assert.rejects(f.controller.play(track));assert.equal(f.calls.length,0);assert.equal(f.audio.plays,0);f.controller.dispose();
});
test('an expired frozen renewal receipt requests a genuinely later ticket without replacing the play',async()=>{
  const f=fixture();await f.controller.play(track);f.advance(2000);await tick();
  f.mode.lose='playback.renew';f.mode.loseAdvance=301000;await f.controller.renew();await tick();
  const renews=f.calls.filter(x=>x.body.action==='playback.renew');assert.equal(renews.length,3);
  assert.equal(renews[0].init.body,renews[1].init.body);assert.notEqual(renews[1].body.request_id,renews[2].body.request_id);
  assert.equal(f.sessions.size,1);assert.equal(f.begins().length,1);assert.equal(f.audio.currentTime,2);f.controller.dispose();
});
test('an immediate Tap Play waits for an aborted begin then replays the same frozen identity',async()=>{
  const f=fixture();f.mode.hold={action:'playback.begin',honorAbort:true,promise:new Promise(()=>{})};
  const first=f.controller.play(track);const rejected=assert.rejects(first,{name:'AbortError'});await tick();
  f.controller.pause();const second=f.controller.play(track);await rejected;await second;await tick();
  assert.equal(f.begins().length,2);assert.equal(f.begins()[0].init.body,f.begins()[1].init.body);
  assert.equal(f.sessions.size,1);assert.equal(f.events()[0].body.cumulative_played_ms,0);f.controller.dispose();
});
test('late native play completion cannot override an explicit pause or create a start event',async()=>{
  const f=fixture(),nativePlay=f.audio.play.bind(f.audio);let release;
  f.audio.play=()=>new Promise(resolve=>{release=()=>nativePlay().then(resolve);});
  const task=f.controller.play(track);const rejected=assert.rejects(task,{name:'AbortError'});await tick();
  f.controller.pause();await release();await rejected;await tick();
  assert.equal(f.audio.paused,true);assert.equal(f.events().length,0);assert.equal(f.controller.state().state,'pending');f.controller.dispose();
});
test('a timer renewal and explicit resume share one request and preserve the current intent',async()=>{
  const f=fixture();await f.controller.play(track);f.advance(2000);await tick();f.setWall(f.wall+290000);
  let release;f.mode.hold={action:'playback.renew',promise:new Promise(resolve=>release=resolve)};
  const renewal=f.controller.renew();await tick();const resume=f.controller.play(track,{position:2});await tick();release();
  await Promise.all([renewal,resume]);await tick();
  assert.equal(f.calls.filter(x=>x.body.action==='playback.renew').length,1);assert.equal(f.begins().length,1);
  assert.equal(f.audio.currentTime,2);assert.equal(f.audio.paused,false);assert.equal(f.controller.state().terminal,false);f.controller.dispose();
});
test('pause during recovery cannot be overridden by its remembered resume intent',async()=>{
  const f=fixture();await f.controller.play(track);f.advance(3000);f.audio.error={code:2};f.audio.pause();
  let release;f.mode.hold={action:'playback.renew',promise:new Promise(resolve=>release=resolve)};
  const recovery=f.controller.recover();await tick();f.controller.pause();const plays=f.audio.plays;release();await recovery;await tick();
  assert.equal(f.audio.paused,true);assert.equal(f.audio.plays,plays);assert.equal(f.begins().length,1);f.controller.dispose();
});
test('server accepted counters cannot move backwards at a newer sequence',async()=>{
  const f=fixture();await f.controller.play(track);f.advance(1000);f.controller.flush();await tick();
  assert.equal(f.controller.state().accepted_played_ms,1000);f.mode.badReceipt={accepted_played_ms:0};f.advance(1000);f.controller.flush();await tick();
  assert.equal(f.controller.state().terminal,true);assert.equal(f.controller.state().accepted_played_ms,1000);assert.equal(f.audio.paused,true);f.controller.dispose();
});
test('the accepted provider MIME profile includes M4A, Wave and Ogg without broadening it',async()=>{
  for(const mime of ['audio/x-m4a','audio/vnd.wave','application/ogg']){
    const f=fixture();f.mode.badMedia={mime};await f.controller.play(track);assert.equal(f.audio.paused,false);f.controller.dispose();
  }
  const f=fixture();f.mode.badMedia={mime:'text/html'};await assert.rejects(f.controller.play(track));assert.equal(f.audio.src,'');f.controller.dispose();
});
test('a host-owned loop retains its play while a natural-end queue replacement finalizes once',async()=>{
  const f=fixture({isLooping:()=>true});await f.controller.play(track);f.advance(1000);f.audio.paused=true;f.audio.ended=true;f.audio.emit('ended');
  f.audio.ended=false;f.audio.seek(0);await f.controller.play(track,{position:0});await tick();
  assert.equal(f.begins().length,1);assert.equal(f.events().some(x=>x.body.event_type==='ended'),false);assert.ok(f.events().every(x=>x.body.loop));f.controller.dispose();
  const g=fixture();await g.controller.play(track);g.advance(2000);g.audio.currentTime=g.audio.duration;g.audio.ended=true;g.audio.paused=true;g.controller.stop();await tick();
  assert.equal(g.events().filter(x=>x.body.event_type==='ended').length,1);assert.equal(g.events().filter(x=>x.body.event_type==='stop').length,0);g.controller.dispose();
});
test('long observation gaps are marked partial and cannot claim the entire unattended interval',async()=>{
  const f=fixture();await f.controller.play(track);f.advance(120000);f.controller.flush();await tick();
  assert.equal(f.controller.state().accepted_played_ms,30000);assert.ok(f.events().some(x=>x.body.observation_partial));f.controller.dispose();
});
test('opaque renewal denial pauses buffered media, parks retries and requires confirmation of the same grant',async()=>{
  const f=fixture();await f.controller.play(track);f.advance(2500);f.controller.flush();await tick();const before=f.controller.state(),position=f.audio.currentTime;
  f.mode.opaque='playback.renew';await assert.rejects(f.controller.renew(),error=>error.retryable===true);await tick();
  const denied=f.controller.state();assert.equal(denied.confirmation_required,true);assert.equal(denied.state,'confirmation_required');assert.equal(denied.terminal,false);
  assert.equal(f.audio.paused,true);assert.equal(denied.session_id,before.session_id);assert.equal(denied.play_id,before.play_id);assert.equal(denied.accepted_played_ms,before.accepted_played_ms);
  const calls=f.calls.length;f.advance(20000);f.controller.flush();await tick();assert.equal(f.calls.length,calls,'no automatic retry or heartbeat while authority is unconfirmed');assert.equal(f.timers.size,0);
  await assert.rejects(f.controller.play(track,{position}),error=>error.retryable===true);await tick();
  const failed=f.calls.filter(x=>x.body.action==='playback.renew');assert.equal(failed.length,6);assert.equal(new Set(failed.map(x=>x.init.body)).size,1);
  assert.equal(f.audio.paused,true);assert.equal(f.audio.currentTime,position);assert.equal(f.begins().length,1);
  f.mode.opaque=false;await f.controller.play(track,{position});await tick();
  assert.equal(f.controller.state().confirmation_required,false);assert.equal(f.controller.state().session_id,before.session_id);assert.equal(f.audio.paused,false);assert.equal(f.begins().length,1);
  assert.equal(new Set(f.calls.filter(x=>x.body.action==='playback.renew').map(x=>x.init.body)).size,1);f.controller.dispose();
});
test('opaque event denial stops playback and preserves its frozen first event for confirmed manual retry',async()=>{
  const f=fixture();await f.controller.play(track);await tick();f.mode.opaque='playback.events';f.advance(2500);f.controller.flush();await tick();
  const before=f.controller.state(),blocked=f.events().filter(x=>x.body.seq===2);assert.equal(blocked.length,3);assert.equal(new Set(blocked.map(x=>x.init.body)).size,1);
  assert.equal(f.audio.paused,true);assert.equal(before.confirmation_required,true);const count=f.calls.length;f.advance(20000);await tick();assert.equal(f.calls.length,count);
  f.mode.opaque=false;await f.controller.play(track,{position:f.audio.currentTime});await tick();
  const retries=f.events().filter(x=>x.body.seq===2);assert.equal(retries.length,4);assert.equal(new Set(retries.map(x=>x.init.body)).size,1);
  assert.equal(f.calls.filter(x=>x.body.action==='playback.renew').length,1);assert.equal(f.controller.state().session_id,before.session_id);
  assert.equal(f.controller.state().accepted_played_ms,2500);assert.equal(f.begins().length,1);assert.equal(f.audio.paused,false);f.controller.dispose();
});
test('exhausted lost renewal acknowledgements retain the original committed receipt identity',async()=>{
  const f=fixture();await f.controller.play(track);await tick();const before=f.controller.state();f.mode.loseAlways='playback.renew';
  await assert.rejects(f.controller.renew(),error=>error.retryable===true);assert.equal(f.audio.paused,true);assert.equal(f.controller.state().confirmation_required,true);
  f.mode.loseAlways=null;await f.controller.play(track);await tick();
  const renews=f.calls.filter(x=>x.body.action==='playback.renew');assert.equal(renews.length,4);assert.equal(new Set(renews.map(x=>x.init.body)).size,1);
  assert.equal(f.controller.state().session_id,before.session_id);assert.equal(f.controller.state().asset_id,before.asset_id);assert.equal(f.begins().length,1);f.controller.dispose();
});
test('an explicitly selected next track is not blocked by an abandoned unconfirmed event sequence',async()=>{
  const f=fixture();await f.controller.play(track);await tick();f.mode.opaque='playback.events';f.advance(1000);f.controller.flush();await tick();
  assert.equal(f.controller.state().confirmation_required,true);f.mode.opaque=false;
  await f.controller.play({...track,id:'another-local-import'},{position:0});await tick();
  assert.equal(f.sessions.size,2);assert.equal(f.controller.state().track_id,'another-local-import');assert.equal(f.controller.state().confirmation_required,false);
  assert.equal(f.controller.state().accepted_seq,1);assert.equal(f.controller.state().accepted_played_ms,0);assert.equal(f.audio.paused,false);f.controller.dispose();
});

test('a premature native end is buffering and never finalizes a natural VP3 end',async()=>{
  const f=fixture();await f.controller.play(track);f.advance(60000);f.audio.ended=true;f.audio.paused=true;f.audio.emit('ended');
  await tick();assert.equal(f.events().some(x=>x.body.event_type==='ended'),false);
  f.controller.stop();await tick();assert.equal(f.events().at(-1).body.event_type,'stop');f.controller.dispose();
});

test('automatic renewal revalidates access and retains a fully buffered tail',async()=>{
  const f=fixture();await f.controller.play(track);await tick();
  f.advance(3000);
  f.audio.buffered={length:1,start:()=>0,end:()=>f.audio.duration};
  const loads=f.audio.loads,session=f.controller.state().session_id;
  const timer=[...f.timers.values()].find(t=>t.ms===285000);assert.ok(timer);
  timer.fn();await tick();
  assert.equal(f.calls.filter(r=>r.body.action==='playback.renew').length,1);
  assert.equal(f.audio.loads,loads);assert.equal(f.audio.paused,false);
  assert.equal(f.controller.state().session_id,session);
  f.controller.dispose();
});
function recoverable(options={}){
  return fixture({
    resolveSource:async()=>({source:{...track.audio_source,provider_api:'https://vp3.example.test/api/music-provider-v1.php',recovery_sha256:'a'.repeat(64)}}),
    recoveryUrl:()=>'/api/vp3-recovery.php',...options
  });
}
for(const action of ['playback.renew','playback.events']){
  test('confirmed '+action+' outage at 76 seconds continues one original play locally',async()=>{
    const f=recoverable();f.audio.playbackRate=1.25;f.audio.volume=.4;
    await f.controller.play(track);await tick();const before=f.controller.state();
    f.mode.outage=action;
    f.advance(60800,76);
    if(action==='playback.renew')await f.controller.renew();
    await tick();const after=f.controller.state();
    assert.equal(after.play_id,before.play_id);assert.equal(after.kind,'local');
    assert.equal(f.audio.currentTime,76);assert.equal(f.audio.paused,false);assert.equal(f.audio.src,'/api/vp3-recovery.php');
    assert.equal(f.audio.playbackRate,1.25);assert.equal(f.audio.volume,.4);
    const requests=f.calls.length;
    f.advance(11000);f.controller.pause();await f.controller.play(track);f.advance(10000);await tick();
    assert.equal(f.calls.length,requests);
    const next={...track,id:'second'};
    await f.controller.play(next,{position:0});await tick();
    assert.equal(f.begins().length,2);f.controller.dispose();
  });
}
for(const scenario of ['changed','denied','opaque','no permission']){
  test('recovery fails closed on '+scenario,async()=>{
    const f=scenario==='no permission'?fixture():scenario==='changed'?
      recoverable({resolveSource:async()=>({...track.audio_source,provider_api:'https://vp3.example.test/api/music-provider-v1.php',recovery_sha256:'b'.repeat(64)})}):recoverable();
    await f.controller.play(track);await tick();f.advance(5000);
    if(scenario==='denied')f.mode.revoked=true;
    else if(scenario==='opaque')f.mode.opaque=true;
    else f.mode.outage='playback.renew';
    await assert.rejects(f.controller.renew());await tick();
    assert.equal(f.audio.paused,true);assert.equal(f.controller.state().kind,'vp3');assert.match(f.audio.src,/vp3\.example/);
    f.controller.dispose();
  });
}
test('a late fallback cannot replace a new song',async()=>{
  let release;const gate=new Promise(resolve=>{release=resolve});let resolves=0;
  const f=recoverable({resolveSource:async()=>{if(++resolves===2)await gate;
    return {...track.audio_source,provider_api:'https://vp3.example.test/api/music-provider-v1.php',recovery_sha256:'a'.repeat(64)};}});
  await f.controller.play(track);await tick();f.mode.outage='playback.events';f.advance(15000);await tick();
  f.mode.outage=null;await f.controller.play({...track,id:'other'},{position:0});release();await tick();
  assert.equal(f.controller.state().kind,'vp3');assert.equal(f.controller.state().track_id,'other');assert.equal(f.audio.paused,false);f.controller.dispose();
});

const hostedTrack={...track,vp3_hosted:true};
function hostedFixture(mode='full',changes={},quality=false){
  const source={...track.audio_source,provider_api:'https://vp3.example.test/api/music-provider-v1.php',
    hosted_grant:'mhg1.test.'+'b'.repeat(64),play_id:webcrypto.randomUUID(),asset_id:'44444444-4444-4444-8444-444444444444',
    mode,sha256:'a'.repeat(64),mime:'audio/mpeg',byte_size:12000,recovery_sha256:'a'.repeat(64),...changes};
  const f=recoverable({resolveSource:async()=>({source,...(quality?{quality_receipt:'c'.repeat(32)}:{})}),qualityEndpoint:'api/vp3-stream-observation.php'});
  f.mode.badReceipt={mode};
  return {...f,source};
}
for(const mode of ['full','preview']){
  test('a hosted '+mode+' uses its bound play and never recovers to the local archive',async()=>{
    const f=hostedFixture(mode);
    await f.controller.play(hostedTrack);await tick();
    assert.equal(f.begins()[0].body.play_id,f.source.play_id);
    assert.equal(f.begins()[0].body.hosted_grant,f.source.hosted_grant);
    assert.equal(JSON.stringify(f.controller.state()).includes(f.source.hosted_grant),false);
    f.mode.outage='playback.renew';await assert.rejects(f.controller.renew());await tick();
    assert.equal(f.audio.paused,true);assert.equal(f.controller.state().kind,'vp3');
    assert.notEqual(f.audio.src,'/api/vp3-recovery.php');f.controller.dispose();
  });
}
test('hosted playback rejects missing or malformed authorization before requesting a session',async()=>{
  assert.equal(music.hasPlayableSource({vp3_hosted:true,audio:'assets/private.mp3'}),false);
  for(const f of [recoverable(),hostedFixture('full',{hosted_grant:'invalid'}),hostedFixture('full',{play_id:'invalid'})]){
    await assert.rejects(f.controller.play(hostedTrack));
    assert.equal(f.calls.length,0);assert.equal(f.audio.plays,0);f.controller.dispose();
  }
});
for(const [key,field,value] of [['badReceipt','mode','full'],['badReceipt','asset_id',ids.site_id],
  ['badMedia','etag','"sha256-'+'c'.repeat(64)+'"'],['badMedia','mime','audio/wav'],['badMedia','byte_size',11999]]){
  test('a hosted preview rejects mismatched '+field+' before playing audio',async()=>{
    const f=hostedFixture('preview');
    f.mode[key]={...f.mode[key],[field]:value};await assert.rejects(f.controller.play(hostedTrack));
    assert.equal(f.audio.src,'');assert.equal(f.audio.plays,0);f.controller.dispose();
  });
}
test('a site throttle waits for explicit retry without local fallback or immediate resends',async()=>{
  let requests=0;
  const f=recoverable({fetch:async()=>{
    requests++;
    return {ok:false,status:429,json:async()=>({ok:false,protocol:music.protocol,retryable:true,details:{retry_after_seconds:30}})};
  }});
  await assert.rejects(f.controller.play(track),/30 seconds/);
  assert.equal(requests,1);assert.equal(f.audio.plays,0);f.controller.dispose();
});

test('pre-seek checkpoint preserves the first 8 seconds, never the jump, across a lost response',async()=>{
  const f=fixture();await f.controller.play(track);await tick();
  f.advance(8000);f.mode.lose='playback.events';f.audio.seek(60);await tick();
  f.advance(4000);f.controller.stop();await tick();
  const events=f.events().map(x=>x.body);
  assert.deepEqual(events[1],events[2]);
  assert.deepEqual(events.map(x=>[x.seq,x.event_type,x.position_ms,x.cumulative_played_ms]),[
    [1,'resume',0,0],[2,'heartbeat',8000,8000],[2,'heartbeat',8000,8000],[3,'seek',60000,8000],
    [4,'resume',60000,8000],[5,'stop',64000,12000]
  ]);
  assert.equal(new Set(events.map(x=>x.session_id)).size,1);f.controller.dispose();
});
test('a seek immediately after a heartbeat emits no redundant progress checkpoint',async()=>{
  const f=fixture();await f.controller.play(track);await tick();f.advance(10000);f.audio.seek(3);await tick();
  assert.deepEqual(f.events().map(x=>x.body.event_type),['resume','heartbeat','seek','resume']);
  f.controller.dispose();
});
for(const status of [401,403,404,406,410]){
  test('readable HTML '+status+' is one definitive denial even without a JSON body',async()=>{
    let requests=0;
    const f=fixture({fetch:async()=>{requests++;return {status,ok:false,json:async()=>{throw new SyntaxError('HTML');}};}});
    await assert.rejects(f.controller.play(track),{retryable:false,status});await tick();
    assert.equal(requests,1);assert.equal(f.audio.plays,0);assert.equal(f.timers.size,0);
    assert.equal(f.controller.state().terminal,true);f.controller.dispose();
  });
}
for(const status of [429,503]){
  test('HTML '+status+' honors a retry deadline across manual plays without replacing the pending grant',async()=>{
    let requests=0;
    const f=fixture({fetch:async()=>{
      requests++;return {status,ok:false,headers:{get:name=>name==='Retry-After'?(status===429?'42':new Date(f.wall+42000).toUTCString()):null},
        json:async()=>{throw new SyntaxError('HTML');}};
    }});
    await assert.rejects(f.controller.play(track),/42 seconds/);
    const play=f.controller.state().play_id;
    f.setWall(f.wall+39000);await assert.rejects(f.controller.play(track),/3 seconds/);assert.equal(requests,1);
    f.setWall(f.wall+3000);await assert.rejects(f.controller.play(track),/42 seconds/);assert.equal(requests,2);
    assert.equal(f.controller.state().play_id,play);f.controller.dispose();
  });
}
test('a new explicit authorization check after expiry may start a fresh verified session',async()=>{
  const f=fixture();await f.controller.play(track);await tick();f.advance(2000);const first=f.controller.state();
  f.mode.revoked=true;await assert.rejects(f.controller.renew());
  f.mode.revoked=false;await assert.rejects(f.controller.recover(2));assert.equal(f.begins().length,1);
  await f.controller.play(track,{position:2,reauthorize:true});await tick();
  assert.notEqual(f.controller.state().session_id,first.session_id);assert.equal(f.audio.currentTime,2);
  assert.equal(f.audio.paused,false);assert.equal(f.begins().length,2);f.controller.dispose();
});
function streamingWrapper(){
  const vm=require('node:vm'),fs=require('node:fs');
  const audio=new Media(),messages=[];
  let f;
  const window={SFVP3Music:{...music,create:options=>{
    f=fixture({...options,resolveSource:async()=>({ok:true,source:{...ids,kind:'vp3',provider_api:'https://vp3.example.test/api/music-provider-v1.php'}})});
    return f.controller;
  }}};
  for(const name of ['player-playback-lifecycle','streaming-player'])
    vm.runInNewContext(fs.readFileSync(require.resolve('../assets/js/'+name+'.js'),'utf8'),{window,navigator:{},URL,URLSearchParams,AbortController});
  const player=window.StonefellowStreamingPlayer.create({audio,catalog:[track,{...track,id:'track-2'}],preview:()=>false,
    tick:()=>{},update:()=>{},notify:message=>messages.push(message),signIn:()=>{}});
  player.start(0);
  return {f,player,messages};
}
for(const action of ['resume','pause','next','scheduled']){
  test('the streaming queue preserves user intent through network recovery · '+action,async()=>{
    const {f,player,messages}=streamingWrapper();await tick();
    f.advance(5000);const id=f.controller.state().session_id;
    let release;f.mode.hold={action:'playback.renew',promise:new Promise(resolve=>release=resolve)};
    if(action==='scheduled'){[...f.timers.values()].find(t=>t.ms===285000).fn();await tick();}
    f.audio.paused=true;f.audio.currentTime=0;f.audio.error={code:2};f.audio.emit('error');await tick();
    if(action==='pause')player.pause();
    if(action==='next')player.start(1);
    release();await tick();
    assert.equal(f.calls.filter(x=>x.body.action==='playback.renew').length,1);
    assert.equal(f.audio.paused,action==='pause');assert.deepEqual(messages,[]);
    if(action==='next'){
      assert.equal(f.controller.state().track_id,'track-2');
      assert.notEqual(f.controller.state().session_id,id);assert.equal(f.audio.currentTime,0);
    }else{
      assert.equal(f.controller.state().session_id,id);assert.equal(f.begins().length,1);
      if(action!=='pause')assert.equal(f.audio.currentTime,5);
    }
    f.controller.dispose();
  });
}

test('decoded progress after a stall resumes without crediting the outage or changing source', async()=>{
  const f=fixture(); await f.controller.play(track); await tick();
  f.advance(3000);f.audio.emit('waiting');f.advance(5500,0);
  assert.equal(f.controller.state().state,'buffering');
  f.advance(1000,45);assert.equal(f.controller.state().state,'buffering');
  f.advance(1000,1);await tick();
  const s=f.controller.state();
  assert.equal(s.state,'playing');assert.equal(s.stall_resumes,1);assert.equal(s.reported_played_ms,3000);
  assert.equal(f.begins().length,1);assert.equal(f.audio.plays,1);
  assert.equal(s.first_play_ms,0);assert.equal(s.source_ms,0);assert.equal(s.begin_ms,0);
  f.controller.dispose();
});
test('unresponsive grant resolver times out without begin or background playback', async()=>{
  let signal;
  const f=fixture({resolveSource:(_,s)=>{signal=s;return new Promise(()=>{});}});
  const intent=f.controller.play(track);await tick();
  [...f.timers.values()].find(t=>t.ms===15000).fn();
  await assert.rejects(intent,{code:'audio_source_timeout',retryable:true});
  assert.equal(signal.aborted,true);assert.equal(f.begins().length,0);assert.equal(f.audio.plays,0);
  f.controller.dispose();
});

test('hosted quality measures forward progress only and never sends personal or provider identifiers',async t=>{
  global.document=Object.assign(new EventTarget(),{baseURI:'https://artist.example.test/'});
  global.location={origin:'https://artist.example.test'};
  t.after(()=>{delete global.document;delete global.location;});
  const f=hostedFixture('full',{},true);
  const reports=()=>f.calls.filter(c=>c.body.receipt);
  await f.controller.play(hostedTrack);await tick();
  f.audio.seek(18);f.advance(400,0);await tick();
  assert.equal(f.controller.state().first_progress_ms,null);
  assert.equal(reports().length,0,'playing and seeking alone are not proof of progress');
  f.advance(250);f.advance(250);
  f.audio.emit('waiting');f.audio.emit('stalled');f.audio.emit('playing');f.audio.emit('waiting');
  await tick();
  assert.equal(f.controller.state().first_progress_ms,650);
  assert.deepEqual(reports().map(c=>c.body),[
    {receipt:'c'.repeat(32),event:'progress',ms:650},{receipt:'c'.repeat(32),event:'stall',ms:0}
  ]);
  for(const row of reports()){
    assert.equal(row.url,'https://artist.example.test/api/vp3-stream-observation.php');
    assert.equal(row.init.mode,'same-origin');assert.equal(row.init.redirect,'error');
    assert.equal(row.init.credentials,'omit');assert.equal(row.init.referrerPolicy,'no-referrer');
    assert.deepEqual(Object.keys(row.init.headers),['Content-Type']);
  }
  assert.equal(JSON.stringify(f.controller.state()).includes('c'.repeat(32)),false);
  assert.equal(f.audio.paused,false,'a report outage never controls audio');
  f.controller.dispose();
});

test('hosted start failure is recorded once and cancellation or autoplay denial never reports failure',async t=>{
  global.document=Object.assign(new EventTarget(),{baseURI:'https://artist.example.test/'});
  global.location={origin:'https://artist.example.test'};
  t.after(()=>{delete global.document;delete global.location;});
  const f=hostedFixture('full',{},true);
  f.mode.revoked=true;
  await assert.rejects(f.controller.play(hostedTrack));await tick();
  assert.deepEqual(f.calls.filter(c=>c.body.receipt).map(c=>c.body.event),['failed']);
  f.controller.dispose();
  const g=hostedFixture('full',{},true);
  g.audio.blocked=true;
  await assert.rejects(g.controller.play(hostedTrack),{name:'NotAllowedError'});await tick();
  assert.equal(g.calls.filter(c=>c.body.receipt).length,0);g.controller.dispose();
  const h=hostedFixture('full',{},true);
  h.mode.hold={action:'playback.begin',promise:new Promise(()=>{}),honorAbort:true};
  const attempt=h.controller.play(hostedTrack);await tick();h.controller.pause();
  await assert.rejects(attempt,{name:'AbortError'});
  assert.equal(h.calls.filter(c=>c.body.receipt).length,0);h.controller.dispose();
});

test('cancel during a provider retry delay removes the timer immediately and never resends',async()=>{
  const f=fixture({retryDelayMs:3000});f.mode.opaque='playback.begin';
  const attempt=f.controller.play(track);await tick();
  assert.ok([...f.timers.values()].some(v=>v.ms===3000));
  f.controller.pause();await assert.rejects(attempt,{name:'AbortError'});
  assert.equal(f.timers.size,0);assert.equal(f.begins().length,1);assert.equal(f.audio.plays,0);f.controller.dispose();
});

test('the begin retry budget limits slow automatic retransmission and manual retry reuses the receipt',async()=>{
  const f=fixture();f.mode.lose='playback.begin';f.mode.loseAdvance=14900;
  await assert.rejects(f.controller.play(track),{retryable:true});await tick();
  assert.equal(f.begins().length,1);assert.equal(f.audio.plays,0);
  await f.controller.play(track);await tick();
  assert.deepEqual(f.begins()[1].body,f.begins()[0].body);assert.equal(f.sessions.size,1);f.controller.dispose();
});
