<?php
declare(strict_types=1);
// Fixed public HTTPS challenge only. No account session, pairing URL or decrypted credentials.
if(!defined('SF_ROOT'))define('SF_ROOT',dirname(__DIR__));
require_once __DIR__.'/vp3-music-core.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, no-transform');
header('X-Content-Type-Options: nosniff');
$body='{"ok":false}';
$status=404;
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'||$_GET||($_SERVER['QUERY_STRING']??'')!==''){
    $status=405;
}else{
    try{
        $state=sf_vp3_music_read_state();
        $origin=sf_vp3_music_origin('https://'.strtolower((string)($_SERVER['HTTP_HOST']??'')));
        $current=$state['connection']??null;
        $pending=$state['pairing']??null;
        $challenges=[];
        if(($current['security']??null)==='https'&&$current['origin']===$origin
            &&$current['expires_ms']>time()*1000&&sf_vp3_v2_hex($current['challenge']??null))
            $challenges[]=$current['challenge'];
        if(($pending['security']??null)==='https'&&$pending['proof']['origin']===$origin&&$pending['revision']===$state['revision']
            &&$pending['proof']['expires_at']>time()&&!$state['pending']&&sf_vp3_v2_hex($pending['challenge']??null))
            $challenges[]=$pending['challenge'];
        if($challenges){
            $body=sf_vp3_music_json(['ok'=>true,'protocol'=>'vp3_domain_v2','origin'=>$origin,
                'challenges'=>array_values(array_unique($challenges))]);
            $status=200;
        }
    }catch(Throwable){}
}
http_response_code($status);
if(!ini_get('zlib.output_compression'))header('Content-Length: '.strlen($body));
echo $body;
