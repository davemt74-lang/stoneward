<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
$method=$_SERVER['REQUEST_METHOD']??'GET';
$me=sf_admin_require_auth($method!=='GET');
$csrf=sf_admin_csrf();
header('Cache-Control: private, no-store');
if(!in_array($method,['GET','POST'],true))sf_json_response(['ok'=>false,'error'=>'method_not_allowed'],405);
if($method==='GET'&&session_status()===PHP_SESSION_ACTIVE)session_write_close();

function sf_admin_settings_snapshot():array {
    $site=sf_site_settings()+['lyrics_budget_override'=>sf_lyrics_budget_override()];
    return ['site'=>$site,'revision'=>hash('sha256',json_encode($site,JSON_THROW_ON_ERROR))];
}

$pdo=sf_db();
sf_site_settings_ensure_schema(); // Run schema checks before starting a transaction.
if($method==='GET'){
    $pdo->beginTransaction();
    try{$snapshot=sf_admin_settings_snapshot();$pdo->commit();}
    finally{if($pdo->inTransaction())$pdo->rollBack();}
    sf_json_response(['ok'=>true,'csrf'=>$csrf,'php'=>[
        'upload_max_bytes'=>sf_media_upload_limit_bytes(),
        'upload_max_filesize'=>ini_get('upload_max_filesize'),
        'post_max_size'=>ini_get('post_max_size'),
        'max_file_uploads'=>ini_get('max_file_uploads'),
    ]]+$snapshot);
}
$body=sf_request_json();
if(($body['action']??'')!=='save_site')sf_json_response(['ok'=>false,'error'=>'unknown_action'],400);
$flags=['splash_enabled','artist_homepage_enabled','fan_community_enabled','announcement_enabled',
    'maintenance_enabled','guest_song_previews','orb_song_moments_enabled','lyrics_budget_override'];
$text=['homepage_template','announcement_text','maintenance_message','seo_title','seo_description',
    'social_instagram','social_youtube','social_bandcamp','social_spotify','privacy_text','terms_text'];
$changes=array_intersect_key($body,array_flip(array_merge($flags,$text)));
if(!$changes)sf_json_response(['ok'=>false,'message'=>'No settings supplied.'],422);
foreach($changes as $key=>$value){
    if(in_array($key,$flags,true)?!is_bool($value):!is_string($value))
        sf_json_response(['ok'=>false,'error'=>'invalid_'.$key,'message'=>'Check the value for '.str_replace('_',' ',$key).'.'],422);
}
// Older automation clients send only these independent switches, never the form.
// Omitted values must remain untouched, including the splash toggle.
$patch=!array_diff(array_keys($changes),['homepage_template','guest_song_previews','lyrics_budget_override','orb_song_moments_enabled']);
if(!$patch&&!array_key_exists('expected_revision',$body))
    sf_json_response(['ok'=>false,'error'=>'revision_required','message'=>'Reload Settings before saving.'],428);

try{
    $pdo->beginTransaction();
    // Serialize compare-and-save across separate administrator sessions.
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
        $pdo->exec('UPDATE app_meta SET meta_value=meta_value WHERE 1=0');
    }else{
        $pdo->query("SELECT meta_key FROM app_meta WHERE meta_key LIKE 'site.%' OR meta_key='admin.lyrics_budget_override' FOR UPDATE")->fetchAll();
    }
    $before=sf_admin_settings_snapshot();
    if(array_key_exists('expected_revision',$body)&&(!is_string($body['expected_revision'])||
        !hash_equals($before['revision'],$body['expected_revision']))){
        $pdo->rollBack();
        sf_json_response(['ok'=>false,'error'=>'stale_settings','message'=>'These settings changed elsewhere. Reload Settings and review the latest values before saving.'],409);
    }
    $changes['splash_enabled']??=$before['site']['splash_enabled'];
    sf_site_settings_update($changes);
    $budgetChanged=isset($changes['lyrics_budget_override'])&&$before['site']['lyrics_budget_override']!==$changes['lyrics_budget_override'];
    if($budgetChanged)sf_meta_set('admin.lyrics_budget_override',$changes['lyrics_budget_override']?'1':'0');
    $snapshot=sf_admin_settings_snapshot();
    $pdo->commit();
}catch(Throwable $e){
    if($pdo->inTransaction())$pdo->rollBack();
    if($e instanceof InvalidArgumentException)sf_json_response(['ok'=>false,'error'=>'invalid_settings','message'=>$e->getMessage()],422);
    throw $e;
}
$site=$snapshot['site'];
if($budgetChanged)sf_log_admin_action((int)$me['id'],'lyrics_budget_override_changed','site','lyrics',['enabled'=>$site['lyrics_budget_override']]);
sf_log_admin_action((int)$me['id'],'site_settings_updated','site','public',['splash'=>$site['splash_enabled'],'artist_homepage'=>$site['artist_homepage_enabled'],'homepage_template'=>$site['homepage_template'],'guest_song_previews'=>$site['guest_song_previews'],'fan_community'=>$site['fan_community_enabled'],'orb_song_moments'=>$site['orb_song_moments_enabled'],'announcement'=>$site['announcement_enabled'],'maintenance'=>$site['maintenance_enabled']]);
sf_json_response(['ok'=>true,'csrf'=>$csrf]+$snapshot);
