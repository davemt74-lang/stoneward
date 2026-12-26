<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** Public text is source material only. Leave out markup, links and contact details. */
function sf_runway_song_plain(string $text): string {
    $text=strip_tags(html_entity_decode($text,ENT_QUOTES|ENT_HTML5,'UTF-8'));
    $text=preg_replace('~(?:https?://|www\.)\S+|\S+@\S+~iu','',$text)??'';
    $text=preg_replace('/[\x00-\x09\x0B-\x1F\x7F\p{Cf}]+/u',' ',$text)??'';
    return trim($text);
}

/** For offline fallback only, look for literal imagery shared by two distinct approved texts.
 * Never pass through a lyric fragment or infer anything about the listener from it. */
function sf_runway_shared_image(array $brief): string {
    $current=$brief['lyrics']??'';
    if($current===''||empty($brief['recent_lyrics']))return '';
    $others=implode("\n",array_diff($brief['recent_lyrics'],[$current]));
    foreach([
        'water'=>'oceans?|rivers?|water|lakes?|seas?|tides?|waves?',
        'a road'=>'roads?|highways?|freeways?',
        'rain'=>'rain|raindrops?|rainstorms?',
        'the night sky'=>'stars?|moon|moonlight|starlight',
        'a doorway'=>'doors?|doorways?',
        'fire'=>'fires?|flames?|embers?',
        'a train'=>'trains?|railways?|railroads?',
        'a window'=>'windows?|windowpanes?',
        'a storm'=>'storms?|thunder|lightning',
        'a sunrise'=>'sunrise|dawn|daybreak',
        'a sunset'=>'sunset|dusk|sundown',
        'a letter'=>'letters?|postcards?',
        'a mirror'=>'mirrors?|looking glass',
        'a photograph'=>'photographs?|photos?|snapshots?',
        'a mountain'=>'mountains?|mountaintops?',
    ] as $image=>$terms){
        $pattern='/\b(?:'.$terms.')\b/iu';
        if(preg_match($pattern,$current)&&preg_match($pattern,$others))return $image;
    }
    return '';
}

/** Use the streaming Songbook or the player's approved timed lines for this recording. */
function sf_runway_public_lyrics(string $id,bool $recent=false): string {
    $book=sf_songbook_public_payload($id);
    $lines=[];
    foreach($book['sections']??[] as $section){
        $lines[]=implode("\n",array_column($section['lines'],'text'));
    }
    if(!$lines){
        require_once __DIR__.'/song-moments-core.php';
        foreach(sf_song_moments_public($id) as $moment){
            if($moment['kind']==='lyric'&&$moment['lyric_state']==='approved')$lines[]=$moment['body'];
        }
    }
    $text=sf_runway_song_plain(implode("\n",$lines));
    // Keep the full arc up to 4,000 characters (1,500 for comparison tracks).
    // Cut on Unicode character boundaries with room for two excerpt markers.
    $limit=$recent?1500:4000;
    $count=preg_match_all('/.{1,50}/us',$text,$parts);
    if($count===false)return '';
    if($count*50<=$limit)return $text;
    $blocks=$parts[0];
    $span=intdiv($limit-6,150);
    return implode("\n…\n",[
        implode('',array_slice($blocks,0,$span)),
        implode('',array_slice($blocks,intdiv($count-$span,2),$span)),
        implode('',array_slice($blocks,-$span)),
    ]);
}

/** Choose a short, exact title from the playable projection. Recent track IDs stay on this server. */
function sf_runway_related_song(array $track,array $tracks,array $recent): string {
    $release=$track['releaseId']??'';
    $tags=static fn(array $values):array=>array_diff(array_map('strtolower',$values),['','unknown','other','n/a']);
    $moods=$tags($track['moods']??[]);
    $genres=$tags($track['genres']??[]);
    $best=null;$choice='';
    foreach($tracks as $candidate){
        $id=$candidate['id'];
        $title=trim($candidate['title']??'');
        if($id===$track['id']||$title===$id||strcasecmp($title,trim($track['title']))===0
            ||!preg_match('/\A.{1,26}\z/u',$title)||count(preg_split('/\s+/u',$title))>4
            ||sf_runway_song_plain($title)!==$title||preg_match('/[<>{}\[\]@]/u',$title))continue;
        $sameRelease=$release!==''&&($candidate['releaseId']??'')===$release;
        $overlap=count(array_intersect($moods,$tags($candidate['moods']??[])))
            +count(array_intersect($genres,$tags($candidate['genres']??[])));
        if(!$sameRelease&&!$overlap)continue;
        $rank=[!isset($recent[$id]),$sameRelease,$overlap];
        if($best===null||$rank>$best){$best=$rank;$choice=$title;}
    }
    return $choice;
}

/** A true flag represents a qualifying listen. Return only distinct text in a non-chronological order. */
function sf_runway_recent_lyrics(string $current,array $tracks,array $recent): array {
    $checked=0;$texts=[];
    foreach($recent as $key=>$eligible){
        $id=(string)$key;
        if($eligible!==true||$id===$current||($tracks[$id]['id']??null)!==$id)continue;
        if(++$checked>5)break;
        try{$text=sf_runway_public_lyrics($id,true);}
        catch(Throwable){continue;}
        if($text===''||in_array($text,$texts,true))continue;
        $texts[]=$text;
        if(count($texts)===3)break;
    }
    sort($texts,SORT_STRING);
    return $texts;
}

/** Supply the current sf_streaming_catalog(false) tracks indexed by ID, never the editing catalog. */
function sf_runway_song_context(array $track,array $tracks,array $recent=[]): array {
    $id=$track['id']??'';
    if($id===''||!isset($tracks[$id])||$tracks[$id]['id']!==$id)return [];
    $context=[];
    try{
        $lyrics=sf_runway_public_lyrics($id);
        if($lyrics!=='')$context['lyrics']=$lyrics;
    }catch(Throwable){/* An unavailable lyrics store must not block the rest of the brief. */}
    try{
        foreach(sf_story_for_entity('track',$id,true) as $story){
            if($story['entry_type']!=='track_story'||$story['entity_id']!==$id)continue;
            $text=sf_runway_song_plain($story['summary']);
            if($text==='')$text=sf_runway_song_plain($story['body_text']);
            if(preg_match('/\A.{1,320}/us',$text,$excerpt)){
                $context['song_note']=rtrim($excerpt[0]);
                break;
            }
        }
    }catch(Throwable){/* Storytelling is optional. */}
    $comparisons=sf_runway_recent_lyrics($id,$tracks,$recent);
    if($comparisons)$context['recent_lyrics']=$comparisons;
    $related=sf_runway_related_song($tracks[$id],$tracks,$recent);
    if($related!=='')$context['related_song']=$related;
    return $context;
}
