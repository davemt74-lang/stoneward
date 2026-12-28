<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

function sf_vp3_connect_links(array $connection,int $workspace): array {
    $base=substr(sf_vp3_music_provider_url($connection['provider_url']),0,-strlen('/api/music-provider-v1.php'));
    return ['site_url'=>$base.'/music-sites.php?workspace='.$workspace,'catalog_url'=>$base.'/music-library.php?workspace='.$workspace,
        'analytics_url'=>$base.'/music-workspace.php?workspace='.$workspace.'#musicListening',
        'earnings_url'=>$base.'/music-workspace.php?workspace='.$workspace.'#musicEarnings','ads_url'=>$base.'/ad-partners.php'];
}

function sf_vp3_connect_start(array $input,int $actor,array $ctx,int $revision,string $origin): array {
    sf_vp3_music_fields($input,['action','expected_revision','security','ttl_days']);
    // Login always goes to VP3, never a browser-provided host. Manual connections remain available separately.
    $url=sf_vp3_music_provider_url('https://vp3.me');
    $discovery=sf_vp3_music_transport($url,'GET',null,null,$ctx);
    if(($discovery['api_url']??null)!==$url)
        sf_vp3_music_fail('provider_origin_mismatch','The VP3 music service is configured for a different address. Check the VP3 Cloud site URL.',409);
    if(($discovery['connection_ready']??true)===false||($discovery['connect_tools_ready']??true)===false||($discovery['connection_v2_ready']??true)===false)
        sf_vp3_music_fail('schema_unavailable','Run Database Upgrade on VP3 Cloud to finish installing VP3 Connect.',409);
    if(($discovery['connection_profile']??null)!=='stoneward_connect_v1')
        sf_vp3_music_fail('upgrade_required','Install the VP3 Connect update on VP3 and run Database Upgrade before signing in.',409);
    if(($discovery['connection_site_format']??null)!=='hostname')
        sf_vp3_music_fail('upgrade_required','Install the latest VP3 Cloud Connect update on VP3 before signing in. This update changes the sign-in link.',409);
    $installation=sf_vp3_music_uuid($discovery['installation_id']??null);
    $request=bin2hex(random_bytes(32));$secret='vmp1_'.bin2hex(random_bytes(32));
    $proof=['ok'=>true,'protocol'=>'vp3_music_pair_v1','provider_url'=>$url,'origin'=>$origin,
        'request_hash'=>hash('sha256',$request),'credential_hash'=>hash('sha256',$secret),'expires_at'=>time()+600];
    require_once __DIR__.'/ai.php';
    $encrypted=sf_ai_encrypt($secret);
    $v2=in_array('connect.prepare',(array)($discovery['capabilities']??[]),true);
    if(!$v2&&(array_key_exists('security',$input)||array_key_exists('ttl_days',$input)||isset(sf_vp3_music_read_state()['connection']['security'])))
        sf_vp3_music_fail('upgrade_required','Install the VP3 Connect 2 update on VP3 and run Database Upgrade before signing in.',409);
    $params=$v2?sf_vp3_v2_prepare($input,$proof,$installation,$revision,$ctx):[];
    [$local,$replaced]=sf_vp3_music_mutate(function(&$state)use($revision,$proof,$actor,$encrypted,$installation,$request,$discovery,$params){
        sf_vp3_music_expect_revision($state,$revision);
        if($state['pending'])sf_vp3_music_fail('import_pending','Finish the saved import before connecting.',409);
        $replaced=$state['pairing']??null;
        $state['pairing']=$params+['actor'=>$actor,'revision'=>$revision,'proof'=>$proof,'credential_payload'=>$encrypted,'installation_id'=>$installation];
        if(in_array('connect.progress',(array)($discovery['capabilities']??[]),true))
            $state['pairing']['progress_key']=hash('sha256','progress:'.$request);
        return [$state,$replaced];
    });
    if(isset($replaced['security'])&&$replaced['proof']['expires_at']>time())
        sf_vp3_v2_cancel($local,$replaced,$ctx);
    // The server-validated domain is enough to identify the site. The full
    // HTTPS origin stays bound to the verification proof and credential.
    return ['ok'=>true,'approval_url'=>'https://vp3.me/music-site-connect.php?site='.rawurlencode(parse_url($origin,PHP_URL_HOST)).'&request='.$request.($v2?'&v=2':''),
        'pair_id'=>$proof['request_hash'],'code'=>strtoupper(substr($proof['request_hash'],0,8)),'expires_at'=>$proof['expires_at'],'origin'=>$origin]+(sf_vp3_v2_pending($local,$actor)??[]);
}

function sf_vp3_connect_provider(array $c,array $body,array $ctx): array {
    sf_vp3_v2_require_binding($c,$ctx);
    require_once __DIR__.'/ai.php';
    try{$key=sf_ai_decrypt($c['credential_payload']);}
    catch(Throwable){sf_vp3_music_fail('credential_unavailable','Reconnect your VP3 account.',409);}
    $data=sf_vp3_music_transport($c['provider_url'],'POST',['protocol'=>SF_VP3_PROVIDER_PROTOCOL,
        'installation_id'=>$c['installation_id'],'origin'=>$c['origin']]+$body,$key,$ctx);
    if(($data['installation_id']??null)!==$c['installation_id'])sf_vp3_music_fail('connection_conflict','The VP3 installation changed.',409);
    sf_vp3_music_validate_site($data,$c+['site_id'=>sf_vp3_music_uuid($data['site']['site_id']??null)]);
    sf_vp3_music_int($data['site']['workspace_id']??null,1);
    return $data;
}

/** Carry presentation choices only across an exact site match. The new revision
 * starts manually. No credentials, grants, approvals, jobs, leases or old batch IDs. */
function sf_vp3_revisit_catalog(array $state,array $next,int $actor):array {
    $old=$state['connection']??null;
    foreach(['installation_id','site_id','workspace_id','origin','provider_url'] as $field)
        if(!isset($old[$field])||$old[$field]!==($next[$field]??null))return [];
    require_once __DIR__.'/vp3-catalog-sync.php';
    $choices=array_intersect_key($old,array_flip(['catalog_primary','catalog_covers','catalog_legacy_keys']));
    $revisit=sf_vp3_sync_file($state,static function($j)use($actor,$next){
        $draft=[];
        if($j['actor']===$actor&&in_array($j['mode'],['all','new'],true))
            $draft['policy']=['mode'=>$j['mode'],'excluded'=>$j['excluded']];
        $review=$j['manual_reviews'][$actor]??null;
        if($review&&$review['workspace']===$next['workspace_id'])
            $draft['selection']=['updating'=>$review['sync'],'ids'=>array_column($review['manifest'],0)];
        return $draft;
    });
    if($choices||$revisit)$choices['catalog_revisit']=$revisit+['actor'=>$actor];
    return $choices;
}

function sf_vp3_connect_pair(array $state,array $input,int $actor,array $ctx,bool $cancel): array {
    sf_vp3_music_fields($input,['action','expected_revision','pair_id']);
    $p=$state['pairing']??null;
    $c=null;
    if(!$p||$p['actor']!==$actor||$p['revision']!==$state['revision']||$p['proof']['request_hash']!==($input['pair_id']??null)||
        $p['proof']['expires_at']<=time())sf_vp3_music_fail('expired','This sign-in expired or was replaced. Start again.',409);
    if(!$cancel){
        if($p['proof']['origin']!==sf_vp3_music_origin($ctx['site_base_url']??''))sf_vp3_music_fail('origin_changed','The site address changed.',409);
        $c=['provider_url'=>$p['proof']['provider_url'],'installation_id'=>$p['installation_id'],'credential_payload'=>$p['credential_payload'],'origin'=>$p['proof']['origin']];
        if(isset($p['security'])){
            sf_vp3_v2_require_origin($c['origin'],$ctx);
            $c+=['security'=>$p['security'],'ttl_days'=>$p['ttl_days'],'challenge'=>$p['challenge']];
        }
        try{$data=sf_vp3_connect_provider($c,['action'=>'connect.status'],$ctx);}
        catch(SfVp3MusicException $error){
            if($error->publicCode==='connection_unavailable'&&$error->httpStatus===401){
                $reply=['ok'=>true,'waiting'=>true];
                if(isset($p['progress_key'])){
                    $reply['phase']='unconfirmed';
                    try{
                        $res=sf_vp3_music_transport($c['provider_url'],'POST',['protocol'=>SF_VP3_PROVIDER_PROTOCOL,'action'=>'connect.progress','progress_key'=>$p['progress_key']],null,$ctx);
                        if(in_array($res['phase']??null,['arrived','signin','review','failed','cancelled','proof_failed','approved'],true))$reply['phase']=$res['phase'];
                        // Only pass known categories from a failed proof. Provider text and request details stay private.
                        if($reply['phase']==='proof_failed'&&in_array($res['proof_reason']??null,[
                            'challenge','blocked','redirect','missing','dns','tls','timeout','transport','response','mismatch','busy','managed'
                        ],true))$reply['proof_reason']=$res['proof_reason'];
                    }catch(SfVp3MusicException $progressError){
                        if($progressError->blocksBatch())throw $progressError;
                    }
                }
                return $reply;
            }
            throw $error;
        }
        $site=$data['site'];
        if($site['environment']!=='production')sf_vp3_music_fail('invalid_site','Connect a production site.',409);
        if(isset($p['security']))$c['expires_ms']=sf_vp3_v2_confirm($c,$data);
        $c+=['site_id'=>$site['site_id'],'state'=>'ready','environment'=>$site['environment'],'updated_by'=>$actor,
            'selection_revision'=>$site['selection_revision'],'recording_ids'=>sf_vp3_music_ids($data['recording_ids']??null),
            'last_checked_at'=>gmdate('c'),'created_at'=>gmdate('c')];
        sf_vp3_hosting_snapshot($c,$data);
        $c+=sf_vp3_revisit_catalog($state,$c,$actor);
    }
    if($cancel)sf_vp3_v2_cancel($state,$p,$ctx);
    return sf_vp3_music_mutate(function(&$latest)use($p,$cancel,$c){
        sf_vp3_music_expect_revision($latest,$p['revision']);
        if(($latest['pairing']??null)!==$p||(!$cancel&&$latest['pending'])||$p['proof']['expires_at']<=time())
            sf_vp3_music_fail('connection_conflict','The connection changed. Refresh before continuing.',409);
        unset($latest['pairing']);
        if(!$cancel){$latest['connection']=$c;$latest['revision']++;}
        return ['ok'=>true,'waiting'=>false,'connection'=>sf_vp3_music_connection_projection($latest)];
    });
}

function sf_vp3_publication_key(string $trackId): string {return hash('sha256','stoneward-track:'.$trackId);}

function sf_vp3_publication_view(array $row,string $revision): array {
    $status=$row['status']??null;
    if(!in_array($status,['published','unavailable','changed'],true))sf_vp3_music_fail('provider_response_invalid','Check your VP3 catalog.',502);
    return ['recording_id'=>sf_vp3_music_uuid($row['recording_id']??null),'catalog_track_id'=>sf_vp3_music_int($row['catalog_track_id']??null,1),
        'audio_status'=>$status,'metadata_state'=>in_array($row['metadata_state']??null,
            ['mapped','legacy','native_changed','album_changed','shared_album','attached'],true)?$row['metadata_state']:'unknown',
        'status'=>$status==='published'&&(($row['source_revision']??null)!==$revision||!empty($row['album_pending']))?'changed':$status,
        'album_id'=>isset($row['album_id'])?sf_vp3_music_int($row['album_id'],1):null,
        'album'=>sf_vp3_music_text($row['album']??'',190),
        'track_number'=>sf_vp3_music_int($row['track_number']??0,0,100000),
        'artwork_source'=>in_array($row['artwork_source']??null,['album','song'],true)?$row['artwork_source']:'none',
        'published_at'=>sf_vp3_music_text($row['published_at']??'',40)];
}

function sf_vp3_publication_review(array $receipt):string {
    return hash('sha256',sf_vp3_music_json([$receipt['recording_id'],$receipt['asset_id'],$receipt['source_revision']]));
}

function sf_vp3_publication_response(array $receipt,string $revision):array {
    $result=['ok'=>true,'published'=>sf_vp3_publication_view($receipt,$revision)];
    if(($receipt['can_sync']??false)===true){
        $result['can_refresh']=true;
        $result['mapping_review']=sf_vp3_publication_review($receipt);
    }
    return $result;
}

function sf_vp3_connect_action(array $input,int $actor,array $ctx): array {
    $state=sf_vp3_music_read_state();$action=$input['action'];
    $revision=sf_vp3_music_int($input['expected_revision']??null);
    sf_vp3_music_expect_revision($state,$revision);
    if($state['pending']&&in_array($action,['pair_start','pair_poll'],true))
        sf_vp3_music_fail('import_pending','Resume or explicitly discard the saved import in VP3 Music before reconnecting.',409);
    if($action==='pair_poll'||$action==='pair_cancel')return sf_vp3_connect_pair($state,$input,$actor,$ctx,$action==='pair_cancel');
    $origin=sf_vp3_music_origin($ctx['site_base_url']??'');
    if($action==='pair_start')return sf_vp3_connect_start($input,$actor,$ctx,$revision,$origin);
    $c=sf_vp3_music_active_connection($state);
    if($origin!==$c['origin'])sf_vp3_music_fail('origin_changed','Reconnect the current site address in VP3.',409);
    if(isset($c['security']))sf_vp3_v2_require_origin($c['origin'],$ctx);
    if($action==='dashboard'){
        sf_vp3_music_fields($input,['action','expected_revision']);
        $state=sf_vp3_v2_renew($state,$ctx);
        sf_vp3_music_expect_revision($state,$revision);
        $c=sf_vp3_music_active_connection($state);
        $data=sf_vp3_connect_provider($c,['action'=>'connect.status'],$ctx);
        if(isset($c['security']))sf_vp3_v2_confirm($c,$data);
        $site=$data['site'];$selected=sf_vp3_music_ids($data['recording_ids']??null);
        $available=isset($data['streamable_ids'])?array_fill_keys(sf_vp3_music_ids($data['streamable_ids']),true):null;
        $state=sf_vp3_music_mutate(function(&$latest)use($revision,$site,$data,$c){
            sf_vp3_music_expect_revision($latest,$revision);
            $current=&$latest['connection'];
            $current['state']='ready';$current['environment']=$site['environment'];$current['last_checked_at']=gmdate('c');
            if(($current['hosting_generation']??0)!==($c['hosting_generation']??0))
                sf_vp3_music_fail('hosting_conflict','Hosting changed. Refresh the connection.',409);
            sf_vp3_hosting_snapshot($current,$data);
            return $latest;
        });
        $c=$state['connection'];
        $connection=sf_vp3_music_connection_projection($state);
        $stats=[];
        foreach(['published','selected','starts','played_ms','last_playback_ms'] as $key)$stats[$key]=sf_vp3_music_int($data['stats'][$key]??0);
        $stats['linked']=0;$stats['ready']=0;
        $catalog=sf_track_map();$links=sf_vp3_music_local_links($state,true);
        foreach($selected as $id){
            $entry=$state['imports'][$c['installation_id'].':'.$id]??null;
            $track=$catalog[$entry['track_id']??'']??null;
            if(!$track||!sf_track_is_public($track))continue;
            $source=$track['audio_source']??sf_vp3_music_linked_source($track,$links);
            if(!$source&&isset($track['vp3_hosted'])&&sf_vp3_music_linked_source($track,$links,true,true))$stats['linked']++;
            if(!sf_vp3_music_matches_import($track,$source,$entry,$c,$id))continue;
            $stats['linked']++;
            if(isset($available[$id]))$stats['ready']++;
        }
        require_once __DIR__.'/vp3-hosting.php';
        return ['ok'=>true,'connection'=>$connection,'hosting'=>sf_vp3_hosting_counts($state),'workspace_id'=>$site['workspace_id'],'label'=>sf_vp3_music_text($site['label']??''),
            'workspace_name'=>sf_vp3_music_text($data['workspace_name']??''),
            'expires_ms'=>sf_vp3_music_int($site['credential_expires_ms']??null),'enabled'=>($data['enabled']??false)===true,
            'stats'=>$stats]+sf_vp3_v2_projection($c)+sf_vp3_connect_links($c,$site['workspace_id']);
    }
    if($state['pending'])sf_vp3_music_fail('import_pending','Finish the pending import before publishing.',409);
    if(($c['state']??'')!=='ready')sf_vp3_music_fail('connection_unavailable','Check the connection first.',409);
    require_once __DIR__.'/vp3-music-export-source.php';
    require_once __DIR__.'/vp3-hosting.php';
    if($action==='set_primary')return sf_vp3_mapping_primary($input,$c);
    if($action==='set_artwork')return sf_vp3_mapping_set($input,$ctx['artwork_files']??[],$c);
    if($action==='activate_hosting')return sf_vp3_activate_hosting($state,$input,$ctx,$actor);
    require_once __DIR__.'/vp3-publishing-batch.php';
    $scope=['site_id'=>$c['site_id']];
    if($action==='publish_catalog'){
        sf_vp3_hosting_retry($state,$ctx);
        sf_vp3_music_fields($input,['action','expected_revision']);
        $excluded=[];$tracks=[];$receipts=[];$inheritors=[];
        foreach(sf_vp3_music_export_entries(null,$excluded,true,true) as [$row])$tracks[]=$row;
        $keys=array_map('sf_vp3_publication_key',array_column($tracks,'track_id'));
        // Each verified receipt now contains field-level differences. Bound worst-case response sizes.
        foreach(array_chunk($keys,50)?:[[]] as $index=>$page){
            $check=$index===0&&!empty($c['recording_ids']);
            $data=sf_vp3_connect_provider($c,$scope+['action'=>'publish.status','keys'=>$page]+($check?['hosting_snapshot'=>true]:[]),$ctx);
            if($check&&isset($data['hosting_proofs'])){
                $state=sf_vp3_music_mutate(static function(&$latest)use($revision,$data,$c){
                    sf_vp3_music_expect_revision($latest,$revision);
                    if(($latest['connection']['hosting_generation']??0)!==($c['hosting_generation']??0))
                        sf_vp3_music_fail('hosting_conflict','Hosting changed. Refresh songs.',409);
                    sf_vp3_hosting_snapshot($latest['connection'],$data);
                    return $latest;
                });
            }
            $receipts+=$data['publications'];
            if(is_array($data['inheritors']??null))$inheritors+=$data['inheritors'];
        }
        $mapped=($data['catalog_sync']??null)===1;
        if($mapped&&sf_vp3_mapping_recover_keys($state,$tracks,$receipts)){
            $excluded=[];$tracks=[];
            foreach(sf_vp3_music_export_entries(null,$excluded,true,true) as [$row])$tracks[]=$row;
        }
        foreach($tracks as &$row){
            $receipt=$receipts[sf_vp3_publication_key($row['track_id'])]??null;
            if($receipt){
                $row['published']=sf_vp3_publication_view($receipt,$row['revision']);
                sf_vp3_mapping_compare($row,$receipt);
            }
            $row['can_refresh']=$mapped&&($receipt['can_sync']??false)===true&&($receipt['status']??null)==='published';
            if($row['can_refresh'])$row['mapping_review']=sf_vp3_publication_review($receipt);
        }unset($row);
        sf_vp3_mapping_impact($tracks,$receipts,$inheritors);
        $workspace=$data['site']['workspace_id'];
        $revisit=($c['catalog_revisit']['actor']??null)===$actor&&($c['workspace_id']??null)===$workspace
            ?($c['catalog_revisit']['selection']??null):null;
        return ['ok'=>true,'tracks'=>$tracks,'revisit'=>$revisit,'manual_batch'=>sf_vp3_batch_restore($state,$actor,$workspace,$tracks,$data,$ctx),'catalog_sync'=>$mapped?1:0,'hosting'=>sf_vp3_hosting_inventory($state),'excluded'=>$excluded,'enabled'=>$data['enabled']===true,'workspace_id'=>$workspace]+sf_vp3_connect_links($c,$workspace);
    }
    $sync=$action==='refresh_mapping';
    sf_vp3_music_fields($input,['action','expected_revision','track_id','revision','confirmed','batch',$sync?'mapping_review':'full_copy_confirmed']);
    if(($input['confirmed']??null)!==true||!is_string($input['track_id']??null)||!is_string($input['revision']??null))
        sf_vp3_music_fail('confirmation_required','Review and confirm the song before publishing.');
    if($sync){
        [$row,$file,$track]=sf_vp3_mapping_entry($input['track_id'],$input['revision']);
        $source=$row['hosted']?$row+$file:sf_vp3_music_verify_entry($row,$file,$track);
    }else{
        $source=sf_vp3_music_export_source($input['track_id'],($input['full_copy_confirmed']??false)===true);
    }
    if(!hash_equals($source['revision'],$input['revision']))sf_vp3_music_fail('song_changed','This song has changed. Review it again.',409);
    if(!empty($source['mapping_block']))sf_vp3_music_fail('mapping_review_required',$source['mapping_block'],409);
    $key=sf_vp3_publication_key($input['track_id']);
    $grant=sf_vp3_mapping_preflight($c,$key,$ctx,$source);
    $source['album_cover_ready']=($grant['album_cover_ready']??false)===true;
    if($grant['enabled']!==true)sf_vp3_music_fail('publishing_disabled','Enable publishing for this site in VP3.',403);
    sf_vp3_music_expect_revision(sf_vp3_music_read_state(),$revision);
    $mapped=($grant['catalog_sync']??null)===1;
    $request=$scope+['action'=>$sync?'publish.sync':'publish.create',
        'grant_id'=>sf_vp3_music_uuid($grant['grant_id']),'confirmed'=>true];
    if(isset($input['batch'])){
        $batch=sf_vp3_batch_review($state,$actor,sf_vp3_music_int($grant['site']['workspace_id'],1),$input,$request['grant_id']);
        if(($grant['batch_support']??0)===1)$request['batch']=$batch;
    }
    $prior=$grant['publications'][$key]??[];
    if(in_array($prior['metadata_state']??null,['native_changed','album_changed'],true))
        sf_vp3_music_fail('publication_conflict','Published audio is still available. Review the independent VP3 edits before syncing.',409);
    if($sync&&$prior){
        sf_vp3_mapping_compare($source,$prior);
        if(!empty($source['mapping_block']))sf_vp3_music_fail('mapping_review_required',$source['mapping_block'],409);
    }
    if(!$sync&&isset($grant['publications'][$key])){
        $prior=$grant['publications'][$key];
        if(($prior['status']??null)==='published'&&($prior['source_revision']??null)===$source['revision'])
            return sf_vp3_publication_response($prior,$source['revision']);
        sf_vp3_music_fail('publication_conflict','Refresh songs and review the existing publication in VP3.',409);
    }
    if($sync){
        $prior=$grant['publications'][$key]??[];
        if(!$mapped)sf_vp3_music_fail('upgrade_required','Update VP3 and run Database Upgrade for catalog sync.',409);
        if(($prior['can_sync']??false)!==true||($prior['status']??null)!=='published'
            ||!sf_vp3_v2_hex($prior['source_revision']??null)
            ||($source['hosted']&&($source['recording_id']!==$prior['recording_id']||$source['asset_id']!==$prior['asset_id']
                ||$track['vp3_hosted']['workspace_id']!==$grant['site']['workspace_id'])))
            sf_vp3_music_fail('publication_conflict','Check this song and its original publication on VP3.',409);
        if(empty($prior['album_pending'])&&$prior['source_revision']===$source['revision']&&($prior['album']??'')===($source['album']['title']??'')
            &&($prior['track_number']??0)===$source['track_number']&&($prior['artwork_source']??'none')===$source['artwork_source'])
            return sf_vp3_publication_response($prior,$source['revision']);
        if(!sf_vp3_v2_hex($input['mapping_review']??null)||!hash_equals(sf_vp3_publication_review($prior),$input['mapping_review']))
            sf_vp3_music_fail('publication_conflict','The VP3 recording changed. Refresh songs before syncing.',409);
        $request+=['recording_id'=>sf_vp3_music_uuid($prior['recording_id']),'expected_revision'=>$prior['source_revision']];
    }
    if(isset($source['copy_review'])){
        // Record the admin's confirmation before sending. If the HTTP reply is lost, an
        // authenticated VP3 return can still link only the approved song and identical audio.
        sf_vp3_music_mutate(static function(array &$latest)use($revision,$input,$source,$c):void{
            sf_vp3_music_expect_revision($latest,$revision);
            if($latest['pending']||($latest['connection']['site_id']??null)!==$c['site_id'])
                sf_vp3_music_fail('connection_conflict','Review the connection before publishing.',409);
            $latest['connection']['full_copy_reviews'][$input['track_id']]=$source['copy_review'];
        });
    }
    $song=sf_vp3_mapping_payload($source,$mapped,$sync);
    $files=sf_vp3_mapping_files($source,$mapped,$sync);
    sf_vp3_batch_capacity($grant,$files,$request+['song'=>$song]);
    $progress=$scope+['action'=>'hosted.progress','source_key'=>$key,'title'=>$song['title']];
    require_once __DIR__.'/vp3-catalog-progress.php';
    $progress+=sf_vp3_catalog_progress($song,$source);
    // Reporting is independent of an approved transfer, including on older provider installations.
    try{sf_vp3_connect_provider($c,$progress+['phase'=>$sync?'syncing':'uploading'],$ctx);}catch(SfVp3MusicException $error){
        if($error->blocksBatch())throw $error;
    }catch(Throwable){}
    try{$data=sf_vp3_connect_provider($c,$request+['song'=>$song],['upload'=>$files?:null]+$ctx);}
    catch(Throwable $error){
        if(!($error instanceof SfVp3MusicException&&$error->blocksBatch())){
            try{sf_vp3_connect_provider($c,$progress+['phase'=>'stopped'],$ctx);}catch(Throwable){}
        }
        throw $error;
    }
    if(($data['published']['status']??'')==='published')sf_vp3_mapping_remember($source,$c);
    return sf_vp3_publication_response($data['published'],$source['revision']);
}
