<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/vp3-operations.php';
require_once __DIR__.'/migrations.php';

/** Cursor scans advance only with persisted observations, and overlap retries
 * safely through the event identity. No scan is run on a listener request. */
function sf_vp3_ops_sql_scan(array &$s,string $name,string $sql,callable $project):bool {
    $id=$s['cursor'][$name]??0;
    $q=sf_db()->prepare($sql.' LIMIT 201');
    $q->execute([$id,gmdate('c',$s['since'])]);
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);
    foreach(array_slice($rows,0,200) as $row){
        $project($row);
        $s['cursor'][$name]=(int)$row['id'];
    }
    return count($rows)<=200;
}

function sf_vp3_ops_audience(array &$s,array &$metrics):bool {
    $db=sf_db();
    $metrics['accounts']=(int)$db->query("SELECT COUNT(*) FROM users WHERE role='user'")->fetchColumn();
    $metrics['verified_accounts']=(int)$db->query("SELECT COUNT(*) FROM users WHERE role='user' AND email_verified_at IS NOT NULL")->fetchColumn();
    $metrics['active_subscribers']=(int)$db->query("SELECT COUNT(*) FROM user_subscriptions s JOIN users u ON u.id=s.user_id
        WHERE u.role='user' AND s.status='active' AND s.provider='stripe' AND s.last_payment_at IS NOT NULL")->fetchColumn();
    $done=sf_vp3_ops_sql_scan($s,'signup',"SELECT id,user_id,created_at,metadata_json FROM user_activity
        WHERE id>? AND created_at>=? AND event_type='account_created' ORDER BY id",static function($r)use($s){
        if((json_decode($r['metadata_json'],true)['entry']??null)==='self')
            sf_vp3_ops_record($s,'signup','account:'.$r['user_id'],(int)strtotime($r['created_at']));
    });
    // Unlike inserts, verification and cancellation can touch older rows.
    // Cycle over changed rows on bounded passes, retaining event receipts.
    foreach([
        'verified'=>["SELECT id,id AS user_id,email_verified_at AS at_time FROM users
            WHERE id>? AND email_verified_at>=? AND role='user' ORDER BY id",false],
        'trial'=>["SELECT user_id AS id,user_id,first_trial_started_at AS at_time FROM user_trial_history
            WHERE user_id>? AND first_trial_started_at>=? ORDER BY user_id",false],
        'canceled'=>["SELECT id,user_id,canceled_at AS at_time FROM user_subscriptions
            WHERE id>? AND canceled_at>=? AND status='canceled' ORDER BY id",true]
    ] as $type=>[$sql,$many]){
        $complete=sf_vp3_ops_sql_scan($s,$type,$sql,static function($r)use($s,$type,$many){
            $t=(int)strtotime($r['at_time']);
            sf_vp3_ops_record($s,$type,'account:'.$r['user_id'].($many?':'.$t:''),$t);
        });
        if($complete)$s['cursor'][$type]=0;
        else $done=false;
    }
    return $done;
}

function sf_vp3_ops_store(array &$s,array &$metrics):bool {
    $db=sf_db();
    $metrics['store_live']=(int)((sf_store_config()['mode']??'')==='production');
    if(sf_migration_table_exists('support_cases'))
        $metrics['support_open']=(int)$db->query("SELECT COUNT(*) FROM support_cases WHERE status NOT IN ('closed','resolved')")->fetchColumn();
    if(sf_migration_table_exists('store_variants'))
        $metrics['low_stock']=(int)$db->query("SELECT COUNT(*) FROM store_variants WHERE status='active' AND inventory_mode='finite'
            AND inventory_qty<=low_stock_threshold")->fetchColumn();
    return sf_vp3_ops_sql_scan($s,'invoice',"SELECT a.id,a.details_json,a.reference_id,i.amount_paid_cents,i.currency,i.paid_at
        FROM billing_audit_log a JOIN billing_invoices i ON i.provider_invoice_id=a.reference_id AND i.user_id=a.user_id
        WHERE a.id>? AND a.created_at>=? AND a.action='invoice_paid' AND a.provider='stripe' AND i.status='paid' ORDER BY a.id",
        static function($r)use($s){
            $detail=json_decode($r['details_json'],true);
            if(($detail['livemode']??null)===true&&($detail['new_invoice']??null)===true&&(int)$r['amount_paid_cents']>0)
                sf_vp3_ops_record($s,'invoice','invoice:'.$r['reference_id'],(int)strtotime($r['paid_at']),
                    (int)$r['amount_paid_cents'],strtoupper($r['currency']));
        });
}

function sf_vp3_ops_read_rows(string $file):array {
    if(!is_file($file))return [];
    if(is_link($file)||filesize($file)>8388608)throw new RuntimeException('Archive needs review.');
    $rows=json_decode((string)file_get_contents($file),true,32,JSON_THROW_ON_ERROR);
    if(!is_array($rows))throw new RuntimeException('Missing source.');
    return $rows;
}

function sf_vp3_ops_vinyl_snapshot(array &$s,array &$metrics):array {
    $dir=SF_ROOT.'/storage/fulfillment/';
    $requests=sf_vp3_ops_read_rows($dir.'vinyl-requests.json');
    $open=0;
    foreach($requests as $id=>$item){
        if(in_array($item['status']??'',['requested','accepted'],true))$open++;
        foreach($item['events']??[] as $e)
            sf_vp3_ops_vinyl_record($s,'request',(string)$id,$e['status'],(string)$e['revision'],$e['at'],null,$item['release_id']??null);
    }
    $metrics['requests_open']=$open;
    return sf_vp3_ops_read_rows($dir.'vinyl-production.json');
}

/** A second, bounded pass recovers successful file writes interrupted before
 * capture. Replaying this scan cannot grant access to any order detail. */
function sf_vp3_ops_reconcile_files(array &$s,array &$metrics,array $records):bool {
    $store=in_array('store',$s['scopes'],true);
    $vinyl=in_array('vinyl',$s['scopes'],true);
    $dir=SF_ROOT.'/storage/orders';
    if(!file_exists($dir)){
        if(!is_readable(dirname($dir)))return false;
        if($store)$metrics['open_orders']=0;
        if($vinyl)$metrics['production_open']=0;
        return true;
    }
    if(is_link($dir)||!is_dir($dir)||!is_readable($dir))return false;
    $archive=new DirectoryIterator($dir);
    $cursor=$s['files']??['offset'=>0,'open'=>0,'pressing'=>0];
    $archive->seek($cursor['offset']);
    $stop=microtime(true)+1.5;
    for($i=0;$archive->valid()&&$i<300&&microtime(true)<$stop;$archive->next(),$i++){
        $cursor['offset']++;
        $name=$archive->getFilename();
        if(!preg_match('/^SF-[A-Z0-9-]+\.json$/D',$name))continue;
        $order=sf_vp3_ops_read_rows($dir.'/'.$name);
        if(($order['id']??'').'.json'!==$name)throw new RuntimeException('Invalid order.');
        if(!sf_vp3_ops_order($s,$order))continue;
        $id=$order['id'];
        $open=$order['payment']['status']!=='refunded'&&!empty($order['quote']['physical'])&&
            !in_array($order['fulfillment']['status']??'',['shipped','delivered','canceled','returned'],true);
        if($store&&$open)$cursor['open']++;
        if(!$vinyl)continue;
        $record=$records[$id]??[];
        foreach($order['quote']['items']??[] as $n=>$item){
            if(!in_array($item['type']??'',['custom_media','album_vinyl'],true)||($item['format']??'vinyl')!=='vinyl')continue;
            $line=$record['lines'][$n]??((int)($record['item_index']??-1)===$n?$record:[]);
            if($open&&($line['status']??'')!=='production_complete')$cursor['pressing']++;
            foreach($line['events']??[] as $e){
                if(isset($e['item_index'])&&(int)$e['item_index']!==$n)continue;
                sf_vp3_ops_vinyl_record($s,'production',$id,$e['to'],(string)($e['revision']??0),$e['at'],$n,$item['release_id']??null);
            }
        }
    }
    if($archive->valid()){
        $s['files']=$cursor;
        return false;
    }
    unset($s['files']);
    if($store)$metrics['open_orders']=$cursor['open'];
    if($vinyl)$metrics['production_open']=$cursor['pressing'];
    return true;
}

function sf_vp3_ops_snapshot(array &$s,array $state):array {
    $metrics=[];$incomplete=[];$records=[];
    foreach($s['scopes'] as $scope){
        try{
            if($scope==='health'){
                $metrics['worker_at']=time();
                $metrics['credential_expires']=intdiv((int)($state['connection']['expires_ms']??0),1000);
                $metrics['storage_ok']=(int)(is_writable(SF_ROOT.'/storage')&&is_writable(dirname(sf_vp3_ops_path())));
                $space=@disk_free_space(SF_ROOT.'/storage');
                if($space!==false)$metrics['free_mb']=(int)floor($space/1048576);
                $build=@file_get_contents(SF_ROOT.'/DEPLOY-MANIFEST.txt',false,null,0,2048);
                if(preg_match('/Source commit: ([a-f0-9]{12})/',(string)$build,$match))
                    $metrics['build']=(int)hexdec($match[1]);
                $metrics['db_ok']=(int)sf_db()->query('SELECT 1')->fetchColumn();
                $schema=sf_migration_status();
                $metrics['pending_migrations']=$schema['pending']+$schema['drift'];
                if(sf_migration_table_exists('site_event_log')){
                    $q=sf_db()->prepare("SELECT COUNT(*) FROM site_event_log WHERE severity='error' AND created_at>=?");
                    $q->execute([gmdate('c',time()-86400)]);
                    $metrics['site_errors_24h']=(int)$q->fetchColumn();
                }
            }elseif($scope==='music'){
                require_once __DIR__.'/vp3-hosting.php';
                $counts=sf_vp3_hosting_counts($state);
                $metrics+=['published'=>count(array_filter(sf_catalog(),'sf_track_is_public')),
                    'selected'=>count($state['connection']['recording_ids']??[]),'linked'=>count(sf_vp3_music_local_links($state,true)),
                    'hosted'=>$counts['current'],'hosting_pending'=>$counts['pending'],
                    'hosting_review'=>$counts['needs_verification'],'unavailable'=>$counts['unavailable']];
            }elseif($scope==='audience'){
                if(!sf_vp3_ops_audience($s,$metrics))$incomplete[]=$scope;
            }elseif($scope==='store'){
                if(!sf_vp3_ops_store($s,$metrics))$incomplete[]=$scope;
            }elseif($scope==='vinyl')$records=sf_vp3_ops_vinyl_snapshot($s,$metrics);
        }catch(Throwable){$incomplete[]=$scope;}
    }
    $sales=array_intersect(['store','vinyl'],$s['scopes']);
    if($sales){
        try{$done=sf_vp3_ops_reconcile_files($s,$metrics,$records);}catch(Throwable){$done=false;}
        if(!$done)$incomplete=array_merge($incomplete,$sales);
    }
    $gap=sf_vp3_ops_path().'.gap';
    if(is_file($gap)){
        $captured=array_intersect(['store','audience','vinyl'],$s['scopes']);
        if(!array_intersect($incomplete,$captured)&&filemtime($gap)<($s['last_attempt']??0))@unlink($gap);
        else $incomplete=array_merge($incomplete,$captured);
    }
    return [$metrics,array_values(array_unique($incomplete))];
}
