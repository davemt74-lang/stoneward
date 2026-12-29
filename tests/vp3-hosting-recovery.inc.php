<?php
declare(strict_types=1);
// Loaded only by the isolated 43-song HTTP fixture. All names, recordings and origins are synthetic.
if(PHP_SAPI!=='cli'||!defined('SF_ROOT')||!str_starts_with(SF_ROOT,sys_get_temp_dir().'/sf-managed-vp3-'))exit;

function managedInterruptSwitch(string $stage,array $fields,array $ctx,PDO $pdo):void {
    $id=$fields['track_id'];$rid=$fields['recording_id'];
    $revision=sf_vp3_music_read_state()['revision'];
    $pending=null;$public=SF_ROOT.'/assets/js/catalog.js';
    $fault=static function($url,$method,$body,$token,$upload)use($ctx,$stage,$id,$rid,&$pending,$public){
        if(($body['action']??'')!=='hosted.verify')return $ctx['transport']($url,$method,$body,$token,$upload);
        $state=sf_vp3_music_read_state();$track=sf_track_map()[$id];
        $key=$state['connection']['installation_id'].':'.$rid;
        if(empty($track['vp3_hosted']['activation_pending'])||!isset($state['hosting_pending'][$key])||
            sf_vp3_music_source_for_track($track,$state)||sf_public_track_projection($track)['audio']!=='')
            throw new RuntimeException('Missing durable and exclusive hosting intent before verification');
        if($stage==='before')sf_vp3_music_fail('provider_unreachable','Simulated unavailable provider.',503);
        $reply=$ctx['transport']($url,$method,$body,$token,$upload);
        if($stage==='dropped')sf_vp3_music_fail('provider_unreachable','Simulated reply lost after verification.',503);
        if($stage==='identity')$reply['body']['proof']['workspace_id']++;
        if($stage==='private_state')$pending=$state;
        if($stage==='public_catalog'){
            rename($public,$public.'.previous');mkdir($public);
        }
        if($stage==='catalog')file_put_contents(SF_ROOT.'/data/catalog.json',"\n",FILE_APPEND);
        return $reply;
    };
    $attempt=fn()=>sf_vp3_music_action(['action'=>'activate_hosting','expected_revision'=>$revision]+$fields,1,
        ['transport'=>$fault]+$ctx);
    if($stage==='private_state'){
        $attempt();
        // Restore the exact journal that would survive a crash between the two local writes.
        sf_vp3_music_write_state($pending);
    }else{
        set_error_handler(static function(int $number,string $message):never{throw new ErrorException($message,0,$number);});
        try{
            managedReject($attempt,match($stage){'catalog','public_catalog'=>'catalog_conflict',
                'identity'=>'hosting_mismatch',default=>'provider_unreachable'});
        }finally{
            restore_error_handler();
            if(is_dir($public)){rmdir($public);rename($public.'.previous',$public);}
        }
    }
    $state=sf_vp3_music_read_state();
    $row=array_column(sf_vp3_hosting_inventory($state),null,'track_id')[$id];
    $q=$pdo->prepare('SELECT COUNT(*) FROM music_provider_hosted_v1 WHERE recording_id=?');
    $q->execute([$rid]);
    managedCheck($row['status']==='pending'&&$row['available']&&!sf_vp3_music_source_for_track(sf_track_map()[$id],$state)
        &&(int)$q->fetchColumn()===($stage==='before'?0:1),
        'Interrupted switch ('.$stage.') has no ungranted start or archive route and offers a reviewed retry');
}

function managedReconnect(array $batch,array $ctx,Closure $post,Closure $http,PDO $pdo,array $fx):void {
    $original=sf_vp3_music_read_state();$c=$original['connection'];
    $id=array_key_first($batch);$rid=$batch[$id];$track=sf_track_map()[$id];
    $old=sf_vp3_music_source_for_track($track,$original);
    $oldGrant=sf_vp3_hosted_playback_source($track,$original,$old,false,$ctx);
    $drop=static function($url,$method,$body,$token,$upload)use($ctx){
        $reply=$ctx['transport']($url,$method,$body,$token,$upload);
        if(in_array($body['action']??null,['connect.status','connect.renew'],true))
            sf_vp3_music_fail('provider_unreachable','Simulated lost response.',503);
        return $reply;
    };
    $pair=$post('pair_start');
    parse_str(parse_url($pair['approval_url'],PHP_URL_QUERY),$query);
    $request=music_site_connect_v1_start($query,time());
    $review=music_site_connect_v1_review($pdo,['id'=>11,'role'=>'customer'],$request,music_provider_v1_now());
    music_site_connect_v1_approve($pdo,11,$review,['form_id'=>$review['form_id'],'action'=>'reconnect',
        'workspace_id'=>'1','confirm'=>'1']); // Deliberately no publishing permission.
    $poll=['pair_id'=>$pair['pair_id']];
    managedReject(fn()=>sf_vp3_music_action(['action'=>'pair_poll','expected_revision'=>$original['revision']]+$poll,
        1,['transport'=>$drop]+$ctx),'provider_unreachable');
    managedCheck(isset(sf_vp3_music_read_state()['pairing'])&&sf_vp3_music_read_state()['connection']===$c,
        'Lost reconnect acknowledgement preserves the exact outstanding manager request');
    $post('pair_poll',$poll);
    $s=sf_vp3_music_read_state();
    $dashboard=$post('dashboard');
    $inventory=$post('publish_catalog');
    $rows=array_column($inventory['hosting'],null,'track_id');
    require_once SF_ROOT.'/api/vp3-connect-tools.php';
    $health=sf_vp3_health($ctx);
    managedCheck($health['ready']===0&&$health['hosting']['needs_verification']===43&&$health['access']==='verified'
        &&!str_contains(json_encode($health),'hosting_proofs'),'Read-only Connection health distinguishes active site access from stale playback');
    foreach([401=>'Authorization revoked or expired',503=>'Temporarily unreachable'] as $code=>$label){
        $down=static function($url,$method,$body,$token,$upload)use($ctx,$code){
            if(($body['action']??'')!=='connect.status')return $ctx['transport']($url,$method,$body,$token,$upload);
            return ['status'=>$code,'body'=>['protocol'=>SF_VP3_PROVIDER_PROTOCOL,'ok'=>false,'code'=>'connection_inactive']];
        };
        $diagnostic=sf_vp3_health(['transport'=>$down]+$ctx);
        managedCheck($diagnostic['access']===$label&&!isset($diagnostic['ready']),'Health reports '.$label.' without claiming playback readiness');
    }
    managedCheck($s['connection']['site_id']===$c['site_id']&&$s['connection']['site_revision']===$c['site_revision']+1
        &&!$inventory['enabled']&&$dashboard['stats']['linked']===43&&$dashboard['stats']['ready']===0
        &&$dashboard['hosting']['needs_verification']===43&&count(array_filter($rows,fn($r)=>$r['status']==='needs_verification'&&$r['available']))===43
        &&!sf_vp3_music_source_for_track($track,$s),'All 43 stale proofs are visible and repairable after a manager reconnect without a publishing grant');
    managedReject(fn()=>sf_vp3_hosted_playback_source($track,$s,$old,false,$ctx),'source_unavailable');
    try{
        music_provider_v1_playback_action($pdo,provider_playback_test_begin($c,$rid,
            ['play_id'=>$oldGrant['play_id'],'hosted_grant'=>$oldGrant['hosted_grant']]),['origin'=>$c['origin']]);
        throw new LogicException('Retired play grant was accepted');
    }catch(MusicProviderV1Exception $e){
        managedCheck($e->publicCode==='hosted_unavailable','Pre-reconnect grant rejected at VP3');
    }
    $first=['track_id'=>$id,'recording_id'=>$rid,'confirmed'=>true];
    managedReject(fn()=>$post('activate_hosting',$first+['review'=>str_repeat('a',64)]),'hosting_conflict');
    foreach(['workspace_id'=>2,'site_id'=>music_song_metadata_v1_uuid(),'installation_id'=>music_song_metadata_v1_uuid(),
        'origin'=>'https://other.example.com'] as $name=>$different){
        $differentState=$s;$differentState['connection'][$name]=$different;
        managedReject(fn()=>sf_vp3_activate_hosting($differentState,$first,$ctx,1),'hosting_not_linked');
    }
    $differentState=$s;
    $differentState['imports'][$c['installation_id'].':'.$rid]['asset_id']=music_song_metadata_v1_uuid();
    managedReject(fn()=>sf_vp3_activate_hosting($differentState,$first,$ctx,1),'hosting_not_linked');
    managedCheck(!isset(sf_vp3_music_read_state()['hosting_pending'][$c['installation_id'].':'.$rid]),
        'Review mismatch and foreign workspace, site, installation, origin and asset blocked before verification');
    foreach($batch as $local=>$recording){
        $result=$post('activate_hosting',['track_id'=>$local,'recording_id'=>$recording,'confirmed'=>true,'review'=>$rows[$local]['review']]);
        if(!$result['hosted'])throw new RuntimeException('Re-verification failed');
    }
    $dashboard=$post('dashboard');
    managedCheck($dashboard['stats']['ready']===43&&$dashboard['hosting']['current']===43,
        'Same-site re-verification restores all 43 proofs against existing assets');
    $due=(time()+3600)*1000;
    $pdo->prepare('UPDATE music_provider_sites_v1 SET credential_expires_ms=? WHERE site_id=?')->execute([$due,$c['site_id']]);
    sf_vp3_music_mutate(static function(&$state)use($due){$state['connection']['expires_ms']=$due;});
    managedReject(fn()=>sf_vp3_catalog_worker(['transport'=>$drop]+$ctx),'provider_unreachable');
    $before=sf_vp3_music_read_state()['connection'];
    $worker=sf_vp3_catalog_worker($ctx);
    $state=sf_vp3_music_read_state();
    managedCheck($worker===['processed'=>0]&&$before['renewal_payload']===$state['connection']['credential_payload']&&
        $before['site_revision']===$state['connection']['site_revision']&&$post('dashboard')['stats']['ready']===43,
        'Manual-mode worker recovers lost renewal acknowledgement with no hosting revision change');
    $tracks=sf_track_map();
    foreach($batch as $local=>$recording){
        $row=$tracks[$local];$ref=sf_vp3_music_source_for_track($row,$state);
        foreach([false,true] as $preview){
            $src=sf_vp3_hosted_playback_source($row,$state,$ref,$preview,$ctx);
            $begin=provider_playback_test_begin($state['connection'],$recording,['play_id'=>$src['play_id'],'hosted_grant'=>$src['hosted_grant']]);
            $ticket=$http('/api/music-provider-v1.php',$begin,null,null,true)['body'];
            $streamed=$http(substr($ticket['media']['url'],strlen($fx['canonical_url'])),null,null,null,true);
            if($streamed['status']!==200||!hash_equals($src['sha256'],hash('sha256',$streamed['body'])))
                throw new RuntimeException('Reconnected stream mismatch');
        }
    }
    managedCheck(true,'43 full and 43 guest streams start from VP3 after reconnect and background credential rotation');
    $pdo->prepare('DELETE FROM music_provider_selections_v1 WHERE site_id=? AND recording_id=?')->execute([$c['site_id'],$rid]);
    $pdo->prepare('UPDATE music_provider_sites_v1 SET selection_revision=selection_revision+1 WHERE site_id=?')->execute([$c['site_id']]);
    $removed=array_column($post('publish_catalog')['hosting'],null,'track_id')[$id];
    managedCheck($removed['status']==='not_selected'&&!$removed['available']&&!sf_vp3_music_source_for_track($tracks[$id])
        &&$post('dashboard')['stats']['ready']===42,'A removed selection closes playback and cannot be re-verified');
    managedReject(fn()=>$post('activate_hosting',$first),'hosting_not_linked');
}
