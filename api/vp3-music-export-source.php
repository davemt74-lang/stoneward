<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/vp3-music-core.php';
require_once __DIR__.'/streaming-catalog.php';
require_once __DIR__.'/canvas-audio-core.php';
require_once __DIR__.'/agent-song-audio-excerpt.php';
require_once __DIR__.'/song-lyrics-editor.php';
require_once __DIR__.'/vp3-catalog-mapping.php';

function sf_vp3_sync_embargo(array $record): bool {
    $instant=(int)($record['stream_page']['instant']??0);
    if($instant>time())return true;
    $date=trim((string)($record['release_date']??$record['metadata']['release_date']??''));
    if($date==='')return false;
    try{
        $zone=new DateTimeZone((string)($record['stream_page']['zone']??$record['timezone']??'America/Phoenix'));
        return (new DateTimeImmutable($date,$zone))->getTimestamp()>time();
    }catch(Throwable){return true;}
}

// Apply the same release boundaries on list, confirmation, automatic sync and local recovery.
function sf_vp3_release_blocker(array $t,array $albums,?array &$restricted=null): string {
    if(!sf_track_is_public($t)||($t['state']??'published')!=='published')return 'Hidden or unpublished';
    if(!empty($t['vp3_excluded'])||!empty($t['archived_at']))return 'Excluded in catalog';
    if(sf_vp3_sync_embargo($t)||!empty($t['territories']))return 'Release date or territory restriction';
    $rid=(string)($t['release_id']??'');$id=(string)$t['id'];
    $restricted=[['track',$id]];
    foreach($albums as $a){
        if(!is_array($a)||empty($a['id']))continue;
        if(($rid!==''&&$rid===(string)$a['id'])||in_array($id,array_map('strval',(array)($a['track_ids']??[])),true)
            ||($rid===''&&($t['release']??'')!==''&&($t['release']===($a['title']??null)))){
            if(($a['state']??'published')!=='published'||empty($a['public_visible']??true)||sf_vp3_sync_embargo($a)||!empty($a['territories']))
                return 'Release is private, scheduled or restricted';
            $restricted[]=['release',$a['id']];
        }
    }
    return '';
}

/** One policy snapshot per inventory or reviewed upload. No per-song party or contract records. */
function sf_vp3_publication_rights(?string $wanted):array {
    sf_rights_ensure_schema();
    $query=sf_db()->prepare('SELECT w.track_id,w.territory,
        SUM(CASE WHEN s.split_type=\'composition\' THEN s.percent_bp ELSE 0 END) AS composition_bp,
        SUM(CASE WHEN s.split_type=\'master\' THEN s.percent_bp ELSE 0 END) AS master_bp
        FROM rights_works w LEFT JOIN (rights_splits s JOIN rights_parties p ON p.id=s.party_id) ON s.work_id=w.id '.
        ($wanted!==null?'WHERE w.track_id=? ':'').'GROUP BY w.id,w.track_id,w.territory');
    $query->execute($wanted!==null?[$wanted]:[]);
    $works=[];$blocked=[];$today=gmdate('Y-m-d');
    foreach($query as $row){
        $id=$row['track_id'];
        $works[$id]=sf_rights_readiness_eval((int)$row['composition_bp'],(int)$row['master_bp'])['ready'];
        if(strtolower(trim($row['territory']))!=='worldwide')$blocked['track'][$id]='Review composition and master territory';
    }
    $query=sf_db()->prepare("SELECT entity_type,entity_id,status,territory,starts_at,ends_at FROM rights_licenses
        WHERE status<>'not_required' AND (entity_type='release' OR (entity_type='track'".($wanted!==null?' AND entity_id=?':'').'))');
    $query->execute($wanted!==null?[$wanted]:[]);
    foreach($query as $l){
        if($l['status']!=='cleared'||strtolower(trim($l['territory']))!=='worldwide'
            ||(!empty($l['starts_at'])&&substr($l['starts_at'],0,10)>$today)
            ||(!empty($l['ends_at'])&&substr($l['ends_at'],0,10)<$today))
            $blocked[$l['entity_type']][$l['entity_id']]='Review track and release licenses';
    }
    return [$works,$blocked];
}

/** A private original is never an alternative source, including across tracks. */
function sf_vp3_music_private_media(array $catalog): array {
    $private=['id'=>[],'ref'=>[]];
    foreach($catalog as $row){
        if(!empty($row['media_private_master_asset']))$private['id'][(int)$row['media_private_master_asset']]=true;
        $original=rawurldecode(ltrim((string)($row['private_master_audio']??''),'/'));
        if($original!=='')$private['ref'][str_replace('&variant=original','',$original)]=true;
    }
    return $private;
}

/** Only the server selects the listening file. Reasons are safe to display to the artist admin. */
function sf_vp3_music_export_file(array $track,array $private,?string &$reason=null): ?array {
    if(isset($track['vp3_hosted']))return null;
    $audio=$track['audio']??'';
    $reason='Choose a local MP3 or PCM WAV listening copy in Media Health.';
    if(!is_string($audio)||$audio===''||str_starts_with($audio,'//')||sf_track_is_vp3_source($track))return null;
    $ref=ltrim($audio,'/');
    $asset=null;
    $protected='Protected original or stem. Choose a separate public listening copy in Media Health.';
    if(preg_match('/\Aapi\/media\.php\?id=(M[A-F0-9]{20})(?:&variant=original)?\z/',$ref,$match)){
        $asset=sf_media_asset($match[1]);
        $reason='The Media Library audio is missing. Relink this song in Media Health.';
        if(!$asset||$asset['uuid']!==$match[1]||$asset['category']!=='audio')return null;
        $assetId=(int)$asset['id'];
        $reason=$protected;
        if(isset($private['id'][$assetId])||isset($private['ref'][sf_media_managed_url($asset)])||
            sf_media_protected_master_asset($assetId))return null;
        $reason='Choose this song’s public listening copy in Media Health to restore its media link.';
        if(!empty($track['media_primary_asset'])&&(int)$track['media_primary_asset']!==$assetId)return null;
        $q=sf_db()->prepare("SELECT 1 FROM media_links WHERE asset_id=? AND entity_type='track' AND entity_id=? AND role='primary_audio' AND public_visible=1 LIMIT 1");
        $q->execute([$assetId,$track['id']]);$linked=(bool)$q->fetchColumn();$q->closeCursor();
        if(!$linked)return null;
        $name=(string)$asset['stored_path'];
        $root='storage/media';
    }else{
        if(!preg_match('~\A(assets|uploads)/.+\.(mp3|wav|wave)\z~i',$ref,$match))return null;
        $name=rawurldecode($ref);
        if(str_contains($name,'?')||str_contains($name,'#'))return null;
        if(isset($private['ref'][$name])){$reason=$protected;return null;}
        $root=$match[1];
    }
    $reason='Cannot read a supported local file. Check the MP3 or PCM WAV in Media Health.';
    $file=sf_canvas_audio_local_file($name,$root,$asset!==null,true);
    if(!$file||$file['size']<44)return null;
    if($file['size']>SF_SONG_AUDIO_SOURCE_MAX){
        $reason='Over 64 MiB. Choose a smaller full-length listening copy, such as an MP3.';
        return null;
    }
    $extension=$file['mime']==='audio/mpeg'?'mp3':'wav';
    $reason='The file and media record disagree. Check the listening copy in Media Health.';
    if($asset&&(!in_array(strtolower($asset['extension']),$extension==='wav'?['wav','wave']:['mp3'],true)
        ||(int)$asset['size_bytes']!==$file['size']||!preg_match('/^[a-f0-9]{64}$/D',(string)$asset['sha256'])))return null;
    $stat=@stat($file['path']);
    if(!$stat||$stat['nlink']!==1)return null;
    $reason=null;
    return $file+['extension'=>$extension,'mtime'=>$stat['mtime'],'ctime'=>$stat['ctime'],'asset'=>$asset];
}

/** Bind manual confirmation to the exact catalog row, listening asset, mode and bytes. */
function sf_vp3_music_copy_review(array $track,string $digest): string {
    return hash('sha256',sf_vp3_music_json(['full-listening-copy-v1',$track['id'],$track['audio'],
        (int)($track['media_primary_asset']??0),$track['public_stream_kind']??'',$track['audio_publishing_mode']??'',$digest]));
}

/** Keep automatic publishing strict. Only an admin can review an unclassified, managed public file.
 * preview_only also limits sales and vinyl. Confirming an export never changes those settings. */
function sf_vp3_music_export_entries(?string $wanted=null,?array &$excluded=null,bool $manual=false,bool $includeHosted=false,?array $preview=null): Generator {
    clearstatcache(true);
    $catalog=sf_catalog(true);
    $ids=[];$private=sf_vp3_music_private_media($catalog);
    foreach($catalog as $row){
        $id=(string)($row['id']??'');
        $ids[$id]=array_key_exists($id,$ids)?null:$row;
    }
    $available=[];$albums=sf_seo_release_rows();
    $stream=sf_streaming_catalog(false,false);
    $state=sf_vp3_music_read_state();
    $mapping=sf_vp3_mapping_context($albums,$stream,$state);
    $links=$includeHosted?sf_vp3_music_local_links($state):[];
    $available=$mapping['songs'];
    [$works,$blocked]=sf_vp3_publication_rights($wanted);
    foreach($catalog as $track){
        $id=(string)($track['id']??'');
        $hosted=isset($track['vp3_hosted']);
        if(($hosted&&!$includeHosted)||($wanted!==null&&$wanted!==$id))continue;
        if($preview){
            $key=$preview['target']==='album'?sf_vp3_mapping_album_key($available[$id]??[]):hash('sha256','stoneward-track:'.$id);
            if($preview['key']!==$key)continue;
        }
        // This list is a publication inventory, never a private-draft or deleted-song listing.
        if(!sf_track_is_public($track)||($track['state']??'published')!=='published'||!($track['public_visible']??true))continue;
        $reject=static function(string $reason)use(&$excluded,$track,$id):void{
            if($excluded===null)return;
            $excluded[]=['track_id'=>sf_canvas_audio_id($id)??'','title'=>sf_vp3_music_text($track['title']??'')?:'Untitled song',
                'release'=>sf_vp3_music_text($track['release']??''),'reason'=>$reason];
        };
        if(!isset($ids[$id])||strlen($id)>100||sf_canvas_audio_id($id)===null){
            $reject('Resolve the duplicate or invalid song ID in Catalog.');continue;
        }
        if(isset($track['audio_source'])||isset($track['vp3_import'])||sf_track_is_vp3_source($track)){
            $reject('Already sourced from VP3. Manage it under Import from VP3.');continue;
        }
        if($block=sf_vp3_release_blocker($track,$albums,$restricted)){
            $reject($block.'. Review the song and its release in Catalog.');continue;
        }
        $kind=$track['public_stream_kind']??'';
        $mode=$track['audio_publishing_mode']??'';
        if(!in_array($kind,['','full'],true)){
            $reject('Marked as a preview. Choose a complete recording as Full public stream in Media Health.');continue;
        }
        if(!$hosted&&empty($track['audio'])){$reject('Choose a public listening copy in Media Health.');continue;}
        $song=$available[$id]??null;
        if(!$song){$reject('Unavailable in the public player. Check release visibility and the listening source.');continue;}
        if($hosted){
            // The retained archive is intentionally inaccessible. Use only the verified
            // hosting proof, pinned import and active site for a metadata-only change.
            $h=$track['vp3_hosted'];
            if(!sf_vp3_music_linked_source($track,$links,true))continue;
            $seconds=$h['duration_ms']/1000;
            $needsReview=false;
            $file=['mime'=>$h['mime'],'size'=>$h['byte_size'],'extension'=>$h['mime']==='audio/mpeg'?'mp3':'wav',
                'sha256'=>$h['sha256'],'duration_ms'=>$h['duration_ms'],'recording_id'=>$h['recording_id'],'asset_id'=>$h['asset_id'],
                'binding'=>$h['mapping_binding']??$h['sha256']];
        }else{
            $file=sf_vp3_music_export_file($track,$private,$reason);
            if(!$file){$reject($reason);continue;}
            $asset=$file['asset'];
            $masterId=(int)($track['media_private_master_asset']??0);
            // Read duration metadata only. A missing or uncertain master is never a fallback file.
            $master=$masterId>0?sf_media_asset($masterId):null;
            $original=$master&&!sf_song_editor_estimated_mp3($master)?(float)$master['duration_seconds']:0;
            $seconds=$asset&&!sf_song_editor_estimated_mp3($asset)?(float)$asset['duration_seconds']:0;
            $needsReview=$mode==='preview_only'||($kind!=='full'&&$mode==='preview_master_split'&&($original<=0||$seconds<=0));
            if($needsReview&&(!$manual||!$asset)){
                $reject('The complete listening copy needs confirmation. Review the song in Publish to VP3 or Media Health.');continue;
            }
            if($seconds>0&&($original-$seconds>max(2,$original*.02)
                ||($kind!=='full'&&(int)($track['editorial_duration_seconds']??0)>$seconds+3))){
                $reject('The listening copy is shorter than the original. Choose the full song in Media Health.');continue;
            }
            $file['binding']=hash('sha256',sf_vp3_music_json([$track['audio'],$kind,$mode,$masterId,$original,
                $track['editorial_duration_seconds']??null,$asset['sha256']??null,$file['device'],$file['inode'],$file['mtime'],$file['ctime']]));
        }
        $m=(array)($track['metadata']??[]);
        $metadata=[];
        foreach(['words_by','music_by','performing_artist','publisher','label','language','composition_copyright','master_copyright','release_date'] as $field)
            $metadata[$field]=sf_vp3_music_text($m[$field]??'',str_ends_with($field,'_copyright')?500:240);
        foreach(['iswc','work_title','recording_version'] as $key){
            $value=sf_vp3_music_text($m[$key]??'',190);
            if($value!=='')$metadata[$key]=$value;
        }
        $metadata['explicit']=is_bool($m['explicit']??null)?($m['explicit']?'yes':'no'):'';
        $row=['track_id'=>$id,'title'=>sf_vp3_music_text($song['title']),'release'=>sf_vp3_music_text($song['release']),
            'artist'=>$metadata['performing_artist']?:sf_vp3_music_text($m['artist_display']??$track['artist']??''),
            'genres'=>sf_stream_tags($m['genre']??'',$track['genre']??'',$m['subgenre']??'',$track['subgenre']??'')?:$song['genres'],
            'isrc'=>sf_distribution_normalize_isrc(sf_vp3_music_text($m['isrc']??$track['isrc']??'')),
            'metadata'=>$metadata,'duration'=>$song['duration']?:(int)round($seconds),'size'=>$file['size'],'mime'=>$file['mime'],'extension'=>$file['extension']];
        if($row['title']===''){
            $reject('Add a song title in Catalog.');continue;
        }
        if(!$hosted&&$kind!=='full'&&$row['duration']<1&&$original<=0&&!$needsReview){
            $reject('Check the duration or choose Full public stream in Media Health.');continue;
        }
        if($needsReview)$row['requires_full_confirmation']=true;
        $row+=sf_vp3_mapping_fields($track,$song,$mapping,$file);
        // The same approved bytes retain their review when switching hosts. Never
        // include hosting state, private digests or a storage path in the dashboard.
        $review=array_diff_key($row,array_flip(['requires_full_confirmation','size','mime','extension','legacy_album']));
        $row['revision']=hash('sha256',sf_vp3_music_json([$review,$file['binding']]));
        $row['hosted']=$hosted;
        // Keep rights separate from the metadata revision. Both publication paths
        // enforce explicit restrictions. Only the reviewed path accepts missing splits.
        foreach($restricted as [$kind,$entity])if(isset($blocked[$kind][$entity])){
            $row['mapping_block']=$blocked[$kind][$entity];
            break;
        }
        $row['rights_review']=empty($works[$id]);
        yield [$row,$file,$track];
    }
}

/** Browser-safe list. Do not hash or decode the entire library when opening Admin. */
function sf_vp3_music_export_candidates(?array &$excluded=null,bool $manual=false): array {
    $items=[];
    foreach(sf_vp3_music_export_entries(null,$excluded,$manual) as [$row])$items[]=$row;
    return $items;
}

/** Null is the strict automatic/recovery path. A manual review still verifies the actual file. */
function sf_vp3_music_export_source(string $trackId,?bool $fullCopyConfirmed=null): array {
    $excluded=null;
    foreach(sf_vp3_music_export_entries($trackId,$excluded,$fullCopyConfirmed!==null) as [$row,$file,$track]){
        if(!empty($row['requires_full_confirmation'])&&$fullCopyConfirmed!==true)
            sf_vp3_music_fail('confirmation_required','Confirm that the marked public listening copies contain the complete songs.');
        $verified=sf_vp3_music_verify_entry($row,$file,$track);
        if(!empty($row['requires_full_confirmation']))
            $verified['copy_review']=sf_vp3_music_copy_review($track,$verified['sha256']);
        return $verified;
    }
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
    return $row+['path'=>$file['path'],'duration_ms'=>$ms,'sha256'=>$sha]+array_intersect_key($file,array_flip(['cover_file','album_cover_file']));
}
