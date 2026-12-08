<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once __DIR__.'/canvas-project-tools.php';
header('Cache-Control: private, no-store');
if($_SERVER['REQUEST_METHOD']!=='POST'||!str_starts_with($_SERVER['CONTENT_TYPE']??'','application/json'))sf_json_response(['ok'=>false],405);
if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
try{
    $request=json_decode(file_get_contents('php://input',false,null,0,10000),true,8,JSON_THROW_ON_ERROR);
    if(!is_array($request))throw new InvalidArgumentException();
    $row=sf_checkpoint_authorize($request);$id=(int)$row['id'];$uid=(int)$row['user_id'];
    if(($request['action']??'')==='comment'){sf_checkpoint_add_note($request);sf_json_response(['ok'=>true]);}
    $scene=sf_agent_scene_history_get($uid,$id);
    $projection=array_intersect_key($scene,array_flip(['canvas_kind','html','css','js','js_hash','title','track_id','agent_design','agent_palette']));
    $map=[];$images=[];
    foreach(sf_agent_canvas_image_bindings($projection) as $source){
        $alias=substr(hash_hmac('sha256',$source,$row['review_key']),0,32);$map[$source]=$alias;
        if(($request['asset']??null)===$alias){
            $file=sf_agent_canvas_image_asset_file($uid,$source);
            if(!$file)throw new InvalidArgumentException();
            $image=sf_canvas_gallery_assets_read($file);header('Content-Type: '.$image['mime']);echo $image['bytes'];exit;
        }
        $images[]=['id'=>$alias,'title'=>'Checkpoint artwork'];
    }
    if(isset($request['asset']))throw new InvalidArgumentException();
    $projection=sf_canvas_gallery_assets_rewrite($projection,$map);
    $projection['image_assets']=$images;
    sf_json_response(['ok'=>true,'scene'=>$projection,'item'=>['title'=>$row['checkpoint_name']],'tracks'=>sf_checkpoint_tracks($scene)]);
}catch(Throwable $e){sf_json_response(['ok'=>false,'message'=>$e instanceof InvalidArgumentException&&$e->getMessage()!==''?$e->getMessage():'This checkpoint review is unavailable.'],422);}
