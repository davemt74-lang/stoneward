<?php
declare(strict_types=1);
// Included from vp3-music-roundtrip.php, with two ephemeral sites.
if(PHP_SAPI!=='cli'||!isset($post,$track))exit;
$inventory=$post('sync_inventory');
$first=array_column($inventory['items'],null,'id')['roundtrip'];
verify($inventory['mode']==='manual'&&$first['linked']&&$first['ready']&&$first['selected'],'Prepared links, selection and initial manual policy');
verify(!str_contains(json_encode($inventory),'sha256')&&!str_contains(json_encode($inventory),$fx['credential']),'Redacted inventory');
$audio=SF_ROOT.'/'.$track['audio'];$body=file_get_contents($audio);
file_put_contents($audio,substr($body,0,-1)."\1");
verify(!sf_vp3_music_source_for_track($track),'Replaced bytes at the same path require review');
file_put_contents($audio,$body);copy($audio,SF_ROOT.'/assets/audio/moved.wav');
verify(sf_vp3_music_source_for_track(['audio'=>'assets/audio/moved.wav']+$track)['recording_id']===$id,'Moved file verified by digest');
$secondTrack=['id'=>'new-public','title'=>'New release','audio'=>'assets/audio/two.wav',
    'metadata'=>['performing_artist'=>'Example']]+$track;
file_put_contents(SF_ROOT.'/'.$secondTrack['audio'],substr($body,0,-1)."\2");
$save=static function($songs){sf_write_json(SF_ROOT.'/data/catalog.json',$songs);sf_catalog(true);};
$save([$track,$secondTrack]);
$refresh=static fn()=>array_column($post('sync_inventory')['items'],null,'id')['new-public'];
verify(str_contains($refresh()['status'],'rights'),'No automatic publication without verified ownership');
$db->exec("INSERT INTO rights_works (id,track_id,title,created_at,updated_at) VALUES (1,'new-public','New release','2026','2026')");
$db->exec("INSERT INTO rights_parties (id,name,created_at,updated_at) VALUES (1,'Name','2026','2026')");
foreach(['composition','master'] as $type)$db->exec("INSERT INTO rights_splits (work_id,party_id,split_type,percent_bp,created_at,updated_at) VALUES (1,1,'$type',10000,'2026','2026')");
verify($refresh()['eligible'],'Cleared local recording');
sf_write_json(SF_ROOT.'/data/releases.json',[['id'=>'placed','title'=>'Placement','state'=>'published','track_ids'=>['new-public']]]);
$license=sf_rights_save_license(['entity_type'=>'release','entity_id'=>'placed','status'=>'restricted'],1);
verify(!$refresh()['eligible'],'Membership-only album restriction');
$manual=array_column($post('publish_catalog')['tracks'],null,'track_id')['new-public'];
verify(!empty($manual['mapping_block']),'Manual review shows the same release license conflict');
try{$post('publish',['track_id'=>'new-public','confirmed'=>true,'revision'=>$manual['revision']]);throw new RuntimeException('Restricted song uploaded');}
catch(SfVp3MusicException $e){verify($e->publicCode==='mapping_review_required','Manual permission never overrides a blocked license');}
sf_rights_delete_license((int)$license['id']);
sf_write_json(SF_ROOT.'/data/releases.json',[]);
$save([$track,['release_date'=>'2999-01-01']+$secondTrack]);
verify(!$refresh()['eligible'],'Future release remains embargoed');
$save([$track,$secondTrack]);
$version=$post('sync_inventory')['version'];
$preview=$post('sync_preview',['mode'=>'all','version'=>$version,'excluded'=>[]]);
verify($preview['mode']==='manual'&&isset($preview['review']),'Preview cannot enable publication');
try{$post('sync_configure',['mode'=>'all','version'=>$version,'confirmed'=>true,'review'=>$preview['review']]);throw new RuntimeException('Accepted stale version');}
catch(SfVp3MusicException $e){verify($e->publicCode==='inventory_changed','Reject late policy changes');}
$policy=$post('sync_configure',['mode'=>'all','version'=>$preview['version'],'confirmed'=>true,'review'=>$preview['review']]);
verify($policy['pending']===1,'One pending intent');
$db->exec("UPDATE users SET status='inactive' WHERE id=1");
try{$post('sync_run',['version'=>$policy['version']]);throw new RuntimeException('Inactive admin started worker');}
catch(SfVp3MusicException $e){verify($e->publicCode==='forbidden','Inactive admin cannot continue publishing');}
$db->exec("UPDATE users SET status='active' WHERE id=1");
$delivered=0;
$interrupted=['transport'=>static function($url,$method,$body,$bearer,$upload)use($ctx,&$delivered){
    $result=$ctx['transport']($url,$method,$body,$bearer,$upload);
    if($body['action']==='publish.create'){$delivered++;throw new RuntimeException('Simulated timeout after commit');}
    return $result;
}]+$ctx;
$uncertain=sf_vp3_music_action(['action'=>'sync_run','version'=>$policy['version'],'expected_revision'=>sf_vp3_music_read_state()['revision']],1,$interrupted);
verify($uncertain['outcome']==='retry'&&$delivered===1,'Lost acknowledgment retained for verification');
$recovered=$post('sync_run',['version'=>$uncertain['version']]);
verify($recovered['outcome']==='idle'&&$recovered['pending']===0&&$post('dashboard')['stats']['published']===2,'Recovered provider receipt without a duplicate');
$candidates=[$track,$secondTrack];
for($n=2;$n<=6;$n++){
    $sid='bounded-'.$n;
    $db->exec("INSERT INTO rights_works (id,track_id,title,created_at,updated_at) VALUES ($n,'$sid','Song $n','2026','2026')");
    foreach(['composition','master'] as $type)$db->exec("INSERT INTO rights_splits (work_id,party_id,split_type,percent_bp,created_at,updated_at) VALUES ($n,1,'$type',10000,'2026','2026')");
    $local='assets/audio/'.$sid.'.wav';
    file_put_contents(SF_ROOT.'/'.$local,substr($body,0,-1).chr($n+3));
    $candidates[]=['id'=>$sid,'title'=>'Song '.$n,'audio'=>$local]+$secondTrack;
}
$save($candidates);
$burst=$post('sync_run',['version'=>$recovered['version']]);
verify($burst['processed']===4&&$burst['pending']===1,'One bounded pass publishes four distinct reviewed songs');
$end=$post('sync_run',['version'=>$burst['version']]);
verify($end['processed']===1&&$end['pending']===0,'Next pass resumes exactly once');
$stop=$post('sync_configure',['version'=>$end['version'],'mode'=>'manual']);
verify($stop['mode']==='manual','Disable sync');
$catalog=[$track];
for($k=0;$k<250;$k++)$catalog[]=['id'=>'song-'.$k]+$secondTrack;
$save($catalog);
verify(count($post('publish_catalog')['tracks'])===251,'Every candidate and receipt batch beyond 250 songs');
verify(count($post('sync_inventory')['items'])>=251,'Catalog includes all local and provider-only entries');
$back=sf_vp3_music_read_state();
$fault=['transport'=>static function(){sf_vp3_music_fail('provider_unreachable','Fixture offline.',503,true);}]+$ctx;
$fallback=sf_vp3_music_action(['action'=>'sync_inventory','expected_revision'=>$back['revision']],1,$fault);
verify(!empty($fallback['stale'])&&count($fallback['items'])>=251,'Outage retains last complete snapshot with stale marker');
$save([$track]);
