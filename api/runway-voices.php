<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** Bind voices to the actual developer key. Saving the same key again must preserve access. */
function sf_runway_voice_key(): string {
    try{
        $row=sf_ai_provider_row('runway');
        if(!empty($row['enabled'])&&!empty($row['secret_payload']))
            return sf_ai_runway_key(sf_ai_decrypt($row['secret_payload']));
    }catch(Throwable){}
    throw new SfRunwayError('Enable Runway ML, save your developer key and check the connection first.');
}

function sf_runway_voice_scope(#[SensitiveParameter] string $key): string {
    return hash_hmac('sha256','stoneward.runway.voices.v1',$key);
}

function sf_runway_voice_id(mixed $id): bool {
    return is_string($id)&&preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i',$id)===1;
}

/** Accept only provider-supplied HTTPS preview links. Never fetch arbitrary preview URLs on the host. */
function sf_runway_voice_preview(mixed $url): string {
    if(!is_string($url)||strlen($url)>8192||!filter_var($url,FILTER_VALIDATE_URL))return '';
    $parts=parse_url($url);
    $host=strtolower($parts['host']??'');
    return ($parts['scheme']??null)==='https'&&($parts['port']??443)===443
        &&!isset($parts['user'])&&!isset($parts['pass'])&&!str_contains($url,'\\')
        &&filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)
        &&preg_match('/\.[a-z]{2,}$/D',$host)&&!preg_match('/\.(?:local|localhost|internal)$/D',$host)?$url:'';
}

function sf_runway_voice_list(int $uid): array {
    if($uid<1)return [];
    $state=sf_runway_read();
    if(empty($state['customVoices']))return [];
    try{$scope=sf_runway_voice_scope(sf_runway_voice_key());}
    catch(SfRunwayError){return [];}
    $items=[];
    foreach($state['customVoices'] as $value=>$row){
        if($row['owner']!==$uid||$row['scope']!==$scope||!empty($row['deleting']))continue;
        $items[]=['value'=>$value,'name'=>$row['name'],'status'=>$row['status'],
            'preview'=>$row['status']==='READY'?sf_runway_voice_preview($row['preview']??null):'',
            'active'=>$state['settings']['voice']===$value];
    }
    return array_reverse($items);
}

/** The streaming worker has no session. Only resolve a local, already selected voice for this credential. */
function sf_runway_voice_payload(string $value): array {
    $row=sf_runway_read()['customVoices'][$value]??null;
    if(!$row||!empty($row['deleting'])||$row['status']!=='READY'||!sf_runway_voice_id($row['remote'])
        ||$row['scope']!==sf_runway_voice_scope(sf_runway_voice_key()))
        throw new SfRunwayError('This custom voice is unavailable. Check the Runway project or select another voice.');
    return ['type'=>'custom','id'=>$row['remote']];
}

/** Purely local inspection. MP3 and PCM WAV work on hosts without FFmpeg. */
function sf_runway_voice_duration(string $path,string $ext): float {
    if($ext==='mp3'||$ext==='wav'){
        require_once __DIR__.'/agent-song-audio-excerpt.php';
        $file=sf_song_audio_open($path,$ext);
        try{
            if($ext==='wav'){
                $info=sf_song_audio_wav_info($file);
                return $info['samples']/$info['rate'];
            }
            $end=sf_song_audio_mp3_bounds($file)['end'];
            $first=sf_song_audio_mp3_frame($file,$end,null);
            $format=$first['info'];
            $timing=sf_song_audio_mp3_timing($first);
            $frames=$timing['tag']?0:1;
            while(ftell($file)<$end){
                sf_song_audio_mp3_frame($file,$end,$format);
                ++$frames;
            }
            return ($frames*$format['samples']-$timing['lead']-$timing['padding'])/$format['rate'];
        }finally{fclose($file);}
    }
    $head=file_get_contents($path,false,null,0,32);
    $valid=match($ext){
        'm4a'=>substr($head,4,4)==='ftyp',
        'flac'=>str_starts_with($head,'fLaC'),
        'aac'=>strlen($head)>=2&&ord($head[0])===255&&(ord($head[1])&246)===240,
        default=>false,
    };
    if(!$valid)throw new InvalidArgumentException();
    $metadata=sf_media_ffprobe($path);
    $streams=$metadata['technical']['streams']??[];
    if(count($streams)!==1||$streams[0]['type']!=='audio'
        ||!in_array($streams[0]['codec'],$ext==='m4a'?['alac','aac']:[$ext],true))throw new InvalidArgumentException();
    return (float)$metadata['duration'];
}

/** Never import the sample into the media library, catalog, cache or diagnostics. */
function sf_runway_voice_sample(array $file): string {
    $path=$file['tmp_name']??null;
    if(($file['error']??null)!==UPLOAD_ERR_OK||!is_string($path)||!is_uploaded_file($path))
        throw new SfRunwayError('Upload one voice recording within the server upload limit.');
    try{
        $ext=strtolower(pathinfo((string)$file['name'],PATHINFO_EXTENSION));
        $mime=match($ext){
            'mp3'=>'audio/mpeg','wav'=>'audio/wav','flac'=>'audio/flac','m4a'=>'audio/mp4','aac'=>'audio/aac',
            default=>throw new SfRunwayError('Choose an MP3, PCM WAV, M4A, AAC or FLAC recording.'),
        };
        $prefix='data:'.$mime.';base64,';
        $length=filesize($path);
        if(!$length||strlen($prefix)+4*intdiv($length+2,3)>5000000)
            throw new SfRunwayError('Use a smaller voice recording. Aim for 3.7 MB or less before encoding.');
        try{$duration=sf_runway_voice_duration($path,$ext);}
        catch(Throwable){throw new SfRunwayError('Could not verify this recording. Try an MP3 or PCM WAV file.');}
        if(!is_finite($duration)||$duration<10||$duration>300)
            throw new SfRunwayError('Use a recording between 10 seconds and 5 minutes long.');
        $raw=file_get_contents($path);
        if($raw===false||strlen($raw)!==$length)throw new SfRunwayError('Could not read your recording.');
        return $prefix.base64_encode($raw);
    }finally{@unlink($path);}
}

/** Voice management returns a voice object, not a generation task. Never log raw transport data. */
function sf_runway_voice_request(#[SensitiveParameter] string $key,string $method,string $id='',#[SensitiveParameter] ?array $body=null): array {
    if(!function_exists('curl_init'))throw new SfRunwayError('Runway needs the PHP cURL extension.');
    if($method!=='POST'&&!sf_runway_voice_id($id))throw new SfRunwayError('Invalid Runway voice reference.');
    $start=hrtime(true);
    $ch=curl_init('https://api.dev.runwayml.com/v1/voices'.($method==='POST'?'':'/'.$id));
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
        CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_USERAGENT=>'Stonefellow/1.0',CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>30,
        CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$key,'X-Runway-Version: 2024-11-06','Accept: application/json','Content-Type: application/json']]);
    if($body!==null)curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
    $raw=curl_exec($ch);
    $http=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
    $errno=curl_errno($ch);
    $duration=(int)((hrtime(true)-$start)/1000000);
    $data=is_string($raw)?json_decode($raw,true):null;
    $ok=$raw!==false&&!$errno&&$http>=200&&$http<300;
    if(!$ok){
        $reason=sf_runway_request_problem($http,$errno,is_array($data));
        if($http===400||$http===422)$reason='Runway rejected the voice request. Review your recording, name and project access.';
        sf_runway_log('voice','error',$reason,$http,$duration);
        throw new SfRunwayError('Voice request failed'.($http?' (HTTP '.$http.')':'').'. '.$reason,$http);
    }
    if($method==='DELETE'){
        sf_runway_log('voice','ok','Runway removed the custom voice.',$http,$duration);
        return [];
    }
    if(!sf_runway_voice_id($data['id']??null)||($method==='GET'&&$data['id']!==$id)
        ||!in_array($data['status']??($method==='POST'?'PROCESSING':''),['PROCESSING','FAILED','READY'],true))
        throw new SfRunwayError('Runway returned an incomplete voice record. Check the developer portal before submitting again.');
    $status=$data['status']??'PROCESSING';
    sf_runway_log('voice',$status==='FAILED'?'error':'ok',match($status){
        'PROCESSING'=>'Runway is processing the voice sample.','READY'=>'The custom voice is ready.',
        'FAILED'=>'Runway could not create the voice. Check the recording in the developer portal.'
    },$http,$duration);
    return ['remote'=>$data['id'],'status'=>$status,
        'preview'=>$status==='READY'?sf_runway_voice_preview($data['previewUrl']??null):''];
}

function sf_runway_voice_owned(array $state,int $uid,string $scope,string $value): array {
    $row=$state['customVoices'][$value]??null;
    if(!$row||$row['owner']!==$uid||$row['scope']!==$scope||!sf_runway_voice_id($row['remote']))
        throw new SfRunwayError('This voice is unavailable for this account and Runway project.');
    return $row;
}

/** Serialize management requests, without holding the job-index lock across any remote call. */
function sf_runway_manage_voice(int $uid,array $body,array $file): void {
    $action=$body['action']??'';
    $value=is_string($body['value']??null)?$body['value']:'';
    if(!in_array($action,['clone','refresh','select','delete'],true))throw new SfRunwayError('Choose a voice action.');
    if($action!=='refresh'&&!in_array($body['confirmed']??null,['1',true],true))
        throw new SfRunwayError($action==='clone'?'Confirm that the recording is your own voice and you consent to cloning it.':'Confirm this voice change.');
    sf_runway_ensure_dir();
    $lock=@fopen(SF_RUNWAY_DIR.'/.voices-lock','c');
    try{
        if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))throw new SfRunwayError('A voice change is already in progress. Try again shortly.');
        if($action==='select'){sf_runway_choose_voice($uid,$value);return;}
        $key=sf_runway_voice_key();
        $scope=sf_runway_voice_scope($key);
        if($action==='clone'){
            $name=is_string($body['name']??null)?trim($body['name']):'';
            if(!preg_match('/\A[\p{L}\p{N}][\p{L}\p{M}\p{N} ._()’\'-]{0,63}\z/u',$name))
                throw new SfRunwayError('Give your voice a short name, up to 64 characters.');
            $sample=sf_runway_voice_sample($file);
            sf_runway_update(static function(&$state)use($uid){
                if(($state['voiceCreateAfter'][$uid]??0)>time())throw new SfRunwayError('Wait a few seconds before submitting another recording.');
                $state['voiceCreateAfter'][$uid]=time()+15;
                $state['balanceChanged']=microtime(true);
            });
            $result=sf_runway_voice_request($key,'POST','',['name'=>$name,'from'=>['type'=>'audio','audio'=>$sample]]);
            unset($sample);
            sf_runway_update(static function(&$state)use($uid,$scope,$name,$result){
                $value='custom:'.bin2hex(random_bytes(16));
                $state['customVoices'][$value]=$result+['scope'=>$scope,'owner'=>$uid,'name'=>$name];
            });
            return;
        }
        if($action==='refresh'){
            $row=sf_runway_update(static function(&$state)use($uid,$scope,$value){
                $voice=sf_runway_voice_owned($state,$uid,$scope,$value);
                if(($voice['checkAfter']??0)>time())return null;
                $state['customVoices'][$value]['checkAfter']=time()+5;
                return $voice;
            });
            if(!$row)return;
            $result=sf_runway_voice_request($key,'GET',$row['remote']);
            sf_runway_update(static function(&$state)use($uid,$scope,$value,$result){
                $voice=sf_runway_voice_owned($state,$uid,$scope,$value);
                unset($voice['deleting']);
                $state['customVoices'][$value]=$result+$voice;
            });
            return;
        }
        $row=sf_runway_update(static function(&$state)use($uid,$scope,$value){
            $voice=sf_runway_voice_owned($state,$uid,$scope,$value);
            if($state['settings']['voice']===$value)throw new SfRunwayError('Select another default voice before removing this one.');
            foreach(['jobs','tests','productions'] as $bucket)foreach($state[$bucket]??[] as $job){
                if($job['voice']===$value&&!in_array($job['state'],['ready','failed','draft'],true))
                    throw new SfRunwayError('A render is still using this voice. Wait for it to finish.');
            }
            $state['customVoices'][$value]['deleting']=true;
            return $voice;
        });
        try{sf_runway_voice_request($key,'DELETE',$row['remote']);}
        catch(Throwable $e){
            sf_runway_update(static function(&$state)use($value){unset($state['customVoices'][$value]['deleting']);});
            throw $e;
        }
        sf_runway_update(static function(&$state)use($value){unset($state['customVoices'][$value]);});
    }finally{if(is_resource($lock))fclose($lock);}
}
