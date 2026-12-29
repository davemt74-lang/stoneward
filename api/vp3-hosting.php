<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** A publication or ordinary import never opts a track into exclusive hosting. */
function sf_vp3_hosting_review(array $c,string $id,array $link):string {
    return hash('sha256',sf_vp3_music_json([$id,$c['installation_id'],$c['site_id'],$c['origin'],
        $c['workspace_id']??null,$c['site_revision']??null,$c['selection_revision'],$link['source']['recording_id'],
        $link['asset_id']??null,$link['audio_sha256']]));
}

function sf_vp3_hosting_inventory(array $state):array {
    $c=$state['connection'];$links=sf_vp3_music_local_links($state,true);$out=[];
    foreach(sf_catalog() as $track){
        $id=(string)($track['id']??'');$h=$track['vp3_hosted']??null;
        if(!sf_track_is_public($track)||($h===null&&!isset($links[$id])))continue;
        $link=$links[$id]??null;
        $rid=$h['recording_id']??$link['source']['recording_id']??null;
        $active=$h!==null;
        $status='linked';
        if($active&&(!is_array($h)||!sf_vp3_hosting_matches($h,$c,true)))$status='different_site';
        elseif(!in_array($rid,$c['recording_ids']??[],true))$status='not_selected';
        elseif(in_array($rid,$c['unavailable_ids']??[],true))$status='unavailable';
        elseif(!$link||($active&&!sf_vp3_music_linked_source($track,$links,true,true)))$status='mismatch';
        elseif(!empty($h['activation_pending'])||!empty($link['hosting_pending'])||
            (!$active&&array_key_exists($rid,$c['hosting_proofs']??[])))$status='pending';
        elseif($active)$status=sf_vp3_music_linked_source($track,$links,true)?'current':'needs_verification';
        $out[]=['track_id'=>$id,'title'=>sf_vp3_music_text($track['title']??$id),
            'recording_id'=>$rid,'asset_id'=>$h['asset_id']??$link['asset_id']??null,'hosted'=>$active,
            'status'=>$status,'verified_ms'=>$h['verified_ms']??null,
            'review'=>$link?sf_vp3_hosting_review($c,$id,$link):null,
            'available'=>in_array($status,['linked','pending','current','needs_verification'],true)];
    }
    return $out;
}

function sf_vp3_hosting_counts(array $state):array {
    $counts=['current'=>0,'pending'=>0,'needs_verification'=>0,'unavailable'=>0];
    foreach(sf_vp3_hosting_inventory($state) as $row){
        if($row['status']==='linked')continue;
        $counts[isset($counts[$row['status']])?$row['status']:'unavailable']++;
    }
    return $counts;
}

/** Earlier local links do not have an asset_id. Recover it from the signed-in site's manifest. */
function sf_vp3_hosting_legacy_asset(array $c,string $rid,string $key,string $sha,array $ctx):string {
    $status=sf_vp3_connect_provider($c,['action'=>'connect.status'],$ctx);
    foreach(sf_vp3_music_manifest($c,$status,$ctx) as $item){
        if($item['recording_id']===$rid&&$item['availability']==='ready'&&($item['source_key']??null)===$key
            &&$item['asset_id']===($item['origin_asset_id']??null)&&$sha===($item['origin_sha256']??null))
            return $item['asset_id'];
    }
    sf_vp3_music_fail('recording_changed','Refresh the selected songs in Import from VP3.',409);
}

/** The catalog itself protects retained files even if the private state write is interrupted. */
function sf_vp3_hosting_save(array $snapshot,int $index,array $marker):array {
    $rows=$snapshot['rows'];$rows[$index]['vp3_hosted']=$marker;
    if(!function_exists('sf_admin_write_catalog'))require_once SF_ROOT.'/admin/api/bootstrap.php';
    try{sf_admin_write_catalog($rows,$snapshot['hash']);}
    catch(Throwable){sf_vp3_music_fail('catalog_conflict','Refresh songs and retry to finish saving the hosted catalog.',409,true);}
    finally{sf_catalog(true);}
    $new=sf_vp3_music_catalog_snapshot();
    if(($new['rows'][$index]['vp3_hosted']??null)!==$marker||
        !hash_equals(hash('sha256',sf_vp3_music_public_catalog_bytes($rows)),(string)hash_file('sha256',SF_ROOT.'/assets/js/catalog.js')))
        sf_vp3_music_fail('hosting_conflict','Refresh the catalog and verify this song again.',409,true);
    return $new;
}

function sf_vp3_activate_hosting(array $state,array $input,array $ctx,int $actor):array {
    sf_vp3_music_fields($input,['action','expected_revision','recording_id','track_id','confirmed','review']);
    if(($input['confirmed']??null)!==true||!is_string($input['track_id']??null))
        sf_vp3_music_fail('confirmation_required','Confirm VP3 as the only streaming host for this song.');
    $rid=sf_vp3_music_uuid($input['recording_id']??null);$id=$input['track_id'];
    $c=$state['connection'];$key=$c['installation_id'].':'.$rid;
    if(!isset($c['site_revision'],$c['workspace_id'],$c['hosting_proofs']))
        sf_vp3_music_fail('hosting_conflict','Update VP3 Cloud, then refresh the connection and songs before verification.',409);
    $snap=sf_vp3_music_catalog_snapshot();
    $matches=array_keys(array_filter($snap['rows'],static fn($r)=>($r['id']??null)===$id));
    if(count($matches)!==1)sf_vp3_music_fail('catalog_conflict','Resolve duplicate or missing track IDs.',409);
    $i=$matches[0];$track=$snap['rows'][$i];$prior=$track['vp3_hosted']??null;
    $link=sf_vp3_music_local_links($state)[$id]??null;
    if(!$link||$link['source']['recording_id']!==$rid||isset($track['audio_source'])||
        sf_vp3_release_blocker($track,sf_seo_release_rows())!==''||
        !sf_vp3_music_linked_source($track,[$id=>$link],false,true))
        sf_vp3_music_fail('hosting_not_linked','Review this song and its full listening copy in Import from VP3.',409);
    if(array_key_exists('review',$input)&&$input['review']!==sf_vp3_hosting_review($c,$id,$link))
        sf_vp3_music_fail('hosting_conflict','The reviewed hosting link changed. Refresh songs.',409);
    if(sf_vp3_hosted_alias_conflict($track,$snap['rows']))
        sf_vp3_music_fail('shared_audio','Another track uses this file. Separate the listening copies before switching.',409);
    $source=sf_vp3_publication_key($id);$sha=$link['audio_sha256'];
    $asset=$link['asset_id']??$prior['asset_id']??sf_vp3_hosting_legacy_asset($c,$rid,$source,$sha,$ctx);
    $request=['site_id'=>$c['site_id'],'recording_id'=>$rid,'asset_id'=>sf_vp3_music_uuid($asset),
        'source_key'=>$source,'sha256'=>$sha];
    $target=$request+['installation_id'=>$c['installation_id'],'workspace_id'=>$c['workspace_id'],
        'origin'=>$c['origin'],'site_revision'=>$c['site_revision'],'selection_revision'=>$c['selection_revision']];
    $binding=$prior['mapping_binding']??$sha;
    if(!$prior){
        $excluded=null;
        foreach(sf_vp3_music_export_entries($id,$excluded,true) as [, $file])$binding=$file['binding'];
    }
    $intent=$target+['actor_id'=>$actor,'mapping_binding'=>$binding];
    $guard=static function(array $latest)use($state,$key,$id,$rid,$c){
        sf_vp3_music_expect_revision($latest,$state['revision']);
        $current=$latest['connection'];
        if($latest['pending']||($latest['imports'][$key]??null)!==$state['imports'][$key]||
            $current['selection_revision']!==$c['selection_revision']||$current['site_revision']!==$c['site_revision']||
            $current['workspace_id']!==$c['workspace_id']||
            (sf_vp3_music_local_links($latest)[$id]['source']['recording_id']??null)!==$rid)
            sf_vp3_music_fail('hosting_conflict','The site changed during verification. Refresh songs.',409);
    };
    // The reviewed "VP3 only" policy must be durable before VP3 can revoke ordinary
    // sessions. A pending row is neither a playable proof nor permission to use the archive.
    $snap=sf_vp3_music_mutate(static function(&$latest)use($guard,$intent,$key,$snap,$i,$rid){
        $guard($latest);
        $saved=sf_vp3_hosting_save($snap,$i,$intent+['activation_pending'=>true]);
        $latest['hosting_pending'][$key]=$intent;
        unset($latest['connection']['recovery'][$rid]);
        $latest['connection']['hosting_generation']=1+($latest['connection']['hosting_generation']??0);
        return $saved;
    });
    // No local lock is held while VP3 validates the existing copy. Repeating the
    // same request returns the same verified proof after a lost reply.
    $data=sf_vp3_connect_provider($c,['action'=>'hosted.verify','expected_workspace_id'=>$c['workspace_id'],
        'expected_site_revision'=>$c['site_revision'],'expected_selection_revision'=>$c['selection_revision']]+$request,$ctx);
    $site=$data['site'];$proof=$data['proof']??null;
    if(!is_array($proof)||$site['selection_revision']!==$c['selection_revision']||
        $site['workspace_id']!==$c['workspace_id']||$site['revision']!==$c['site_revision']||
        ($proof['preview_ready']??false)!==true||!in_array($proof['mime']??'', ['audio/mpeg','audio/wav','audio/x-wav','audio/vnd.wave'],true))
        sf_vp3_music_fail('hosting_proof_invalid','VP3 could not confirm this selection and its preview. Refresh the connection.',409);
    foreach(['installation_id','workspace_id','site_id','site_revision','recording_id','asset_id','source_key','sha256'] as $field)
        if(($proof[$field]??null)!==$target[$field])sf_vp3_music_fail('hosting_mismatch','VP3 returned a different recording or version.',409);
    $marker=$intent+['verified_ms'=>sf_vp3_music_int($proof['verified_ms']??null,1),
        'byte_size'=>sf_vp3_music_int($proof['byte_size']??null,1,67108864),
        'mime'=>$proof['mime'],'duration_ms'=>sf_vp3_music_int($proof['duration_ms']??null,1),'preview_ready'=>true];
    $hash=sf_vp3_music_mutate(static function(&$latest)use($guard,$intent,$key,$marker,$snap,$i,$rid){
        $guard($latest);
        if(($latest['hosting_pending'][$key]??null)!==$intent)
            sf_vp3_music_fail('hosting_conflict','The hosting request changed. Refresh songs.',409);
        $new=sf_vp3_hosting_save($snap,$i,$marker);
        unset($latest['hosting_pending'][$key]);
        $latest['connection']['hosting_proofs'][$rid]=sf_vp3_hosting_fingerprint($marker);
        $latest['connection']['hosting_generation']=1+($latest['connection']['hosting_generation']??0);
        $latest['imports'][$key]['hosted']=true;
        $latest['imports'][$key]['asset_id']=$marker['asset_id'];
        $latest['hosted_activity_pending'][$key]=true;
        return $new['hash'];
    });
    // A declined activity report cannot roll back a verified switch. Acknowledge it
    // and tell the batch to stop before the next recording.
    $warning=null;
    $reported=sf_vp3_hosting_report($c,$key,$marker,$ctx,$warning);
    $result=['ok'=>true,'hosted'=>true,'recording_id'=>$rid,'verified_ms'=>$marker['verified_ms'],
        'catalog_hash'=>$hash,'activity_pending'=>!$reported];
    if($warning)$result['pause']=['status'=>$warning->httpStatus,'message'=>$warning->getMessage(),
        'provider'=>$warning->provider];
    return $result;
}

function sf_vp3_hosting_report(array $c,string $key,array $marker,array $ctx,?SfVp3MusicException &$warning=null):bool {
    try{
        $fields=array_intersect_key($marker,array_flip(['site_id','recording_id','asset_id','source_key','sha256']));
        sf_vp3_connect_provider($c,['action'=>'hosted.active','expected_site_revision'=>$marker['site_revision'],
            'expected_workspace_id'=>$marker['workspace_id']]+$fields,$ctx);
        sf_vp3_music_mutate(static function(&$s)use($key,$marker){
            if(($s['connection']['site_id']??'')===$marker['site_id']&&($s['imports'][$key]['asset_id']??'')===$marker['asset_id'])
                unset($s['hosted_activity_pending'][$key]);
        });
        return true;
    }catch(Throwable $error){
        if($error instanceof SfVp3MusicException&&$error->blocksBatch())$warning=$error;
        return false;
    }
}

function sf_vp3_hosting_retry(array $state,array $ctx):void {
    if(empty($state['hosted_activity_pending'])||empty($state['connection']))return;
    $c=$state['connection'];$tracks=sf_track_map();$budget=3;
    foreach($state['hosted_activity_pending'] as $key=>$_){
        $h=$tracks[$state['imports'][$key]['track_id']??'']['vp3_hosted']??null;
        if(!$h||!sf_vp3_hosting_matches($h,$c)||!in_array($h['recording_id'],$c['recording_ids'],true)
            ||isset($state['hosting_pending'][$key]))continue;
        $warning=null;
        $reported=sf_vp3_hosting_report($c,$key,$h,$ctx,$warning);
        if($warning)throw $warning;
        if(!$reported||--$budget===0)break;
    }
}
