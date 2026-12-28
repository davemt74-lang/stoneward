<?php
declare(strict_types=1);
define('SF_ROOT',dirname(__DIR__));
require_once SF_ROOT.'/api/vp3-music-core.php';
function providerCheck(bool $value,string $message): void {
    if(!$value)throw new RuntimeException($message);
}
$api='https://vp3.me/api/music-provider-v1.php';
$headers=[];
$read=sf_vp3_response_headers($headers);
foreach(['HTTP/1.1 100 Continue','Retry-After: 999','HTTP/1.1 429 Too many requests','Retry-After: 120',
    'CF-Ray: 0123456789abcdef-LAX','CF-Mitigated: challenge','X-Request-ID: PRIVATE', 'Set-Cookie: PRIVATE'] as $line)$read(null,$line);
providerCheck(!isset($headers['set-cookie'])&&$headers['retry-after']==='120','HTTP header isolation failed');
$future=gmdate(DATE_RFC7231,time()+120);
providerCheck(in_array(sf_vp3_provider_retry($future),[119,120],true)&&!sf_vp3_provider_retry('PRIVATE'),'Retry date handling');
foreach([[403,403],[429,429],[406,502],[200,502],[503,503]] as [$status,$http]){
    $result=['status'=>$status,'headers'=>$headers,'content_type'=>'text/html; charset=utf-8','body'=>'<h1>PRIVATE</h1>'];
    $ctx=['transport'=>static fn()=>$result];
    try{
        sf_vp3_music_transport($api,'POST',['action'=>'publish.create','title'=>'PRIVATE'],'vmp1_'.str_repeat('b',64),$ctx);
        throw new RuntimeException('Unexpected success');
    }catch(SfVp3MusicException $e){
        $d=$e->provider;
        providerCheck($e->httpStatus===$http&&$d['status']===$status&&$d['content_type']==='text/html'
            &&$d['method']==='POST'&&$d['operation']==='publish.create'&&$d['source']==='vp3'
            &&$d['path']==='/api/music-provider-publish-v1.php'&&$d['ray_id']==='0123456789abcdef-LAX'
            &&$d['attempt']===1&&$d['duration_ms']>=0&&$d['retry_after']===120&&$d['challenge'],
            'Missing provider context');
        providerCheck(!preg_match('/PRIVATE|vmp1_/',json_encode($d).$e->getMessage()),'Reflected secrets');
    }
}
echo "PASS provider HTML 403, 429, 406, 200, 503, retry delay, UTC and redacted metadata\n";
