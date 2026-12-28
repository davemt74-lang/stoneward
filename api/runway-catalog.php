<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** Only opaque catalog IDs leave Admin. The independent, random storage key never leaves the server. */
function sf_runway_catalog_owned(array $state,int $uid,string $id): array {
    $record=$state['catalog'][$id]??null;
    if($uid<1||!preg_match('/\A[a-f0-9]{32}\z/',$id)||($record['id']??null)!==$id||$record['owner']!==$uid)
        throw new SfRunwayError('This saved video is unavailable.');
    return $record;
}

function sf_runway_catalog_view(array $record): array {
    $url='api/runway-catalog-media.php?id='.$record['id'];
    return array_intersect_key($record,array_flip([
        'id','title','scene','voice','prompt','line','created','archived','parent','performance','regenerate','estimatedSeconds'
    ]))+sf_runway_shots($record,$url)+sf_runway_timing($record)+['separate'=>$record['audio']!=='','video'=>$url,'audio'=>$record['audio']!==''?$url.'&part=audio':'','poster'=>$url.'&part=poster'];
}

function sf_runway_catalog_dir(array $record): string {
    $base=SF_RUNWAY_DIR.'/catalog';
    $key=$record['fileKey']??'';
    if(!preg_match('/\A[a-f0-9]{32}\z/',$key)||is_link($base)||is_link($base.'/'.$key))
        throw new SfRunwayError('The video catalog folder is unavailable.');
    return $base.'/'.$key;
}

/** Neither the source clip nor another entry ever shares a catalog directory. */
function sf_runway_catalog_purge(array $record): void {
    $dir=sf_runway_catalog_dir($record);
    if(!is_dir($dir))return;
    foreach(['video','audio','poster'] as $part)@unlink($dir.'/'.$part);
    if(!@rmdir($dir))sf_runway_log('storage','warning','The video was removed from the catalog. Check private storage permissions for file cleanup.');
}

/** Recheck against the canonical ready job before publishing any files. Never accept a listener delivery. */
function sf_runway_catalog_job(array $state,int $uid,array $job): array {
    $id=$job['id']??'';
    $bucket=isset($job['testOwner'])?'tests':(isset($job['catalogOwner'])?'productions':'jobs');
    $stored=$state[$bucket][$id]??null;
    if($uid<1||!preg_match('/\A[a-f0-9]{32}\z/',$id)||($stored['id']??null)!==$id
        ||isset($stored['play'])||isset($job['play'])||!empty($stored['reuse'])
        ||($stored['testOwner']??$uid)!==$uid||($stored['catalogOwner']??$uid)!==$uid
        ||($job['testOwner']??$uid)!==$uid||($job['catalogOwner']??$uid)!==$uid
        ||$stored['state']!=='ready'||($job['state']??'')!=='ready'
        ||!in_array($stored['audio'],['','mp3','wav'],true))
        throw new SfRunwayError('Choose one of your completed videos or an available sample.');
    return $stored;
}

function sf_runway_catalog_existing(array $state,int $uid,string $jobId): ?array {
    foreach($state['catalog']??[] as $item){
        if($item['owner']===$uid&&$item['job']===$jobId)return $item;
    }
    return null;
}

/** Copy into a private directory outside the index lock. Publishing the record commits the entire set. */
function sf_runway_catalog_save(int $uid,array $job,string $title): array {
    $state=sf_runway_read();
    $stored=sf_runway_catalog_job($state,$uid,$job);
    if($saved=sf_runway_catalog_existing($state,$uid,$stored['id']))return $saved;
    $source=sf_runway_source($stored['source']);
    if(!sf_runway_valid($stored,$source)||!sf_runway_complete($stored))
        throw new SfRunwayError('The reference banner or rendered media is no longer available.');
    [$mime,$bytes]=sf_runway_reference_bytes($source);
    $record=[
        'id'=>bin2hex(random_bytes(16)),'owner'=>$uid,'job'=>$stored['id'],
        'fileKey'=>bin2hex(random_bytes(16)),'posterMime'=>$mime,'created'=>time(),'archived'=>false,
        'source'=>$stored['source'],'sha'=>$stored['sha'],'title'=>$title,'parent'=>$stored['parent']??'',
        'scene'=>$stored['scene'],'voice'=>$stored['voice'],'prompt'=>$stored['prompt'],'audio'=>$stored['audio'],
        // The authorized test caller supplied the exact prefixed narration used for synthesis.
        'line'=>isset($stored['testOwner'])?$job['line']:$stored['line'],
    ]+sf_runway_timing($stored)+array_intersect_key($stored,array_flip([
        'actions','actionTrack','performance','regenerate','estimatedSeconds','model','group','cinema','motionVersion','shotIds','originalShot','kind','leadId','analysisExt'
    ]));
    $dir=sf_runway_catalog_dir($record);
    if(!@mkdir($dir,0700,true))throw new SfRunwayError('Could not create private video storage. Check folder permissions.');
    $committed=false;
    try{
        $files=['video'=>sf_runway_visual($stored)];
        if($stored['audio']!=='')$files['audio']=sf_runway_base($stored).'.'.$stored['audio'];
        if(!empty($stored['analysisExt']))$files['audio']=sf_runway_base($stored).'.'.$stored['analysisExt'];
        foreach($files as $part=>$path){
            $size=@filesize($path);
            if(is_link($path)||!$size||!@copy($path,$dir.'/'.$part)||@filesize($dir.'/'.$part)!==$size)
                throw new SfRunwayError('Could not save the video and voice. Check available storage and try again.');
        }
        if(@file_put_contents($dir.'/poster',$bytes)!==strlen($bytes))
            throw new SfRunwayError('Could not save the reference image. Check available storage and try again.');
        if(isset($stored['testOwner'])){
            require_once __DIR__.'/runway-admin-test.php';
            sf_runway_test_recheck($stored);
        }
        $saved=sf_runway_update(static function(&$current)use($uid,$stored,$record){
            sf_runway_catalog_job($current,$uid,$stored);
            // A manual save and automatic capture can race. Only the first copy is retained.
            if($other=sf_runway_catalog_existing($current,$uid,$stored['id']))return $other;
            if(isset($current['savedVideos'][$stored['id']])&&$current['savedVideos'][$stored['id']]===sf_runway_library_owner_key($uid)){
                $current['savedVideos'][$record['id']]=$current['savedVideos'][$stored['id']];
                unset($current['savedVideos'][$stored['id']]);
            }
            return $current['catalog'][$record['id']]=$record;
        });
        $committed=$saved['id']===$record['id'];
        return $saved;
    }finally{
        if(!$committed)sf_runway_catalog_purge($record);
    }
}

function sf_runway_catalog_change(int $uid,string $id,string $action,string $title=''): void {
    $removed=sf_runway_update(static function(&$state)use($uid,$id,$action,$title){
        $record=sf_runway_catalog_owned($state,$uid,$id);
        switch($action){
            case 'rename':
                if(trim($title)==='')throw new SfRunwayError('Enter a title for this video.');
                $state['catalog'][$id]['title']=$title;
                break;
            case 'archive':
            case 'restore':
                $state['catalog'][$id]['archived']=$action==='archive';
                if($action==='archive')$state['catalog'][$id]['shared']=false;
                break;
            case 'delete':
                // Removing a saved copy must never make its temporary source reappear in My videos.
                foreach(['tests','productions'] as $bucket){
                    if(isset($state[$bucket][$record['job']]))$state[$bucket][$record['job']]['libraryHidden']=true;
                }
                unset($state['catalog'][$id],$state['savedVideos'][$id]);
                return $record;
            default:throw new SfRunwayError('Unknown video catalog action.');
        }
        return null;
    });
    // A failed index replacement must leave both the original record and its files intact.
    if($removed)sf_runway_catalog_purge($removed);
}
