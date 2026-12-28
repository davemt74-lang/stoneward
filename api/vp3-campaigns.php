<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/migrations.php';

/** A separate externally approved allocation. Vendor credits and token estimates stay separate. */
function sf_film_bridge_schema(): void {
    $db=sf_db();
    $tail=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin':'';
    $db->exec("CREATE TABLE IF NOT EXISTS video_vp3_funding (
        partner_id CHAR(32) PRIMARY KEY, revision CHAR(32) NOT NULL, grant_id CHAR(32) NOT NULL,
        site_id CHAR(36) NOT NULL, installation_id CHAR(36) NOT NULL, enabled INTEGER NOT NULL,
        changed_by BIGINT NOT NULL, changed_at BIGINT NOT NULL
    )$tail");
    $db->exec("CREATE TABLE IF NOT EXISTS video_vp3_receipts (
        job_id CHAR(32) PRIMARY KEY, partner_id CHAR(32) NOT NULL, revision CHAR(32) NOT NULL,
        grant_id CHAR(32) NOT NULL, site_id CHAR(36) NOT NULL, installation_id CHAR(36) NOT NULL,
        state VARCHAR(20) NOT NULL, quote_cents INTEGER NOT NULL DEFAULT 0, charged_cents INTEGER NOT NULL DEFAULT 0,
        outcome VARCHAR(16) NOT NULL DEFAULT '', vendor_credits INTEGER NOT NULL DEFAULT 0,
        tokens INTEGER NOT NULL DEFAULT 0, updated_at BIGINT NOT NULL
    )$tail");
}
function sf_film_bridge_connection(): array {
    require_once __DIR__.'/vp3-music-core.php';
    $c=sf_vp3_music_active_connection(sf_vp3_music_read_state());
    if(($c['state']??null)!=='ready'||sf_vp3_music_origin(sf_public_base_url())!==$c['origin'])
        throw new RuntimeException('Recheck the VP3 site.');
    return $c;
}

function sf_film_bridge_call(array $row,string $action,array $extra=[]): array {
    $c=sf_film_bridge_connection();
    if($c['site_id']!==$row['site_id']||$c['installation_id']!==$row['installation_id'])
        throw new RuntimeException('Original connection unavailable.');
    $body=['action'=>'campaign.'.$action,'installation_id'=>$c['installation_id'],'origin'=>$c['origin']];
    if($action!=='rehearse')$body+=['grant'=>$row['grant_id'],'partner'=>$row['partner_id'],'revision'=>$row['revision']];
    $ctx=function_exists('sf_vp3_music_runtime_context')?sf_vp3_music_runtime_context():[];
    $result=sf_vp3_music_backend($c,$body+$extra,is_array($ctx)?$ctx:[]);
    sf_vp3_music_validate_site($result,$c);
    if($action==='rehearse')return $result['rehearsal']??[];
    if($action==='status')return $result['funding']??[];
    $r=$result['receipt']??[];
    if(($r['grant']??null)!==$row['grant_id']||($r['opportunity']??null)!==$row['job_id']||
        !is_int($r['quote']??null)||$r['quote']<1||!is_int($r['charged']??null)||$r['charged']<0||$r['charged']>$r['quote'])
        throw new RuntimeException('VP3 receipt unavailable.');
    return $r;
}

function sf_film_bridge_config(string $partner): ?array {
    if(!sf_migration_table_exists('video_vp3_funding'))return null;
    $q=sf_db()->prepare('SELECT * FROM video_vp3_funding WHERE partner_id=?');
    $q->execute([$partner]);
    return $q->fetch(PDO::FETCH_ASSOC)?:null;
}

/** Called outside the production lock. An allocation is checked before writing and before each additional paid step. */
function sf_film_bridge_authorize(array $job): void {
    $o=$job['experience']['offer'];
    try {
        $grant=$o['funding']??null;
        $row=sf_film_bridge_config($o['id']);
        if(!$row&&!$grant)return;
        if(!$row||!$row['enabled']||$row['revision']!==$o['revision']||$row['grant_id']!==$grant)
            throw new RuntimeException('Allocation changed.');
        $row['job_id']=$job['id'];
        $db=sf_db();
        $get=$db->prepare('SELECT * FROM video_vp3_receipts WHERE job_id=?');
        $get->execute([$job['id']]);$prior=$get->fetch(PDO::FETCH_ASSOC);
        if(!$prior){
            if($job['stage']!=='writing')throw new RuntimeException('Missing original receipt.');
            $db->prepare("INSERT INTO video_vp3_receipts(job_id,partner_id,revision,grant_id,site_id,installation_id,state,updated_at)
              VALUES(?,?,?,?,?,?,'requesting',?)")->execute([$job['id'],$o['id'],$o['revision'],$grant,$row['site_id'],$row['installation_id'],time()]);
        }elseif($prior['state']!=='held'||$prior['grant_id']!==$grant||$prior['site_id']!==$row['site_id']||
            $prior['installation_id']!==$row['installation_id'])throw new RuntimeException('Check the original receipt.');
        try {
            $r=sf_film_bridge_call($row,'hold',['opportunity'=>$job['id']]);
        }catch(SfVp3MusicException $e){
            if(!$prior&&$e->httpStatus===409&&$e->publicCode==='provider_conflict')
                $db->prepare("UPDATE video_vp3_receipts SET state='denied' WHERE job_id=? AND state='requesting'")->execute([$job['id']]);
            throw $e;
        }
        if($r['state']!=='held'||$r['charged']!==0)throw new RuntimeException('Allocation unavailable.');
        $db->prepare("UPDATE video_vp3_receipts SET state='held',quote_cents=?,updated_at=? WHERE job_id=? AND state IN ('requesting','held')")
            ->execute([$r['quote'],time(),$job['id']]);
        $latest=sf_film_bridge_config($o['id']);
        if($latest!==array_diff_key($row,['job_id'=>1]))throw new RuntimeException('Allocation changed.');
    }catch(Throwable){
        throw new SfRunwayRejected('VP3 allocation unavailable. Review this placement before another request.');
    }
}

/** Deduplicate acknowledgements. No provider receipt is ever converted back into another production request. */
function sf_film_bridge_reconcile(?string $jobId=null): void {
    if(!sf_migration_table_exists('video_vp3_receipts'))return;
    $db=sf_db();
    $sql="SELECT * FROM video_vp3_receipts WHERE state IN ('requesting','held','pending')";
    if($jobId!==null)$sql.=' AND job_id=?';
    else $sql.=" AND (state='pending' OR updated_at<?)";
    $get=$db->prepare($sql.' ORDER BY updated_at,job_id LIMIT 3');
    $get->execute([$jobId??(time()-60)]);
    $rows=$get->fetchAll(PDO::FETCH_ASSOC);
    if(!$rows)return;
    require_once __DIR__.'/runway-hero.php';
    $jobs=sf_runway_read()['jobs'];
    foreach($rows as $row){
        $id=$row['job_id'];
        $job=$jobs[$id]??null;
        if(!$row['outcome']){
            $q=$db->prepare('SELECT * FROM video_partner_costs WHERE partner_id=? AND render_id=?');
            $q->execute([$row['partner_id'],$id]);
            $cost=$q->fetch(PDO::FETCH_ASSOC);
            if(!$cost)continue;
            $done=$job['state']??$cost['state'];
            if(!in_array($done,['failed','ready','expired'],true)){
                if(time()-(int)$cost['created']<=86520){
                    $db->prepare('UPDATE video_vp3_receipts SET updated_at=? WHERE job_id=?')->execute([time(),$id]);
                    continue;
                }
                $done='expired';
            }
            $uncertain=$done==='expired'||($done==='failed'&&(!empty($job['vendorUncertain'])||(int)$cost['runway']>(int)($job['spent']??0)));
            $row['outcome']=$done==='ready'?'ready':($uncertain?'review':'rejected');
            $row['vendor_credits']=(int)$cost['runway'];
            $row['tokens']=(int)$cost['input_count']+(int)$cost['output_count'];
            $q=$db->prepare("UPDATE video_vp3_receipts SET state='pending',outcome=?,vendor_credits=?,tokens=?,updated_at=? WHERE job_id=? AND outcome=''");
            $q->execute([$row['outcome'],$row['vendor_credits'],$row['tokens'],time(),$id]);
            if(!$q->rowCount())continue;
        }
        try {
            $r=sf_film_bridge_call($row,'resolve',['opportunity'=>$id,'outcome'=>$row['outcome'],
                'credits'=>(int)$row['vendor_credits'],'tokens'=>(int)$row['tokens']]);
            if(($r['state']??'')!==['ready'=>'settled','rejected'=>'released','review'=>'review'][$row['outcome']])
                throw new RuntimeException('Check the receipt.');
            $db->prepare("UPDATE video_vp3_receipts SET state=?,charged_cents=?,quote_cents=?,updated_at=? WHERE job_id=? AND state='pending'")
                ->execute([$r['state'],$r['charged'],$r['quote'],time(),$id]);
        }catch(Throwable){
            $db->prepare("UPDATE video_vp3_receipts SET updated_at=? WHERE job_id=? AND state='pending'")->execute([time(),$id]);
        }
    }
}

/** Fictional signed amounts in cents. Disputed rights remain held. Never write into a payable ledger. */
function sf_music_earnings_rehearsal(): array {
    $seen=[];$total=$artist=$held=0;
    foreach([['stream',1001],['stream',1001],['correction',-50],['correction',-50]] as [$id,$amount]){
        if(isset($seen[$id]))continue;
        $seen[$id]=true;
        $total+=$amount;
        $share=($amount<0?-1:1)*intdiv(abs($amount)*65+50,100);
        $artist+=$share;$held+=$amount-$share;
    }
    return ['total'=>$total,'artist'=>$artist,'disputed'=>$held,'events'=>count($seen),'posted'=>0];
}

function sf_film_rehearse(string $case): array {
    $state=match($case){
        'ready','late','skip','replay'=>'settled','paused','exhausted'=>'denied',
        'review'=>'review','rejected','partial'=>'released',default=>throw new InvalidArgumentException('Choose a scenario.')
    };
    $charged=$state==='settled'?95:0;
    $held=$state==='review'?120:0;
    $delivered=$charged>0&&!in_array($case,['skip','late'],true);
    return ['state'=>$state,'held'=>$held,'charged'=>$charged,'released'=>$state==='denied'?0:120-$charged-$held,
        'credits'=>$charged?27:0,'tokens'=>$charged||$case==='partial'?850:0,'vouchers'=>$delivered?1:0,
        'redeemed'=>$delivered&&$case==='replay'?1:0];
}
