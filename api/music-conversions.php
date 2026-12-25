<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/fan-conversion-verified.php';

/** Count each real outcome once. Never join a customer to a listener by IP, name or email. */
function sf_music_goals(int $since,int $now,array &$quality):array {
    $db=sf_db();
    $dates=[gmdate('c',$since),gmdate('c',$now)];
    $goals=[];
    $q=$db->prepare("SELECT id,created_at FROM users WHERE role='user' AND created_at BETWEEN ? AND ?");
    $q->execute($dates);
    while($r=$q->fetch(PDO::FETCH_ASSOC)){
        $uid=(int)$r['id'];
        $goals[]=['metric'=>'registrations','uid'=>$uid,'at'=>strtotime($r['created_at']),'key'=>hash('sha256','signup:'.$uid)];
    }
    if(sf_migration_table_exists('billing_invoices')&&sf_migration_table_exists('billing_audit_log')){
        // Look outside the report window for an earlier paid invoice. A free trial is not a purchase.
        $q=$db->prepare("SELECT i.provider_invoice_id,i.user_id,i.paid_at,i.created_at,i.amount_paid_cents,
                i.currency,a.details_json,
                EXISTS(SELECT 1 FROM billing_invoices trial WHERE trial.provider=i.provider
                    AND trial.provider_subscription_id=i.provider_subscription_id AND trial.user_id=i.user_id
                    AND trial.amount_paid_cents=0 AND trial.status='paid' AND trial.paid_at<i.paid_at) AS had_free_period
            FROM billing_invoices i
            LEFT JOIN billing_audit_log a ON a.reference_id=i.provider_invoice_id AND a.user_id=i.user_id
                AND a.action='invoice_paid' AND a.provider='stripe'
            WHERE i.provider='stripe' AND i.provider_subscription_id<>'' AND i.status='paid' AND i.amount_paid_cents>0
            AND i.paid_at BETWEEN ? AND ?
            AND NOT EXISTS(SELECT 1 FROM billing_invoices b WHERE b.provider=i.provider
                AND b.provider_subscription_id=i.provider_subscription_id AND b.user_id=i.user_id
                AND b.amount_paid_cents>0 AND b.status='paid'
                AND (b.paid_at<i.paid_at OR (b.paid_at=i.paid_at AND b.id<i.id)))");
        $q->execute($dates);
        $invoices=[];
        while($r=$q->fetch(PDO::FETCH_ASSOC)){
            $key=$r['provider_invoice_id'];
            $invoices[$key]??=false;
            $proof=json_decode((string)$r['details_json'],true);
            $reason=$proof['billing_reason']??'';
            if(($proof['livemode']??false)!==true||($proof['new_invoice']??false)!==true
                ||!($reason==='subscription_create'||($reason==='subscription_cycle'&&$r['had_free_period']))
                ||!preg_match('/^[A-Z]{3}$/D',$r['currency']))continue;
            $invoices[$key]=['metric'=>'subscriptions','uid'=>(int)$r['user_id'],'at'=>min(strtotime($r['paid_at']),strtotime($r['created_at'])),
                'currency'=>$r['currency'],'net'=>(int)$r['amount_paid_cents']];
        }
        foreach($invoices as $goal){
            if($goal)$goals[]=$goal;
            else $quality['excludedInvoices']++;
        }
    }
    $paths=glob(SF_ROOT.'/storage/orders/*.json')?:[];
    $quality['partial']=count($paths)>20000;
    $seen=[];
    foreach(array_slice($paths,0,20000) as $path){
        if(!is_file($path)||filesize($path)>262144){$quality['partial']=true;continue;}
        $o=json_decode((string)@file_get_contents($path),true);
        if(!is_array($o)){$quality['partial']=true;continue;}
        $id=(string)($o['id']??'');
        if(!preg_match('/^SF-[A-Z0-9-]{3,96}$/D',$id)||isset($seen[$id]))continue;
        if(!in_array(sf_87d_order_payment_class($o),['live_paid','live_partially_refunded'],true))continue;
        $payment=$o['payment'];
        $paid=strtotime($payment['paid_at']);
        $currency=strtoupper($payment['currency']);
        $gross=(int)$payment['amount_cents'];$refund=(int)($payment['refunded_cents']??0);
        if($paid<$since||$paid>$now||!preg_match('/^[A-Z]{3}$/D',$currency)||$gross>1000000000||$refund<0||$refund>=$gross)continue;
        $seen[$id]=true;
        $goals[]=['metric'=>'purchases','uid'=>(int)($o['user_id']??0),'at'=>min($paid,(int)strtotime((string)($o['created_at']??''))),
            'currency'=>$currency,'net'=>$gross-$refund,'key'=>hash('sha256','order:'.$id)];
    }
    return $goals;
}

/** Last measured listen before signup or checkout. No future progress can qualify a play. */
function sf_music_conversions(int $since,int $now):array {
    $db=sf_db();
    $quality=['excludedInvoices'=>0,'partial'=>false];
    $goals=sf_music_goals($since,$now,$quality);
    $q=$db->prepare("SELECT r.goal_key,r.heard_at,p.track_id FROM listening_referrals r
        JOIN listening_playbacks p ON p.play_id=r.play_id
        LEFT JOIN user_profiles f ON f.user_id=r.registration_id
        WHERE r.occurred_at BETWEEN ? AND ? AND COALESCE(f.listening_history_enabled,1)=1");
    $q->execute([gmdate('c',$since-7*86400-1800),gmdate('c',$now)]);
    $refs=[];
    while($row=$q->fetch(PDO::FETCH_ASSOC))$refs[$row['goal_key']]=$row;
    $last=$db->prepare("SELECT e.track_id,MAX(e.created_at) AS heard_at FROM listening_events e
        JOIN users u ON u.id=e.user_id LEFT JOIN user_profiles f ON f.user_id=u.id
        WHERE e.user_id=? AND COALESCE(f.listening_history_enabled,1)=1
        AND e.play_id IS NOT NULL AND e.evidence='host_media_report' AND e.listened_seconds>0
        AND e.created_at BETWEEN ? AND ? GROUP BY e.track_id,e.play_id
        HAVING SUM(e.listened_seconds)>=10 ORDER BY MAX(e.created_at) DESC,MAX(e.id) DESC LIMIT 1");
    $catalog=sf_track_map();
    $rows=[];
    $totals=$matched=['registrations'=>0,'subscriptions'=>0,'purchases'=>0];
    $amounts=[];
    foreach($goals as $goal){
        $metric=$goal['metric'];$totals[$metric]++;
        $uid=$goal['uid'];$at=$goal['at'];
        $signup=$metric==='registrations';
        $candidate=$refs[$uid?hash('sha256','signup:'.$uid):$goal['key']]??null;
        $cutoff=$at-($uid&&!$signup?7*86400:1800);
        if($candidate&&(strtotime($candidate['heard_at'])<$cutoff||strtotime($candidate['heard_at'])>$at))$candidate=null;
        if($uid&&!$signup&&$at>0){
            $last->execute([$uid,gmdate('c',$cutoff),gmdate('c',$at)]);
            $account=$last->fetch(PDO::FETCH_ASSOC);$last->closeCursor();
            if($account&&(!$candidate||$account['heard_at']>=$candidate['heard_at']))$candidate=$account;
        }
        if(!$candidate)continue;
        $id=$candidate['track_id'];
        $rows[$id]??=['id'=>(string)$id,'title'=>$catalog[$id]['title']??'Unavailable song','amounts'=>[],'outcomes'=>0,
            'registrations'=>0,'subscriptions'=>0,'purchases'=>0];
        $matched[$metric]++;$rows[$id][$metric]++;$rows[$id]['outcomes']++;
        if(isset($goal['net'])){
            $ccy=$goal['currency'];
            $amounts[$ccy]=($amounts[$ccy]??0)+$goal['net'];
            $rows[$id]['amounts'][$ccy]=($rows[$id]['amounts'][$ccy]??0)+$goal['net'];
        }
    }
    $rows=array_values($rows);
    usort($rows,static fn($a,$b)=>$b['outcomes']<=>$a['outcomes']?:strcasecmp($a['title'],$b['title']));
    return compact('rows','matched','totals','amounts','quality');
}
