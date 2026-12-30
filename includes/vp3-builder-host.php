<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/vp3-builder-core.php';
require_once SF_ROOT.'/api/agent-song-intake.php';
require_once SF_ROOT.'/api/media-core.php';
require_once __DIR__.'/vp3-builder-recording.php';
require_once __DIR__.'/vp3-builder-installation.php';
require_once __DIR__.'/vp3-builder-snapshots.php';

/** Test edition signing is a separate capability. No implicit admin or sales grant. */
function sf_builder_publisher(int $owner):bool {
    $ids=array_map('trim',explode(',',(string)getenv('SF_VP3_BUILDER_TEST_PUBLISHERS')));
    return $owner>0&&in_array((string)$owner,$ids,true);
}

function sf_builder_context(array $user):array {
    $owner=(int)$user['id'];
    $csrf=sf_admin_csrf();
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $release=$_GET['release']??null;
    $title='';$selection=null;
    if(is_string($release)&&$release!==''){
        foreach(sf_admin_releases() as $row){
            if(($row['id']??null)===$release){$title=(string)$row['title'];$selection=$row;break;}
        }
    }
    $merchant=sf_builder_merchant($user);
    $scope=$merchant['scope'];
    $publish=sf_builder_publisher($owner);
    return [
        'brand'=>'stoneward','scope'=>$scope,'actor'=>(string)$owner,
        'sellerActor'=>$merchant['sellerActor'],'title'=>(string)$user['display_name'],
        'back'=>'/admin/?view=releases',
        'endpoint'=>'/admin/api/vp3-builder.php'.($selection?'?release='.rawurlencode($release):''),
        'releaseTitle'=>$title,'csrf'=>$csrf,'publish'=>$publish,
        'authority'=>hash('sha256',$scope.'|'.(int)$publish.'|stoneward-private-v1'),
        'authorized'=>static function(bool $freeze=false)use($owner,$user,$merchant):bool {
            if(sf_auth_restore_user_id()!==$owner||($freeze&&!sf_builder_publisher($owner)))return false;
            $q=sf_db()->prepare("SELECT created_at FROM users WHERE id=? AND status='active' AND role='admin'");
            $q->execute([$owner]);
            return $q->fetchColumn()===$user['created_at'] && sf_builder_merchant_current($user,$merchant);
        },
        'library'=>static fn()=>sf_builder_sources($owner,null,$selection),
        'snapshots'=>static fn(string $id,?string $choice)=>sf_builder_snapshots($owner,$id,$choice),
        'releaseLibrary'=>static function(string $key)use($owner):array {
            $matches=array_values(array_filter(sf_admin_releases(),static fn($r)=>($r['id']??null)===$key&&($r['state']??'')!=='deleted'));
            vp3b_require(count($matches)===1,'Check the release identity and visibility in Admin.',409);
            return sf_builder_sources($owner,null,$matches[0]);
        },
        'hostedPin'=>static fn(string $ref,string $object)=>sf_builder_sources($owner,$ref,null,$object),
        'resolve'=>static fn(string $ref)=>sf_builder_sources($owner,$ref)
    ];
}

/** Rebuild private candidates on each decision. Neither paths nor media keys come from the client. */
function sf_builder_sources(int $owner,?string $wanted=null,?array $selection=null,?string $frozenObject=null):?array {
    clearstatcache(true);
    sf_media_ensure_schema(true);
    $catalog=sf_catalog(true);
    $releases=sf_admin_releases();
    $drafts=sf_agent_song_intake_list($owner,null,null);
    $hosting=null;
    if($frozenObject!==null) {
        // Only a verified switch of an existing local catalog entry can be
        // compared to a frozen receipt. Never consult the streaming audio.
        require_once SF_ROOT.'/api/vp3-music-core.php';
        $state=sf_vp3_music_read_state();
        $connection=$state['connection']??[];
        foreach($catalog as $index=>$item) {
            $key=(string)($item['id']??'');
            if($key===''||substr(hash('sha256','catalog|'.$key),0,32)!==$wanted)continue;
            $marker=$item['vp3_hosted']??null;
            $rid=$marker['recording_id']??null;
            vp3b_require(!$hosting && is_array($marker) && is_string($rid)
                && !isset($item['audio_source']) && ($item['audio_publishing_mode']??'')!=='vp3_stream_only'
                && isset($connection['site_id'],$connection['site_revision'],$connection['workspace_id'],$connection['installation_id'])
                && !in_array($rid,$connection['unavailable_ids']??[],true)
                && !empty($connection['hosting_proofs'][$rid]) && sf_vp3_hosting_matches($marker,$connection)
                && in_array($rid,$connection['recording_ids']??[],true)
                && ($marker['source_key']??null)===hash('sha256','stoneward-track:'.$key),
                'Recheck the verified host in Admin.',409);
            $hosting=sf_vp3_hosting_fingerprint($marker);
            unset($catalog[$index]['vp3_hosted']);
        }
        vp3b_require($hosting,'Review the original local release.',409);
    }
    $reserved=$blocked=sf_vp3_hosted_media_index($catalog);
    foreach($catalog as $row){
        $reserved+=sf_vp3_local_audio_keys($row,true);
        $blocked+=sf_vp3_local_audio_keys($row);
        if(sf_track_has_vp3_playback($row)||($row['audio_publishing_mode']??'')==='preview_only')
            $blocked+=sf_vp3_local_audio_keys($row,true);
    }
    $published=[];
    foreach($drafts as $draft){
        foreach(array_merge([$draft['asset_id']??0],$draft['imported_asset_ids']??[]) as $id)
            $reserved['id:'.(int)$id]=true;
        if(!empty($draft['candidate_preview_asset_id']))
            $blocked['id:'.(int)$draft['candidate_preview_asset_id']]=true;
        if(isset($draft['published_track_id']))$published[$draft['published_track_id']]=$draft;
    }
    $links=$masters=[];
    $linkRows=sf_db()->prepare("SELECT l.* FROM media_links l JOIN media_assets a ON a.id=l.asset_id
        WHERE a.category='audio' AND (a.created_by=? OR a.created_by=0 OR a.created_by IS NULL) ORDER BY l.id");
    $linkRows->execute([$owner]);
    foreach($linkRows as $link){
        $links[(int)$link['asset_id']][]=$link;
        if($link['entity_type']==='track'&&$link['role']==='master_audio')
            $masters[$link['entity_id']][(int)$link['asset_id']]=true;
        if($link['public_visible']||$link['download_allowed']||in_array($link['role'],['primary_audio','preview_audio'],true))
            $blocked['id:'.(int)$link['asset_id']]=true;
    }
    $assets=[];
    // Retain administrator and site assets only. Never enumerate another account's material.
    $q=sf_db()->prepare("SELECT id,uuid,category,extension,original_name,stored_path,sha256,size_bytes,
        created_by,title,credit,copyright_text,updated_at FROM media_assets
        WHERE category='audio' AND (created_by=? OR created_by=0 OR created_by IS NULL) ORDER BY id DESC");
    $q->execute([$owner]);
    foreach($q as $asset){
        if(sf_vp3_index_has_media($blocked,$asset)||!in_array(strtolower($asset['extension']),['wav','wave','mp3'],true))continue;
        $assets[(int)$asset['id']]=$asset;
    }
    $candidates=[];
    foreach($catalog as $track){
        $id=(string)($track['id']??'');
        if($id===''||($track['state']??'')==='deleted'||sf_track_has_vp3_playback($track)
            ||($track['audio_publishing_mode']??'')==='preview_only')continue;
        $aid=(int)($track['media_private_master_asset']??0);
        $reference=(string)($track['private_master_audio']??'');
        if(!$aid){
            // Legacy folder import wrote a private master link and a source digest
            // before the Catalog included a separate master ID.
            $attached=array_keys($masters[$id]??[]);
            if(count($attached)!==1)continue;
            $aid=$attached[0];
            if($reference===''&&($track['metadata']['source']['master_sha256']??'')!==($assets[$aid]['sha256']??null))continue;
        }elseif($reference==='')continue;
        $asset=$assets[$aid]??null;
        if(!$asset||empty($masters[$id][$aid]))continue;
        if($reference!==''&&$reference!=='api/media.php?id='.$asset['uuid'])continue;
        $release=null;
        foreach($releases as $r){
            if(!empty($track['release_id'])?$track['release_id']===$r['id']:
               (in_array($id,$r['track_ids']??[],true)||(!empty($track['release'])&&$track['release']===$r['title']))){
                $release=$r;break;
            }
        }
        if(!empty($track['release_id'])&&!$release)continue;
        $candidates[]=['catalog',$id,$asset,$track,$release,$published[$id]??null];
    }
    foreach($drafts as $draft){
        $aid=(int)($draft['asset_id']??0);
        if(!isset($assets[$aid])||!empty($links[$aid])||$draft['status']==='published'
            ||!hash_equals($assets[$aid]['sha256'],(string)($draft['asset_sha256']??'')))continue;
        $candidates[]=['intake',$draft['id'],$assets[$aid],null,null,$draft];
    }
    foreach($assets as $aid=>$asset){
        if(!empty($links[$aid])||sf_vp3_index_has_media($reserved,$asset))continue;
        $candidates[]=['library',$asset['uuid'],$asset,null,null,null];
    }
    // An existing release can use a track from another album. Preselect and
    // order the eligible originals as arranged in this release only.
    $sequence=$selection['track_ids']??[];
    $positions=array_fill_keys($sequence,true);
    $ordered=[];
    $items=[];$result=null;
    foreach($candidates as [$source,$key,$asset,$track,$release,$draft]){
        $ref=substr(hash('sha256',$source.'|'.$key),0,32);
        if($wanted!==null&&$ref!==$wanted)continue;
        $path=$frozenObject??sf_builder_original($asset,$wanted!==null);
        if($frozenObject!==null) {
            vp3b_require($track && $source==='catalog' && is_file($path)
                && filesize($path)===(int)$asset['size_bytes'] && hash_file('sha256',$path)===$asset['sha256'],
                'Review the private master again before making copies.',409);
        }
        if(!$path)continue;
        if($wanted===null){
            if($track&&isset($positions[$key]))$release=$selection;
            $item=['id'=>$ref,'title'=>($track['title']??$draft['title']??$asset['title'])?:$asset['original_name'],
                'release'=>(string)($release['id']??''),'album'=>$release['title']??$track['release']??$draft['release']??'Media Library',
                'version'=>sf_builder_hash([$source,$key,$asset,$track,$draft]),'artist'=>$track['metadata']['performing_artist']??$draft['artist_display']??'','eligible'=>true];
            if($track&&isset($positions[$key]))$ordered[$key][]=$item;
            else {
                if($sequence && $item['release']===$selection['id'])$item['release']='';
                $items[]=$item;
            }
            continue;
        }
        vp3b_require($result===null,'Resolve the duplicate recording in the Catalog.',409);
        $snapshot=[$source,$key,$asset,$links[$asset['id']]??[],$track,$release,$draft];
        if($track)foreach($releases as $r)if(in_array($key,$r['track_ids']??[],true))$snapshot[]=$r;
        if($draft)sf_builder_verify_folder($draft,$asset,$owner,$snapshot,$frozenObject!==null);
        $parts=$track?sf_builder_project($key,$asset,$owner,$snapshot):[];
        $result=['path'=>$path,'revision'=>sf_builder_hash($snapshot),'knownParts'=>$parts];
    }
    if($wanted!==null) {
        if($result && $hosting)$result['hosting']=$hosting;
        return $result;
    }
    $arranged=[];
    foreach($sequence as $key) {
        $choices=$ordered[$key]??[];
        $arranged[]=count($choices)===1 ? $choices[0] : [
            'id'=>'','title'=>'Unavailable position '.(count($arranged)+1),'eligible'=>false,
            'release'=>$selection['id'],'reason'=>'Choose an approved private master or review this omission'];
    }
    return array_merge($arranged,$items);
}
