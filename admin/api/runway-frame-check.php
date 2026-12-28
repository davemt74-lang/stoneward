<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/api/runway-hero.php';
header('Cache-Control: private, no-store');
$method=$_SERVER['REQUEST_METHOD']??'GET';
if(!in_array($method,['GET','POST'],true))sf_json_response(['ok'=>false],405);
sf_admin_require_auth($method==='POST');
$csrf=sf_admin_csrf();
session_write_close();

try{
    $providers=array_map(static fn($p)=>$p['provider']==='openai'?'OpenAI':'Anthropic',sf_runway_frame_providers());
    if($method==='POST'){
        $body=sf_request_json();
        $enabled=$body['enabled']??null;$retries=$body['retries']??null;
        if(!is_bool($enabled)||!is_int($retries)||$retries<0||$retries>SF_RUNWAY_FRAME_LIMIT)
            throw new SfRunwayError('Choose a review setting and a retry limit between zero and two.');
        if($enabled&&!$providers)throw new SfRunwayError('Enable a supported OpenAI or Anthropic provider before activating visual review.');
        sf_runway_update(static function(&$state)use($enabled,$retries){
            $state['frameCheck']=['enabled'=>$enabled,'retries'=>$enabled?$retries:0];
            $state['heroUpdated']=time();
        });
        sf_runway_log('settings','ok','Saved opening image review settings.');
    }
    $state=sf_runway_read();
    $frameCheck=sf_runway_frame_settings($state);
    $reviews=sf_runway_frame_reports($state);
    sf_json_response(['ok'=>true]+compact('csrf','frameCheck','providers','reviews'));
}catch(Throwable $e){
    sf_json_response(['ok'=>false,'message'=>$e instanceof SfRunwayError?$e->getMessage():'Unable to load visual review settings.'],$e instanceof SfRunwayError?422:500);
}
