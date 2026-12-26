<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/api/runway-hero.php';
header('Cache-Control: private, no-store');
if(($_SERVER['REQUEST_METHOD']??'')!=='POST')sf_json_response(['ok'=>false],405);
sf_admin_require_auth(true);
session_write_close();
if((int)($_SERVER['CONTENT_LENGTH']??0)>1024)sf_json_response(['ok'=>false],413);

try{
    $body=sf_request_json();
    $action=$body['action']??null;
    if($action==='status'){
        $enabled=sf_music_films_enabled(sf_runway_read());
    }elseif($action==='save'&&is_bool($body['enabled']??null)){
        $enabled=$body['enabled'];
        sf_runway_update(static function(&$state)use($enabled){
            // This switch never enables paid messages, rewrites budgets or changes account preferences.
            $state['musicFilmsEnabled']=$enabled;
        });
        sf_runway_log('settings','ok',$enabled?'Personalized music videos enabled.':'New personalized music video scenes paused.');
    }else{
        sf_json_response(['ok'=>false,'message'=>'Choose on or off for personalized music videos.'],422);
    }
    sf_json_response(['ok'=>true,'enabled'=>$enabled]);
}catch(Throwable){
    sf_json_response(['ok'=>false,'message'=>'Could not access the music video setting. Check Runway storage.'],503);
}
