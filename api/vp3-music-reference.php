<?php
declare(strict_types=1);

/** A protected file cannot become ordinary media by changing its name. */
function sf_vp3_protected_file(string $path): bool {
    if($path===''||!is_file($path))return true;
    $magic=@file_get_contents($path,false,null,0,4);
    return $magic===false || in_array($magic,['VP3M','VP3P','VP3B','VP3L','VP3U'],true);
}


/** This decision must survive loss of the connection, selection, or private state file.
 * A malformed binding can never make the retained local copy playable again. */
function sf_track_is_vp3_hosted(array $track): bool {
    return isset($track['vp3_hosted']);
}
/** Imported streams have different commerce rights from a locally owned, VP3-hosted recording. */
function sf_track_is_vp3_source(array $track): bool {
    return !sf_track_is_vp3_hosted($track) && (
        (is_array($track['audio_source']??null)&&($track['audio_source']['kind']??null)==='vp3')
        ||($track['audio_publishing_mode']??null)==='vp3_stream_only');
}
/** Stable public identity for a native VP3 release. A locally placed track keeps
 * its artist's explicit placement and publication controls. */
function sf_vp3_import_album(array $track):?array {
    if(!empty($track['release_id'])||!sf_track_is_vp3_source($track)||empty($track['vp3_album_id'])
        ||!sf_track_has_playable_source($track))return null;
    $identity=$track['audio_source']['installation_id'].':'.(int)$track['vp3_album_id'];
    return ['id'=>'vp3-album-'.substr(hash('sha256',$identity),0,32),'title'=>$track['release']??'',
        'genre'=>$track['album_genre']??'','artwork'=>['cover'=>$track['album_artwork']??''],
        'type'=>($track['album_type']??'')?:'album','release_date'=>$track['release_date']??'',
        'description'=>$track['album_description']??''];
}

function sf_track_has_vp3_playback(array $track): bool {
    return sf_track_is_vp3_hosted($track)||sf_track_is_vp3_source($track);
}

/** Compare catalog metadata only. Never stat, inspect or decode retained audio here. */
function sf_vp3_local_audio_keys(array $track,bool $master=false): array {
    $keys=[];
    $id=$track[$master?'media_private_master_asset':'media_primary_asset']??null;
    if(is_numeric($id)&&(int)$id>0)$keys['id:'.(int)$id]=true;
    $ref=$track[$master?'private_master_audio':'audio']??'';
    if(is_string($ref)&&$ref!==''){
        $url=parse_url($ref);
        $path=ltrim(rawurldecode($url['path']??''),'/');
        if($path==='api/media.php'){
            parse_str($url['query']??'',$q);
            if(is_string($q['id']??null))$keys[ctype_digit($q['id'])?'id:'.(int)$q['id']:'uuid:'.strtoupper($q['id'])]=true;
        }elseif($path!==''){
            $keys['path:'.$path]=true;
        }
    }
    return $keys;
}
function sf_vp3_hosted_alias_conflict(array $track,array $catalog): bool {
    $keys=sf_vp3_local_audio_keys($track);
    if(!$keys||array_intersect_key($keys,sf_vp3_local_audio_keys($track,true)))return true;
    $seen=false;
    foreach($catalog as $other){
        if(!is_array($other))continue;
        if((string)($other['id']??'')===(string)($track['id']??'')){
            if($seen)return true;
            $seen=true;continue;
        }
        if(array_intersect_key($keys,sf_vp3_local_audio_keys($other)+sf_vp3_local_audio_keys($other,true)))return true;
    }
    return false;
}
// One catalog snapshot for bulk admin audits. Never cache across catalog changes.
function sf_vp3_hosted_media_index(array $catalog): array {
    $keys=[];
    foreach($catalog as $row){
        if(is_array($row)&&sf_track_is_vp3_hosted($row))
            $keys+=sf_vp3_local_audio_keys($row)+sf_vp3_local_audio_keys($row,true);
    }
    return $keys;
}
function sf_vp3_index_has_media(array $keys,array $asset): bool {
    return isset($keys['id:'.(int)($asset['id']??0)])||isset($keys['uuid:'.strtoupper((string)($asset['uuid']??''))]);
}
function sf_vp3_hosted_local_media(mixed $asset,?array $catalog=null): bool {
    if(!is_array($asset)){
        $id=$asset;
        if(!is_int($id)&&!is_string($id))return false;
        $asset=function_exists('sf_media_asset')?sf_media_asset($id):null;
        $asset??=is_numeric($id)?['id'=>(int)$id]:['uuid'=>$id];
    }
    $keys=['id:'.(int)($asset['id']??0)=>true,'uuid:'.strtoupper((string)($asset['uuid']??''))=>true];
    foreach($catalog??sf_catalog() as $row){
        if(is_array($row)&&sf_track_is_vp3_hosted($row)&&
           array_intersect_key($keys,sf_vp3_local_audio_keys($row)+sf_vp3_local_audio_keys($row,true)))return true;
    }
    return false;
}
function sf_vp3_hosted_local_path(string $path,?array $catalog=null): bool {
    $key='path:'.ltrim($path,'/');
    foreach($catalog??sf_catalog() as $row){
        if(is_array($row)&&sf_track_is_vp3_hosted($row)&&
           (isset(sf_vp3_local_audio_keys($row)[$key])||isset(sf_vp3_local_audio_keys($row,true)[$key])))return true;
    }
    return false;
}
/** Visibility and current provider access remain caller/resolver checks. */
function sf_track_has_playable_source(array $track): bool {
    if(!sf_track_has_vp3_playback($track))return is_string($track['audio']??null)&&trim($track['audio'])!=='';
    if(is_array($track['vp3_hosted']??null))$track=sf_public_track_projection($track);
    $source=$track['audio_source']??null;
    if(!is_array($source)||($source['kind']??null)!=='vp3'||($track['vp3_availability']??null)!=='ready')return false;
    foreach(['installation_id','site_id','recording_id'] as $field)
        if(!is_string($source[$field]??null)||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$source[$field]))return false;
    return true;
}
function sf_public_track_projection(array $track): array {
    unset($track['lyrics'],$track['lyrics_translations']);
    unset($track['vp3_connection'],$track['vp3_import'],$track['vp3_receipt'],$track['vp3_journal']);
    if(!sf_track_has_vp3_playback($track))return $track;
    $hosted=sf_track_is_vp3_hosted($track);
    $source=$hosted&&is_array($track['vp3_hosted'])?$track['vp3_hosted']:($track['audio_source']??[]);
    $safe=['kind'=>'vp3'];
    foreach(['installation_id','site_id','recording_id'] as $field){
        $value=$source[$field]??null;
        $safe[$field]=is_string($value)&&preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$value)?$value:'';
    }
    $track['audio_source']=$safe;$track['audio']='';
    unset($track['private_master_audio'],$track['media_primary_asset'],$track['media_private_master_asset']);
    if($hosted){
        $track['vp3_hosted']=true;
        $track['vp3_availability']=!empty($source['activation_pending'])||in_array('',$safe,true)?'unavailable':'ready';
    }else{
        $track['audio_publishing_mode']='vp3_stream_only';
        $track['digital_purchase_enabled']=false;$track['podEligible']=false;$track['price']=0;$track['vinyl_license_packages']=[];
    }
    return $track;
}
