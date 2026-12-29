<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** Unselected recordings do not have public image grants. Only Admin's catalog
 * view receives these local previews. Imported song records retain public URLs. */
function sf_vp3_preview_stamp(array $c,string $recording,string $target):string {
    return hash_hmac('sha256',sf_vp3_music_json(['catalog-preview',$c['installation_id'],$c['site_id'],$recording,$target]),$c['credential_payload']);
}

function sf_vp3_preview_item(array $item,array $c):array {
    if(!empty($item['selected']))return $item;
    foreach(['artwork'=>'song','album_artwork'=>'album'] as $field=>$target){
        if(empty($item[$field]['url']))continue;
        $id=$item['recording_id'];
        $item[$field]['url']='api/vp3-music.php?action=provider_artwork&recording_id='.$id.'&target='.$target
            .'&stamp='.sf_vp3_preview_stamp($c,$id,$target);
    }
    return $item;
}

function sf_vp3_preview_fetch(string $url,string $bearer):array {
    if(!function_exists('curl_init'))sf_vp3_music_fail('transport_unavailable','PHP cURL is required for artwork.',503);
    $host=(string)parse_url($url,PHP_URL_HOST);$ip=sf_vp3_music_resolve($host)[0];
    $ch=curl_init($url);$bytes='';$headers=[];
    curl_setopt_array($ch,[CURLOPT_HEADERFUNCTION=>sf_vp3_response_headers($headers),CURLOPT_HTTPHEADER=>['Accept: image/jpeg,image/png,image/webp','Authorization: Bearer '.$bearer],
        CURLOPT_FOLLOWLOCATION=>false,CURLOPT_MAXREDIRS=>0,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_PROXY=>'',
        CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_NETRC=>CURL_NETRC_IGNORED,
        CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>12,
        CURLOPT_RESOLVE=>[$host.':443:'.(str_contains($ip,':')?'['.$ip.']':$ip)],
        CURLOPT_WRITEFUNCTION=>static function($unused,string $chunk)use(&$bytes):int{
            if(strlen($bytes)+strlen($chunk)>8388608)return 0;
            $bytes.=$chunk;return strlen($chunk);
        }]);
    $ok=curl_exec($ch);
    $type=strtolower(trim(explode(';',(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE))[0]));
    $status=$ok?(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE):0;
    curl_close($ch);
    return [$status,$type,$bytes,$headers];
}

function sf_vp3_preview_read(array $query,array $ctx):array {
    sf_vp3_music_fields($query,['action','recording_id','target','stamp']);
    $id=sf_vp3_music_uuid($query['recording_id']??null);
    $target=$query['target']??'';
    $state=sf_vp3_music_read_state();
    $c=sf_vp3_music_active_connection($state);
    $fail=static fn()=>sf_vp3_music_fail('artwork_missing','Refresh the VP3 catalog artwork.',404);
    if($c['state']!=='ready'||$c['origin']!==sf_vp3_music_origin($ctx['site_base_url']??'')
        ||!in_array($target,['song','album'],true)||!sf_vp3_v2_hex($query['stamp']??null)
        ||!hash_equals(sf_vp3_preview_stamp($c,$id,$target),$query['stamp']))$fail();
    sf_vp3_v2_require_binding($c,$ctx);
    $provider=sf_vp3_music_provider_url($c['provider_url']);
    if($provider!==$c['provider_url'])$fail();
    $url=substr($provider,0,-strlen('music-provider-v1.php')).'music-provider-artwork-v1.php?site_id='
        .sf_vp3_music_uuid($c['site_id']).'&recording_id='.$id.($target==='album'?'&kind=album':'');
    require_once __DIR__.'/ai.php';
    try{$bearer=sf_ai_decrypt($c['credential_payload']);}catch(Throwable){$fail();}
    if(!is_string($bearer)||!preg_match('/^vmp1_[a-f0-9]{64}$/D',$bearer))$fail();
    // Only the CLI fixture supplies a loopback transport. The browser cannot choose the destination.
    $start=hrtime(true);
    $response=(PHP_SAPI==='cli'&&isset($ctx['preview_transport']))
        ?$ctx['preview_transport']($url,$bearer):sf_vp3_preview_fetch($url,$bearer);
    [$status,$type,$bytes]=$response;
    sf_vp3_provider_http($status,$type,$response[3]??[],'GET','music-provider-artwork-v1.php','catalog.preview',
        (int)((hrtime(true)-$start)/1000000),false);
    if($status!==200||!in_array($type,['image/png','image/jpeg','image/webp'],true)||!is_string($bytes)||strlen($bytes)>8388608)$fail();
    $info=@getimagesizefromstring($bytes);
    if(!$info||$info['mime']!==$type||$info[0]<1||$info[1]<1||max($info[0],$info[1])>16384||$info[0]*$info[1]>40000000
        ||(new finfo(FILEINFO_MIME_TYPE))->buffer($bytes)!==$type)$fail();
    sf_vp3_music_expect_revision(sf_vp3_music_read_state(),$state['revision']);
    require_once __DIR__.'/vp3-catalog-progress.php';
    return sf_vp3_admin_thumbnail($type,$bytes);
}
