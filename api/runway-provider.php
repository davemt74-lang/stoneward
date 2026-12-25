<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** Only these fixed, safe messages may be surfaced by the Admin API. */
final class SfRunwayError extends RuntimeException {}
final class SfRunwayTemporary extends RuntimeException {}

function sf_runway_enabled(): bool {
    $provider=sf_ai_provider_public('runway');
    return $provider['enabled']&&$provider['key_configured'];
}

/** Requests go only to the Runway API. Do not forward credentials to output URLs. */
function sf_runway_request(string $path,?array $body=null): array {
    if(!sf_runway_enabled())throw new SfRunwayError('Enable Runway ML and save its API key first.');
    if(!function_exists('curl_init'))throw new SfRunwayError('Runway needs the PHP cURL extension.');
    $key=sf_ai_provider_secret('runway');
    $ch=curl_init('https://api.dev.runwayml.com/v1/'.$path);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>18,
        CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$key,'X-Runway-Version: 2024-11-06',
            'Accept: application/json','Content-Type: application/json']]);
    if($body!==null)curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($body,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    $response=curl_exec($ch);
    $code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
    $data=is_string($response)?json_decode($response,true):null;
    if($code>=200&&$code<300&&is_array($data))return $data;
    if($code===401||$code===403)throw new SfRunwayError('Runway rejected the API key or its permissions.');
    if($code===402)throw new SfRunwayError('Check your Runway API credit balance.');
    if($code===429||$code>=500||$code===0||$response===false)throw new SfRunwayTemporary();
    if($code===404)throw new SfRunwayError('The Runway task is unavailable or expired.');
    throw new SfRunwayError('Runway could not process this request (HTTP '.$code.'). Check the image and provider settings.');
}

function sf_runway_balance(): float {
    $org=sf_runway_request('organization');
    if(!is_numeric($org['creditBalance']??null))throw new SfRunwayError('Runway did not return an API balance.');
    return (float)$org['creditBalance'];
}

function sf_runway_create(array $job,?string $image): string {
    $video=$image!==null;
    $payload=$video?
        ['model'=>'gen4_turbo','promptImage'=>$image,'promptText'=>$job['prompt'],'duration'=>5,'ratio'=>'1584:672']:
        ['model'=>'eleven_multilingual_v2','promptText'=>$job['line'],
            'voice'=>['type'=>'runway-preset','presetId'=>$job['voice']]];
    $r=sf_runway_request($video?'image_to_video':'text_to_speech',$payload);
    if(!is_string($r['id']??null)||!preg_match('/^[a-f0-9-]{36}$/iD',$r['id']))throw new SfRunwayTemporary();
    return $r['id'];
}

/** Resolve once and pin the public address. No redirects, cookies, or provider key on CDN calls. */
function sf_runway_download(string $url,string $path,int $limit): void {
    $parts=parse_url($url);
    $host=strtolower($parts['host']??'');
    if(($parts['scheme']??'')!=='https'||($parts['port']??443)!==443||isset($parts['user'])||isset($parts['pass'])
        ||!preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/D',$host))throw new SfRunwayError('Runway returned an invalid output link.');
    $ip=gethostbyname($host);
    if(!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE))
        throw new SfRunwayTemporary();
    $file=fopen($path,'xb');
    if(!$file)throw new SfRunwayError('The video cache is not writable.');
    try{
        $ch=curl_init($url);
        curl_setopt_array($ch,[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>18,CURLOPT_RESOLVE=>[$host.':443:'.$ip],
            CURLOPT_WRITEFUNCTION=>static function($ch,$chunk)use($file,&$limit){
                $limit-=strlen($chunk);
                return $limit<0?0:fwrite($file,$chunk);
            }]);
        if(!curl_exec($ch)||curl_getinfo($ch,CURLINFO_RESPONSE_CODE)!==200||ftell($file)<32)
            throw new SfRunwayTemporary();
    }finally{fclose($file);}
}

function sf_runway_store(string $url,string $base,bool $video): string {
    $tmp=$base.'.'.bin2hex(random_bytes(6)).'.part';
    try{
        sf_runway_download($url,$tmp,$video?33554432:2097152);
        $head=file_get_contents($tmp,false,null,0,12);
        $ext=match(true){
            $video&&substr($head,4,4)==='ftyp'=>'mp4',
            !$video&&(str_starts_with($head,'ID3')||(ord($head[0])===255&&(ord($head[1])&224)===224))=>'mp3',
            !$video&&str_starts_with($head,'RIFF')&&substr($head,8,4)==='WAVE'=>'wav',
            default=>throw new SfRunwayError('Runway returned an unsupported media format.')
        };
        if(!rename($tmp,$base.'.'.$ext))throw new SfRunwayError('Could not store the Runway output.');
        return $ext;
    }finally{if(is_file($tmp))@unlink($tmp);}
}

/** Some shared hosts disable subprocesses. Keep the synchronized pair in that case. */
function sf_runway_mux(string $base,string $ext): bool {
    $tmp=$base.'-mix.mp4';
    try{
        require_once __DIR__.'/story-render-worker-core.php';
        sf_render_exec([sf_render_ffmpeg(),'-nostdin','-loglevel','error','-y',
            '-protocol_whitelist','file','-f','mov','-i',$base.'.mp4',
            '-protocol_whitelist','file','-f',$ext,'-i',$base.'.'.$ext,
            '-map','0:v:0','-map','1:a:0','-map_metadata','-1','-c:v','copy','-c:a','aac',
            '-af','apad','-t','5','-movflags','+faststart',$tmp],8);
        if(!is_file($tmp)||filesize($tmp)<32||!rename($tmp,$base.'.mp4'))return false;
        @unlink($base.'.'.$ext);
        return true;
    }catch(Throwable){return false;}
    finally{if(is_file($tmp))@unlink($tmp);}
}
