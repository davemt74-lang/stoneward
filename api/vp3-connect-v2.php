<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

// Only the fixed provider discovered by Stoneward can receive an installation secret.
const SF_VP3_CONNECT_PROVIDER='https://vp3.me/api/music-provider-v1.php';
const SF_VP3_CONNECT_SECURITY=['standard','https','dns','managed'];

function sf_vp3_v2_hex(mixed $value):bool {
    return is_string($value)&&preg_match('/^[a-f0-9]{64}$/D',$value)===1;
}

function sf_vp3_v2_managed_available(string $origin):bool {
    return $origin!==''&&getenv('STONEWARD_VP3_MANAGED_ORIGIN')===$origin
        &&sf_vp3_v2_hex(getenv('STONEWARD_VP3_MANAGED_CONTROL'));
}

function sf_vp3_v2_require_origin(string $origin,array $ctx):void {
    $address=$ctx['site_base_url']??sf_public_base_url();
    if($address==='')sf_vp3_music_fail('origin_changed','Set the public HTTPS site address in Stoneward before using VP3 Connect.',409);
    if($origin!==sf_vp3_music_origin($address))
        sf_vp3_music_fail('origin_changed','The public address changed. Approve the new address in VP3.',409);
    if(PHP_SAPI!=='cli'){
        $host=strtolower((string)($_SERVER['HTTP_HOST']??''));
        if(!sf_cookie_secure()||!in_array('https://'.$host,[$origin,$origin.':443'],true))
            sf_vp3_music_fail('origin_changed','Use the configured public HTTPS hostname for VP3 Connect.',409);
    }
}

// All v2 service calls, including catalog uploads, are scoped to one Stoneward site and one VP3 provider.
function sf_vp3_v2_require_binding(array $binding,array $ctx):void {
    if(!isset($binding['security']))return;
    if($binding['provider_url']!==SF_VP3_CONNECT_PROVIDER)
        sf_vp3_music_fail('provider_origin_mismatch','Check the saved VP3 address.',409);
    sf_vp3_v2_require_origin($binding['origin'],$ctx);
}

function sf_vp3_v2_projection(array $c):array {
    if(!isset($c['security']))return [];
    return ['security'=>$c['security'],'ttl_days'=>$c['ttl_days'],'expires_ms'=>$c['expires_ms'],
        'renewal_pending'=>isset($c['renewal_payload'])];
}

// Only the initiating admin can recover a pending request after closing the tab.
function sf_vp3_v2_pending(array $state,int $actor):?array {
    $p=$state['pairing']??null;
    if($actor<1||!isset($p['security'])||$p['actor']!==$actor||$p['revision']!==$state['revision']
        ||$p['proof']['expires_at']<=time()||!empty($state['pending']))return null;
    $id=$p['proof']['request_hash'];
    $info=['pair_id'=>$id,'code'=>strtoupper(substr($id,0,8)),'origin'=>$p['proof']['origin'],
        'security'=>$p['security'],'ttl_days'=>$p['ttl_days'],'expires_at'=>$p['proof']['expires_at']];
    if($p['security']==='dns'){
        $info['dns_name']='_vp3-connect.'.parse_url($info['origin'],PHP_URL_HOST);
        $info['dns_value']='vp3-connect='.$p['challenge'];
    }
    return $info;
}

function sf_vp3_v2_control(array $state,string $origin,string $security):string {
    if($security==='managed'){
        if(!sf_vp3_v2_managed_available($origin))
            sf_vp3_music_fail('managed_unavailable','Managed verification requires provisioning for this exact site.',409);
        return getenv('STONEWARD_VP3_MANAGED_CONTROL');
    }
    require_once __DIR__.'/ai.php';
    try{$control=sf_ai_decrypt($state['connect_control']??'');}
    catch(Throwable){$control='';}
    if(!sf_vp3_v2_hex($control))sf_vp3_music_fail('credential_unavailable','Restore this installation’s protected connection settings.',409);
    return $control;
}

function sf_vp3_v2_request(array $state,array $binding,string $action,array $fields,array $ctx,?string $bearer=null):array {
    sf_vp3_v2_require_binding($binding,$ctx);
    $origin=$binding['origin'];
    $result=sf_vp3_music_transport(SF_VP3_CONNECT_PROVIDER,'POST',[
        'protocol'=>SF_VP3_PROVIDER_PROTOCOL,'action'=>$action,'installation_id'=>$binding['installation_id'],
        'origin'=>$origin,'control'=>sf_vp3_v2_control($state,$origin,$binding['security']),
    ]+$fields,$bearer,$ctx);
    if(($result['installation_id']??null)!==$binding['installation_id']
        ||(isset($fields['site_id'])&&($result['site_id']??null)!==$fields['site_id']))
        sf_vp3_music_fail('connection_conflict','The provider or site changed. Refresh VP3 Connect.',409);
    return $result;
}

// Persist the control before talking to VP3. Simultaneous launches must share the same installation identity.
function sf_vp3_v2_prepare(array $input,array &$proof,string $installation,int $revision,array $ctx):array {
    $origin=$proof['origin'];
    sf_vp3_v2_require_origin($origin,$ctx);
    $state=sf_vp3_music_read_state();
    sf_vp3_music_expect_revision($state,$revision);
    $current=$state['connection']??null;
    $security=array_key_exists('security',$input)?$input['security']:($current['security']??($current?'https':'standard'));
    $days=array_key_exists('ttl_days',$input)?$input['ttl_days']:($current['ttl_days']??90);
    if(!in_array($security,SF_VP3_CONNECT_SECURITY,true)||!in_array($days,[30,60,90],true)
        ||($security==='standard'&&$days!==90))
        sf_vp3_music_fail('invalid_request','Choose a supported security mode and access period.');
    if($current&&$current['origin']===$origin&&($current['security']??'https')!=='standard'&&$security==='standard')
        sf_vp3_music_fail('verification_required','This site requires domain verification. Select Enhanced security.',409);
    if($security!=='managed'&&!isset($state['connect_control'])){
        $state=sf_vp3_music_mutate(function(&$s)use($revision){
            sf_vp3_music_expect_revision($s,$revision);
            if(!isset($s['connect_control']))$s['connect_control']=sf_ai_encrypt(bin2hex(random_bytes(32)));
            return $s;
        });
    }
    $binding=['provider_url'=>$proof['provider_url'],'installation_id'=>$installation,'origin'=>$origin,'security'=>$security];
    $res=sf_vp3_v2_request($state,$binding,'connect.prepare',['request_hash'=>$proof['request_hash'],
        'credential_hash'=>$proof['credential_hash'],'security'=>$security,'ttl_days'=>$days],$ctx);
    $now=time();
    if(($res['security']??null)!==$security||($res['ttl_days']??null)!==$days
        ||($res['request_hash']??null)!==$proof['request_hash']||!sf_vp3_v2_hex($res['challenge']??null)
        ||!is_int($res['expires_at']??null)||$res['expires_at']<=$now||$res['expires_at']>$now+660)
        sf_vp3_music_fail('provider_response_invalid','VP3 did not confirm this connection request.',502);
    $proof['expires_at']=min($proof['expires_at'],$res['expires_at']);
    return ['security'=>$security,'ttl_days'=>$days,'challenge'=>$res['challenge']];
}

function sf_vp3_v2_cancel(array $state,array $pairing,array $ctx):void {
    if(!isset($pairing['security']))return;
    $binding=$pairing['proof']+['installation_id'=>$pairing['installation_id'],'security'=>$pairing['security']];
    try{
        sf_vp3_v2_request($state,$binding,'connect.cancel',['request_hash'=>$binding['request_hash']],$ctx);
    }catch(Throwable){} // A failed cancellation still invalidates the local request.
}

function sf_vp3_v2_confirm(array $c,array $status):int {
    $expires=$status['site']['credential_expires_ms']??$status['credential_expires_ms']??null;
    $now=time()*1000;
    if(($status['security']??null)!==$c['security']||($status['ttl_days']??null)!==$c['ttl_days']
        ||!is_int($expires)||$expires<=$now||$expires>$now+$c['ttl_days']*86400000+60000)
        sf_vp3_music_fail('provider_identity_mismatch','The connection security settings or expiry changed. Review the connection.',409);
    return $expires;
}

/** Rotate once within the renewal window. Keep the candidate encrypted before the provider commits.
 * Reuse the exact candidate on retry. Nothing holds a file lock during a network call. */
function sf_vp3_v2_renew(array $state,array $ctx):array {
    $c=$state['connection']??null;
    if(!isset($c['security']))return $state;
    sf_vp3_v2_require_origin($c['origin'],$ctx);
    if(!isset($c['renewal_payload'])&&$c['expires_ms']>time()*1000+7*86400000)return $state;
    if(!empty($state['pending'])||($state['pairing']['proof']['expires_at']??0)>time())return $state;
    require_once __DIR__.'/ai.php';
    $c=sf_vp3_music_mutate(function(&$s)use($state,$c){
        sf_vp3_music_expect_revision($s,$state['revision']);
        if(!empty($s['pending'])||($s['pairing']['proof']['expires_at']??0)>time()
            ||$s['connection']['credential_payload']!==$c['credential_payload'])return null;
        $s['connection']['renewal_payload']??=sf_ai_encrypt('vmp1_'.bin2hex(random_bytes(32)));
        return $s['connection'];
    });
    if(!$c)return sf_vp3_music_read_state();
    try{
        $old=sf_ai_decrypt($c['credential_payload']);
        $new=sf_ai_decrypt($c['renewal_payload']);
    }catch(Throwable){sf_vp3_music_fail('credential_unavailable','Restore the saved credential or reconnect to VP3.',409);}
    if(!preg_match('/^vmp1_[a-f0-9]{64}$/D',$new)||$old===$new)
        sf_vp3_music_fail('credential_unavailable','Reconnect to VP3 to renew access.',409);
    $result=sf_vp3_v2_request($state,$c,'connect.renew',['site_id'=>$c['site_id'],
        'credential_hash'=>hash('sha256',$new)],$ctx,$old);
    $expires=sf_vp3_v2_confirm($c,$result);
    if($expires<=$c['expires_ms'])sf_vp3_music_fail('provider_response_invalid','VP3 did not extend connection access.',502);
    return sf_vp3_music_mutate(function(&$s)use($state,$c,$expires){
        sf_vp3_music_expect_revision($s,$state['revision']);
        $latest=&$s['connection'];
        if($latest['credential_payload']===$c['renewal_payload'])return $s;
        if($latest['credential_payload']!==$c['credential_payload']||($latest['renewal_payload']??null)!==$c['renewal_payload'])
            sf_vp3_music_fail('connection_conflict','The connection changed during renewal.',409);
        $latest['credential_payload']=$c['renewal_payload'];
        unset($latest['renewal_payload']);
        $latest['expires_ms']=$expires;
        $latest['last_renewed_at']=gmdate('c');
        return $s;
    });
}

function sf_vp3_v2_revoke(array $state,array $ctx):bool {
    $c=$state['connection']??null;
    if(!isset($c['security']))return false;
    require_once __DIR__.'/ai.php';
    foreach(['credential_payload','renewal_payload'] as $key){
        if(!isset($c[$key]))continue;
        try{
            $result=sf_vp3_v2_request($state,$c,'connect.revoke',['site_id'=>$c['site_id']],$ctx,sf_ai_decrypt($c[$key]));
            if(($result['revoked']??false)===true)return true;
        }catch(Throwable){} // If the provider is offline, the administrator can still disconnect locally.
    }
    return false;
}
