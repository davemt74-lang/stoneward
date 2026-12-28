<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/api/vp3-campaigns.php';
header('Cache-Control: private, no-store');
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||$_GET)sf_json_response(['ok'=>false],405);
$admin=sf_admin_require_auth(true);
if((int)($_SERVER['CONTENT_LENGTH']??0)>4096)sf_json_response(['ok'=>false],413);
session_write_close();
try{
    $body=sf_request_json();
    $action=$body['action']??'';
    if($action==='rehearse'){
        $case=is_string($body['case']??null)?$body['case']:'';
        $test=sf_film_rehearse($case);
        $compared=($body['compare']??false)===true;
        if($compared){
            $remote=sf_film_bridge_call(sf_film_bridge_connection(),'rehearse',compact('case'));
            if(count($remote)!==count($test))throw new RuntimeException('Incomplete response.');
            foreach($test as $k=>$v)if(($remote[$k]??null)!==$v)throw new RuntimeException('Different result.');
        }
        sf_json_response(['ok'=>true,'simulation'=>true,'result'=>$test,'matched'=>$compared,'statement'=>sf_music_earnings_rehearsal()]);
    }
    if(!in_array($action,['list','status','link','pause','reconcile'],true))sf_json_response(['ok'=>false],422);
    $db=sf_db();
    if($action==='reconcile')sf_film_bridge_reconcile();
    if(in_array($action,['status','link','pause'],true)){
        $partner=$body['partner']??null;
        $revision=$body['revision']??null;
        $grant=$body['grant']??null;
        foreach([$partner,$revision,$grant] as $id)if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id))throw new InvalidArgumentException();
        if(!sf_migration_table_exists('video_partners'))throw new InvalidArgumentException();
        $q=$db->prepare('SELECT 1 FROM video_partners WHERE id=? AND revision=? AND active=1');
        $q->execute([$partner,$revision]);
        if($action!=='pause'&&!$q->fetchColumn())throw new InvalidArgumentException();
        $q->closeCursor();
        if($action==='pause'){
            sf_film_bridge_schema();
            $db->prepare("UPDATE video_vp3_funding SET enabled=0,changed_by=?,changed_at=? WHERE partner_id=? AND grant_id=?")
                ->execute([(int)$admin['id'],time(),$partner,$grant]);
        }else{
            $c=sf_film_bridge_connection();
            $funding=sf_film_bridge_call($c+['partner_id'=>$partner,'revision'=>$revision,'grant_id'=>$grant],'status');
            if(($funding['grant']??null)!==$grant)throw new RuntimeException();
            if($action==='status')sf_json_response(['ok'=>true,'funding'=>$funding]);
            if(($body['confirmed']??null)!==true||($funding['active']??false)!==true||$funding['remaining']<$funding['quote'])
                throw new InvalidArgumentException();
            sf_film_bridge_schema();
            $db->beginTransaction();
            try{
                $lock=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
                if(!$lock)$db->prepare('UPDATE video_partners SET active=active WHERE id=?')->execute([$partner]);
                $q=$db->prepare('SELECT 1 FROM video_partners WHERE id=? AND revision=? AND active=1'.$lock);
                $q->execute([$partner,$revision]);
                if(!$q->fetchColumn())throw new InvalidArgumentException();
                $db->prepare('DELETE FROM video_vp3_funding WHERE partner_id=?')->execute([$partner]);
                $db->prepare('INSERT INTO video_vp3_funding(partner_id,revision,grant_id,site_id,installation_id,enabled,changed_by,changed_at)
                    VALUES (?,?,?,?,?,1,?,?)')->execute([$partner,$revision,$grant,$c['site_id'],$c['installation_id'],(int)$admin['id'],time()]);
                $db->commit();
            }finally{if($db->inTransaction())$db->rollBack();}
        }
    }
    $partners=$receipts=[];
    if(sf_migration_table_exists('video_partners')){
        foreach($db->query('SELECT id,revision,payload,active FROM video_partners ORDER BY updated_at DESC')->fetchAll(PDO::FETCH_ASSOC) as $p){
            $cfg=sf_film_bridge_config($p['id']);
            $partners[]=['id'=>$p['id'],'revision'=>$p['revision'],'active'=>(bool)$p['active'],
                'brand'=>json_decode($p['payload'],true)['brand']??'Partner','grant'=>$cfg['grant_id']??'',
                'state'=>!$cfg?'Local':($cfg['revision']!==$p['revision']?'Needs review':($cfg['enabled']?'Linked':'Paused'))];
        }
    }
    if(sf_migration_table_exists('video_vp3_receipts')){
        $receipts=$db->query('SELECT SUBSTR(job_id,1,10) AS ref,state,quote_cents,charged_cents,vendor_credits,tokens,updated_at FROM video_vp3_receipts
            ORDER BY updated_at DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
    }
    sf_json_response(['ok'=>true]+compact('partners','receipts'));
}catch(InvalidArgumentException){
    sf_json_response(['ok'=>false,'message'=>'Refresh this placement. Check the current creative, available funding and approval.'],422);
}catch(Throwable){
    sf_json_response(['ok'=>false,'message'=>'Could not confirm this request. Review the original site, VP3 allocation and receipt history.'],503);
}
