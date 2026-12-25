<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/api/streaming-catalog.php';
$method=$_SERVER['REQUEST_METHOD']??'GET';
if(!in_array($method,['GET','POST'],true))sf_json_response(['ok'=>false],405);
$admin=sf_admin_require_auth($method==='POST');
header('Cache-Control: private, no-store');
$music=sf_streaming_catalog();
$summary=static fn($r)=>['id'=>$r['id'],'title'=>$r['title']];
$tracks=array_map($summary,$music['tracks']);
$albums=array_map($summary,array_values(array_filter($music['releases'],static fn($r)=>strtolower($r['type'])!=='single')));
if($method==='GET')sf_json_response(['ok'=>true,'featured'=>sf_stream_spotlight(),'tracks'=>$tracks,'albums'=>$albums]);
$body=sf_request_json();
$changes=[];
foreach(['track'=>$tracks,'album'=>$albums] as $key=>$rows){
    $value=$body[$key]??null;
    if(!is_string($value)||($value!==''&&!in_array($value,array_column($rows,'id'),true)))
        sf_json_response(['ok'=>false,'message'=>'Select a published '.$key.'.'],422);
    $changes[$key]=$value;
}
sf_write_json(SF_ROOT.'/data/streaming-features.json',$changes);
sf_log_admin_action((int)$admin['id'],'streaming_features_saved','site','live_streaming',$changes);
sf_json_response(['ok'=>true,'featured'=>$changes]);
