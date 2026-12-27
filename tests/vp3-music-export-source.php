<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
// Isolate media, catalog and links from the installation. The fixtures contain silence only.
define('SF_ROOT',sys_get_temp_dir().'/sf-vp3-export-'.bin2hex(random_bytes(8)));
foreach(['data','config','assets/audio','storage/media','uploads'] as $dir)mkdir(SF_ROOT.'/'.$dir,0700,true);
register_shutdown_function(static function(){
    $all=new RecursiveIteratorIterator(new RecursiveDirectoryIterator(SF_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($all as $f)if($f->isLink()||!$f->isDir())unlink($f->getPathname());else rmdir($f->getPathname());
    rmdir(SF_ROOT);
});
file_put_contents(SF_ROOT.'/config/database.php',"<?php return ['driver'=>'sqlite','path'=>':memory:'];");
require_once dirname(__DIR__).'/api/bootstrap.php';
require_once dirname(__DIR__).'/api/vp3-music-export-source.php';

function check(bool $ok,string $test): void {
    if(!$ok)throw new RuntimeException('FAIL '.$test);
    echo 'PASS '.$test.PHP_EOL;
}
function wav(int $seconds,int $rate=8000): string {
    $size=$rate*2*$seconds;
    return 'RIFF'.pack('V',36+$size).'WAVEfmt '.pack('VvvVVvv',16,1,1,$rate,2*$rate,2,16).'data'.pack('V',$size).str_repeat("\0",$size);
}
function managed(string $name,int $seconds,int $rate): array {
    $file='storage/media/'.$name.'.wav';
    file_put_contents(SF_ROOT.'/'.$file,wav($seconds,$rate));
    return sf_media_register_existing_file($file,$name.'.wav');
}
function blocked(string $id,string $code='song_unavailable'): bool {
    try{sf_vp3_music_export_source($id);return false;}
    catch(SfVp3MusicException $e){return $e->publicCode===$code&&!str_contains($e->getMessage(),SF_ROOT);}
}
sf_db()->exec("CREATE TABLE users(id INTEGER PRIMARY KEY)");
$public=managed('listening',4,11025);$private=managed('original',4,22050);
sf_media_attach((int)$public['id'],'track','local','primary_audio',['public_visible'=>true]);
sf_media_attach((int)$private['id'],'track','local','master_audio');
$base=['title'=>'Known track','duration'=>4,'state'=>'published','public_visible'=>true,'audio'=>'assets/audio/local%20recording.wav'];
$local=['id'=>'local','audio'=>sf_media_managed_url($public),'media_primary_asset'=>(int)$public['id'],
    'private_master_audio'=>sf_media_managed_url($private),'media_private_master_asset'=>(int)$private['id'],
    'audio_publishing_mode'=>'preview_master_split','release_id'=>'first',
    'metadata'=>['performing_artist'=>'Test artist','words_by'=>'Writer','explicit'=>false,'genre'=>'Jazz, Acoustic',
        'isrc'=>'US-ABC-25-00012','artist_legal'=>'PRIVATE-DATA','payee_id'=>'PRIVATE-DATA','ipi_cae'=>'PRIVATE-DATA',
        'source'=>['notes'=>'PRIVATE-DATA']],'lyrics'=>'PRIVATE-DATA']+$base;
$releases=[['id'=>'first','title'=>'First','track_ids'=>['local'],'state'=>'published'],
    ['id'=>'future','title'=>'Unreleased','state'=>'scheduled'],['id'=>'draft','title'=>'Unlisted','public_visible'=>false]];
sf_write_json(SF_ROOT.'/data/releases.json',$releases);
$path=SF_ROOT.'/assets/audio/local recording.wav';
file_put_contents($path,wav(4));
file_put_contents(SF_ROOT.'/uploads/silent.mp3',str_repeat("\xff\xfb\x90\0".str_repeat("\0",413),153));
file_put_contents(SF_ROOT.'/uploads/original.wav',wav(4));
file_put_contents(SF_ROOT.'/uploads/broken.wav',substr(wav(6),0,1000));
$fh=fopen(SF_ROOT.'/uploads/large.wav','wb');fwrite($fh,wav(1));ftruncate($fh,SF_SONG_AUDIO_SOURCE_MAX+1);fclose($fh);
symlink($path,SF_ROOT.'/uploads/symlink.wav');
$ok=[$local,['id'=>'legacy']+$base,['id'=>'mp3','audio'=>'/uploads/silent.mp3']+$base];
$invalid=[];
foreach(['pending','draft','scheduled','hidden','archived','deleted','private'] as $state)$invalid[]=['id'=>$state,'state'=>$state]+$base;
foreach([
    'no-visibility'=>['public_visible'=>false],
    'preview'=>['public_stream_kind'=>'preview'],
    'no-full'=>['audio_publishing_mode'=>'preview_only'],
    'split'=>['audio_publishing_mode'=>'preview_master_split'],
    'imported'=>['audio_source'=>['kind'=>'vp3']],
    'provider-mode'=>['audio_publishing_mode'=>'vp3_stream_only'],
    'release'=>['release_id'=>'future'],
    'release-name'=>['release'=>'Unlisted'],
    'remote'=>['audio'=>'https://example.invalid/song.mp3'],
    'scheme-relative'=>['audio'=>'//assets/audio/local%20recording.wav'],
    'traversal'=>['audio'=>'uploads/%2e%2e/assets/audio/local%20recording.wav'],
    'master'=>['audio'=>sf_media_managed_url($private).'&variant=original'],
    'mismatched-link'=>['audio'=>sf_media_managed_url($public)],
    'old-master'=>['private_master_audio'=>'/uploads/original.wav','audio'=>'uploads/original.wav'],
    'aliased-master'=>['audio'=>'uploads/%6friginal.wav'],
    'link'=>['audio'=>'uploads/symlink.wav'],
    'too-large'=>['audio'=>'uploads/large.wav'],
    'missing'=>['audio'=>'uploads/missing.mp3'],
    'duplicate'=>[]
] as $id=>$fields)$invalid[]=['id'=>$id]+$fields+$base;
$invalid[]=['id'=>'duplicate']+$base;
sf_write_json(SF_ROOT.'/data/catalog.json',array_merge($ok,$invalid));
$list=sf_vp3_music_export_candidates();
check(array_column($list,'track_id')===['local','legacy','mp3'],'only published local listening copies and complete measured split recordings are candidates');
foreach($invalid as $row)if(!blocked($row['id']))throw new RuntimeException('Unblocked '.$row['id']);
check(blocked('../uploads/silent.mp3'),'publication rechecks invalid IDs, visibility, private originals, provider sources, file roots and symlinks');
$json=sf_vp3_music_json($list);
foreach(['PRIVATE-DATA','api/media.php','storage/media','assets/audio','uploads/','sha256',$public['uuid'],$private['uuid'],SF_ROOT] as $secret)
    if(str_contains($json,$secret))throw new RuntimeException('Leaked private field');
check($list[0]['isrc']==='USABC2500012'&&$list[0]['artist']==='Test artist'&&$list[0]['release']==='First'&&
    $list[0]['genres']===['Jazz','Acoustic']&&$list[0]['metadata']['explicit']==='no'&&!array_filter($list[0]['metadata'],fn($v)=>!is_string($v)),
    'only authorized public display metadata and no file locations, private fields or storage identifiers');
foreach($list as $row){
    $src=sf_vp3_music_export_source($row['track_id']);
    check($src['revision']===$row['revision']&&$src['size']===filesize($src['path'])&&hash_file('sha256',$src['path'])===$src['sha256']
        &&abs($src['duration_ms']-4000)<20,'verified file, timing, hash and stable review for '.$row['track_id']);
}
$before=$list[0]['revision'];
$ok[1]['title']='Unrelated edit';sf_write_json(SF_ROOT.'/data/catalog.json',$ok);
check(sf_vp3_music_export_source('local')['revision']===$before,'unrelated catalog edits preserve a review');
$ok[0]['title']='Edited track';sf_write_json(SF_ROOT.'/data/catalog.json',$ok);
check(sf_vp3_music_export_source('local')['revision']!==$before,'changed metadata invalidates review');
$releases[0]['state']='draft';sf_write_json(SF_ROOT.'/data/releases.json',$releases);
check(blocked('local'),'withdrawn release is rechecked at submission');
$releases[0]['state']='published';sf_write_json(SF_ROOT.'/data/releases.json',$releases);
sf_db()->exec("UPDATE media_links SET public_visible=0 WHERE entity_id='local' AND role='primary_audio'");
check(blocked('local'),'withdrawn listening link cannot be sent');
sf_db()->exec("UPDATE media_links SET public_visible=1 WHERE entity_id='local' AND role='primary_audio'");
$media=SF_ROOT.'/'.$public['stored_path'];
$old=file_get_contents($media);$old[100]="\1";file_put_contents($media,$old);
check(blocked('local','audio_changed'),'same-size replacement is detected at publish time');
$ok[]=['id'=>'broken','audio'=>'uploads/broken.wav']+$base;
$ok[]=['id'=>'short','duration'=>120]+$base;
sf_write_json(SF_ROOT.'/data/catalog.json',$ok);
check(blocked('broken','invalid_audio')&&blocked('short','short_audio'),'truncated and short files cannot be published');
