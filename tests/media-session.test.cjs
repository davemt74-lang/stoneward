const test=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const source=fs.readFileSync('assets/js/player-playback-lifecycle.js','utf8');

function fixture(session){
  const window={MediaMetadata:class {constructor(fields){Object.assign(this,fields)}}};
  vm.runInNewContext(source,{window,MediaMetadata:window.MediaMetadata,navigator:{mediaSession:session},URL,
    document:{baseURI:'https://artist.example/music/'}});
  const audio=Object.assign(new EventTarget(),{paused:false,duration:180,currentTime:14,playbackRate:1,readyState:4});
  const state={track:{id:'a',title:'First',release:'Album',artwork:'cover.jpg',metadata:{performing_artist:'The Band'}},actions:{}};
  const sync=window.StonefellowPlaybackLifecycle.bindMediaSession({audio,getTrack:()=>state.track,getActions:()=>state.actions});
  return {audio,state,sync};
}

test('registers supported controls independently and drops stale callbacks after track changes or close',()=>{
  const handlers={};
  const session={setActionHandler(name,handler){
    if(name==='seekto')throw Error('Unsupported action');
    handlers[name]=handler;
  }};
  const {state,sync}=fixture(session);
  let calls=0;
  state.actions={nexttrack:()=>calls++,seekto:()=>{}};
  sync();
  assert.equal(session.metadata.artist,'The Band');
  assert.equal(session.metadata.artwork[0].src,'https://artist.example/music/cover.jpg');
  const old=handlers.nexttrack;
  old();assert.equal(calls,1);
  state.actions={};
  old();assert.equal(calls,1);
  state.track={id:'b',title:'Second'};state.actions={nexttrack:()=>calls++};
  sync();old();assert.equal(calls,1);
  assert.equal(session.metadata.artwork,undefined);
  handlers.nexttrack();assert.equal(calls,2);
  state.track=null;sync();
  assert.equal(session.metadata,null);
  assert.equal(session.playbackState,'none');
  assert.ok(Object.values(handlers).every(handler=>handler===null));
});

test('publishes the native clock, clamps out-of-range position and clears an unloaded timeline',()=>{
  let position;
  const session={setActionHandler(){},setPositionState(value){position=value}};
  const {audio,sync}=fixture(session);
  sync();
  assert.equal(position.position,14);
  audio.currentTime=200;audio.playbackRate=1.5;audio.dispatchEvent(new Event('ratechange'));
  assert.equal(position.position,180);assert.equal(position.playbackRate,1.5);
  audio.paused=true;audio.dispatchEvent(new Event('pause'));assert.equal(session.playbackState,'paused');
  audio.duration=NaN;audio.dispatchEvent(new Event('emptied'));assert.equal(position,undefined);
});

test('the existing player can run without browser system controls',()=>{
  const {sync}=fixture(undefined);
  assert.doesNotThrow(sync);
});

test('classic footer and lock screen use the active published release and follow cover changes',()=>{
  const app=fs.readFileSync('assets/js/app.js','utf8');
  const track={id:'track',release:'Previous title',artwork:'song.jpg',title:'Demo'};
  const st={track,playlistPlayback:{}};
  const releases=[
    {id:'hidden',state:'draft',title:'Hidden',artwork:{cover:'private.jpg'},track_ids:['track']},
    {id:'original',title:'Album',track_ids:['track'],artwork:{cover:'front.jpg'}},
    {id:'another',title:'Collection',track_ids:['track'],artwork:{cover:'other.jpg'}}
  ];
  const ctx={st,releases};
  vm.runInNewContext(app.slice(app.indexOf('  function releaseForTrack('),app.indexOf('  function relatedTracksFor(')),ctx);
  const session={setActionHandler(){}};
  const window={MediaMetadata:class {constructor(fields){Object.assign(this,fields)}}};
  vm.runInNewContext(source,{window,MediaMetadata:window.MediaMetadata,navigator:{mediaSession:session},URL,
    document:{baseURI:'https://artist.example/'}});
  const sync=window.StonefellowPlaybackLifecycle.bindMediaSession({audio:new EventTarget(),getTrack:()=>track,
    getPresentation:ctx.playerPresentation,getActions:()=>({})});
  sync();
  assert.equal(ctx.trackArtwork(track),'front.jpg');
  assert.equal(session.metadata.artwork[0].src,'https://artist.example/front.jpg');
  st.playlistPlayback.playlistId='release:another';sync();
  assert.equal(session.metadata.album,'Collection');
  assert.equal(session.metadata.artwork[0].src,'https://artist.example/other.jpg');
  releases[2].artwork.cover='replaced.jpg';sync();
  assert.equal(session.metadata.artwork[0].src,'https://artist.example/replaced.jpg');
  releases[2].artwork.cover='';sync();
  assert.equal(ctx.trackArtwork(track),'song.jpg');
  assert.equal(session.metadata.artwork[0].src,'https://artist.example/song.jpg');
  assert.equal(track.artwork,'song.jpg');
});
