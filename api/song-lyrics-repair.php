<?php
declare(strict_types=1);

/** Rechecks are immutable editor-only revisions of an existing recording.
 * The unique profile per parent prevents a second purchase on a duplicate click. */
function sf_song_editor_repair(array $job): bool {
    return preg_match('/^editor-rescan-v1-[1-9][0-9]*$/D',(string)($job['profile']??''))===1;
}

function sf_song_editor_latest(array $original): array {
    $q=sf_db()->prepare("SELECT * FROM song_lyrics_import_jobs WHERE track_id=? AND source_fingerprint=? AND model=?
        AND (profile=? OR profile LIKE 'editor-rescan-v1-%') ORDER BY id DESC LIMIT 1");
    $q->execute([$original['track_id'],$original['source_fingerprint'],SF_SONG_CATALOG_MODEL,SF_LYRICS_IMPORT_PROFILE]);
    $row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
    if(!$row)throw new InvalidArgumentException('Reopen this recording before scanning.');
    return $row;
}

// Deep review splits a 24s clip in half with a 2s overlap. A balanced
// split avoids very short, context-free tails and is stable on repeat scans.
function sf_song_editor_short_windows(array $window): array {
    $a=$window['start_ms'];$b=$window['end_ms'];
    if($b-$a<=13000)return [$window];
    $middle=intdiv($a+$b,2);
    return [['start_ms'=>$a,'end_ms'=>$middle+1000],['start_ms'=>$middle-1000,'end_ms'=>$b]];
}

function sf_song_editor_subdivide(int $start,int $end,bool $deep=false): array {
    $segments=sf_song_lyrics_import_plan($end-$start,24000);
    foreach($segments as $i=>$s)$segments[$i]=['start_ms'=>$s['start_ms']+$start,'end_ms'=>$s['end_ms']+$start];
    return $deep?array_merge(...array_map('sf_song_editor_short_windows',$segments)):$segments;
}

/** Only admit original windows or their exact, shorter subdivisions. A changed
 * file, dropped window, corrupt timestamp or unprocessed part blocks assembly. */
function sf_song_editor_complete_rows(int $adminId,array $job): array {
    $user=sf_song_lyrics_import_admin($adminId);
    if($job['status']!=='ready')throw new InvalidArgumentException('Finish all parts of this song before loading lyrics.');
    $source=sf_song_lyrics_import_source($job['track_id'],sf_song_lyrics_import_catalog(),$user,$job['source_ref']);
    if(!hash_equals($job['source_fingerprint'],$source['fingerprint']))throw new InvalidArgumentException('The recording changed. Reopen the song.');
    sf_song_editor_check_length($job,$source['track']);
    $plan=sf_song_lyrics_import_media_plan($source);
    $q=sf_db()->prepare('SELECT * FROM song_lyrics_import_chunks WHERE job_id=? ORDER BY chunk_index');
    $q->execute([$job['id']]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$q->closeCursor();
    $i=0;
    foreach($plan['segments'] as $s){
        $expected=[$s];
        if(sf_song_editor_repair($job)&&(int)($rows[$i]['end_ms']??0)!==$s['end_ms'])
            $expected=sf_song_editor_subdivide($s['start_ms'],$s['end_ms']);
        foreach($expected as $window){
            $groups=sf_song_editor_repair($job)&&(int)($rows[$i]['end_ms']??0)!==$window['end_ms']
                ?sf_song_editor_short_windows($window):[$window];
            foreach($groups as $part){
                $r=$rows[$i]??null;
                if(!$r||$r['status']!=='completed'||(int)$r['chunk_index']!==$i||
                    (int)$r['start_ms']!==$part['start_ms']||(int)$r['end_ms']!==$part['end_ms']||
                    abs((int)$r['actual_start_ms']-$part['start_ms'])>100||abs((int)$r['actual_end_ms']-$part['end_ms'])>100)
                    throw new InvalidArgumentException('Incomplete audio coverage. Your existing lyrics are unchanged.');
                ++$i;
            }
        }
    }
    if($i!==count($rows)||(int)$job['duration_ms']!==$plan['duration_ms'])
        throw new InvalidArgumentException('The transcription does not match the complete recording.');
    return $rows;
}

function sf_song_editor_rescan(int $adminId,string $trackId,int $id,array $body): array {
    $parts=$body['parts']??null;
    $deep=$body['deep']??false;
    if(!is_bool($deep))throw new InvalidArgumentException('Choose a rescan length.');
    // Preserve the options confirmed by the administrator even after a pause
    // or page reload. Completion replaces this queue metadata with actual usage.
    $options=sf_song_vocal_options($body);
    $pending=json_encode(['scan'=>['mix'=>$options['mix'],'sung_language'=>$options['language']]],JSON_THROW_ON_ERROR);
    if(($body['confirmed']??false)!==true||!is_array($parts)||!array_is_list($parts)||!$parts||count($parts)>128)
        throw new InvalidArgumentException('Select the sections and confirm the additional transcription cost.');
    $job=sf_song_editor_job($trackId,$id);
    $rows=sf_song_editor_complete_rows($adminId,$job);
    $selected=[];
    foreach($parts as $part){
        if(!is_int($part)||$part<1||$part>count($rows)||isset($selected[$part]))
            throw new InvalidArgumentException('Choose each section once from this scan.');
        $selected[$part]=true;
    }
    $db=sf_db();$db->beginTransaction();
    try{
        if((int)sf_song_editor_latest($job)['id']!==$id)
            throw new InvalidArgumentException('A newer scan exists. Load it before requesting more sections.');
        $now=gmdate('c');
        $q=$db->prepare("INSERT INTO song_lyrics_import_jobs(track_id,source_fingerprint,source_ref,model,profile,duration_ms,status,created_by,created_at,updated_at) VALUES(?,?,?,?,?,?,'queued',?,?,?)");
        $q->execute([$trackId,$job['source_fingerprint'],$job['source_ref'],$job['model'],'editor-rescan-v1-'.$id,
            $job['duration_ms'],$adminId,$now,$now]);
        $new=(int)$db->lastInsertId();
        $insert=$db->prepare("INSERT INTO song_lyrics_import_chunks(job_id,chunk_index,start_ms,end_ms,actual_start_ms,actual_end_ms,status,raw_text,transcript_text,usage_json) VALUES(?,?,?,?,?,?,?,?,?,?)");
        $index=0;
        foreach($rows as $i=>$r){
            if(!isset($selected[$i+1])){
                // Copy successful text without assigning a new payer, usage or operation.
                $previous=sf_song_editor_audio_info($r);
                $insert->execute([$new,$index++,$r['start_ms'],$r['end_ms'],$r['actual_start_ms'],$r['actual_end_ms'],
                    'completed',$r['raw_text'],$r['transcript_text'],json_encode($previous,JSON_THROW_ON_ERROR)]);
                continue;
            }
            foreach(sf_song_editor_subdivide((int)$r['start_ms'],(int)$r['end_ms'],$deep) as $s)
                $insert->execute([$new,$index++,$s['start_ms'],$s['end_ms'],0,0,'queued','','',$pending]);
        }
        $db->commit();
    }catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        throw $e;
    }
    return sf_song_lyrics_import_job_view(sf_song_editor_job($trackId,$new));
}

function sf_song_editor_audio_info(array $row): array {
    $data=json_decode((string)($row['usage_json']??'{}'),true);
    $mix=$data['mix']??'original';$language=$data['sung_language']??'';
    return ['mix'=>in_array($mix,['focus','fallback'],true)?$mix:'original',
        'sung_language'=>is_string($language)&&preg_match('/^[a-z]{2}$/D',$language)?$language:''];
}

/** The provider can return valid JSON without recognizing a single word.
 * Keep the raw result for review. Only skip an obvious non-vocal placeholder. */
function sf_song_editor_review(array $rows): array {
    $parts=$silent=$sections=[];
    $previous='';$weak=false;
    foreach($rows as $index=>$r){
        $raw=trim((string)$r['raw_text']);
        if(!preg_match('/[\p{L}\p{N}]/u',$raw)||
            preg_match('/^(?:\s*[\[(](?:music|instrumental|silence|no lyrics|no speech|inaudible)[\])]\s*)+$/iuD',$raw))$raw='';
        $text=sf_song_lyrics_import_dedupe($previous,$raw);
        // A repeated chorus may be the entire recognized passage. Never discard it.
        if($text===''&&$raw!=='')$text=$raw;
        $previous=$raw;
        $words=preg_match_all('/[\p{L}\p{N}]+/u',$raw);
        $part=$index+1;
        $start_ms=(int)$r['start_ms'];$end_ms=(int)$r['end_ms'];
        $span=$end_ms-$start_ms;
        // A low density is a review flag only. Never discard short refrains or
        // infer silence based on the length of a song section.
        $issue=$raw===''?'empty':($span>=8000&&$words*4000<$span?'sparse':'');
        if($issue!=='')$weak=true;
        $rescan_requests=count(sf_song_editor_subdivide($start_ms,$end_ms));
        $deep_requests=count(sf_song_editor_subdivide($start_ms,$end_ms,true));
        if($raw==='')$silent[]=$part;
        else $parts[]=$text;
        $sections[]=compact('part','start_ms','end_ms','words','issue','text','rescan_requests','deep_requests')
            +sf_song_editor_audio_info($r);
    }
    return ['lyrics'=>sf_song_editor_text(implode("\n\n",$parts)),'silent_blocks'=>$silent,
        'sections'=>$sections,'partial'=>$weak,'total'=>count($rows)];
}

/** A free, ten-second audition through the same vocal filter used by transcription.
 * Accept a verified part number only, never a client file, offset or URL. */
function sf_song_editor_audition(int $adminId,string $trackId,int $jobId,mixed $part): array {
    if(!is_int($part)||$part<1)throw new InvalidArgumentException('Choose a section of this recording.');
    $job=sf_song_editor_job($trackId,$jobId);
    $row=sf_song_editor_complete_rows($adminId,$job)[$part-1]??null;
    if(!$row)throw new InvalidArgumentException('Choose an available part.');
    $user=sf_song_lyrics_import_admin($adminId);
    $source=sf_song_lyrics_import_source($trackId,sf_song_lyrics_import_catalog(),$user,$job['source_ref']);
    if(!hash_equals($job['source_fingerprint'],$source['fingerprint']))throw new InvalidArgumentException('The recording changed. Reopen the song.');
    $from=(int)$row['start_ms'];$to=(int)$row['end_ms'];
    $start=$from+max(0,intdiv($to-$from-10000,2));
    $end=min($to,$start+10000);
    $window=['start_ms'=>$start,'end_ms'=>$end];
    $clip=sf_song_audio_extract($source['path'],$source['extension'],$start,$end);
    try{
        sf_song_catalog_check_excerpt($clip,$window);
        $clip=sf_song_vocal_excerpt($clip,$window,sf_song_vocal_options([]));
        if($clip['mix']!=='focus')return ['mix'=>'fallback'];
        if(filesize($clip['path'])>4194304)throw new RuntimeException('Preview too large.');
        $content=file_get_contents($clip['path']);
        if(!$content)throw new RuntimeException('Preview unavailable.');
        return $window+['mix'=>'focus','wav'=>base64_encode($content)];
    }finally{
        if(isset($clip['path']))@unlink($clip['path']);
    }
}
