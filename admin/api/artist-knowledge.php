<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/api/runway-knowledge.php';
$method=$_SERVER['REQUEST_METHOD']??'';
if(!in_array($method,['GET','POST'],true))sf_json_response(['ok'=>false],405);
$user=sf_admin_require_auth($method==='POST');
$csrf=sf_admin_csrf();
session_write_close();
if((int)($_SERVER['CONTENT_LENGTH']??0)>32768)sf_json_response(['ok'=>false],413);
$body=$method==='POST'?sf_request_json():$_GET;
$id=$body['id']??'';
if(!is_string($id)||$id===''||strlen($id)>180)sf_json_response(['ok'=>false,'message'=>'Choose a catalog song.'],422);

final class SFArtistKnowledgeConflict extends RuntimeException {}

function sf_artist_knowledge_view(array $row,?array $record,array $track): array {
    $draft=$row['draft']??['moments'=>[]];
    $published=$row['published']??null;
    return ['revision'=>$row['revision']??0,
        'trackRevision'=>$record['identity']??hash('sha256',json_encode($track,JSON_THROW_ON_ERROR)),
        'track'=>$track['id'],'title'=>$track['title']??'','duration'=>$record['duration']??max(0,(int)($track['duration']??0)),
        'audio'=>$record['audio']??'','available'=>$record!==null,
        'draft'=>$draft,'live'=>$published['notes']??null,
        'current'=>$record!==null&&($published['identity']??null)===$record['identity'],
        'approvedAt'=>$published['approvedAt']??null,'updatedAt'=>$row['updatedAt']??null,
        'limits'=>SF_ARTIST_FACTS+['moments'=>SF_ARTIST_CUE_LIMIT]];
}

function sf_artist_knowledge_admin(string $id,?array $edit,int $uid): array {
    $lock=null;
    if($edit!==null){
        $dir=dirname(SF_ARTIST_KNOWLEDGE);
        if(!is_dir($dir)&&!mkdir($dir,0770,true)&&!is_dir($dir))throw new RuntimeException('Storage unavailable.');
        $lock=fopen($dir.'/.lock','c');
        if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('Cannot obtain lock.');
        sf_catalog(true);
    }
    try{
        $track=sf_track_map()[$id]??null;
        if(!$track)throw new InvalidArgumentException('Choose a catalog song.');
        $record=sf_artist_knowledge_recordings([$id])[$id]??null;
        $rows=sf_artist_knowledge_read();
        $row=$rows[$id]??[];
        $view=sf_artist_knowledge_view($row,$record,$track);
        if($edit===null)return $view;
        if(($edit['revision']??null)!==$view['revision']||($edit['trackRevision']??null)!==$view['trackRevision'])
            throw new SFArtistKnowledgeConflict('The recording or artist notes changed. Copy your edits and reopen this song.');
        $action=$edit['action']??null;
        if(!in_array($action,['draft','publish','withdraw'],true))
            throw new InvalidArgumentException('Choose a valid artist knowledge action.');
        if($action!=='draft'&&($edit['confirmed']??null)!==true)
            throw new InvalidArgumentException('Confirm the artist knowledge change first.');
        $now=gmdate('c');
        if($action==='withdraw'){
            unset($row['published']);
        }else{
            $notes=sf_artist_knowledge_notes($edit['notes']??null,$view['duration']);
            if($action==='publish'){
                if(!$record)throw new InvalidArgumentException('Publish a playable song and release before sharing artist knowledge.');
                if(!$notes['moments']&&count($notes)===1)
                    throw new InvalidArgumentException('Add a detail or a listening moment before publishing.');
                $row['published']=['notes'=>$notes,'identity'=>$record['identity'],'approvedAt'=>$now,'approvedBy'=>$uid];
            }
            $row['draft']=$notes;
        }
        $row['updatedAt']=$now;
        $row['revision']=$view['revision']+1;
        $rows[$id]=$row;
        sf_write_json(SF_ARTIST_KNOWLEDGE,['schema'=>1,'songs'=>$rows]);
        sf_log_admin_action($uid,'artist_knowledge_'.$action,'track',$id,['revision'=>$row['revision']]);
        return sf_artist_knowledge_view($row,$record,$track);
    }finally{if($lock)fclose($lock);}
}

try{
    $knowledge=sf_artist_knowledge_admin($id,$method==='POST'?$body:null,(int)$user['id']);
    sf_json_response(['ok'=>true,'csrf'=>$csrf,'knowledge'=>$knowledge]);
}catch(InvalidArgumentException $e){sf_json_response(['ok'=>false,'message'=>$e->getMessage()],422);}
catch(SFArtistKnowledgeConflict $e){sf_json_response(['ok'=>false,'message'=>$e->getMessage()],409);}
catch(Throwable $e){
    error_log('[Artist knowledge] '.get_class($e));
    sf_json_response(['ok'=>false,'message'=>'Could not load or save these artist notes. Check the song and private storage.'],503);
}
