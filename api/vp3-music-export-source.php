<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/vp3-music-core.php';
require_once __DIR__.'/streaming-catalog.php';
require_once __DIR__.'/canvas-audio-core.php';
require_once __DIR__.'/agent-song-audio-excerpt.php';
require_once __DIR__.'/song-lyrics-editor.php';

/** Only the server selects the listening file. No URL, local path or original can be requested by the caller. */
function sf_vp3_music_export_file(array $track,array $private): ?array {
    $audio=$track['audio']??'';
    if(!is_string($audio)||$audio===''||str_starts_with($audio,'//')||sf_track_is_vp3_source($track))return null;
    $ref=ltrim($audio,'/');
    $asset=null;
    if(preg_match('/\Aapi\/media\.php\?id=(M[A-F0-9]{20})(?:&variant=original)?\z/',$ref,$match)){
        $asset=sf_media_asset($match[1]);
        if(!$asset||$asset['uuid']!==$match[1]||$asset['category']!=='audio')return null;
        $assetId=(int)$asset['id'];
        if(isset($private['id'][$assetId])||isset($private['ref'][sf_media_managed_url($asset)])||
            (!empty($track['media_primary_asset'])&&(int)$track['media_primary_asset']!==$assetId)||
            sf_media_protected_master_asset($assetId))return null;
        $q=sf_db()->prepare("SELECT 1 FROM media_links WHERE asset_id=? AND entity_type='track' AND entity_id=? AND role='primary_audio' AND public_visible=1 LIMIT 1");
        $q->execute([$assetId,$track['id']]);$linked=(bool)$q->fetchColumn();$q->closeCursor();
        if(!$linked)return null;
        $name=(string)$asset['stored_path'];
        $root='storage/media';
    }else{
        // Same legacy path boundary as streaming-file.php, including its cross-track master protection.
        if(!preg_match('~\A(assets|uploads)/.+\.(mp3|wav|wave)\z~i',$ref,$match))return null;
        $name=rawurldecode($ref);
        if(isset($private['ref'][$name])||str_contains($name,'?')||str_contains($name,'#'))return null;
        $root=$match[1];
    }
    $file=sf_canvas_audio_local_file($name,$root,$asset!==null,true);
    if(!$file||$file['size']<44||$file['size']>SF_SONG_AUDIO_SOURCE_MAX)return null;
    $extension=$file['mime']==='audio/mpeg'?'mp3':'wav';
    if($asset&&($asset['extension']!==$extension||(int)$asset['size_bytes']!==$file['size']||
        !preg_match('/^[a-f0-9]{64}$/D',(string)$asset['sha256'])))return null;
    $stat=@stat($file['path']);
    if(!$stat||$stat['nlink']!==1)return null;
    return $file+['extension'=>$extension,'mtime'=>$stat['mtime'],'ctime'=>$stat['ctime'],'asset'=>$asset];
}

/** A legacy split may be a complete listening transcode. It needs independent length evidence.
 * Guest playback limits are applied by the player and do not make a full file a preview. */
function sf_vp3_music_export_entries(?string $wanted=null): Generator {
    clearstatcache(true);
    $catalog=sf_catalog(true);
    $ids=[];$private=[];
    foreach($catalog as $row){
        $id=(string)($row['id']??'');
        $ids[$id]=array_key_exists($id,$ids)?null:$row; // ambiguous IDs cannot be sent
        if(!empty($row['media_private_master_asset']))$private['id'][(int)$row['media_private_master_asset']]=true;
        $original=rawurldecode(ltrim((string)($row['private_master_audio']??''),'/'));
        if($original!=='')$private['ref'][str_replace('&variant=original','',$original)]=true;
    }
    // Includes the current release visibility and membership checks. Never use a scheduled teaser.
    foreach(sf_streaming_catalog(false)['tracks'] as $song){
        $id=$song['id'];
        if($wanted!==null&&$wanted!==$id)continue;
        $track=$ids[$id]??null;
        if(!$track||strlen($id)>100||sf_canvas_audio_id($id)===null||($track['state']??'published')!=='published'||
            !($track['public_visible']??true)||isset($track['audio_source'])||isset($track['vp3_import']))continue;
        $kind=$track['public_stream_kind']??'';
        $mode=$track['audio_publishing_mode']??'';
        if(!in_array($kind,['','full'],true)||$mode==='preview_only')continue;
        $file=sf_vp3_music_export_file($track,$private);
        if(!$file)continue;
        $asset=$file['asset'];
        $masterId=(int)($track['media_private_master_asset']??0);
        // Read duration metadata only. A missing or uncertain master is never a fallback file.
        $master=$masterId>0?sf_media_asset($masterId):null;
        $original=$master&&!sf_song_editor_estimated_mp3($master)?(float)$master['duration_seconds']:0;
        $seconds=$asset&&!sf_song_editor_estimated_mp3($asset)?(float)$asset['duration_seconds']:0;
        if($kind!=='full'&&$mode==='preview_master_split'&&($original<=0||$seconds<=0))continue;
        if($seconds>0&&$original-$seconds>max(2,$original*.02))continue;
        $m=(array)($track['metadata']??[]);
        $metadata=[];
        foreach(['words_by','music_by','performing_artist','publisher','label','language','composition_copyright','master_copyright','release_date'] as $field)
            $metadata[$field]=sf_vp3_music_text($m[$field]??'',str_ends_with($field,'_copyright')?500:240);
        $metadata['explicit']=is_bool($m['explicit']??null)?($m['explicit']?'yes':'no'):'';
        $row=['track_id'=>$id,'title'=>sf_vp3_music_text($song['title']),'release'=>sf_vp3_music_text($song['release']),
            'artist'=>$metadata['performing_artist']?:sf_vp3_music_text($m['artist_display']??$track['artist']??''),
            'genres'=>$song['genres'],'isrc'=>sf_distribution_normalize_isrc(sf_vp3_music_text($m['isrc']??$track['isrc']??'')),
            'metadata'=>$metadata,'duration'=>$song['duration']?:(int)round($seconds),'size'=>$file['size'],'mime'=>$file['mime'],'extension'=>$file['extension']];
        if($row['title']===''||($kind!=='full'&&$row['duration']<1&&$original<=0))continue;
        // A review binds only this track and its file. Another song's edit need not cancel publication.
        $row['revision']=hash('sha256',sf_vp3_music_json([$row,$track['audio'],$kind,$mode,$masterId,$original,
            $track['editorial_duration_seconds']??null,$asset['sha256']??null,$file['device'],$file['inode'],$file['mtime'],$file['ctime']]));
        yield [$row,$file,$track];
    }
}

/** Browser-safe selection list. Do not hash or decode the entire library when opening Admin. */
function sf_vp3_music_export_candidates(): array {
    $items=[];
    foreach(sf_vp3_music_export_entries() as [$row])$items[]=$row;
    return $items;
}

/** Server-only source. Verify the current asset, playable duration and bytes for the chosen song. */
function sf_vp3_music_export_source(string $trackId): array {
    foreach(sf_vp3_music_export_entries($trackId) as [$row,$file,$track])
        return sf_vp3_music_verify_entry($row,$file,$track);
    sf_vp3_music_fail('song_unavailable','Choose a published local song with a full public listening copy in Media Health.',409);
}

/** Called only with the server's entries. This lets a scan walk the library once. */
function sf_vp3_music_verify_entry(array $row,array $file,array $track): array {
    $asset=$file['asset'];
    try{
        $handle=sf_song_audio_open($file['path'],$file['extension']);
        try{
            $stat=fstat($handle);
            if(!$stat||$stat['dev']!==$file['device']||$stat['ino']!==$file['inode']||$stat['size']!==$file['size'])
                throw new RuntimeException();
            if($file['extension']==='wav'){
                $wav=sf_song_audio_wav_info($handle);
                $ms=intdiv($wav['samples']*1000,$wav['rate']);
            }else{
                $mp3=sf_media_mp3_samples($handle);
                $ms=(int)round(($mp3['duration']??0)*1000);
            }
            if($ms<1||!rewind($handle))throw new RuntimeException();
            $digest=hash_init('sha256');
            if(hash_update_stream($digest,$handle)!==$file['size'])throw new RuntimeException();
            $sha=hash_final($digest);
        }finally{fclose($handle);}
    }catch(Throwable){
        sf_vp3_music_fail('invalid_audio','Choose a complete, readable MP3 or PCM WAV listening copy.');
    }
    if($asset&&!hash_equals($asset['sha256'],$sha))
        sf_vp3_music_fail('audio_changed','The listening file changed. Verify it in Media Health before publishing.',409);
    // Reuse the whole-song length checks, including corrections for older VBR duration estimates.
    $fingerprint=$asset?hash('sha256',json_encode([$asset['uuid'],$track['audio'],$sha],JSON_THROW_ON_ERROR)):'';
    try{sf_song_editor_check_length(['duration_ms'=>$ms,'source_fingerprint'=>$fingerprint],$track);}
    catch(InvalidArgumentException $e){sf_vp3_music_fail('short_audio',$e->getMessage());}
    return $row+['path'=>$file['path'],'duration_ms'=>$ms,'sha256'=>$sha];
}
