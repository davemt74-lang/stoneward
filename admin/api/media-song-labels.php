<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once SF_ROOT.'/api/agent-song-intake.php';

/** Admin-only lookup. Do not copy song or private draft metadata into public assets. */
function sf_admin_audio_index(int $owner):array {
    $labels=[];$tracks=[];$byUrl=[];
    $add=static function(int $asset,string $title,string $role,string $track='',string $draft='')use(&$labels):void{
        if($asset<1||$title==='')return;
        $labels[$asset]??=['titles'=>[],'song_role'=>$role];
        if(!in_array($title,$labels[$asset]['titles'],true))$labels[$asset]['titles'][]=$title;
        if($track!=='')$labels[$asset]['catalog_track_id']??=$track;
        if($draft!=='')$labels[$asset]['song_draft_id']??=$draft;
    };
    foreach(sf_catalog() as $row){
        $id=(string)($row['id']??'');$title=trim((string)($row['title']??''));
        if($id===''||$title==='')continue;
        $primary=(int)($row['media_primary_asset']??0);
        $master=(int)($row['media_private_master_asset']??0);
        $tracks[$id]=[$title,$primary,$master];
        $add($master,$title,'Private master',$id);
        $add($primary,$title,$master?'Listening copy':'Catalog audio',$id);
        if(!$primary&&preg_match('~^/?api/media\.php\?id=([a-zA-Z0-9_-]+)(?:&|$)~',(string)($row['audio']??''),$m))
            $byUrl[$m[1]][]=$id;
    }
    // Earlier Catalog versions sometimes stored the managed URL or a media link alone.
    if($byUrl){
        foreach(sf_db()->query("SELECT id,uuid FROM media_assets WHERE category='audio'") as $asset){
            foreach($byUrl[$asset['uuid']]??[] as $id){
                $tracks[$id][1]=(int)$asset['id'];
                $add((int)$asset['id'],$tracks[$id][0],$tracks[$id][2]?'Listening copy':'Catalog audio',$id);
            }
        }
    }
    $links=sf_db()->query("SELECT asset_id,entity_id,role FROM media_links WHERE entity_type='track'
        AND role IN ('primary_audio','preview_audio','master_audio') ORDER BY id DESC");
    foreach($links as $link){
        $id=(string)$link['entity_id'];
        if(!isset($tracks[$id]))continue;
        [$title,$primary,$master]=$tracks[$id];
        $private=$link['role']==='master_audio';
        if($private?$master:$primary)continue;
        $add((int)$link['asset_id'],$title,$private?'Private master':($master?'Listening copy':'Catalog audio'),$id);
    }
    foreach(sf_agent_song_intake_list($owner,limit:null) as $draft){
        if($draft['status']==='published')continue;
        $ids=array_merge((array)($draft['imported_asset_ids']??[]),[$draft['asset_id']??0,$draft['candidate_preview_asset_id']??0]);
        foreach(array_unique($ids) as $asset)
            $add((int)$asset,(string)($draft['title']??''),'Private draft','',(string)($draft['id']??''));
    }
    return $labels;
}

function sf_admin_audio_matches(array $labels,string $query):array {
    $ids=[];
    if($query!=='')foreach($labels as $id=>$label){
        foreach($label['titles'] as $title){
            $hit=function_exists('mb_stripos')?mb_stripos($title,$query):stripos($title,$query);
            if($hit!==false){$ids[]=$id;break;}
        }
    }
    return $ids;
}

function sf_admin_audio_labels(array $rows,array $labels,string $key='id'):array {
    foreach($rows as &$row){
        if(($row['category']??'')!=='audio')continue;
        $id=(int)$row[$key];
        $generated=str_starts_with((string)($row['stored_path']??''),'storage/media/listening/');
        if(isset($labels[$id])){
            $info=$labels[$id];
            $row['library_title']=implode(' / ',$info['titles']);
            unset($info['titles']);
            $row+=$info;
            if($generated)$row['song_role']='Listening copy';
        }elseif($generated){
            $row['library_title']=trim((string)($row['title']??''))?:'Unlinked listening copy #'.$id;
            $row['song_role']='No matching song';
        }
    }
    unset($row);
    return $rows;
}
