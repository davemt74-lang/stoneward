<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET') sf_json_response(['ok'=>false,'error'=>'method_not_allowed'],405);
$catalog=sf_public_catalog();
if(($_GET['playback']??null)==='hosted'){
    header('Cache-Control: private, no-store');
    $hosted=[];
    foreach($catalog as $row)if(sf_track_is_vp3_hosted($row))
        $hosted[]=['id'=>$row['id'],'audio_source'=>$row['audio_source']];
    sf_json_response(['ok'=>true,'hosted'=>$hosted]);
}
$releases=array_values(array_filter(sf_release_rows(),static function($r){
    return is_array($r) && (($r['state']??'')==='published') && (($r['public_visible']??true)!==false);
}));
$archive=sf_archive_payload($catalog,$releases);
$shows=sf_live_public_shows();
sf_json_response(['ok'=>true,'catalog'=>$catalog,'releases'=>$releases,'archive'=>$archive,'shows'=>$shows,'generated_at'=>gmdate('c')]);
