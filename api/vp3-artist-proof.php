<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/vp3-artist-bridge.php';
header('Cache-Control: private, no-store');
if(($_SERVER['REQUEST_METHOD']??'')!=='GET'||$_GET)sf_json_response(['ok'=>false],405);
try{
    $c=sf_vp3_music_active_connection(sf_vp3_music_read_state());
    if(($c['state']??'')==='ready'&&!empty($c['artist']['digests'])&&$c['origin']===sf_vp3_music_origin(sf_public_base_url())){
        $current=sf_vp3_artist_fields($c['origin']);$valid=[];
        foreach($c['artist']['digests'] as $key=>$digest)
            if(isset($current[$key])&&hash_equals($digest,hash('sha256',$current[$key])))$valid[$key]=$digest;
        sf_json_response(['ok'=>true,'site_id'=>$c['site_id'],'version'=>$c['artist']['version'],'valid'=>$valid]);
    }
}catch(Throwable){}
sf_json_response(['ok'=>false],404);
