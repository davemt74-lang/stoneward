<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once __DIR__.'/streaming-catalog.php';
header('Cache-Control: private, no-store');
$method=$_SERVER['REQUEST_METHOD']??'GET';
if(!in_array($method,['GET','POST'],true))sf_json_response(['ok'=>false],405);
$write=$method==='POST';
$shared=!$write&&isset($_GET['public_id']);
$user=$shared?null:sf_require_user(false,$write);
$owner=(int)($user['id']??0);
$body=$write?sf_request_json():[];
if($write&&($body['owner']??null)!==$owner)
    sf_json_response(['ok'=>false,'message'=>'Your account changed. Reload your library.'],409);
$music=sf_streaming_catalog();
$allowed=array_fill_keys(array_column($music['tracks'],'id'),true);
$releases=array_fill_keys(array_column($music['releases'],'id'),true);

// The same playlist records are used by the library, the agent and the streaming view.
function sf_stream_list(array $row,array $allowed,bool $owned):array {
    $ids=array_column($row['tracks'],'id');
    $out=['id'=>'user-'.$row['id'],'title'=>$row['name'],'visibility'=>$row['visibility'],
        'ids'=>array_values(array_filter($ids,static fn($id)=>isset($allowed[$id])))];
    if($owned){
        $out['revision']=hash('sha256',json_encode($row,JSON_THROW_ON_ERROR));
        $out['canEdit']=count($ids)===count($out['ids'])&&count(array_unique($ids))===count($ids)&&count($ids)<=200;
    }
    return $out;
}
function sf_stream_activity(int $uid,string $kind,string $label,string $entity,string $id):void {
    try{sf_log_user_activity($uid,$kind,$label,$entity,$id);}
    catch(Throwable $e){error_log('Streaming activity log unavailable');}
}
try{
    if($shared){
        $id=filter_var($_GET['public_id'],FILTER_VALIDATE_INT);
        $playlist=$id>0?sf_playlist_get_public($id):null;
        if(!$playlist)sf_json_response(['ok'=>false,'message'=>'This playlist is private or unavailable.'],404);
        sf_json_response(['ok'=>true,'playlist'=>sf_stream_list($playlist,$allowed,false)]);
    }
    if(!$write){
        $privacy=sf_privacy_profile($owner);
        $historyEnabled=$privacy['listening_history_enabled'];
        $history=$historyEnabled?sf_personalization_history_page($owner,80,max(0,(int)($_GET['before']??0))):[];
        $events=[];
        foreach($history['rows']??[] as $r)if(isset($allowed[$r['track_id']]))
            $events[]=['id'=>$r['id'],'track'=>$r['track_id'],'event'=>$r['event_type'],'at'=>$r['created_at'],
                'position'=>$r['position_seconds']];
        $resume=[];
        if($historyEnabled)foreach(sf_personalization_continue_listening($owner,50) as $r)
            if(isset($allowed[$r['track_id']]))$resume[]=['track'=>$r['track_id'],'position'=>$r['position_seconds']];
        $out=['ok'=>true,'owner'=>$owner,'agentAccess'=>sf_streaming_agent_allowed($user),'historyEnabled'=>$historyEnabled,'history'=>$events,
            'personalizationEnabled'=>$privacy['personalization_enabled'],
            'resume'=>$resume,'before'=>$history['next_before_id']??null,'csrf'=>sf_user_csrf()];
        if(!isset($_GET['before'])){
            // The preference controls the listener tab. Pausing new renders
            // sitewide must not hide a listener's existing films.
            $out['film']=false;
            if($historyEnabled&&$privacy['personalization_enabled']){
                try{
                    require_once __DIR__.'/runway-hero.php';
                    $play=['user_id'=>$owner,'epoch'=>sf_listening_playback_epoch($owner)];
                    $out['film']=sf_story_settings(sf_runway_read(),$play)['film']===true;
                }catch(Throwable){ /* Keep music available if the video index is unavailable. */ }
            }
            $out['lists']=array_map(static fn($r)=>sf_stream_list($r,$allowed,true),sf_playlist_list($owner));
            $favorites=sf_personalization_favorites($owner);
            $out['likes']=array_values(array_filter(array_column($favorites['tracks'],'id'),
                static fn($id)=>isset($allowed[$id])));
            $out['albums']=array_values(array_filter(array_column($favorites['releases'],'id'),
                static fn($id)=>isset($releases[$id])));
        }
        sf_json_response($out);
    }
    $action=$body['action']??'';
    if($action==='favorite'){
        $id=$body['id']??null;
        $type=$body['type']??'track';
        if(!is_string($id)||!is_bool($body['favorite']??null)||
            !(($type==='track'&&isset($allowed[$id]))||($type==='release'&&isset($releases[$id]))))
            throw new InvalidArgumentException('Choose an available song or release.');
        $saved=sf_personalization_set_favorite($owner,$type,$id,$body['favorite']);
        sf_stream_activity($owner,$saved?'favorite_added':'favorite_removed',$saved?'Added a favorite':'Removed a favorite',$type,$id);
        sf_json_response(['ok'=>true,'favorite'=>$saved]);
    }
    if(!in_array($action,['create','edit','delete','visibility'],true))throw new InvalidArgumentException('Unknown library action.');
    $ids=$body['ids']??[];
    $title=sf_clean_text($body['title']??'',120);
    if(in_array($action,['create','edit'],true)){
        if($title===''||!is_array($ids)||!array_is_list($ids)||count($ids)>200)
            throw new InvalidArgumentException('Give the playlist a name and choose up to 200 songs.');
        foreach($ids as $id)if(!is_string($id)||!isset($allowed[$id]))throw new InvalidArgumentException('A song is no longer available.');
        if(count($ids)!==count(array_unique($ids)))throw new InvalidArgumentException('Choose each song once.');
    }
    if($action==='create'){
        $saved=sf_playlist_create($owner,$title,'','private','user',$ids);
        $pid=(int)$saved['id'];
    }else{
        if(!preg_match('/^user-([1-9][0-9]*)$/D',(string)($body['id']??''),$match))
            throw new InvalidArgumentException('Choose your playlist.');
        $pid=(int)$match[1];
        $saved=sf_playlist_mutation($owner,$pid,static function($row)use($owner,$pid,$body,$allowed,$action,$ids,$title){
            $snapshot=sf_playlist_public_payload($row,true,true);
            $list=sf_stream_list($snapshot,$allowed,true);
            if(($body['revision']??null)!==$list['revision'])throw new RuntimeException('Playlist changed.');
            if($action==='delete'){sf_playlist_delete($owner,$pid);return null;}
            if($action==='visibility'){
                if(!in_array($body['visibility']??null,['private','public'],true)||($body['confirmed']??false)!==true)
                    throw new InvalidArgumentException('Confirm playlist sharing first.');
                return sf_playlist_update($owner,$pid,$row['name'],$row['description'],$body['visibility']);
            }
            // Never remove a hidden song or duplicate by editing a filtered selection.
            $q=sf_db()->prepare('SELECT COUNT(*) FROM user_playlist_tracks WHERE playlist_id=?');
            $q->execute([$pid]);
            if(!$list['canEdit']||(int)$q->fetchColumn()!==count($list['ids']))
                throw new InvalidArgumentException('This playlist contains unavailable or repeated tracks. Edit it in the full library.');
            $items=array_column($snapshot['tracks'],'item_id','id');
            $drop=sf_db()->prepare('DELETE FROM user_playlist_tracks WHERE playlist_id=? AND id=?');
            foreach($items as $id=>$item)if(!in_array((string)$id,$ids,true))$drop->execute([$pid,$item]);
            $move=sf_db()->prepare('UPDATE user_playlist_tracks SET position=? WHERE playlist_id=? AND id=?');
            $add=sf_db()->prepare('INSERT INTO user_playlist_tracks(playlist_id,track_id,position,added_at) VALUES(?,?,?,?)');
            foreach($ids as $n=>$id){
                if(isset($items[$id]))$move->execute([$n,$pid,$items[$id]]);
                else $add->execute([$pid,$id,$n,gmdate('c')]);
            }
            return sf_playlist_update($owner,$pid,$title,$row['description'],$row['visibility']);
        });
    }
    $event=match($action){'create'=>'playlist_created','delete'=>'playlist_deleted',default=>'playlist_updated'};
    sf_stream_activity($owner,$event,'Streaming playlist '.$action,'playlist',(string)$pid);
    sf_json_response(['ok'=>true,'playlist'=>$saved?sf_stream_list($saved,$allowed,true):null]);
}catch(InvalidArgumentException $e){
    sf_json_response(['ok'=>false,'message'=>$e->getMessage()],422);
}catch(RuntimeException $e){
    sf_json_response(['ok'=>false,'message'=>'Your library changed. Reload to get the latest version.'],409);
}
