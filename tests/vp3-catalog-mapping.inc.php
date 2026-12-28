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
    $refresh=static fn($row,$params=[])=>$post('refresh_mapping',$params+['confirmed'=>true,'track_id'=>$row['track_id'],
        'revision'=>$row['revision'],'mapping_review'=>$row['mapping_review']]);
    $read=static fn()=>array_column($post('publish_catalog')['tracks'],null,'track_id');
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
    foreach([$first,$second] as $id){
        $reply=$refresh($updated[$id]);
        managedCheck($reply['published']['album_id']===$a['published']['album_id']&&$reply['published']['recording_id']===$batch[$id],
            'Metadata and album cover sync preserve both native album and song IDs');
    }
    managedCheck($albumTransfers===2,'Replacement album cover is sent once, even when all songs refresh');
    $after=$songs();
    managedCheck($after[$a['title']]['album_photo']!==$one['album_photo']&&$after[$a['title']]['album_photo']===$after[$b['title']]['album_photo']
        &&$uploads===43&&count($after)===43&&count($cards())===1,'Updated art reaches the same Chat card without another audio upload or duplicate post');
})();
