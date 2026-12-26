<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/streaming-catalog.php';
require_once __DIR__.'/runway-song-context.php';

const SF_ARTIST_KNOWLEDGE=SF_ROOT.'/storage/admin/artist-knowledge/index.json';
const SF_ARTIST_FACTS=['story'=>320,'inspiration'=>320,'meaning'=>320,'production'=>320,'versions'=>240,'recordedOn'=>10,'recordedAt'=>100];
const SF_ARTIST_CUE_LIMIT=12;

/** Keep drafts and approval records out of catalog.json and its public JavaScript mirror. */
function sf_artist_knowledge_read(): array {
    if(!is_file(SF_ARTIST_KNOWLEDGE))return [];
    $state=json_decode((string)file_get_contents(SF_ARTIST_KNOWLEDGE),true,16,JSON_THROW_ON_ERROR);
    if(!is_array($state)||($state['schema']??null)!==1||!is_array($state['songs']??null))
        throw new RuntimeException('Artist knowledge is unavailable.');
    return $state['songs'];
}

function sf_artist_fact(mixed $value,int $limit): string {
    if(!is_string($value)||strlen($value)>$limit*4||!preg_match('//u',$value))
        throw new InvalidArgumentException('Use short plain text in artist knowledge.');
    $text=trim(preg_replace('/\s+/u',' ',$value)??'');
    if(preg_match_all('/./u',$text)>$limit)throw new InvalidArgumentException('Keep this note within '.$limit.' characters.');
    if(sf_runway_song_plain($text)!==$text
        ||preg_match('~[<>{}\[\]@\x00-\x1F\x7F\p{Cf}]|https?:|www\.|data:|key_[a-z0-9]|(?:^|\s)[\w-]+\.(?:com|net|org|io|ai|invalid)\b|(?:\+?\d[\s().-]*){10}~iu',$text))
        throw new InvalidArgumentException('Use plain artist notes without links, contact details, secrets or markup.');
    return $text;
}

function sf_artist_knowledge_notes(mixed $input,int $duration): array {
    if(!is_array($input)||array_diff_key($input,SF_ARTIST_FACTS+['moments'=>0]))
        throw new InvalidArgumentException('Use the available artist knowledge fields.');
    $notes=[];
    foreach(SF_ARTIST_FACTS as $field=>$limit){
        $text=sf_artist_fact($input[$field]??'',$limit);
        if($text!=='')$notes[$field]=$text;
    }
    if(isset($notes['recordedOn'])){
        $value=$notes['recordedOn'];
        if(!preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D',$value,$m)||!checkdate((int)$m[2],(int)$m[3],(int)$m[1]))
            throw new InvalidArgumentException('Choose a valid recording date.');
    }
    $rows=$input['moments']??[];
    if(!is_array($rows)||!array_is_list($rows)||count($rows)>SF_ARTIST_CUE_LIMIT)
        throw new InvalidArgumentException('Add up to '.SF_ARTIST_CUE_LIMIT.' listening moments per song.');
    $moments=[];
    foreach($rows as $row){
        if(!is_array($row)||array_diff(array_keys($row),['seconds','label','question'])||!is_int($row['seconds']??null))
            throw new InvalidArgumentException('Each listening moment needs a whole-second timestamp.');
        $seconds=$row['seconds'];
        if($seconds<0||$seconds>=$duration||$seconds>=86400)
            throw new InvalidArgumentException('Choose a timestamp within the playable recording.');
        if(isset($moments[$seconds]))throw new InvalidArgumentException('Use a different timestamp for each listening moment.');
        $label=sf_artist_fact($row['label']??'',90);
        $question=sf_artist_fact($row['question']??'',160);
        if($label===''||$question==='')throw new InvalidArgumentException('Describe each listening moment and add a follow-up question.');
        $moments[$seconds]=compact('seconds','label','question');
    }
    ksort($moments,SORT_NUMERIC);
    return $notes+['moments'=>array_values($moments)];
}

/** Resolve public recording identity once for the requested batch. Use the shorter of the
 * catalog length and managed media length. A new reference invalidates old cue approval. */
function sf_artist_knowledge_recordings(array $ids): array {
    if(!$ids)return [];
    $wanted=array_fill_keys($ids,true);
    $tracks=[];$assets=[];$masters=[];
    foreach(sf_catalog() as $raw){
        $master=$raw['private_master_audio']??'';
        if(is_string($master)&&$master!=='')$masters[rawurldecode(ltrim($master,'/'))]=true;
    }
    foreach(sf_streaming_catalog(false)['tracks'] as $row){
        $id=$row['id'];
        if(!isset($wanted[$id])||!empty($row['teaser']))continue;
        $audio=$row['audio'];
        $source=$row['audio_source']??[];
        if($source){
            // Streaming only. The existing player resolves provider access at playback.
            $marker=$source;
            $audio='';
        }elseif(preg_match('/^api\/media\.php\?id=(M[A-F0-9]{20})(?:&variant=original)?$/D',$audio,$match)){
            $assets[$id]=$match[1];
            $marker=$match[1];
        }elseif(str_starts_with($audio,'api/streaming-file.php?file=')){
            $path=rawurldecode(substr($audio,strlen('api/streaming-file.php?file=')));
            if(isset($masters[$path])||!preg_match('~^(assets|uploads)/.+\.(mp3|wave?)$~iD',$path,$m))continue;
            require_once __DIR__.'/canvas-audio-core.php';
            $file=sf_canvas_audio_local_file($path,$m[1],false,true);
            if(!$file)continue;
            $marker=[$file['size'],filemtime($file['path'])];
        }else continue;
        $tracks[$id]=['title'=>$row['title'],'audio'=>$audio,'duration'=>$row['duration'],'marker'=>$marker];
    }
    if($assets){
        // No N+1 asset queries while scoring many songs. Never admit an unpublished
        // media link or a private production master just because a song is listed.
        $eligible=[];
        foreach(array_chunk(array_values(array_unique($assets)),300) as $batch){
            $slots=implode(',',array_fill(0,count($batch),'?'));
            $query=sf_db()->prepare("SELECT a.uuid,a.sha256,a.duration_seconds,l.entity_id
                FROM media_assets a JOIN media_links l ON l.asset_id=a.id
                WHERE a.uuid IN ($slots) AND a.category='audio' AND l.entity_type='track'
                AND l.role='primary_audio' AND l.public_visible=1
                AND NOT EXISTS (SELECT 1 FROM media_links p WHERE p.asset_id=a.id AND p.role IN ('master_audio','stem_audio'))");
            $query->execute($batch);
            while($asset=$query->fetch(PDO::FETCH_ASSOC)){
                $id=$asset['entity_id'];
                if(($assets[$id]??null)!==$asset['uuid'])continue;
                $eligible[$id]=true;
                $tracks[$id]['marker']=$asset['sha256'];
                $length=(int)ceil((float)$asset['duration_seconds']);
                if($length>0)$tracks[$id]['duration']=min($tracks[$id]['duration']?:$length,$length);
            }
            $query->closeCursor();
        }
        $tracks=array_diff_key($tracks,array_diff_key($assets,$eligible));
    }
    foreach($tracks as $id=>&$record){
        $record['identity']=hash('sha256',json_encode([$id,$record],JSON_THROW_ON_ERROR));
        unset($record['marker']);
    }
    unset($record);
    return $tracks;
}

/** Only the server's live catalog can establish eligibility. Caller rows supply IDs alone. */
function sf_runway_knowledge_map(array $tracks): array {
    try{
        $rows=sf_artist_knowledge_read();
        $ids=[];
        foreach($tracks as $track){
            $id=$track['id']??'';
            if(is_string($id)&&isset($rows[$id]['published']))$ids[]=$id;
        }
        $recordings=sf_artist_knowledge_recordings($ids);
    }catch(Throwable){return [];}
    $map=[];
    foreach($recordings as $id=>$track){
        $published=$rows[$id]['published'];
        if(($published['identity']??null)!==$track['identity']||empty($published['approvedAt']))continue;
        try{$notes=sf_artist_knowledge_notes($published['notes']??null,$track['duration']);}
        catch(InvalidArgumentException){continue;}
        $moments=$notes['moments'];
        $story=$notes['story']??$notes['inspiration']??$notes['meaning']??$notes['production']??$notes['versions']??'';
        $details=array_diff_key($notes,['story'=>1,'moments'=>1]);
        $map[$id]=compact('story','details','moments');
    }
    return $map;
}

function sf_runway_knowledge(array $track): array {
    $id=$track['id']??'';
    $empty=['story'=>'','details'=>[],'moments'=>[]];
    return is_string($id)?(sf_runway_knowledge_map([$track])[$id]??$empty):$empty;
}
