<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/vp3-music-core.php';
require_once __DIR__.'/vp3-music-connect.php';
require_once __DIR__.'/vp3-edition-inventory.php';

/** Check only the public address and local files. Do not create or inspect any grants. */
function sf_vp3_listener_preflight():string {
    foreach(['vp3-connections.php','assets/js/vp3-connections.js','assets/css/vp3-connections.css',
        'api/stoneward-vp3.php','api/stoneward-vp3-audio.php','api/stoneward-vp3-core.php',
        'api/stoneward-vp3-settings.php'] as $file){
        if(!is_readable(SF_ROOT.'/'.$file))return 'missing_files';
    }
    try{
        require_once __DIR__.'/stoneward-vp3-core.php';
        sf_vp3_listener_origin();
        return 'configured';
    }catch(SfVp3ListenerError $e){
        return $e->getMessage()==='site_origin_mismatch'?'wrong_host':'missing_address';
    }catch(Throwable){return 'unchecked';}
}

function sf_vp3_health(array $ctx):array {
    $s=sf_vp3_music_read_state();$c=$s['connection']??null;$start=microtime(true);
    $r=['ok'=>true,'build'=>'1.3.394','events'=>array_reverse($s['connect_events']??[]),'checked'=>gmdate('c'),
        'listener_setup'=>sf_vp3_listener_preflight(),'catalog'=>false,'access'=>$c?'unchecked':'disconnected','publishing'=>null,'schema'=>false,'compatible'=>false,
        'tools'=>false,'import_pending'=>!empty($s['pending']),'remote_revocation'=>!empty($s['vp3_revoke_pending'])];
    $r['edition_policy']=sf_vp3_edition_policy();
    if($c)$r+=sf_vp3_v2_projection($c);
    try{sf_vp3_music_catalog_snapshot();$r['catalog']=true;}catch(Throwable){}
    try{
        $url=$c['provider_url']??sf_vp3_music_provider_url('https://vp3.me');
        $info=sf_vp3_music_transport($url,'GET',null,null,$ctx);
        $r['schema']=($info['connection_ready']??false)===true&&($info['connection_v2_ready']??true)===true;
        $r['outbound_available']=in_array('connect.prepare',(array)($info['capabilities']??[]),true);
        $r['tools']=($info['connect_tools_ready']??false)===true;
        $r['compatible']=($info['connection_profile']??'')==='stoneward_connect_v1'
            &&($info['connection_site_format']??'')==='hostname'&&($info['api_url']??null)===$url;
        if(is_string($info['connect_build']??null)&&preg_match('/^[0-9.]{1,20}$/D',$info['connect_build']))$r['provider']=$info['connect_build'];
        if($c){
            if($c['installation_id']!==($info['installation_id']??null)||$c['origin']!==sf_vp3_music_origin($ctx['site_base_url']??''))
                sf_vp3_music_fail('origin_changed','Reconnect the correct artist site.',409);
            if(isset($c['security']))sf_vp3_v2_require_origin($c['origin'],$ctx);
            $report=sf_vp3_connect_provider($c,['action'=>'connect.status'],$ctx);
            if(isset($c['security']))sf_vp3_v2_confirm($c,$report);
            $r['access']='verified';
            $r['publishing']=($report['enabled']??false)===true;
            $r['selected']=count(sf_vp3_music_ids($report['recording_ids']??[]));
            $ready=array_flip(sf_vp3_music_ids($report['streamable_ids']??[]));
            if($r['catalog']){
                // Health remains read-only. Check this response against the actual local grants
                // in memory, even if a dashboard refresh has not persisted the new status.
                require_once __DIR__.'/vp3-hosting.php';
                sf_vp3_hosting_snapshot($s['connection'],$report);
                $s['connection']['state']='ready';
                $r['hosting']=sf_vp3_hosting_counts($s);
                foreach(sf_vp3_hosting_inventory($s) as $row)
                    if(!in_array($row['status'],['linked','current'],true))unset($ready[$row['recording_id']]);
            }
            $r['edition_policy']=sf_vp3_edition_policy($c,$report);
            $r['ready']=count($ready);
            $r['last_stream_ms']=sf_vp3_music_int($report['stats']['last_playback_ms']??0);
        }
    }catch(SfVp3MusicException $e){
        $r['problem']=$e->publicCode;$r['remedy']=$e->getMessage();
        if($c)$r['access']=match($e->publicCode){
            'connection_unavailable','invalid_credential'=>'Authorization revoked or expired',
            'provider_unreachable','provider_rate_limited','provider_http_403','provider_http_401'=>'Temporarily unreachable',
            default=>'Unverified'
        };
    }
    $r['duration_ms']=(int)round((microtime(true)-$start)*1000);
    return $r;
}
function sf_vp3_record_check(string $step,string $result,int $ms):void {
    // No payload, user identifiers, provider text, URL or token fragments.
    try{
        sf_vp3_music_mutate(static function(&$s)use($step,$result,$ms){
            $rows=$s['connect_events']??[];$last=end($rows);
            if($step==='pair_poll'&&($last['step']??null)===$step&&($last['result']??null)===$result)return;
            $rows[]=['step'=>$step,'result'=>$result,'time'=>gmdate('c'),'ms'=>$ms,'ref'=>bin2hex(random_bytes(5))];
            $s['connect_events']=array_slice($rows,-36);
            if($step==='disconnect'&&$result==='ok'&&empty($s['connection']))$s['vp3_revoke_pending']=true;
            if($step==='pair_poll'&&$result==='connected')unset($s['vp3_revoke_pending']);
        });
    }catch(Throwable){}
}
function sf_vp3_tools_dispatch(array $input,int $actor,array $ctx):array {
    if($actor<1)sf_vp3_music_fail('forbidden','An administrator must be signed in.',403);
    $action=$input['action']??null;
    if(!is_string($action))sf_vp3_music_fail('invalid_request','Choose a connection action.');
    if($action==='edition_inventory')return sf_vp3_edition_inventory($input);
    if($action==='connect_health'){
        sf_vp3_music_fields($input,['action']);
        return sf_vp3_health($ctx);
    }
    $start=microtime(true);$result='unavailable';
    $extra=in_array($action,['artist_preview','artist_submit','artist_withdraw','edition_pilot'],true);
    try{
        if(in_array($action,['listening_report','recovery_policy','selection_patch'],true)){
            require_once __DIR__.'/vp3-listening-report.php';
            $data=sf_vp3_listening_action($input,$actor,$ctx);
        }elseif($extra){
            $s=sf_vp3_music_read_state();$rev=sf_vp3_music_int($input['expected_revision']??null);
            sf_vp3_music_expect_revision($s,$rev);$c=sf_vp3_music_active_connection($s);
            if($c['state']!=='ready'||$c['origin']!==sf_vp3_music_origin($ctx['site_base_url']??''))
                sf_vp3_music_fail('origin_changed','Check this site connection first.',409);
            if($action==='edition_pilot'){
                if(($c['security']??null)==='standard')
                    sf_vp3_music_fail('verification_required','Verify the site before a rehearsal.',403);
                sf_vp3_music_fields($input,['action','expected_revision','request_id','edition']);
                $r=sf_vp3_music_backend($c,['action'=>'edition.pilot','request_id'=>sf_vp3_music_uuid($input['request_id']??null),'edition'=>$input['edition']??null],$ctx);
                sf_vp3_music_validate_site($r,$c);
                if(($r['simulation']??false)!==true||($r['charged_cents']??null)!==0)
                    sf_vp3_music_fail('invalid_receipt','VP3 did not verify an isolated rehearsal.',502);
                $data=['ok'=>true,'unit'=>sf_vp3_music_text($r['unit']??'',12),'receipt'=>sf_vp3_music_text($r['receipt']??'',12)];
            }else{
                require_once __DIR__.'/vp3-artist-bridge.php';
                $data=sf_vp3_artist_admin($c,$input,$ctx);
            }
            sf_vp3_music_expect_revision(sf_vp3_music_read_state(),$rev);
        }else $data=sf_vp3_music_action($input,$actor,$ctx);
        $result=$action==='pair_poll'?($data['phase']??(!empty($data['waiting'])?'pending':'connected')):'ok';
        if($action==='disconnect'&&!empty($data['remote_revoked']))$result='revoked';
        return $data;
    }catch(SfVp3MusicException $e){$result=$e->publicCode;throw $e;}
    finally{
        if($extra||in_array($action,['pair_start','pair_poll','pair_cancel','connect','disconnect','dashboard','import','publish','sync_run','recovery_policy'],true))
            sf_vp3_record_check($action,$result,(int)round((microtime(true)-$start)*1000));
    }
}
