<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/runway-debug.php';
require_once __DIR__.'/runway-accounting.php';

/** Only these fixed, safe messages may be surfaced by the Admin API. */
class SfRunwayError extends RuntimeException {}
/** Only for a paid submission that was definitely refused or never sent. */
final class SfRunwayRejected extends SfRunwayError {}
final class SfRunwayTemporary extends RuntimeException {}

function sf_runway_enabled(): bool {
    $provider=sf_ai_provider_public('runway');
    return $provider['enabled']&&$provider['key_configured'];
}

/** Never surface a provider response, request header, task identifier or raw cURL error. */
function sf_runway_request_problem(int $code,int $errno,bool $json): string {
    if($errno!==0||$code===0)return match($errno){
        CURLE_COULDNT_RESOLVE_HOST=>'The host could not resolve api.dev.runwayml.com. Check DNS on your server.',
        CURLE_COULDNT_CONNECT=>'Check that your server allows outbound HTTPS to api.dev.runwayml.com.',
        CURLE_OPERATION_TIMEDOUT=>'The request timed out. Check Runway request history before submitting again.',
        CURLE_SSL_CONNECT_ERROR,CURLE_SSL_CACERT=>'Check your server’s TLS configuration and trusted certificate bundle.',
        default=>'The connection was interrupted. Check Runway request history before submitting again.'
    };
    return match($code){
        401=>'Runway did not accept the saved key. Verify it is active in the Runway developer portal, then save the full key and check the connection again.',
        402=>'Check the API project’s credit balance in the Runway developer portal.',
        403=>$json?'Access was denied. Check the API project, permissions and request history in the Runway developer portal.'
            :'A gateway or firewall may have blocked the request. Check Runway request history and your host’s outbound HTTPS access to api.dev.runwayml.com.',
        404=>'This endpoint or task is unavailable. Check Runway request history.',
        429=>'The API rate limit was reached. Wait before checking again.',
        default=>$code>=500?'The service is temporarily unavailable. Check Runway request history before retrying.'
            :'Unexpected response. Review the request in the Runway developer portal.'
    };
}

/** Requests go only to the Runway API. Do not forward credentials to output URLs. */
function sf_runway_request(string $path,?array $body=null): array {
    [$stage,$label]=match($path){
        'organization'=>['connection','balance check'],
        'text_to_image'=>[count($body['referenceImages']??[])>1?'portrait':'scene','image submission'],
        'avatars'=>['casting','avatar registration'],
        'image_to_video'=>['video','video submission'],
        'avatar_videos'=>['avatar','avatar submission'],
        'text_to_speech'=>['voice','voice submission'],
        default=>['poll','task status check']
    };
    try{
        if(!sf_runway_enabled())throw new SfRunwayError('Enable Runway ML and save its API key first.');
        if(!function_exists('curl_init'))throw new SfRunwayError('Runway needs the PHP cURL extension.');
        // Apply the same cleanup to keys saved before paste validation was added.
        try{$key=sf_ai_runway_key(sf_ai_provider_secret('runway'));}
        catch(InvalidArgumentException){throw new SfRunwayError('The saved Runway key has an invalid format. Save the full developer key starting with key_ followed by 128 lowercase hexadecimal characters.');}
        catch(Throwable){throw new SfRunwayError('Unable to read the saved Runway key. Check your server’s application secret or save the developer key again.');}
    }catch(SfRunwayError $e){
        sf_runway_log($stage,'error',$e->getMessage());
        if($body!==null)throw new SfRunwayRejected($e->getMessage());
        throw $e;
    }
    $started=hrtime(true);
    $ch=curl_init('https://api.dev.runwayml.com/v1/'.$path);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_USERAGENT=>'Stonefellow/1.0',
        CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>18,
        CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$key,'X-Runway-Version: 2024-11-06',
            'Accept: application/json','Content-Type: application/json']]);
    if($body!==null)curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($body,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    $response=curl_exec($ch);
    $code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
    $elapsed=(int)round((hrtime(true)-$started)/1000000);
    $data=is_string($response)?json_decode($response,true):null;
    $success=$response!==false&&$code>=200&&$code<300;
    $valid=$success&&is_array($data)&&match($stage){
        'connection'=>is_numeric($data['creditBalance']??null)&&is_finite((float)$data['creditBalance']),
        'poll'=>is_string($data['status']??null)&&$data['status']!=='',
        default=>is_string($data['id']??null)&&preg_match('/^[a-f0-9-]{36}$/iD',$data['id'])
    };
    if($valid){
        sf_runway_log($stage,'ok','Runway returned a response.',$code,$elapsed);
        return $data;
    }
    $temporary=$code===429||$code>=500||$code===0||$response===false||$success;
    $reason=$success?match($stage){
        'connection'=>'Runway did not return an API credit balance.',
        'poll'=>'Runway did not return a task status.',
        default=>'Runway did not return a usable task ID. Check request history before submitting again.'
    }:sf_runway_request_problem($code,curl_errno($ch),is_array($data));
    sf_runway_log($stage,$temporary&&$stage==='poll'?'warning':'error',$reason,$code,$elapsed);
    if($body!==null&&$response!==false&&curl_errno($ch)===0&&sf_runway_rejection_code($code))
        throw new SfRunwayRejected('Runway '.$label.' failed (HTTP '.$code.'). '.$reason,$code);
    if($temporary&&$stage!=='connection')throw new SfRunwayTemporary($reason,$code);
    throw new SfRunwayError('Runway '.$label.' failed'.($code?' (HTTP '.$code.')':'').'. '.$reason,$code);
}

function sf_runway_balance(): float {
    $org=sf_runway_request('organization');
    return (float)$org['creditBalance'];
}

function sf_runway_create(array $job,?string $image): string {
    $video=$image!==null;
    if(!$video&&!in_array($job['voice'],SF_RUNWAY_VOICES,true)){
        try{$custom=sf_runway_voice_payload($job['voice']);}
        catch(SfRunwayError $e){throw new SfRunwayRejected($e->getMessage());}
    }
    $payload=$video?
        sf_runway_picture_payload($job,$image):
        ['model'=>'eleven_multilingual_v2','promptText'=>$job['line'],
            'voice'=>$custom??['type'=>'runway-preset','presetId'=>$job['voice']]];
    $r=sf_runway_request($video?'image_to_video':'text_to_speech',$payload);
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
