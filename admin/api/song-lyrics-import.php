<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/api/song-lyrics-editor.php';
$method=(string)($_SERVER['REQUEST_METHOD']??'GET');
if(!in_array($method,['GET','POST'],true))sf_json_response(['ok'=>false,'error'=>'method_not_allowed'],405);
$me=sf_admin_require_auth($method==='POST');header('Cache-Control: private, no-store');
try{
    if($method==='GET' && session_status()===PHP_SESSION_ACTIVE)session_write_close();
    if($method==='GET' && isset($_GET['jobs'])){
        $ids=$_GET['jobs'];
        if(!is_string($ids)||!preg_match('/^[1-9][0-9]{0,17}(?:,[1-9][0-9]{0,17}){0,19}$/D',$ids))
            sf_json_response(['ok'=>false,'message'=>'Invalid import selection.'],400);
        sf_song_lyrics_import_admin((int)$me['id']);
        sf_song_lyrics_import_schema();sf_song_lyrics_import_recover();
        $jobs=explode(',',$ids);
        $slots=implode(',',array_fill(0,count($jobs),'?'));
        $q=sf_db()->prepare("SELECT * FROM song_lyrics_import_jobs WHERE id IN ($slots) ORDER BY id DESC");
        $q->execute($jobs);
        sf_json_response(['ok'=>true,'jobs'=>array_map('sf_song_lyrics_import_job_view',$q->fetchAll(PDO::FETCH_ASSOC))]);
    }
    if($method==='GET')sf_json_response(['ok'=>true,'jobs'=>sf_song_lyrics_import_jobs((int)$me['id'],sf_clean_text($_GET['track_id']??'',180))]);
    if((int)($_SERVER['CONTENT_LENGTH']??0)>8192)sf_json_response(['ok'=>false,'message'=>'Song import request is too large.'],413);
    $stream=fopen('php://input','rb');if($stream===false)throw new RuntimeException('Request body unavailable.');
    try{$raw=stream_get_contents($stream,8193);}finally{fclose($stream);}
    if(!is_string($raw)||strlen($raw)>8192)sf_json_response(['ok'=>false,'message'=>'Song import request is too large.'],413);
    $body=json_decode($raw,true);if(!is_array($body)||array_is_list($body))throw new InvalidArgumentException('Invalid song import request.');
    $action=(string)($body['action']??'');$adminId=(int)$me['id'];
    $trackId=sf_clean_text($body['track_id']??'',180);
    if($action==='enqueue'||$action==='prepare'){
        sf_song_lyrics_import_schema();sf_song_lyrics_import_recover();
        $job=sf_song_lyrics_import_enqueue($adminId,$trackId);
        if($action==='prepare'){
            $latest=sf_song_editor_latest($job);
            $job=sf_song_lyrics_import_job_view($latest);
            if(sf_song_editor_repair($latest)&&$job['status']!=='ready'){
                $q=sf_db()->prepare("SELECT usage_json FROM song_lyrics_import_chunks WHERE job_id=? AND status='queued' ORDER BY chunk_index LIMIT 1");
                $q->execute([$job['id']]);$options=json_decode((string)$q->fetchColumn(),true)['scan']??null;$q->closeCursor();
                if(is_array($options))$job['scan_options']=sf_song_vocal_options($options);
            }
            $job['duration_note']=sf_song_editor_check_length($job,sf_track_map()[$trackId]??[]);
        }
        sf_log_admin_action($adminId,'song_lyrics_import_queued','track',$job['track_id'],['job_id'=>$job['id'],'model'=>$job['model']]);
        sf_json_response(['ok'=>true,'job'=>$job]);
    }
    $id=filter_var($body['job_id']??null,FILTER_VALIDATE_INT);if($id===false||$id<1)throw new InvalidArgumentException('Choose a song lyric import.');
    if($action==='audition'){
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        sf_json_response(['ok'=>true]+sf_song_editor_audition($adminId,$trackId,$id,$body['part']??null));
    }
    if($action==='draft')sf_json_response(['ok'=>true]+sf_song_editor_draft($adminId,$trackId,$id,true));
    if($action==='rescan'){
        $next=sf_song_editor_rescan($adminId,$trackId,$id,$body);
        sf_log_admin_action($adminId,'song_lyrics_rescan','track',$trackId,['job_id'=>$next['id'],'previous'=>$id,'parts'=>$body['parts']]);
        sf_json_response(['ok'=>true,'job'=>$next]);
    }
    if($trackId!==''||$action==='transcribe'){
        $job=sf_song_editor_job($trackId,$id);
        if($action==='transcribe')sf_song_editor_check_length($job,sf_track_map()[$trackId]??[]);
    }
    if(in_array($action,['pause','resume'],true))sf_json_response(['ok'=>true,'job'=>sf_song_lyrics_import_pause($adminId,$id,$action==='pause')]);
    if($action==='retry')sf_json_response(['ok'=>true,'job'=>sf_song_lyrics_import_retry($adminId,$id)]);
    if(!in_array($action,['advance','transcribe'],true))throw new InvalidArgumentException('Unknown song import action.');
    if(session_status()===PHP_SESSION_ACTIVE&&!session_write_close())throw new RuntimeException('Could not release the administrator session.');
    if(function_exists('ignore_user_abort'))ignore_user_abort(true);
    if(function_exists('set_time_limit'))@set_time_limit(100);
    sf_json_response(sf_song_lyrics_import_advance($adminId,$id,null,$action==='transcribe',$body));
}catch(SFSongCatalogError $e){sf_json_response(['ok'=>false,'message'=>$e->getMessage()],$e->httpStatus);}
catch(InvalidArgumentException $e){sf_json_response(['ok'=>false,'message'=>$e->getMessage()],422);}
catch(Throwable $e){sf_json_response(['ok'=>false,'message'=>'Song lyric import is unavailable. Check the published listening copy and OpenAI provider settings.'],409);}
