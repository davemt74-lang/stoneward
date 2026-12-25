<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once __DIR__.'/streaming-catalog.php';

header('Cache-Control: private, no-store');
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET')sf_json_response(['ok'=>false],405);
$id=is_string($_GET['track_id']??null)?sf_clean_text($_GET['track_id'],160):'';
if($id===''||!in_array($id,array_column(sf_streaming_catalog(false)['tracks'],'id'),true))
    sf_json_response(['ok'=>false,'message'=>'This song is unavailable.'],404);

// Only the existing public Songbook projection can authorize lyric text.
// Never send the editor record, annotation notes, rights metadata or hidden language names.
$track=sf_songbook_track($id);
$book=sf_songbook_public_payload($id);
$sections=[];$translations=[];$credits=[];
if($book){
    foreach($book['sections'] as $section){
        $sections[]=['label'=>$section['label'],'text'=>implode("\n",array_column($section['lines'],'text'))];
    }
    foreach($track['lyrics_translations']??[] as $row){
        if(sf_songbook_approved_version($track,$row))
            $translations[]=['language'=>$row['language'],'text'=>$row['text']];
    }
}
// Catalog credits are display strings. Respect the artist's Songbook visibility choice too.
$settings=sf_songbook_get($id);
if(!$settings||$settings['show_credits']){
    foreach((array)($track['credits']??[]) as $credit){
        if(is_string($credit)&&trim($credit)!=='')$credits[]=trim($credit);
    }
    foreach($book['credits']??[] as $row){
        $combined='Words and music by '.$row['value'];
        if($row['label']!=='Publisher'&&in_array($combined,$credits,true))continue;
        $credits[]=$row['label'].' '.$row['value'];
    }
}
sf_json_response(['ok'=>true,'track_id'=>$id,'sections'=>$sections,
    'language'=>$book['language']??null,'translations'=>$translations,'credits'=>array_values(array_unique($credits))]);
