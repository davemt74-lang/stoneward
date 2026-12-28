<?php
// php tests/vp3-managed-full-copy.php ../vp3 --hosted --mapping
if(PHP_SAPI!=='cli'||!defined('SF_ROOT')||!str_starts_with(SF_ROOT,sys_get_temp_dir().'/sf-managed-vp3-'))exit;
(static function()use($post,$pdo,$inventory,$singles,$batch,&$uploads,&$albumTransfers,$releases,$ctx){
    $first=$singles[0]['id'];$second=$singles[1]['id'];
    $rows=array_column($inventory['tracks'],null,'track_id');
    $a=$rows[$first];$b=$rows[$second];
    managedCheck(count($rows)===43&&$a['hosted']&&$a['can_refresh']&&$a['published']['status']==='published'
        &&$a['published']['album_id']>0&&$a['published']['album_id']===$b['published']['album_id']
        &&$a['published']['artwork_source']==='song'&&$b['published']['artwork_source']==='album',
        '43 exclusive-host reviews remain stable and return the actual native album ID');
    $owner=music_provider_v1_manager($pdo,1,11);
    $cards=static fn()=>music_hosting_cards_v1($pdo,$owner,0,2);
    $songs=static fn()=>array_column($cards()[0]['songs'],null,'title');
    $card=$songs();
    $one=$card[$a['title']];$two=$card[$b['title']];
    managedCheck(count($card)===43&&$one['artist']==='Test artist'&&$one['track_number']===2&&$one['album']==='Mapped release'
        &&$one['artwork']==='song'&&$one['song_photo']>0&&$one['album_photo']>0&&$one['song_photo']!==$one['album_photo']
        &&$one['album_photo']===$two['album_photo']&&$two['artwork']==='album'&&$two['song_photo']===0,
        'One private VP3 Chat card resolves native album IDs, direct and inherited photos, artist and order for 43 recordings');
    $page=sf_vp3_music_action(['action'=>'catalog','offset'=>0,'search'=>'Managed song 1'],1,$ctx);
    $item=array_column($page['items'],null,'recording_id')[$batch[$first]];
    managedCheck($item['metadata']['album']==='Mapped release'&&$item['album_description']==='Our album description'
        &&$item['album_release_date']==='2024-02-29'&&$item['artwork_source']==='song'&&$item['track_number']===2
        &&$item['album_artwork']['url']===$item['artwork']['url'].'&kind=album','The VP3 import tab gets separate song and album previews');
    $catalog=sf_catalog(true);
    $public=array_column(sf_streaming_catalog(false,false)['tracks'],null,'id');
    managedCheck($public[$first]['artwork']===$singles[0]['artwork']&&$public[$second]['artwork']==='assets/images/catalog/album.png',
        'Public playback keeps the direct song image and inherits the release cover only as fallback');
    $connection=sf_vp3_music_read_state()['connection'];
    $native=$item;
    unset($native['source_key'],$native['origin_asset_id'],$native['origin_sha256']);
    $native['metadata']['iswc']='T1234567890';
    $native['metadata']['explicit_content']='yes';
    $group=[];
    foreach([[51,7],[85,2],[51,1]] as [$albumId,$position]){
        $group[]=['recording_id'=>music_song_metadata_v1_uuid(),'album_id'=>$albumId,'track_number'=>$position]+$native;
    }
    $ids=array_column($group,'recording_id');
    $stage=sf_vp3_music_stage([],[],$group,$connection,$ids);
    $managed=$stage['catalog'];
    $m=$managed[0]['metadata'];
    managedCheck($m['iswc']==='T1234567890'&&$m['explicit']===true&&$m['words_by']==='Writer'&&$m['music_by']==='Composer'
        &&$m['writers']===$item['metadata']['writers']&&$managed[0]['album_genre']==='Folk'&&$managed[0]['album_type']==='album'
        &&$managed[0]['album_artwork']===$item['album_artwork']['url']&&$managed[0]['artwork']===$item['artwork']['url']
        &&$managed[0]['release_date']==='2024-02-29'&&$managed[0]['track_number']===7&&$managed[1]['vp3_album_id']===85,
        'Native import preserves distinct roles, explicit flag, ISWC, classifications, dates and artwork');
    try{
        sf_write_json(SF_ROOT.'/data/catalog.json',array_merge($catalog,$managed));sf_catalog(true);
        $projection=sf_streaming_catalog(false,false);$public=array_column($projection['tracks'],null,'id');
        $releasesById=array_column($projection['releases'],null,'id');
        $rid=$public[$managed[0]['id']]['releaseId'];
        $rid2=$public[$managed[1]['id']]['releaseId'];
        managedCheck($rid!=='album-a'&&$rid2!=='album-a'&&$rid!==$rid2
            &&$releasesById[$rid]['ids']===[$managed[2]['id'],$managed[0]['id']]
            &&sf_seo_public_release($rid)['track_ids']===$releasesById[$rid]['ids']
            &&sf_seo_public_track($managed[1]['id'])['_release']['id']===$rid2,
            'Same-title VP3 albums stay separate from each other and a local namesake, in native order');
        $managed[0]['metadata']['music_by']='Editorial credit';
        foreach($group as $i=>$g)if($g['album_id']===51)$group[$i]['metadata']['album']='Retitled';
        $again=sf_vp3_music_stage($managed,$stage['imports'],$group,$connection,$ids)['catalog'];
        managedCheck($again[0]['metadata']['music_by']==='Editorial credit'&&$again[0]['release']==='Retitled'
            &&sf_vp3_import_album($again[0])['id']===$rid,'Native refresh preserves local edits and stable album identity after rename');
    }finally{
        sf_write_json(SF_ROOT.'/data/catalog.json',$catalog);sf_catalog(true);
    }
    $refresh=static fn($row,$params=[])=>$post('refresh_mapping',$params+['confirmed'=>true,'track_id'=>$row['track_id'],
        'revision'=>$row['revision'],'mapping_review'=>$row['mapping_review']??'']);
    $read=static fn()=>array_column($post('publish_catalog')['tracks'],null,'track_id');
    $cover=SF_ROOT.'/assets/images/catalog/album.png';
    rename($cover,$cover.'.held');
    try{
        $unreadable=$read()[$second];
        managedCheck(!empty($unreadable['mapping_block'])&&$unreadable['art_action']==='unavailable',
            'Unreadable local image is reported separately from explicit inheritance');
        managedReject(fn()=>$refresh($b),'song_changed');
        managedReject(fn()=>$refresh($unreadable),'mapping_review_required');
        managedCheck($songs()[$b['title']]['album_photo']===$two['album_photo'],'A missing file after review cannot remove valid VP3 artwork');
    }finally{rename($cover.'.held',$cover);}
    $more=['id'=>'extra-placement','title'=>'Other release','state'=>'published','type'=>'single','track_ids'=>[$first]];
    sf_write_json(SF_ROOT.'/data/releases.json',[...$releases,$more]);
    try{
        $ambiguous=$read()[$first];
        managedCheck(count($ambiguous['placements'])===2&&!empty($ambiguous['mapping_block']),'Multiple placements require a primary release');
        managedReject(fn()=>$refresh($ambiguous),'mapping_review_required');
        $selection=['track_id'=>$first,'revision'=>$ambiguous['revision']];
        managedReject(fn()=>$post('set_primary',$selection+['release_id'=>'not-a-member']),'invalid_request');
        $post('set_primary',$selection+['release_id'=>'extra-placement']);
        $placed=$read()[$first];
        managedCheck($placed['primary']==='extra-placement'&&$placed['album']['title']==='Other release'&&$placed['track_number']===1
            &&empty($placed['mapping_block'])&&sf_track_map()[$first]['release_id']==='album-a',
            'Primary release and track order change in Connect only');
    }finally{sf_write_json(SF_ROOT.'/data/releases.json',$releases);}
    $legacyId=$singles[2]['id'];
    $renamed=sf_streaming_catalog(false,false);
    foreach($renamed['tracks'] as &$t)if($t['releaseId']===''&&$t['release']==='Local collection')$t['release']='Renamed collection';
    unset($t);
    $renamed=sf_vp3_mapping_context($releases,$renamed,sf_vp3_music_read_state());
    managedCheck(sf_vp3_mapping_album_key($renamed['songs'][$legacyId])===$rows[$legacyId]['album']['source_key']
        &&$renamed['songs'][$legacyId]['release']==='Renamed collection','Legacy release rename retains the accepted site-scoped key');
    $post('set_artwork',['target'=>'song','track_id'=>$first,'revision'=>$a['revision'],'use_album'=>'1']);
    managedReject(fn()=>$refresh($a),'song_changed');
    $changed=$read()[$first];
    managedReject(fn()=>$refresh($changed,['mapping_review'=>str_repeat('0',64)]),'publication_conflict');
    $receipt=$refresh($changed);
    managedCheck($receipt['published']['status']==='published'&&$receipt['published']['artwork_source']==='album'
        &&$receipt['published']['recording_id']===$batch[$first]&&$refresh($changed)===$receipt
        &&$songs()[$a['title']]['artwork']==='album','Review, conflict checks, direct-to-album fallback and idempotent retry keep the recording identity');
    file_put_contents(SF_ROOT.'/assets/images/catalog/album.png',managedImage(130));
    $releases[0]['description']='Changed description';
    sf_write_json(SF_ROOT.'/data/releases.json',$releases);
    $updated=$read();
    managedCheck(in_array($b['title'],$updated[$first]['affected_tracks']??[],true)&&in_array('Album cover',array_column($updated[$first]['differences'],0),true),
        'Review lists affected album inheritors, including unselected songs');
    foreach([$first,$second] as $id){
        $reply=$refresh($updated[$id]);
        managedCheck($reply['published']['album_id']===$a['published']['album_id']&&$reply['published']['recording_id']===$batch[$id],
            'Metadata and album cover sync preserve both native album and song IDs');
    }
    managedCheck($albumTransfers===2,'Replacement album cover is sent once, even when all songs refresh');
    $after=$songs();
    managedCheck($after[$a['title']]['album_photo']!==$one['album_photo']&&$after[$a['title']]['album_photo']===$after[$b['title']]['album_photo']
        &&$uploads===43&&count($after)===43&&count($cards())===1,'Updated art reaches the same Chat card without another audio upload or duplicate post');
    $q=$pdo->prepare('UPDATE artist_catalog_tracks_v181 SET title=? WHERE id=? AND workspace_id=1');
    $q->execute(['Native edit',$a['published']['catalog_track_id']]);
    try{
        $conflict=$read()[$first];
        $edited=array_column($post('sync_inventory')['items'],null,'id')[$first];
        managedCheck($edited['metadata_conflict']&&$edited['mapping']['changed']&&$edited['hosting_verified']&&$edited['ready'],
            'A native title edit requires metadata review without reducing verified playback readiness');
        managedCheck(!$conflict['can_refresh']&&$conflict['published']['metadata_state']==='native_changed'
            &&$conflict['published']['audio_status']==='published'&&in_array(['Song','Native edit',$a['title']],$conflict['differences'],true),
            'Published audio stays distinct from a native metadata conflict and Admin shows both values');
        $badProof=['transport'=>static function($url,$method,$body,$bearer,$upload)use($ctx,$batch,$first){
            $response=$ctx['transport']($url,$method,$body,$bearer,$upload);
            if($body['action']==='publish.inventory'){
                foreach($response['body']['items'] as &$row)if($row['id']===$batch[$first])$row['hosting_proof']=null;
                unset($row);
            }
            return $response;
        }]+$ctx;
        $sync=sf_vp3_music_action(['action'=>'sync_inventory','expected_revision'=>sf_vp3_music_read_state()['revision']],1,$badProof);
        $missing=array_column($sync['items'],null,'id')[$first];
        managedCheck(!$missing['hosting_verified']&&!$missing['ready'],'A lost VP3 hosting proof immediately removes readiness even with a valid cached marker');
        managedReject(fn()=>$refresh($conflict,['mapping_review'=>str_repeat('0',64)]),'publication_conflict');
    }finally{$q->execute([$a['title'],$a['published']['catalog_track_id']]);}
})();
