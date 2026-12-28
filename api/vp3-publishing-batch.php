<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/vp3-catalog-sync.php';

/** The private journal is scoped by origin, installation, site and connection revision.
 * Saving the reviewed order is not a grant. No worker consumes this manifest. */
function sf_vp3_batch_review(array $state,int $actor,int $workspace,array $input):array {
    $b=$input['batch']??null;
    $invalid=static fn()=>sf_vp3_music_fail('batch_changed','Review this selection again for the current workspace.',409);
    if(!is_array($b)||($b['workspace']??null)!==$workspace)$invalid();
    sf_vp3_music_fields($b,['id','position','count','workspace','manifest']);
    $id=sf_vp3_music_uuid($b['id']??null);
    $count=sf_vp3_music_int($b['count']??null,1,4096);
    $pos=sf_vp3_music_int($b['position']??null,1,$count);
    $sync=$input['action']==='refresh_mapping';
    $manifest=$b['manifest']??null;
    if($manifest!==null){
        if(!is_array($manifest)||!array_is_list($manifest)||count($manifest)!==$count||$pos!==1)$invalid();
        $seen=[];
        foreach($manifest as $item){
            if(!is_array($item)||!array_is_list($item)||count($item)!==2||!is_string($item[0])||
                $item[0]===''||strlen($item[0])>160||isset($seen[$item[0]])||!sf_vp3_v2_hex($item[1]))$invalid();
            $seen[$item[0]]=true;
        }
    }
    sf_vp3_sync_file($state,static function(&$j)use($actor,$workspace,$sync,$id,$manifest,$pos,$count,$input,$invalid){
        $prior=$j['manual_reviews'][$actor]??null;
        if($manifest!==null){
            $review=compact('id','workspace','sync','manifest');
            if(($prior['id']??null)===$id&&$prior!==$review)$invalid();
            $j['manual_reviews'][$actor]=$review;
        }
        $r=$j['manual_reviews'][$actor]??null;
        if(($r['id']??null)!==$id||$r['workspace']!==$workspace||$r['sync']!==$sync||count($r['manifest'])!==$count||
            $r['manifest'][$pos-1]!==[$input['track_id'],$input['revision']])$invalid();
    });
    return ['id'=>$id,'position'=>$pos,'count'=>$count];
}
function sf_vp3_batch_restore(array $state,int $actor,int $workspace,array $tracks):?array {
    $r=sf_vp3_sync_file($state,static fn($j)=>$j['manual_reviews'][$actor]??null);
    if(!$r||$r['workspace']!==$workspace)return null;
    $byId=array_column($tracks,null,'track_id');
    $remaining=[];$changed=0;$confirmed=0;
    foreach($r['manifest'] as $i=>[$id,$revision]){
        $row=$byId[$id]??null;
        if(!$row||!empty($row['mapping_block'])||in_array($row['published']['metadata_state']??null,['native_changed','album_changed'],true)||$row['revision']!==$revision){$changed++;continue;}
        if(($row['published']['status']??null)==='published'){$confirmed++;continue;}
        if($r['sync']?empty($row['can_refresh']):(!empty($row['published'])||!empty($row['hosted']))){$changed++;continue;}
        $remaining[]=['track_id'=>$id,'position'=>$i+1];
    }
    if(!$remaining&&!$changed){
        // Clear only this completed review. A concurrent approval may have replaced it.
        sf_vp3_sync_file($state,static function(&$j)use($actor,$r){
            if(($j['manual_reviews'][$actor]??null)===$r)unset($j['manual_reviews'][$actor]);
        });
        return null;
    }
    return ['id'=>$r['id'],'updating'=>$r['sync'],'count'=>count($r['manifest'])]+compact('remaining','confirmed','changed');
}

/** Apply the receiving PHP limits before starting a multipart transfer, including both artwork parts. */
function sf_vp3_batch_capacity(array $grant,array $files,array $payload):void {
    if(!$files||empty($grant['upload_limits']))return;
    $limits=$grant['upload_limits'];
    $parts=array_filter([(int)($files['size']??0),(int)($files['cover_file']['size']??0),(int)($files['album_cover_file']['size']??0)]);
    if(!$parts)return;
    if(max($parts)>($limits['file']??0)||count($parts)>($limits['parts']??0)||
        array_sum($parts)+strlen(sf_vp3_music_json($payload))+16384>($limits['post']??0))
        sf_vp3_music_fail('upload_too_large','The audio and artwork exceed the VP3 upload limits. Check file and total request sizes in VP3.',413);
}
