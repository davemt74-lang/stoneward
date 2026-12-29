<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/vp3-catalog-sync.php';

/** The private journal is scoped by origin, installation, site and connection revision.
 * Saving the reviewed order is not a grant. No worker consumes this manifest. */
function sf_vp3_batch_review(array $state,int $actor,int $workspace,array $input,?string $grant=null):array {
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
    sf_vp3_sync_file($state,static function(&$j)use($actor,$workspace,$sync,$id,$manifest,$pos,$count,$input,$invalid,$grant){
        // Pre-upgrade reviews have no grant field. Bind only during a new,
        // explicitly confirmed transfer after the provider preflight.
        if(isset($j['manual_reviews'][$actor])&&!array_key_exists('grant',$j['manual_reviews'][$actor]))
            $j['manual_reviews'][$actor]['grant']=$grant;
        $prior=$j['manual_reviews'][$actor]??null;
        if($manifest!==null){
            $review=compact('id','workspace','sync','manifest','grant');
            if(($prior['id']??null)===$id&&$prior!==$review)$invalid();
            $j['manual_reviews'][$actor]=$review;
        }
        $r=$j['manual_reviews'][$actor]??null;
        if(($r['grant']??null)!==$grant||($r['id']??null)!==$id||$r['workspace']!==$workspace||$r['sync']!==$sync||count($r['manifest'])!==$count||
            $r['manifest'][$pos-1]!==[$input['track_id'],$input['revision']])$invalid();
    });
    return ['id'=>$id,'position'=>$pos,'count'=>$count];
}
function sf_vp3_batch_restore(array $state,int $actor,int $workspace,array $tracks,?array $grant=null,array $ctx=[]):?array {
    $r=sf_vp3_sync_file($state,static fn($j)=>$j['manual_reviews'][$actor]??null);
    if(!$r||$r['workspace']!==$workspace)return null;
    $byId=array_column($tracks,null,'track_id');
    $remaining=[];$slots=[];$changed=0;
    $accessChanged=$grant&&(!$grant['enabled']||(!empty($r['grant'])&&$r['grant']!==($grant['grant_id']??null)));
    $confirmed=0;
    foreach($r['manifest'] as $i=>[$id,$revision]){
        $row=$byId[$id]??null;
        if($accessChanged||!$row||!empty($row['mapping_block'])||in_array($row['published']['metadata_state']??null,['native_changed','album_changed'],true)||$row['revision']!==$revision){$changed++;continue;}
        if(($row['published']['status']??null)==='published'){
            $confirmed++;
            $slots[]=[sf_vp3_publication_key($id),$revision,$i+1];
            continue;
        }
        if($r['sync']?empty($row['can_refresh']):(!empty($row['published'])||!empty($row['hosted']))){$changed++;continue;}
        $remaining[]=['track_id'=>$id,'position'=>$i+1];
    }
    // A successful publication alone does not prove that the ordered playlist and
    // owner card survived. Repair them before forgetting the private reviewed order.
    $activity_pending=false;
    if($slots&&($grant['batch_repair_support']??0)===1){
        $c=$state['connection'];
        foreach(array_chunk($slots,50) as $page){
            $review=['id'=>$r['id'],'count'=>count($r['manifest']),'grant'=>$grant['grant_id'],
                'stage'=>$r['sync']?'synced':'uploaded','slots'=>$page];
            try{
                sf_vp3_music_expect_revision(sf_vp3_music_read_state(),$state['revision']);
                $reply=sf_vp3_connect_provider($c,['site_id'=>$c['site_id'],'action'=>'publish.status',
                    'keys'=>array_column($page,0),'reviewed_batch'=>$review],$ctx);
                if(($reply['site']['workspace_id']??null)===$workspace&&($reply['grant_id']??null)===$review['grant']
                    &&($reply['slots_confirmed']??null)===count($page)&&($reply['activity_ready']??false)===true)continue;
            }catch(SfVp3MusicException){}
            $activity_pending=true;
            break;
        }
    }
    if(!$remaining&&!$changed&&!$activity_pending){
        // Clear only this completed review. A concurrent approval may have replaced it.
        sf_vp3_sync_file($state,static function(&$j)use($actor,$r){
            if(($j['manual_reviews'][$actor]??null)===$r)unset($j['manual_reviews'][$actor]);
        });
        return null;
    }
    return ['id'=>$r['id'],'updating'=>$r['sync'],'count'=>count($r['manifest'])]+compact('remaining','confirmed','changed','activity_pending');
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
