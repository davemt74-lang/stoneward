<?php
declare(strict_types=1);
require_once __DIR__.'/streaming-releases.php';

function sf_stream_art(mixed $value): string {
    if(is_array($value))$value=$value['cover']??'';
    return is_string($value)?trim($value):'';
}

/** Only short public classification tags are needed by the station picker. */
function sf_stream_tags(mixed ...$values): array {
    $tags=[];
    foreach($values as $value)foreach((array)$value as $raw){
        if(!is_string($raw))continue;
        foreach(explode(',',$raw) as $item){
            $tag=sf_clean_text($item,64);
            if($tag!=='')$tags[strtolower($tag)]=$tag;
            if(count($tags)>=12)break 3;
        }
    }
    return array_values($tags);
}

/** Preserve release order and project only public display fields, never production originals. */
function sf_streaming_catalog(bool $includePlaylists=true,bool $resolveLocalLinks=true): array {
    $releases=[];$published=[];$byTitle=[];$allTitles=[];$tracks=[];$ids=[];$memberships=[];$albumGenres=[];
    foreach(sf_seo_release_rows() as $row){
        $title=(string)($row['title']??'');
        $allTitles[$title]=true;
        if(($row['state']??'published')!=='published'||($row['public_visible']??true)===false)continue;
        $id=(string)($row['id']??'');
        if($id==='')continue;
        $byTitle[$title]=$id;
        $albumGenres[$id]=$row['genre']??'';
        $published[$id]=['id'=>$id,'title'=>$title,'artwork'=>sf_stream_art($row['artwork']??''),
            'type'=>(string)($row['type']??'album'),'date'=>(string)($row['release_date']??''),
            'featured'=>(string)($row['featured_track_id']??''),'ids'=>array_map('strval',(array)($row['track_ids']??[]))];
        foreach($published[$id]['ids'] as $member)$memberships[$member][]=$id;
    }
    $linked=[];
    if($resolveLocalLinks&&defined('SF_ROOT')&&is_file(SF_ROOT.'/storage/vp3-music/state.json')){
        require_once __DIR__.'/vp3-music-core.php';
        try{
            if(!function_exists('sf_guest_preview_required')||!sf_guest_preview_required())
                $linked=sf_vp3_music_local_links(sf_vp3_music_read_state());
        }catch(Throwable){$linked=[];} // A provider outage must not take the local library offline.
    }
    $vp3Order=[];
    foreach(sf_public_catalog() as $track){
        $id=(string)($track['id']??'');
        if($id===''||isset($ids[$id])||!sf_track_has_playable_source($track))continue;
        $title=trim((string)($track['release']??''));
        $rid=(string)($track['release_id']??'');
        // Imported albums are virtual releases. Keep them out of the local title index
        // and out of the artist's releases file, even when two public titles coincide.
        $imported=sf_vp3_import_album($track);
        if($imported){
            $rid=$imported['id'];
            $published[$rid]??=['id'=>$rid,'title'=>$title,'artwork'=>sf_stream_art($imported['artwork']),
                'type'=>$imported['type'],'date'=>$imported['release_date'],
                'description'=>$imported['description'],'featured'=>'','ids'=>[]];
            $albumGenres[$rid]=$imported['genre'];
            $vp3Order[$rid][$id]=(int)($track['track_number']??0)?:PHP_INT_MAX;
        }elseif($rid===''&&$title!=='')$rid=$byTitle[$title]??'';
        if(($rid!==''&&!isset($published[$rid]))||($rid===''&&$title!==''&&isset($allTitles[$title])))continue;
        // The release builder can add an existing single without rewriting its original release_id.
        // Prefer the saved track sequence over legacy labels, after enforcing visibility above.
        $owners=$memberships[$id]??[];
        if(!$imported&&$owners&&!in_array($rid,$owners,true)){
            $named=$byTitle[$title]??'';
            if(in_array($named,$owners,true))$rid=$named;
            elseif(!in_array($rid,$owners,true))$rid=$owners[0];
        }
        $album=$published[$rid]??null;
        $audio=(string)($track['audio']??'');
        if(!sf_track_has_vp3_playback($track)){
            if($audio===($track['private_master_audio']??null))continue;
            if(preg_match('~^/?(assets|uploads)/.+\.(mp3|wav|wave)$~iD',$audio)){
                $audio='api/streaming-file.php?file='.rawurlencode(rawurldecode(ltrim($audio,'/')));
            }
        }
        $m=$track['metadata']??[];
        $t=['id'=>$id,'artist'=>sf_clean_text(($m['performing_artist']??'')?:($m['artist_display']??$track['artist']??''),240),'title'=>(string)($track['title']??$id),'duration'=>max(0,(int)($track['duration']??0)),
            'release'=>$album['title']??$title,'releaseId'=>$rid,'date'=>($album['date']??'')?:($track['release_date']??$track['year']??''),
            'artwork'=>sf_stream_art($track['artwork']??'')?:($album['artwork']??''),'audio'=>$audio];
        if($imported)$t['trackNumber']=(int)($track['track_number']??0);
        $t['genres']=sf_stream_tags($m['genre']??'',$track['genre']??'',$m['subgenre']??'',$track['subgenre']??'',$albumGenres[$rid]??'');
        $t['moods']=sf_stream_tags($track['mood']??[]);
        if(count($owners)>1)$t['songArtwork']=sf_stream_art($track['artwork']??'');
        if(sf_track_has_vp3_playback($track)){
            $t['audio']='';$t['audio_source']=$track['audio_source'];
            if(sf_track_is_vp3_hosted($track))$t['vp3_hosted']=true;
        }
        elseif(isset($linked[$id])&&($source=sf_vp3_music_linked_source($track,$linked,true))){
            $t['audio']='';$t['audio_source']=$source;
        }
        $tracks[]=$t;$ids[$id]=true;
        if($rid!=='')$published[$rid]['ids'][]=$id;
    }
    foreach($published as $release){
        $release['ids']=array_values(array_filter(array_unique($release['ids']),fn($id)=>isset($ids[$id])));
        if(isset($vp3Order[$release['id']])){
            $order=$vp3Order[$release['id']];
            usort($release['ids'],static fn($a,$b)=>[$order[$a]??PHP_INT_MAX,$a]<=>[$order[$b]??PHP_INT_MAX,$b]);
        }
        if($release['ids'])$releases[]=$release;
    }
    $artist=[];
    if(!$includePlaylists)return compact('tracks','releases','artist');
    try{
        // The approval inventory enforces current publication, owner and revision checks.
        require_once __DIR__.'/canvas-playlists-core.php';
        sf_canvas_playlists_ensure_schema();
        if(sf_db()->query("SELECT 1 FROM canvas_artist_playlists WHERE status='published' LIMIT 1")->fetchColumn()){
            foreach(sf_canvas_playlists_inventory(0) as $list){
                $songs=[];
                foreach($list['items'] as $item)if($item['available']&&isset($ids[$item['track_id']]))$songs[]=$item['track_id'];
                if($songs)$artist[]=['id'=>$list['ref'],'title'=>$list['title'],'ids'=>$songs];
            }
        }
    }catch(Throwable $e){error_log('Streaming artist playlists unavailable: '.get_class($e));}
    return compact('tracks','releases','artist');
}
