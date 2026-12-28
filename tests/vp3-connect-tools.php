<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||!isset($post,$fx))exit;
require_once $repo.'/api/vp3-connect-tools.php';
$tools=static fn($action,$payload=[])=>sf_vp3_tools_dispatch(['action'=>$action,'expected_revision'=>sf_vp3_music_read_state()['revision']]+$payload,1,$ctx);
$edition=['edition'=>hash('sha256','local pilot'),'request_id'=>'7351bdec-30da-4196-a912-671e0c78e020'];
$sim=$tools('edition_pilot',$edition);
verify($sim===$tools('edition_pilot',$edition)&&!isset($sim['issue_ref']),'Edition replay uses one isolated receipt');
sf_write_json(SF_ROOT.'/data/releases.json',[['id'=>'shown','title'=>'Public release','state'=>'published'],['id'=>'private','title'=>'Review only','state'=>'draft']]);
$preview=$tools('artist_preview');
verify(($preview['available']['releases']??'')==='Public release','Preview uses public fields only');
$submission=$tools('artist_submit',['fields'=>['releases'],'review'=>$preview['review'],'version'=>$preview['remote']['version']]);
verify($submission['remote']['active']&&!$submission['remote']['approved'],'Artist owner must review details');
$removed=$tools('artist_withdraw',['version'=>$submission['remote']['version']]);
verify(!$removed['remote']['active'],'Artist submission can be withdrawn');
verify(!str_contains(json_encode(sf_vp3_music_read_state()['connect_events']),$fx['credential']),'Diagnostics omit credentials');
