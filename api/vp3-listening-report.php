<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/vp3-listening-recovery.php';
require_once __DIR__.'/listening-audience.php';

/** Aggregate before returning to admin. Two clocks cover the same play.
 * Never add the overlapping channel totals or infer a payout. */
function sf_vp3_listening_totals(array $state,array $rows,array $local,array $tracks): array {
    $totals=[];$c=$state['connection'];
    foreach($rows as $row){
        $recording=sf_vp3_music_uuid($row['recording_id']??null);
        $play=str_replace('-','',sf_vp3_music_uuid($row['play_id']??null));
        $entry=$state['imports'][$c['installation_id'].':'.$recording]??[];
        $track=($entry['site_id']??'')===$c['site_id']?($entry['track_id']??''):'';
        $localRow=$local[$play]??null;
        if(!$track||($localRow['track_id']??null)!==$track)$localRow=null;
        if(!empty($localRow['preview']))continue;
        $accepted=sf_vp3_music_int($row['accepted_ms']??null);
        $site=(int)round(1000*($localRow['listened_seconds']??0));
        $totals[$recording]??=['id'=>$recording,'title'=>$tracks[$track]['title']??('Recording '.substr($recording,0,8)),
            'starts'=>0,'accepted_ms'=>0,'qualified'=>0,'known'=>0,'completed'=>0,'natural'=>0,'site_ms'=>0,'site_finishes'=>0,
            'matched'=>0,'unmatched'=>0,'site_skips'=>0,'partial'=>0,'observed_ms'=>0];
        $item=&$totals[$recording];
        $item['starts']++;
        $item['accepted_ms']+=$accepted;
        $item['qualified']+=(int)($accepted>=10000);
        $item['known']+=(int)isset($row['completed']);
        $item['completed']+=(int)!empty($row['completed']);
        $item['natural']+=(int)!empty($row['natural_end']);
        $item['site_ms']+=$site;
        $item['site_finishes']+=(int)!empty($localRow['completed']);
        $item['matched']+=(int)($localRow!==null);
        $item['unmatched']+=(int)($localRow===null);
        $item['site_skips']+=(int)!empty($localRow['skipped']);
        $item['partial']+=(int)!empty($row['partial']);
        $item['observed_ms']+=max($site,$accepted);
        unset($item);
    }
    return array_values($totals);
}

function sf_vp3_listening_action(array $input,int $actor,array $ctx): array {
    if($actor<1)sf_vp3_music_fail('forbidden','Administrator access required.',403);
    $state=sf_vp3_music_read_state();
    $revision=sf_vp3_music_int($input['expected_revision']??null);
    sf_vp3_music_expect_revision($state,$revision);
    $c=sf_vp3_music_active_connection($state);
    if($c['state']!=='ready'||$c['origin']!==sf_vp3_music_origin($ctx['site_base_url']??''))
        sf_vp3_music_fail('origin_changed','Review the connected site.',409);
    if($input['action']==='selection_patch'){
        sf_vp3_music_fields($input,['action','expected_revision','recording_id','selected','expected_selection_revision','request_id','offset','search']);
        if($state['pending'])sf_vp3_music_fail('import_pending','Finish the pending import before changing selection.',409);
        if(!isset($input['recording_id'])){
            // Viewing a page is read-only. A delayed search must never
            // overwrite a newer selection or invalidate an active link.
            $offset=sf_vp3_music_int($input['offset']??0,0,100000);
            $page=sf_vp3_music_backend($c,['action'=>'catalog.read','offset'=>$offset,'limit'=>50,
                'search'=>sf_vp3_music_text($input['search']??'',100)],$ctx);
            $site=sf_vp3_music_validate_site($page,$c);
            $ids=sf_vp3_music_ids($page['recording_ids']??null);
            $next=$page['next_offset']??null;
            if(!is_array($page['items']??null)||!array_is_list($page['items'])||count($page['items'])>50||
                ($next!==null&&$next!==$offset+50))sf_vp3_music_fail('provider_response_invalid','Refresh the song selection.',502);
            sf_vp3_music_expect_revision(sf_vp3_music_read_state(),$revision);
            $items=[];
            foreach($page['items'] as $item){
                if(!is_array($item))sf_vp3_music_fail('provider_response_invalid','Refresh the song selection.',502);
                $item=sf_vp3_music_public_item($item,$c);
                $id=$item['recording_id'];
                $items[]=['id'=>$id,'title'=>$item['metadata']['title']??('Recording '.substr($id,0,8)),
                    'ready'=>$item['availability']==='ready','selected'=>in_array($id,$ids,true)];
            }
            return ['ok'=>true,'items'=>$items,'next_offset'=>$next,'count'=>count($ids),
                'selection_revision'=>$site['selection_revision']];
        }
        $id=sf_vp3_music_uuid($input['recording_id']);
        $selected=$input['selected']??null;
        if(!is_bool($selected))sf_vp3_music_fail('invalid_selection','Confirm the song selection.');
        $expected=sf_vp3_music_int($input['expected_selection_revision']??null);
        $result=sf_vp3_music_backend($c,['action'=>'selection.patch','request_id'=>sf_vp3_music_uuid($input['request_id']??null),
            'expected_selection_revision'=>$expected,'add_ids'=>$selected?[$id]:[],'remove_ids'=>$selected?[]:[$id]],$ctx);
        $site=sf_vp3_music_validate_site($result,$c);
        $ids=sf_vp3_music_ids($result['recording_ids']??null);
        if($site['selection_revision']<$expected||in_array($id,$ids,true)!==$selected)
            sf_vp3_music_fail('selection_conflict','Refresh the VP3 selection.',409);
        sf_vp3_music_mutate(static function(&$s)use($revision,$site,$ids){
            sf_vp3_music_expect_revision($s,$revision);
            $current=&$s['connection'];
            if($s['pending']||$current['selection_revision']>$site['selection_revision'])
                sf_vp3_music_fail('selection_conflict','Refresh the VP3 selection.',409);
            $current['selection_revision']=$site['selection_revision'];
            $current['recording_ids']=$ids;
            $current['recovery']=array_intersect_key($current['recovery']??[],array_flip($ids));
        });
        return ['ok'=>true,'selection_revision'=>$site['selection_revision'],'count'=>count($ids)];
    }
    $tracks=sf_track_map();
    if($input['action']==='recovery_policy'){
        sf_vp3_music_fields($input,['action','expected_revision','recording_id','enabled','confirmed']);
        $links=sf_vp3_music_local_links($state);
        if(isset($input['recording_id'])){
            $id=sf_vp3_music_uuid($input['recording_id']);
            $enabled=$input['enabled']??null;
            if(!is_bool($enabled)||($enabled&&($input['confirmed']??false)!==true))
                sf_vp3_music_fail('confirmation_required','Confirm independent local streaming permission.',422);
            $key=$c['installation_id'].':'.$id;
            $entry=$state['imports'][$key]??[];
            $trackId=$entry['track_id']??'';
            $digest=$entry['audio_sha256']??'';
            if($enabled){
                require_once __DIR__.'/vp3-music-export-source.php';
                if(sf_track_is_vp3_hosted($tracks[$trackId]??[])||$state['pending']||!isset($links[$trackId])||$links[$trackId]['source']['recording_id']!==$id||
                    sf_vp3_recovery_source($trackId,$entry)['sha256']!==$digest)
                    sf_vp3_music_fail('source_changed','Review this recording before enabling recovery.',409);
            }
            sf_vp3_music_mutate(static function(&$s)use($key,$entry,$revision,$id,$trackId,$digest,$enabled){
                sf_vp3_music_expect_revision($s,$revision);
                if($enabled){
                    if(($s['imports'][$key]??null)!==$entry||$s['pending']||!in_array($id,$s['connection']['recording_ids'],true))sf_vp3_music_fail('source_changed','Refresh the song list.',409);
                    $s['connection']['recovery'][$id]=hash('sha256',$trackId.':'.$digest);
                }else unset($s['connection']['recovery'][$id]);
            });
            $state=sf_vp3_music_read_state();
            sf_vp3_music_expect_revision($state,$revision);
        }
        $options=[];
        foreach($links as $trackId=>$link){
            if(empty($link['audio_sha256'])||!isset($tracks[$trackId])||sf_track_is_vp3_hosted($tracks[$trackId]))continue;
            $options[]=['id'=>$link['source']['recording_id'],'title'=>$tracks[$trackId]['title']??$trackId,
                'enabled'=>sf_vp3_recovery_digest($state,$link['source'],(string)$trackId,$links)!==null];
        }
        return ['ok'=>true,'options'=>$options];
    }
    sf_vp3_music_fields($input,['action','expected_revision','days','until_ms','cursor']);
    $days=$input['days']??7;$now=(int)floor(microtime(true)*1000);
    $until=sf_vp3_music_int($input['until_ms']??$now,1);
    if(!in_array($days,[7,30,90],true)||$until>$now+300000||$until<$now-86400000)
        sf_vp3_music_fail('invalid_window','Refresh the listening report.');
    $from=$until-$days*86400000;
    $result=sf_vp3_music_backend($c,['action'=>'listening.report','from_ms'=>$from,'until_ms'=>$until,'cursor'=>$input['cursor']??null],$ctx);
    sf_vp3_music_validate_site($result,$c);
    sf_vp3_music_expect_revision(sf_vp3_music_read_state(),$revision);
    $rows=$result['rows']??null;
    if(!is_array($rows)||count($rows)>500||($result['from_ms']??0)!==$from||($result['until_ms']??0)!==$until)
        sf_vp3_music_fail('provider_response_invalid','Refresh the listening report.',502);
    $cursor=$result['next_cursor']??null;
    if($cursor!==null&&(!is_string($cursor)||!preg_match('/^[0-9]{1,16}\.[1-9][0-9]{0,7}$/D',$cursor)))
        sf_vp3_music_fail('provider_response_invalid','Invalid report cursor.',502);
    $local=[];
    if($rows&&function_exists('sf_audience_installed')&&sf_audience_installed()){
        $ids=array_map(static fn($row)=>str_replace('-','',sf_vp3_music_uuid($row['play_id']??null)),$rows);
        $slots=implode(',',array_fill(0,count($ids),'?'));
        $q=sf_db()->prepare("SELECT p.play_id,p.track_id,p.listened_seconds,p.completed,a.preview,
            EXISTS(SELECT 1 FROM listening_events e WHERE e.play_id=p.play_id AND e.event_type='skip') AS skipped
            FROM listening_playbacks p JOIN listening_audience a ON a.play_id=p.play_id
            WHERE p.playback_method='main' AND p.play_id IN ($slots)");
        $q->execute($ids);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r)$local[$r['play_id']]=$r;
    }
    return ['ok'=>true,'tracks'=>sf_vp3_listening_totals($state,$rows,$local,$tracks),'until_ms'=>$until,
        'next_cursor'=>$result['next_cursor']??null,'earnings'=>'unconfigured'];
}
