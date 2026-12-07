// Exercise Media Health's actual administrator publication endpoint and public resolver.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import {execFileSync} from 'node:child_process';
import {musicIntegrationFixture} from './vp3-music-fixture.mjs';
import {httpClient} from './vp3-music-integration.mjs';

const fixture=await musicIntegrationFixture();
try{
  const client=httpClient(fixture);await client.login();
  const route='/admin/api/media-health.php',trackId=fixture.native.id;
  const dir=path.join(fixture.root,'storage/media');fs.mkdirSync(dir,{recursive:true});
  function asset(name,seconds,hz){
    execFileSync('ffmpeg',['-v','error','-f','lavfi','-i','sine=sample_rate=16000:frequency='+hz,'-t',String(seconds),'-ac','1',path.join(dir,name)]);
    return JSON.parse(fixture.run('echo json_encode(sf_media_register_existing_file("storage/media/".$argv[2],$argv[2],1));',name));
  }
  const full=asset('listening.wav',65,330),master=asset('master.wav',65,440),preview=asset('preview.wav',15,550);
  fixture.run('sf_media_attach((int)$argv[2],"track",$argv[3],"master_audio",["public_visible"=>false]);',String(master.id),trackId);
  const file=path.join(fixture.root,'data/catalog.json');
  const current=()=>JSON.parse(fs.readFileSync(file))[0];
  fs.writeFileSync(file,JSON.stringify([{...current(),private_master_audio:'api/media.php?id='+master.uuid,media_private_master_asset:master.id}]));
  const publish=(a,kind,expectedKind)=>client.request(route,{action:'publish_listening_copy',track_id:trackId,asset_id:a.id,
    expected_audio:current().audio,expected_kind:expectedKind,confirmed:true,kind});
  assert.equal((await publish(master,'full','local')).status,422);
  assert.equal((await publish(preview,'full','local')).status,422);
  let result=await publish(full,'full','local');assert.equal(result.status,200,JSON.stringify(result.data));
  assert.equal(current().public_stream_kind,'full');assert.ok(Math.abs(current().public_stream_seconds-65)<1);
  assert.equal(current().private_master_audio,'api/media.php?id='+master.uuid);
  const health=await client.request(route);const row=health.data.tracks.find(t=>t.id===trackId);
  assert.equal(row.kind,'full');assert.equal(row.status,'ready');assert.ok(Math.abs(row.master_seconds-row.asset_seconds)<1);
  assert.equal((await publish(preview,'preview','local')).status,422,'stale format rejected');
  result=await publish(preview,'preview','full');assert.equal(result.status,200,JSON.stringify(result.data));
  assert.equal(current().public_stream_kind,'preview');assert.equal(current().private_master_audio,'api/media.php?id='+master.uuid);
  console.log('Full stream and preview publication passed: measured durations, master isolation, short-copy rejection and stale update.');
} finally{await fixture.close();}
