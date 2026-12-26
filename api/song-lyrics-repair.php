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

function sf_song_editor_subdivide(int $start,int $end): array {
    $segments=sf_song_lyrics_import_plan($end-$start,24000);
    foreach($segments as $i=>$s)$segments[$i]=['start_ms'=>$s['start_ms']+$start,'end_ms'=>$s['end_ms']+$start];
    return $segments;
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
        foreach($expected as $part){
            $r=$rows[$i]??null;
            if(!$r||$r['status']!=='completed'||(int)$r['chunk_index']!==$i||
                (int)$r['start_ms']!==$part['start_ms']||(int)$r['end_ms']!==$part['end_ms']||
                abs((int)$r['actual_start_ms']-$part['start_ms'])>100||abs((int)$r['actual_end_ms']-$part['end_ms'])>100)
                throw new InvalidArgumentException('Incomplete audio coverage. Your existing lyrics are unchanged.');
            ++$i;
        }
    }
    if($i!==count($rows)||(int)$job['duration_ms']!==$plan['duration_ms'])
        throw new InvalidArgumentException('The transcription does not match the complete recording.');
    return $rows;
}

function sf_song_editor_rescan(int $adminId,string $trackId,int $id,array $body): array {
    $parts=$body['parts']??null;
    if(($body['confirmed']??false)!==true||!is_array($parts)||!array_is_list($parts)||!$parts||count($parts)>64)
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
        $insert=$db->prepare("INSERT INTO song_lyrics_import_chunks(job_id,chunk_index,start_ms,end_ms,actual_start_ms,actual_end_ms,status,raw_text,transcript_text,usage_json) VALUES(?,?,?,?,?,?,?,?,?,'{}')");
        $index=0;
        foreach($rows as $i=>$r){
            if(!isset($selected[$i+1])){
                // Copy successful text without assigning a new payer, usage or operation.
                $insert->execute([$new,$index++,$r['start_ms'],$r['end_ms'],$r['actual_start_ms'],$r['actual_end_ms'],
                    'completed',$r['raw_text'],$r['transcript_text']]);
                continue;
            }
            foreach(sf_song_editor_subdivide((int)$r['start_ms'],(int)$r['end_ms']) as $s)
                $insert->execute([$new,$index++,$s['start_ms'],$s['end_ms'],0,0,'queued','','']);
        }
        $db->commit();
    }catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        throw $e;
    }
    return sf_song_lyrics_import_job_view(sf_song_editor_job($trackId,$new));
}

/** The provider can return valid JSON without recognizing a single word.
 * Keep the raw result for review. Only skip an obvious non-vocal placeholder. */
function sf_song_editor_review(array $rows): array {
    $parts=$silent=$sections=[];
    $previous='';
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
        $issue=$raw===''?'empty':(($span>=30000&&$words<6)||($span>=15000&&$words<3)?'sparse':'');
        if($raw==='')$silent[]=$part;
        else $parts[]=$text;
        $sections[]=compact('part','start_ms','end_ms','words','issue','text');
    }
    return ['lyrics'=>sf_song_editor_text(implode("\n\n",$parts)),'silent_blocks'=>$silent,
        'sections'=>$sections,'partial'=>(bool)$silent,'total'=>count($rows)];
}
