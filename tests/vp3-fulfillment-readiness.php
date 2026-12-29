<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
define('SF_ROOT',sys_get_temp_dir().'/sw-owned-'.bin2hex(random_bytes(8)));
require_once dirname(__DIR__).'/api/fan-owned-music-core.php';
require_once dirname(__DIR__).'/api/track-media-publishing.php';
require_once dirname(__DIR__).'/api/kunaki-publishing-jobs.php';
function sf_order_paid_for_library(array $order):bool{return $order['status']==='paid';}
function sf_track_is_public(array $track):bool{return $track['public_visible']??true;}
function sf_catalog():array{return array_values($GLOBALS['tracks']);}
function ready_check(bool $ok,string $label):void{
    if(!$ok)throw new RuntimeException($label);
    echo "PASS $label\n";
}
$id='song';
$hosted=['installation_id'=>'11111111-1111-4111-8111-111111111111','site_id'=>'22222222-2222-4222-8222-222222222222','recording_id'=>'33333333-3333-4333-8333-333333333333'];
$base=['id'=>$id,'title'=>'Fixture','vp3_hosted'=>$hosted,'podEligible'=>true,'audio_publishing_mode'=>'preview_master_split'];
$tracks=[$id=>$base];
$library=[['item_type'=>'track','item_key'=>$id,'source_order_id'=>'one']];
$orders=['one'=>['status'=>'paid','user_id'=>4,'quote'=>['items'=>[['type'=>'track','track_id'=>$id]]]]];
$wallet=static function()use(&$tracks,$library,&$orders):array {
    return sf_fan_owned_project(4,$library,$orders,$tracks,[],static fn()=>throw new RuntimeException('Hosted original probed'));
};
$song=$wallet()['tracks'][0];
ready_check($song['can_play']&&!$song['download_ready']&&!$song['download_requires_check'],'Hosted-only ownership keeps typed playback, without a download');
$status=sf_track_media_publication_status($id);
ready_check($status['stream_status']==='review'&&$status['manufacturing_status']==='missing_master','A disconnected stream and a missing manufacturing master have distinct states');
$master='api/media.php?id=M1234567890ABCDEF1234';
$tracks[$id]['private_master_audio']=$master;
$status=sf_track_media_publication_status($id);
$song=$wallet()['tracks'][0];
ready_check(!$song['download_ready']&&$song['download_requires_check']&&$status['download_requires_check']&&!$status['download_ready'],
    'Paid file availability remains unverified until download, without probing the original');
ready_check($status['manufacturing_status']==='check_on_order'&&sf_kunaki_production_master($tracks[$id])===$master,
    'Private-master-only manufacturing selection ignores absent local streaming audio');
ready_check(sf_kunaki_production_master(['audio_publishing_mode'=>'legacy','audio'=>$master]+$base)===$master,
    'An approved legacy full release keeps its existing production source');
$tracks[$id]['public_visible']=false;
ready_check(!$wallet()['tracks'][0]['can_play']&&sf_track_media_publication_status($id)['stream_status']==='private','Hidden tracks never gain streaming access');
$orders['one']['status']='refunded';
ready_check($wallet()['total']===0,'A refund removes the entitlement');
ready_check(sf_kunaki_production_master(['audio'=>$master]+$base)===''
    &&sf_kunaki_production_master(['audio_publishing_mode'=>'preview_only']+$tracks[$id])===''
    &&sf_kunaki_production_master(['podEligible'=>false]+$tracks[$id])===''
    &&sf_kunaki_production_master(['private_master_audio'=>'https://example.com/song']+$tracks[$id])==='',
    'Preview, unapproved, hosted URL and unassigned master cannot enter manufacturing');

$tracks[$id]=['id'=>$id,'audio_source'=>['kind'=>'vp3']+$hosted,'podEligible'=>true,'private_master_audio'=>$master];
$status=sf_track_media_publication_status($id);
ready_check(!$status['download_ready']&&!$status['download_requires_check']&&$status['manufacturing_status']==='disabled',
    'Imported stream references do not grant manufacturing or download rights');
