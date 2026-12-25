<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
header('Cache-Control: private, no-store');
sf_admin_require_auth(false);
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){
    header('Allow: GET');sf_json_response(['ok'=>false,'error'=>'method_not_allowed'],405);
}
if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
require_once SF_ROOT.'/api/music-analytics-core.php';
$panel=$_GET['panel']??'live';
$days=filter_var($_GET['days']??30,FILTER_VALIDATE_INT);
$tid=$_GET['track']??'';
if(!in_array($days,[7,30,90,365],true)||!is_string($tid)||strlen($tid)>180
    ||!in_array($panel,['live','retention','releases','conversions'],true)){
    sf_json_response(['ok'=>false,'error'=>'invalid_report'],400);
}
try{
    if(!sf_audience_installed()||!sf_schema_column_exists('listening_events','heard_to'))sf_listening_playback_schema();
    if($panel==='retention')require_once SF_ROOT.'/api/music-retention.php';
    if($panel==='conversions')require_once SF_ROOT.'/api/music-conversions.php';
    $now=time();$since=$now-$days*86400;
    $report=match($panel){
        'live'=>sf_music_live($now),
        'retention'=>sf_music_retention($since,$now,$tid),
        'releases'=>sf_music_releases($now),
        'conversions'=>sf_music_conversions($since,$now)
    };
    sf_json_response(['ok'=>true,'panel'=>$panel,'days'=>$days,'asOf'=>gmdate('c',$now),'report'=>$report]);
}catch(InvalidArgumentException $e){
    sf_json_response(['ok'=>false,'error'=>'invalid_filter','message'=>'Choose a song in this report.'],400);
}catch(Throwable $e){
    error_log('Music analytics '.$panel.' failed: '.get_class($e).' in '.basename($e->getFile()).' line '.$e->getLine());
    sf_json_response(['ok'=>false,'error'=>'report_unavailable','message'=>'This report could not load. Please retry.'],500);
}
