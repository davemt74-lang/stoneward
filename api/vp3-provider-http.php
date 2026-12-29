<?php
declare(strict_types=1);

/** Only keep bounded response metadata. Never forward URLs, cookies, credentials or response text. */
function sf_vp3_response_headers(array &$headers): Closure {
    return static function($handle,string $line)use(&$headers):int{
        if(str_starts_with($line,'HTTP/'))$headers=[];
        if(strlen($line)<160&&str_contains($line,':')){
            [$name,$value]=explode(':',$line,2);
            $name=strtolower(trim($name));
            if(in_array($name,['retry-after','cf-ray','cf-mitigated','x-request-id'],true))$headers[$name]=trim($value);
        }
        return strlen($line);
    };
}

function sf_vp3_provider_retry(string $value):int {
    if(preg_match('/^[0-9]{1,10}$/D',$value))return (int)$value;
    $date=DateTimeImmutable::createFromFormat(DATE_RFC7231,$value,new DateTimeZone('UTC'));
    return $date && $date->format(DATE_RFC7231)===$value ? max(0,$date->getTimestamp()-time()) : 0;
}

function sf_vp3_provider_http(int $status,string $mime,array $headers,string $method,string $endpoint,string $action,int $duration,bool $expected):void {
    $limited=$status===429;
    $blocked=in_array($status,[401,403,406],true);
    if($expected&&!$limited&&$status!==406&&empty($headers['retry-after']))return;
    if(!$limited&&!$blocked&&$status<500&&$mime!=='text/html')return;
    $path='/api/'.$endpoint;
    $action=preg_match('/^[a-z][a-z_.]{0,48}$/D',$action)?$action:'provider';
    $mime=in_array($mime,['application/json','text/html','text/plain','application/problem+json'],true)?$mime:'other';
    $at=gmdate('Y-m-d H:i:s');
    $details=['source'=>'vp3','utc'=>$at,'method'=>$method,'path'=>$path,'operation'=>$action,
        'status'=>$status,'content_type'=>$mime,'attempt'=>1,'duration_ms'=>max(0,$duration)];
    $ray=$headers['cf-ray']??'';
    if(preg_match('/^[a-f0-9]{12,32}(?:-[A-Z]{3})?$/iD',$ray))$details['ray_id']=$ray;
    $id=$headers['x-request-id']??'';
    if(preg_match('/^(?:[a-f0-9]{16,32}|[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12})$/iD',$id))$details['request_id']=$id;
    if(($headers['cf-mitigated']??'')==='challenge')$details['challenge']=true;
    $delay=sf_vp3_provider_retry((string)($headers['retry-after']??''));
    if($delay>0)$details['retry_after']=$delay;
    $label=$limited?'VP3 is limiting requests.':($blocked?'VP3 hosting rejected the request.':
        ($status>=500?'VP3 is temporarily unavailable.':'VP3 returned an unexpected page.'));
    $message="$label $method $path (HTTP $status) · $mime at $at UTC.".
        (isset($details['ray_id'])?' Ray ID '.$details['ray_id'].'.':'').
        ($delay?' Wait '.$delay.' seconds before checking again.':'');
    $code=$limited?'provider_rate_limited':($blocked?'provider_http_'.$status:
        ($status>=500?'provider_unreachable':'provider_response_invalid'));
    throw new SfVp3MusicException($code,$message,$status===403||$limited?$status:($status>=500?503:502),
        $limited||$status>=500,$details);
}
