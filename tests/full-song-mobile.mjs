// Real imports, HTTP byte delivery, native decoding and production player handlers.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import {execFileSync} from 'node:child_process';
import {musicIntegrationFixture,artistOrigin,providerOrigin,createRegistration,verifyActualProof} from './vp3-music-fixture.mjs';
import {httpClient,importInput} from './vp3-music-integration.mjs';
import {playerHost} from './vp3-music-browser.mjs';

const engine=process.env.SF_AUDIO_BROWSER||'chromium';
const playwright=await import(process.env.SF_PLAYWRIGHT_MODULE||'playwright');
const fixture=await musicIntegrationFixture();
let browser,page;
try {
  const nativeSeconds=150,providerSeconds=320;
  const song=fixture.provider.identities.find(r=>Number(r.catalog_track_id)===10);
  function generate(file,seconds){
    execFileSync('ffmpeg',['-y','-v','error','-f','lavfi','-i','sine=frequency=330:sample_rate=16000','-t',String(seconds),'-ac','1',file]);
  }
  const local=path.join(fixture.root,fixture.native.audio);
  generate(local,nativeSeconds);
  fixture.native.duration=nativeSeconds;
  const catalogFile=path.join(fixture.root,'data/catalog.json');
  fs.writeFileSync(catalogFile,JSON.stringify([fixture.native]));
  const remote=path.join(fixture.provider.root,'uploads/artist-music/1/legacy.wav');
  generate(remote,providerSeconds);
  const bytes=fs.readFileSync(remote);
  fixture.provider.execute('UPDATE music_assets_v1 SET sha256=?,byte_size=? WHERE asset_id=?',[crypto.createHash('sha256').update(bytes).digest('hex'),bytes.length,song.asset_id]);
  fixture.provider.execute('UPDATE artist_catalog_tracks_v181 SET duration_seconds=? WHERE id=10',[providerSeconds]);
  const client=httpClient(fixture);await client.login();
  const management='/admin/api/vp3-music.php';
  const grant=createRegistration(fixture);
  assert.equal((await client.request(management,{action:'connect',request_id:crypto.randomUUID(),expected_revision:0,provider_url:providerOrigin,
    credential:grant.credential,verification:grant.site.verification.response})).status,200);
  await verifyActualProof(fixture,grant);
  const list=await client.request(management,{action:'catalog'});
  assert.equal((await client.request(management,importInput(list.data,[song.recording_id]))).status,200);
  const imported=JSON.parse(fs.readFileSync(catalogFile)).find(t=>t.audio_source?.kind==='vp3');
  const health=await client.request('/admin/api/media-health.php');assert.equal(health.status,200,JSON.stringify(health.data));
  const row=health.data.tracks.find(t=>t.id===imported.id);
  assert.equal(row.status,'vp3_ready');assert.equal(row.can_relink,false);
  const asset=JSON.parse(fixture.run('echo json_encode(sf_media_register_local_copy(SF_ROOT."/".$argv[2],"full-song.mp3",1));',fixture.native.audio));
  const published=await client.request('/admin/api/media-health.php',{action:'publish_listening_copy',kind:'full',track_id:fixture.native.id,
    asset_id:asset.id,expected_kind:'local',expected_audio:fixture.native.audio,confirmed:true});
  assert.equal(published.status,200,JSON.stringify(published.data));
  fixture.native=JSON.parse(fs.readFileSync(catalogFile)).find(t=>t.id==='local-song');
  playerHost(fixture,imported);
  const launch={headless:true,proxy:fixture.browserProxy};
  if(engine==='chromium')Object.assign(launch,{args:['--no-sandbox'],executablePath:process.env.CHROMIUM_BIN||undefined});
  browser=await playwright[engine].launch(launch);
  const context=await browser.newContext({viewport:{width:390,height:844},hasTouch:true,isMobile:true,ignoreHTTPSErrors:true});
  // Capture the handlers actually registered with the engine. Playwright
  // cannot press hardware keys or operate the physical phone's lock screen.
  await context.addInitScript(()=>{
    const session=navigator.mediaSession;
    window.systemActions={};
    if(!session)return;
    const register=session.setActionHandler.bind(session);
    session.setActionHandler=(name,handler)=>{
      register(name,handler);
      window.systemActions[name]=handler;
    };
  });
  page=await context.newPage();const errors=[];
  page.on('pageerror',error=>errors.push(error.message));
  await page.goto(artistOrigin+'/music.php');await page.evaluate(()=>window.fixtureReady);
  const probe=await page.evaluate(async track=>{
    const stages=[],controller=SFVP3Music.create({audio:new Audio(),resolveSource:async t=>(await fetch('/api/vp3-music-source.php?track_id='+t.id)).json()});
    try{return {...await controller.inspect(track,s=>stages.push(s)),stages}}finally{controller.dispose()}
  },row);
  assert.ok(Math.abs(probe.duration-providerSeconds)<1);
  assert.equal(probe.bytes,bytes.length);assert.deepEqual(probe.stages,['Resolve published source','Open VP3 session','Read first byte range','Read audio duration','Renew same asset','Read final byte range']);
  assert.equal(fixture.traffic.filter(r=>r.action==='playback.events').length,0);
  const sessions=()=>fixture.provider.readDb('SELECT accepted_played_ms,state,natural_ended FROM music_provider_sessions_v1');
  assert.equal(sessions()[0].accepted_played_ms,0);
  // Default speed four validates every decoded second. The realtime run also
  // crosses the provider's actual five-minute ticket boundary during playback.
  const rate=process.env.SF_REALTIME_RENEW==='1'?1:4;
  for(const [index,track] of [fixture.native,fixture.native,imported,imported].entries()){
    await page.evaluate(({id,rate})=>{audio.defaultPlaybackRate=rate;audio.playbackRate=rate;document.querySelector('#main').onclick=()=>executePlayerAgentAction({type:'play_track',track_id:id})},
      {id:track.id,rate:index===2?rate:4});
    await page.tap('#main');
    if(index===0||index===2){
      await page.waitForFunction(()=>audio.currentTime>12&&!audio.paused);
      const paused=await page.evaluate(()=>{
        const identity=navigator.mediaSession.metadata;
        if(identity.title!==st.track.title||identity.album!==(st.track.release||'')||
            identity.artist!==(st.track.metadata?.performing_artist||st.track.artist||'Stonefellow'))
          throw new Error('System player metadata did not match the requested song');
        if(st.track.artwork&&identity.artwork[0]?.src!==new URL(st.track.artwork,document.baseURI).href)
          throw new Error('System player artwork did not match the requested song');
        if(systemActions.nexttrack||systemActions.previoustrack)throw new Error('Single request offered a skip');
        systemActions.pause();
        return audio.currentTime;
      });
      assert.equal(await page.evaluate(()=>audio.paused&&navigator.mediaSession.playbackState==='paused'),true);
      await page.evaluate(()=>{void systemActions.play()});
      await page.waitForFunction(at=>!audio.paused&&audio.currentTime>at&&navigator.mediaSession.playbackState==='playing',paused);
    }
    await page.waitForFunction(count=>audio.ended&&completions.length===count,index+1,{timeout:350000});
  }
  if(rate===1)assert.ok(fixture.traffic.filter(r=>r.action==='playback.renew').length>=2,'Diagnostic and automatic playing renewals');
  await page.evaluate(()=>{audio.defaultPlaybackRate=4;audio.playbackRate=4;document.querySelector('#main').onclick=()=>playPlaylist({id:7,name:'Mixed playlist',tracks:fixtureTracks})});
  for(const count of [6,8]){
    await page.tap('#main');
    await page.waitForFunction(n=>audio.ended&&completions.length===n,count,{timeout:170000});
  }
  const ends=await page.evaluate(()=>completions);
  assert.deepEqual(ends.map(r=>r.id),[fixture.native.id,fixture.native.id,imported.id,imported.id,imported.id,fixture.native.id,imported.id,fixture.native.id]);
  for(const e of ends){
    const expected=e.id===imported.id?providerSeconds:nativeSeconds;
    assert.ok(Math.abs(e.at-expected)<1&&Math.abs(e.total-expected)<1&&e.largestGap<8,JSON.stringify(e));
  }
  assert.equal(sessions().filter(r=>Number(r.natural_ended)===1).length,4);
  // Inject only the suspect native event. Delivery, decoding and resumption
  // still run against the real local/VP3 routes and retain their real clocks.
  for(const track of [imported,fixture.native]){
    await page.evaluate(id=>{
      audio.defaultPlaybackRate=1;audio.playbackRate=1;
      document.querySelector('#main').onclick=()=>executePlayerAgentAction({type:'play_track',track_id:id});
    },track.id);
    await page.tap('#main');
    await page.waitForFunction(id=>st.track?.id===id&&!audio.paused&&audio.currentTime>.2,track.id);
    await page.evaluate(()=>{audio.currentTime=18});
    await page.waitForFunction(()=>!audio.seeking&&audio.currentTime>=18);
    const before=await page.evaluate(()=>{
      rememberPlaybackPosition();const saved={at:audio.currentTime,session:vp3Main?.state()?.session_id};
      Object.defineProperty(audio,'ended',{configurable:true,value:true});
      try{audio.dispatchEvent(new Event('ended'))}finally{delete audio.ended}
      return saved;
    });
    await page.waitForFunction(at=>!pendingNetworkRecovery&&!vp3Main?.isRenewing()&&!audio.paused&&audio.currentTime>at+.3,before.at,{timeout:25000});
    if(track===imported)assert.equal(await page.evaluate(()=>vp3Main.state().session_id),before.session);
    assert.equal(sessions().filter(r=>Number(r.natural_ended)===1).length,4);
  }
  await page.tap('#footer');
  const pausedAt=await page.evaluate(()=>audio.currentTime);
  await page.tap('#footer');
  await page.waitForFunction(at=>!audio.paused&&audio.currentTime>at,pausedAt);
  await page.tap('#main');await page.waitForFunction(()=>!audio.paused&&audio.currentTime<2);
  // Exercise the actual copy action, including the manual-copy fallback.
  await page.evaluate(()=>{Object.defineProperty(navigator,'clipboard',{configurable:true,value:{writeText:async value=>{window.copied=value}}});});
  await page.click('#copyPlaybackReport');
  const report=await page.evaluate(()=>window.copied);
  assert.doesNotMatch(report,/mpd1\.|mps1_|vmp1_|https?:\/\//);
  assert.equal(JSON.parse(report).track_id,fixture.native.id);
  await page.evaluate(()=>{
    const [vp3,local]=fixtureTracks;
    document.querySelector('#main').onclick=()=>playPlaylist({id:11,name:'Phone controls',tracks:[vp3,local,vp3]});
  });
  await page.tap('#main');
  await page.waitForFunction(()=>!audio.paused&&st.playlistPlayback.index===0&&!!systemActions.nexttrack&&audio.currentTime>.2);
  await page.evaluate(()=>{void systemActions.nexttrack()});
  await page.waitForFunction(()=>!audio.paused&&st.playlistPlayback.index===1&&navigator.mediaSession.metadata.title===fixtureTracks[1].title);
  await page.evaluate(()=>{void systemActions.previoustrack()});
  await page.waitForFunction(()=>!audio.paused&&st.playlistPlayback.index===0&&navigator.mediaSession.metadata.title===fixtureTracks[0].title);
  await page.evaluate(()=>{void systemActions.nexttrack()});
  await page.waitForFunction(()=>st.playlistPlayback.index===1&&!audio.paused&&audio.currentTime>.2);
  const beforeEnd=await page.evaluate(()=>{
    const count=completions.length;
    systemActions.seekto({seekTime:audio.duration-2});
    return count;
  });
  await page.waitForFunction(()=>st.playlistPlayback.index===2&&!audio.paused&&audio.currentTime>.2);
  assert.equal(await page.evaluate(()=>completions.length),beforeEnd+1);
  assert.equal(await page.evaluate(()=>!systemActions.nexttrack&&!!systemActions.previoustrack&&
    navigator.mediaSession.metadata.title===fixtureTracks[0].title),true);
  assert.deepEqual(errors,[]);
  console.log(engine+' 390px touch: Agent local and VP3, mixed playlist VP3 and local, decoded to EOF '+ends.map(e=>Math.round(e.at)).join(', ')+' seconds. Test stream and copied report verified.');
} catch(error){
  if(page)console.error('Player at failure:',await page.evaluate(()=>typeof playbackReport==='function'?playbackReport():null).catch(()=>null));
  throw error;
} finally {await browser?.close();await fixture.close();}
