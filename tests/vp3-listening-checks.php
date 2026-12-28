<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||!isset($post,$track))exit;
require_once $repo.'/api/vp3-connect-tools.php';
$listen=static fn(string $action,array $fields=[])=>sf_vp3_tools_dispatch(['action'=>$action,'expected_revision'=>sf_vp3_music_read_state()['revision']]+$fields,1,$ctx);
$empty=$listen('listening_report');
verify(!$empty['tracks']&&!$empty['next_cursor']&&!str_contains(json_encode($empty),$fx['credential']),'Empty site report excludes credentials');
$sim=['play_id'=>$id,'recording_id'=>$id,'accepted_ms'=>76000,'completed'=>false,'natural_end'=>false,'partial'=>true];
$sitePlay=['track_id'=>'roundtrip','listened_seconds'=>180,'completed'=>1,'preview'=>0];
$totals=static fn(array $play)=>sf_vp3_listening_totals(sf_vp3_music_read_state(),[$sim],[str_replace('-','',$id)=>$play],sf_track_map());
$entry=$totals($sitePlay)[0];
verify($entry['starts']===1&&$entry['observed_ms']===180000&&$entry['accepted_ms']===76000&&$entry['site_finishes']===1&&$entry['completed']===0,'A recovered play is counted once and earns no extra VP3 time');
verify(!$totals(['preview'=>1]+$sitePlay)&&!$totals(['track_id'=>'unrelated']+$sitePlay)[0]['matched'],'No preview or unrelated song join');
verify(!$listen('recovery_policy')['options'][0]['enabled'],'Local recovery defaults off');
try{$listen('recovery_policy',['recording_id'=>$id,'enabled'=>true]);throw new RuntimeException('Missing independent permission');}
catch(SfVp3MusicException $e){verify($e->publicCode==='confirmation_required','Independent authorization required');}
verify($listen('recovery_policy',['recording_id'=>$id,'enabled'=>true,'confirmed'=>true])['options'][0]['enabled'],'Verified public copy enabled explicitly');
$readCopy=static function($endpoint,$params){
    $child=proc_open([PHP_BINARY,'-r','define("SF_ROOT",$argv[1]);$_GET=json_decode($argv[2],true);$_SERVER["HTTP_RANGE"]="bytes=0-3";require $argv[3];',
        SF_ROOT,json_encode($params),SF_ROOT.'/api/'.$endpoint.'.php'],[['pipe','r'],['pipe','w'],STDERR],$pipe);
    fclose($pipe[0]);$out=stream_get_contents($pipe[1]);fclose($pipe[1]);
    if(proc_close($child)!==0)throw new RuntimeException('Public media probe failed');
    return $out;
};
$source=json_decode($readCopy('vp3-music-source',['track_id'=>'roundtrip']),true);
$copy=['track_id'=>'roundtrip','recording'=>$id,'digest'=>$source['source']['recovery_sha256']??null];
verify($copy['digest']===hash_file('sha256',SF_ROOT.'/'.$track['audio'])&&$readCopy('vp3-recovery',$copy)==='RIFF','Public resolver and local recovery support verified byte ranges');
verify($readCopy('vp3-recovery',['digest'=>str_repeat('0',64)]+$copy)==='','Changed digest fails closed');
$patchPage=$listen('selection_patch',['search'=>'Silent Test']);
verify($patchPage['count']===1&&$patchPage['items'][0]['selected'],'Streaming selection read');
$patch=static fn(bool $selected,int $selection,string $uuid)=>$listen('selection_patch',['recording_id'=>$id,'selected'=>$selected,'expected_selection_revision'=>$selection,'request_id'=>$uuid]);
$removed=$patch(false,$patchPage['selection_revision'],'7351bdec-30da-4196-a912-671e0c78e099');
verify(!$removed['count']&&!sf_vp3_music_source_for_track($track)&&$readCopy('vp3-recovery',$copy)==='','Removing a recording revokes source and local recovery');
$restored=$patch(true,$removed['selection_revision'],'7351bdec-30da-4196-a912-671e0c78e098');
verify($restored['count']===1&&sf_vp3_music_source_for_track($track)['recording_id']===$id&&!$listen('recovery_policy')['options'][0]['enabled'],'Selecting a song again preserves its link without reviving recovery permission');
