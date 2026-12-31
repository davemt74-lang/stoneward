<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** Private byte and session checks shared by Catalog, Media Library and folder drafts. */
function sf_builder_hash(array $data):string {
    return hash('sha256',json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
}

function sf_builder_original(array $asset,bool $verify=true):?string {
    $root=realpath(SF_ROOT.'/storage/media');
    $raw=SF_ROOT.'/'.ltrim((string)$asset['stored_path'],'/');
    $path=realpath($raw);
    if(!$root||!$path||!str_starts_with($path,$root.DIRECTORY_SEPARATOR)
        ||is_link($raw)||!is_file($path)||!is_readable($path)
        ||filesize($path)!==(int)$asset['size_bytes']||($asset['category']??'')!=='audio'
        ||!preg_match('/^[0-9a-f]{64}$/D',(string)$asset['sha256']))return null;
    if($verify){
        if(sf_vp3_protected_file($path)||!hash_equals($asset['sha256'],(string)hash_file('sha256',$path)))return null;
    }
    return $path;
}

function sf_builder_verify_folder(array $draft,array $master,int $owner,array &$snapshot,bool $frozen=false):void {
    $message='Folder or selected recording changed. Review the original in Media Library.';
    $source=$draft['template_metadata']['source']??[];
    vp3b_require((int)$draft['owner_id']===$owner&&(int)$draft['asset_id']===(int)$master['id']
        &&hash_equals($draft['asset_sha256'],$master['sha256']),$message,409);
    if(!empty($source['private_master_sha256']))
        vp3b_require(hash_equals($source['private_master_sha256'],$master['sha256']),$message,409);
    $ids=array_map('intval',$draft['imported_asset_ids']??[$master['id']]);
    vp3b_require(count($ids)<=24&&in_array((int)$master['id'],$ids,true),$message,409);
    $digests=[];
    foreach($ids as $id){
        $asset=sf_media_asset($id);
        // A frozen comparison uses the verified private object. Compare every
        // folder record to its pinned revision without opening hosted audio.
        vp3b_require($asset&&in_array((int)$asset['created_by'],[0,$owner],true)&&($frozen||sf_builder_original($asset)),$message,409);
        $digests[$asset['sha256']]=(int)$asset['size_bytes'];
        $snapshot[]=$asset;
    }
    foreach($source['source_files']??[] as $take)
        vp3b_require(isset($digests[$take['sha256']])&&$digests[$take['sha256']]===(int)$take['size'],$message,409);
    if(!empty($draft['candidate_preview_asset_id']))
        vp3b_require(in_array((int)$draft['candidate_preview_asset_id'],$ids,true),$message,409);
}

/** Preserve every project lane (including hidden, muted and bus tracks) as an
 * unknown contribution. No project name, input path or plugin state leaves the host. */
function sf_builder_project(string $track,array $master,int $owner,array &$snapshot):array {
    $base=SF_ROOT.'/storage/stem-projects/'.hash('sha256',$track);
    if(!file_exists($base.'.json')&&!file_exists($base.'.rpp'))return [];
    require_once SF_ROOT.'/api/stem-studio-core.php';
    require_once SF_ROOT.'/api/stem-release-readiness.php';
    $message='Recheck the project, stem files and selected master in Stem Studio.';
    try{$project=sf_stem_project_read($track);}
    catch(Throwable){throw new Vp3BuilderProblem($message,409);}
    vp3b_require($project&&is_array($project['tracks']??null)&&is_file($base.'.rpp')
        &&!is_link($base.'.rpp')&&!is_link($base.'.json')
        &&hash_equals((string)($project['source_sha256']??''),(string)hash_file('sha256',$base.'.rpp')),$message,409);
    $stage=$project['stem_publication']??[];
    if(($stage['state']??'')==='published_private_master'){
        vp3b_require((int)$stage['asset_id']===(int)$master['id']
            &&hash_equals((string)$stage['sha256'],$master['sha256'])
            &&hash_equals((string)$stage['audio_signature'],sf_stem_86h_signature($project)),$message,409);
    }
    $revision=sf_builder_hash($project);
    $snapshot[]=$revision;
    $parts=[];
    $add=function(string $key,string $role,array $data,array $actions=[])use(&$parts,$track,$revision):void {
        vp3b_require(count($parts)<128,'This project exceeds the 128-part recording limit.',422);
        $id=substr(sf_builder_hash([$track,$key]),0,32);
        vp3b_require(!isset($parts[$id]),'Resolve duplicate project lane identities.',409);
        $parts[$id]=['id'=>$id,'revision'=>substr(sf_builder_hash([$revision,$data]),0,32),
            'role'=>$role,'origin'=>'unknown','actions'=>$actions];
    };
    foreach($project['tracks'] as $index=>$lane){
        $uuid=(string)($lane['asset_uuid']??'');
        $actions=[];$asset=null;
        if($uuid!==''){
            $asset=sf_media_asset($uuid);
            vp3b_require($asset&&$asset['uuid']===$uuid&&(int)$asset['id']!==(int)$master['id']
                &&in_array((int)$asset['created_by'],[0,$owner],true)
                &&!sf_vp3_hosted_local_media($asset)&&sf_builder_original($asset),$message,409);
            $q=sf_db()->prepare("SELECT id FROM media_links WHERE asset_id=? AND entity_type='track'
                AND entity_id=? AND role='stem_audio' AND public_visible=0 AND download_allowed=0");
            $q->execute([$asset['id'],$track]);
            vp3b_require((bool)$q->fetchColumn(),$message,409);
            $snapshot[]=$asset;
        }elseif(!empty($lane['source_file'])||!empty($lane['clips'])){
            $actions[]='Unresolved media';
        }
        if(!empty($lane['mute']))$actions[]='Muted';
        if(!empty($lane['fx']))$actions[]=count($lane['fx']).' track effects';
        $role=sf_clean_text($lane['role']??'Other',48);
        $add('track:'.($lane['guid']??$index),'Track '.($index+1).' · '.$role,[$lane,$asset],$actions);
    }
    foreach(($project['routing']['buses']??[]) as $index=>$bus)
        $add('bus:'.($bus['id']??$index),'Return bus '.($index+1),$bus);
    if(!empty($project['master_fx']))$add('master-fx','Master effects',$project['master_fx']);
    return array_values($parts);
}
