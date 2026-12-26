<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/partner-story.php';

// Integer thousandths of a campaign credit. This subledger attributes existing
// costs to sponsors. It never debits the listener or makes a second provider charge.
function sf_partner_budget_schema(): void {
    $db=sf_db();
    $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $db->exec("CREATE TABLE IF NOT EXISTS video_partner_costs (
        partner_id CHAR(32) NOT NULL, render_id CHAR(32) NOT NULL, created INTEGER NOT NULL,
        state VARCHAR(16) NOT NULL, runway INTEGER NOT NULL DEFAULT 0, remaining_hold INTEGER NOT NULL,
        input_count INTEGER NOT NULL DEFAULT 0, output_count INTEGER NOT NULL DEFAULT 0,
        writing INTEGER NOT NULL DEFAULT 0, estimated INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY(partner_id,render_id)
    )".($mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin':''));
}

function sf_partner_budget_totals(string $id,int $budget): array {
    $db=sf_db();
    $stale=$db->prepare("SELECT 1 FROM video_partner_costs WHERE partner_id=? AND created<? AND state NOT IN ('ready','failed','expired') LIMIT 1");
    $stale->execute([$id,time()-86520]);
    if($stale->fetchColumn()){
        $stale->closeCursor();
        // The worker will not advance a day-old render. A lost POST may have
        // succeeded. Keep a conservative estimate rather than resubmitting.
        $db->prepare("UPDATE video_partner_costs SET
            runway=runway+CASE WHEN state='sending' THEN remaining_hold/1000 ELSE 0 END,
            estimated=CASE WHEN writing>0 OR state='sending' THEN 1 ELSE estimated END,
            input_count=input_count+writing,writing=0,remaining_hold=0,state='expired'
            WHERE partner_id=? AND created<? AND state NOT IN ('ready','failed','expired')")
            ->execute([$id,time()-86520]);
    }
    $q=$db->prepare('SELECT SUM(runway),SUM(input_count),SUM(output_count),SUM(remaining_hold+writing) FROM video_partner_costs WHERE partner_id=?');
    $q->execute([$id]);
    [$runway,$input,$output,$held]=array_map('intval',$q->fetch(PDO::FETCH_NUM));
    $tokens=($input+$output)/1000;
    $spent=$runway+$tokens;
    $remaining=max(0,$budget*1000-$runway*1000-$input-$output-$held)/1000;
    $held/=1000;
    return compact('budget','spent','held','remaining','runway','input','output','tokens');
}

function sf_partner_budget_room(string $id,int $budget,int $minimum=1): bool {
    return $budget>0&&sf_partner_budget_totals($id,$budget)['remaining']>=$minimum;
}

/** A cap reduction can halt unsubmitted work. Completed, fully reserved
 * offers stay redeemable even when no further renders fit in the budget. */
function sf_partner_budget_approved(array $offer,string $job): bool {
    $q=sf_db()->prepare("SELECT 1 FROM video_partner_costs WHERE partner_id=? AND render_id=? AND state NOT IN ('ready','failed','expired')");
    $q->execute([$offer['id'],$job]);
    if(!$q->fetchColumn())return false;
    $t=sf_partner_budget_totals($offer['id'],$offer['budget']);
    return round(($t['spent']+$t['held'])*1000)<=$offer['budget']*1000;
}

function sf_partner_budget_report(string $id,int $budget): array {
    $result=sf_partner_budget_totals($id,$budget);
    $q=sf_db()->prepare('SELECT * FROM video_partner_costs WHERE partner_id=? ORDER BY created DESC,render_id DESC LIMIT 100');
    $q->execute([$id]);
    $result['renders']=[];
    foreach($q as $r){
        $tokens=($r['input_count']+$r['output_count'])/1000;
        $result['renders'][]=['ref'=>substr($r['render_id'],0,8),'created'=>(int)$r['created'],'state'=>$r['state'],
            'runway'=>(int)$r['runway'],'input'=>(int)$r['input_count'],'output'=>(int)$r['output_count'],
            'tokens'=>$tokens,'spent'=>$r['runway']+$tokens,'held'=>($r['remaining_hold']+$r['writing'])/1000,
            'estimated'=>(bool)$r['estimated']];
    }
    return $result;
}

/** Serialize the budget decision with campaign edits and other listeners. No HTTP inside. */
function sf_partner_budget_hold(array $offer,string $job,int $units,bool $script=false,string $audience=''): bool {
    $db=sf_db();
    $id=$offer['id'];
    $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $db->beginTransaction();
    try{
        if(!$mysql)$db->prepare('UPDATE video_partners SET active=active WHERE id=?')->execute([$id]);
        $q=$db->prepare("SELECT payload FROM video_partners WHERE id=? AND revision=? AND active=1 AND (expires='' OR expires>=?)".($mysql?' FOR UPDATE':''));
        $q->execute([$id,$offer['revision'],gmdate('Y-m-d')]);
        $data=json_decode((string)$q->fetchColumn(),true);
        $budget=(int)($data['budget']??0);
        if(!$budget||$units<=0)return false;
        $available=sf_partner_budget_totals($id,$budget)['remaining'];
        if(round($available*1000)<$units){$db->commit();return false;}
        if($script){
            $q=$db->prepare("UPDATE video_partner_costs SET writing=? WHERE partner_id=? AND render_id=? AND writing=0 AND state IN ('queued','writing','sending','pending')");
            $q->execute([$units,$id,$job]);
            if(!$q->rowCount())return false;
        }else{
            if(!sf_partner_story_reserve($offer,$data['campaign']??[],$job,$audience))return false;
            $db->prepare("INSERT INTO video_partner_costs(partner_id,render_id,created,state,remaining_hold) VALUES(?,?,?,'queued',?)")
                ->execute([$id,$job,time(),$units]);
        }
        $db->commit();
        return true;
    }finally{if($db->inTransaction())$db->rollBack();}
}

function sf_partner_budget_write(array $ledger,int $max,array $response,bool $rejected=false): void {
    $i=max(0,(int)($response['input_tokens']??0));
    $o=max(0,(int)($response['output_tokens']??0));
    $estimated=!$rejected&&$i+$o===0;
    // If the service omitted usage or the connection broke, keep the upper bound.
    if($estimated)$i=$max;
    sf_db()->prepare('UPDATE video_partner_costs SET input_count=input_count+?,output_count=output_count+?,
        estimated=CASE WHEN CAST(? AS SIGNED)>0 THEN 1 ELSE estimated END,writing=0 WHERE partner_id=? AND render_id=? AND writing=?')
        ->execute([$i,$o,(int)$estimated,$ledger['offer']['id'],$ledger['job'],$max]);
}

function sf_partner_budget_sync(array $job): void {
    $id=$job['experience']['offer']['id']??'';
    if(!$id)return;
    $r=$job['reservation'];
    $total=$r['credits']-$r['released'];
    $done=in_array($job['state'],['failed','ready'],true);
    $spent=$done?$total:(int)($job['spent']??0);
    $uncertain=$job['state']==='failed'&&$spent>($job['spent']??0);
    $finalize=$done?',input_count=input_count+writing,writing=0':'';
    $state=$job['stage']==='writing'&&!$done?'writing':$job['state'];
    $estimate=$done?' OR writing>0':'';
    sf_db()->prepare("UPDATE video_partner_costs SET runway=?,remaining_hold=?,state=?,
        estimated=CASE WHEN CAST(? AS SIGNED)>0 $estimate THEN 1 ELSE estimated END $finalize
        WHERE partner_id=? AND render_id=? AND state NOT IN ('ready','failed','expired')")
        ->execute([$spent,1000*max(0,$total-$spent),$state,(int)$uncertain,$id,$job['id']]);
}
