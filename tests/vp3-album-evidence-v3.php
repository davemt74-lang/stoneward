<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(64);
require __DIR__.'/vp3-operations.php';

$ctx=['key'=>hash('sha256','grant-key'),'grant'=>'unit-test','scopes'=>['store','music','vinyl'],
    'album_keys'=>true,'since'=>time()-17*86400,'approved_at'=>time()-16*86400];
$ref=hash('sha256','release-ref');
$source=hash('sha256','release');
$receipt=static function(string $status,string $currency='USD',int $units=3):array{
    return ['id'=>'SF-PRIVATE','status'=>$status,'quote'=>['currency'=>$currency,'total_cents'=>4100],
        'payment'=>['status'=>$status,'provider'=>'stripe','livemode'=>true,'checkout_session_id'=>'cs_live_PRIVATE',
            'payment_intent'=>'pi_private','paid_at'=>gmdate('c',time()-60),'amount_cents'=>4100,'currency'=>$currency],
        'timeline'=>[['type'=>'payment_confirmed']]];
};
$ledger=['album_scanned'=>true];
sf_vp3_album_line_v3($ledger,$ctx,$receipt('refunded'),$ref,1,3);
sf_vp3_album_line_v3($ledger,$ctx,$receipt('partially_refunded','GBP'),$ref,1,3);
sf_vp3_album_line_v3($ledger,$ctx,$receipt('paid','EUR'),$ref,1,1);
$balances=$ledger['album_ledger'][$ref];
checkSite($balances['USD']['gross']===3&&$balances['USD']['net']===0,'fully refunded pressing');
checkSite($balances['GBP']['net']===null&&$balances['EUR']['net']===1,'partial unallocated and separate currencies');
$ctx+=['file_totals'=>$ledger,'releases'=>[['ref'=>$ref,'album_source'=>$source,'paid'=>7]]];
checkSite(sf_vp3_album_snapshot_v3($ctx,time(),[])===null,'new sender suppresses extension before negotiation');
$ctx['album_contract']=1;
$v=sf_vp3_album_snapshot_v3($ctx,time(),[]);
checkSite(count($v['sales'])===3&&!str_contains(json_encode($v),'PRIVATE'),'contract active, no customer or transaction identifiers');
checkSite(sf_vp3_album_snapshot_v3(['scopes'=>['music','vinyl']]+$ctx,time(),[])===null
    &&sf_vp3_album_snapshot_v3($ctx,time(),['store'])===null,'removed or incomplete store prevents sales');
checkSite(sf_vp3_album_snapshot_v3(['request_unacked'=>true]+$ctx,time(),[])===null,'pending scope request suppresses optional extension');
$changed=[];
sf_vp3_album_line_v3($changed,$ctx,$receipt('refunded'),$ref,4,3);
checkSite($changed['album_ledger'][$ref]['USD']['basis']!==$balances['USD']['basis'],'same totals with changed pressing line trigger review');
$metrics=['registrations'=>3,'subscriptions'=>1,'purchases'=>5];
$one=['registrations'=>1,'subscriptions'=>0,'purchases'=>1];
$report=['totals'=>$metrics,'quality'=>[],'rows'=>[['id'=>'public']+$one,['id'=>'hidden']+$one,['id'=>'ambiguous']+$one]];
$map=['public'=>['release_id'=>'r'],'hidden'=>['release_id'=>'r','state'=>'hidden'],'ambiguous'=>['release_id'=>'r']];
$data=sf_vp3_album_matches_v3($report,['r'=>$source],['ambiguous'=>['other'=>true]],$map);
checkSite($data['matched']===$one&&$data['unmatched']===['registrations'=>2,'subscriptions'=>1,'purchases'=>4]
    &&count($data['albums'])===1,'public associated events reconcile, unmatched and ambiguous remain separate');
checkSite(sf_vp3_album_matches_v3(['quality'=>['partial'=>true]]+$report,[],[],[])===null,'partial report gives no attribution');
$request=['seq'=>10,'through'=>time()-4,'metrics'=>['worker_at'=>time()-4],'events'=>[['id'=>'unchanged']],'album_v3'=>$v];
sf_vp3_album_prepare_v3($ctx,$request);
$copy=json_decode(json_encode($ctx),true);$retry=$request;$retry['seq']++;$retry['through']++;$retry['metrics']['worker_at']++;
sf_vp3_album_prepare_v3($copy,$retry);
checkSite($retry===$request,'lost acknowledgement replays identical extension after restart');
$revision=$request;$revision['seq']++;$revision['through']++;$revision['album_v3']['sales'][0]['net']=null;
sf_vp3_album_prepare_v3($copy,$revision);
checkSite($revision['seq']===11,'corrected amount is a new snapshot');
$sent=[];
$ack=sf_vp3_album_send_v3($ctx,$request,static function($body)use(&$sent){
    $sent[]=$body;
    if(isset($body['album_v3']))throw new SfVp3MusicException('album_contract_unavailable','rollback');
    return ['accepted'=>['unchanged']];
});
unset($request['album_v3']);
checkSite($sent[1]===$request&&!isset($ctx['album_contract'])&&$ack['accepted']===['unchanged'],'rolled-back receiver preserves v2 event identities');
echo "PASS $checks Stoneward operations and album checks\n";
