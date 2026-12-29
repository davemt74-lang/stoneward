<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/vp3-operations.php';
require_once __DIR__.'/vp3-album-evidence-v3.php';
require_once __DIR__.'/migrations.php';
require_once __DIR__.'/vinyl-lines.php';

/** Cursor scans advance only with persisted observations, and overlap retries
 * safely through the event identity. No scan is run on a listener request. */
function sf_vp3_ops_sql_scan(array &$s,string $name,string $sql,callable $project):bool {
    $id=$s['cursor'][$name]??0;
    $q=sf_db()->prepare($sql.' LIMIT 201');
    $scope=$name==='invoice'?'store':'audience';
    $since=max($s['scope_since'][$scope]??$s['since'],$s['window'][$name]['from']??0);
    $q->execute([$id,gmdate('c',$since)]);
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
    // An account may already have rejoined before the next cron run.
    // Keep the original cancellation identity so replay and the mutable
    // subscription scan collapse to one confirmed transition.
    $log=sf_vp3_ops_sql_scan($s,'cancel_log',"SELECT id,user_id,details_json FROM billing_audit_log
        WHERE id>? AND created_at>=? AND provider='stripe' AND user_id IS NOT NULL
        AND action IN ('customer.subscription.deleted','customer.subscription.updated') ORDER BY id",
        static function($r)use($s){
            $detail=json_decode($r['details_json'],true);
            if(($detail['status']??'')!=='canceled'||($detail['livemode']??false)!==true)return;
            $t=(int)strtotime((string)($detail['canceled_at']??''));
            if($t>0)sf_vp3_ops_record($s,'canceled','account:'.$r['user_id'].':'.$t,$t);
        });
    $done=$done&&$log;
    if(($s['ops_version']??1)===2){
        // Only a verified positive recurring invoice can count as a paid
        // activation. Zero-value trials, renewals and replayed webhook names
        // must never masquerade as a new subscriber.
        $activated=sf_vp3_ops_sql_scan($s,'activation',"SELECT a.id,a.details_json,i.provider_subscription_id,i.paid_at
            FROM billing_audit_log a JOIN billing_invoices i ON i.provider_invoice_id=a.reference_id AND i.user_id=a.user_id
            WHERE a.id>? AND a.created_at>=? AND a.action='invoice_paid' AND a.provider='stripe'
            AND i.provider_subscription_id<>'' AND i.status='paid' AND i.amount_paid_cents>0 AND NOT EXISTS
                (SELECT 1 FROM billing_invoices p WHERE p.user_id=i.user_id AND p.provider_subscription_id=i.provider_subscription_id
                AND (p.paid_at<i.paid_at OR (p.paid_at=i.paid_at AND p.id<i.id)) AND p.status='paid' AND p.amount_paid_cents>0) ORDER BY a.id",
            static function($r)use($s){
                $d=json_decode($r['details_json'],true);
                if(($d['livemode']??null)===true&&($d['new_invoice']??null)===true&&($d['period_eligible']??null)===true)
                    sf_vp3_ops_record($s,'paid_activation','subscription:'.$r['provider_subscription_id'],(int)strtotime($r['paid_at']));
            });
        $resumed=sf_vp3_ops_sql_scan($s,'resumed',"SELECT id,created_at FROM billing_audit_log
            WHERE id>? AND created_at>=? AND action='resume' AND provider IN ('stripe','local') AND user_id IS NOT NULL ORDER BY id",
            static function($r)use($s){
                sf_vp3_ops_record($s,'resumed','resume:'.$r['id'],(int)strtotime($r['created_at']));
            });
        $done=$done&&$activated&&$resumed;
    }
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
        // Fence a complete pass, then overlap one minute to cover writes
        // racing it. Old verified/trial rows should never consume every pass.
        if(!$many)$s['window'][$type]['started']??=time();
        $complete=sf_vp3_ops_sql_scan($s,$type,$sql,static function($r)use($s,$type,$many){
            $t=(int)strtotime($r['at_time']);
            sf_vp3_ops_record($s,$type,'account:'.$r['user_id'].($many?':'.$t:''),$t);
        });
        if($complete){
            $s['cursor'][$type]=0;
            if(!$many)$s['window'][$type]=['from'=>$s['window'][$type]['started']-60];
        }else $done=false;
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
    $s['demand']=[];
    foreach($requests as $id=>$item){
        if(in_array($item['status']??'',['requested','accepted'],true)){
            $open++;
            $ref=sf_vp3_ops_release_ref($s,$item);
            if($ref!==null)$s['demand'][$ref]=($s['demand'][$ref]??0)+1;
        }
        foreach($item['events']??[] as $e)
            sf_vp3_ops_vinyl_record($s,'request',(string)$id,$e['status'],(string)$e['revision'],$e['at'],null,$item['release_id']??null);
    }
    $metrics['requests_open']=$open;
    return sf_vp3_ops_read_rows($dir.'vinyl-production.json');
}

function sf_vp3_ops_release_ref(array $s,array $item):?string {
    $id=$item['release_id']??null;
    return is_string($id)&&$id!==''?hash_hmac('sha256','release:'.$id,$s['key']):null;
}

/** Count per release, never by title or order. Keep private titles out of
 * the wire even when a release was publicly visible at purchase time. */
function sf_vp3_ops_releases(array &$s,array &$metrics):void {
    $rows=$s['file_totals']['groups']??[];
    $extended=!empty($s['decision_evidence']);
    unset($s['release_set'],$s['release_next']);
    foreach($s['demand']??[] as $ref=>$open)$rows[$ref]['open']=$open;
    $labels=[];$sources=[];
    $map=!empty($s['album_keys'])&&in_array('music',$s['scopes'],true);
    if($map)require_once __DIR__.'/vp3-catalog-mapping.php';
    foreach(sf_release_rows() as $release){
        $label=sf_vp3_ops_public_label($release);
        if($label===null||!is_string($release['id']??null)||$release['id']==='')continue;
        $key=hash_hmac('sha256','release:'.$release['id'],$s['key']);
        $labels[$key]=$label;
        // Never match a title or advertise private releases. Use the same
        // stable public ID as the approved album export, without disclosing it.
        if($map)$sources[$key]=sf_vp3_mapping_album_key(['releaseId'=>$release['id'],'release'=>$label]);
    }
    foreach($rows as $ref=>&$row){
        if(!$extended)unset($row['block_set']);
        $row+=['ref'=>$ref,'open'=>0,'paid'=>0,'blocked'=>0];
        if(isset($labels[$ref]))$row['label']=$labels[$ref];
        if(!empty($sources[$ref]))$row['album_source']=$sources[$ref];
    }
    unset($row);
    usort($rows,static fn($a,$b)=>[$b['blocked'],$b['open'],$b['paid'],$a['ref']]<=>[$a['blocked'],$a['open'],$a['paid'],$b['ref']]);
    $metrics['vinyl_threshold']=$s['vinyl_threshold']??0;
    $metrics['releases_omitted']=max(0,count($rows)-32);
    $s['releases']=array_slice($rows,0,32);
    if(!$extended||count($rows)<=32)return;
    // Keep the highest-priority sixteen, then advance independently by
    // source key. Changes to an unrelated count can't restart the rotation.
    $pinned=array_slice($rows,0,16);
    $rest=array_slice($rows,16);
    usort($rest,static fn($a,$b)=>strcmp($a['ref'],$b['ref']));
    $cursor=$s['release_cursor']??'';
    $page=[];
    foreach($rest as $row)if(strcmp($row['ref'],$cursor)>0&&count($page)<16)$page[]=$row;
    if(!$page)$page=array_slice($rest,0,16);
    $s['release_next']=end($page)['ref']===end($rest)['ref']?'':end($page)['ref'];
    if(count($page)<16)$page=array_merge($page,array_slice($rest,0,16-count($page)));
    $s['releases']=array_merge($pinned,$page);
    // Only pages from this exact, grant-specific inventory may be joined.
    foreach($rows as &$entry)ksort($entry);
    unset($entry);
    $s['release_set']=hash('sha256',sf_vp3_music_json($rows));
}

/** A second, bounded pass recovers successful file writes interrupted before
 * capture. Replaying this scan cannot grant access to any order detail. */
function sf_vp3_ops_reconcile_files(array &$s,array &$metrics,array $records):bool {
    $store=in_array('store',$s['scopes'],true);
    $vinyl=in_array('vinyl',$s['scopes'],true);
    $automatic=false;$catalog=null;
    if($vinyl){
        require_once __DIR__.'/vinyl-checkout.php';
        $automatic=sf_vinyl_automatic(sf_store_config());
    }
    $dir=SF_ROOT.'/storage/orders';
    if(!file_exists($dir)){
        if(!is_readable(dirname($dir)))return false;
        unset($s['files']);
        $s['file_totals']=['open'=>0,'pressing'=>0,'items'=>0,'vinyl'=>0,'blocked'=>0,'groups'=>[]];
        return true;
    }
    if(is_link($dir)||!is_dir($dir)||!is_readable($dir))return false;
    $archive=new DirectoryIterator($dir);
    $cursor=isset($s['files']['groups'],$s['files']['block_keys'])?$s['files']:
        ['offset'=>0,'open'=>0,'pressing'=>0,'items'=>0,'vinyl'=>0,'blocked'=>0,'groups'=>[],'block_keys'=>[]];
    $canMeasure=!empty($s['album_contract'])&&$store&&$vinyl&&in_array('music',$s['scopes'],true);
    if(!$cursor['offset'])$cursor['album_scanned']=$canMeasure;
    if(!$canMeasure)unset($cursor['album_scanned'],$cursor['album_ledger']);
    $archive->seek($cursor['offset']);
    $stop=microtime(true)+1.5;
    for($i=0;$archive->valid()&&$i<300&&microtime(true)<$stop;$archive->next(),$i++){
        $cursor['offset']++;
        $name=$archive->getFilename();
        if(!preg_match('/^SF-[A-Z0-9-]+\.json$/D',$name))continue;
        try{
            $order=sf_vp3_ops_read_rows($dir.'/'.$name);
            if(($order['id']??'').'.json'!==$name)throw new RuntimeException('Invalid order.');
        }catch(Throwable){
            // One unreadable order cannot starve newer receipts. Discard the
            // unfinished totals at the end and retry on the next full pass.
            $cursor['gap']=true;
            continue;
        }
        if(!sf_vp3_ops_order($s,$order))continue;
        $id=$order['id'];
        $items=$order['quote']['items']??[];
        $pressings=sf_vinyl_lines($items);
        $open=$order['payment']['status']!=='refunded'&&$order['status']!=='refunded'
            &&(!empty($order['quote']['physical'])||$pressings)
            &&!in_array($order['fulfillment']['status']??'',['shipped','delivered','canceled','cancelled','returned'],true);
        if($store){
            if($open)$cursor['open']++;
            foreach($items as $item)$cursor['items']+=max(1,(int)($item['quantity']??1));
        }
        if(!$vinyl||!$pressings)continue;
        // Use the same whole-design legacy fallback as Production. This is
        // read-only and never opens media, proof files or third-party jobs.
        $lines=sf_vinyl_production_rows($records[$id]??[],$pressings,$id);
        $paymentHold=sf_vinyl_payment_override($order)!=='';
        foreach($pressings as $n=>$item){
            $line=$lines[$n];
            $units=max(1,(int)($item['quantity']??1));
            $cursor['vinyl']+=$units;
            $outstanding=$open&&$line['status']!=='production_complete';
            $blocked=$outstanding&&($paymentHold||!empty($line['blocker'])||$line['status']==='paid_production_blocked');
            if($automatic&&$outstanding&&!$blocked){
                $catalog??=sf_track_map();
                $blocked=empty($order['user_id'])||!sf_kunaki_live_purchase_confirmed($order,true)
                    ||!sf_vinyl_production_references_match($item,$catalog);
            }
            if($outstanding)$cursor['pressing']++;
            if($blocked)$cursor['blocked']++;
            $ref=$item['type']==='album_vinyl'?sf_vp3_ops_release_ref($s,$item):null;
            if($ref!==null){
                $cursor['groups'][$ref]??=['paid'=>0,'blocked'=>0];
                $cursor['groups'][$ref]['paid']+=$units;
                if(!empty($cursor['album_scanned']))sf_vp3_album_line_v3($cursor,$s,$order,$ref,(int)$n,$units);
                if($blocked){
                    $cursor['groups'][$ref]['blocked']++;
                    // Scope the opaque line to this grant. Only the digest of
                    // the entire outstanding set is ever shared with VP3.
                    $identity=[$s['grant'],$ref,$id,$n,$line['status'],$paymentHold,$line['blocker']??''];
                    $cursor['block_keys'][$ref][]=hash_hmac('sha256',sf_vp3_music_json($identity),$s['key']);
                }
            }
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
    if(!empty($cursor['gap']))return false;
    foreach($cursor['block_keys'] as $ref=>$keys){
        sort($keys,SORT_STRING);
        $cursor['groups'][$ref]['block_set']=hash('sha256',implode('',$keys));
    }
    unset($cursor['block_keys']);
    $s['file_totals']=$cursor;
    return true;
}

function sf_vp3_ops_snapshot(array &$s,array $state):array {
    $metrics=[];$incomplete=[];$records=[];
    $v2=($s['ops_version']??1)===2;
    unset($s['releases'],$s['demand'],$s['release_set'],$s['release_next']);
    foreach($s['scopes'] as $scope){
        try{
            if($scope==='health'){
                $metrics['worker_at']=$s['last_worker']??0;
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
                if($v2){
                    require_once __DIR__.'/vp3-stream-quality.php';
                    $metrics+=sf_vp3_stream_quality_snapshot($s['grant'],!empty($s['quality_progress']),!empty($s['decision_evidence']));
                }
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
        if(!$done){
            if(!empty($s['decision_evidence'])&&$v2&&!is_file(sf_vp3_ops_path().'.gap')){
                if(isset($metrics['requests_open'])&&!in_array('vinyl',$incomplete,true))$metrics['requests_verified']=1;
                if(isset($metrics['store_live'])&&!in_array('store',$incomplete,true))$metrics['archive_pending']=1;
            }
            $incomplete=array_merge($incomplete,$sales);
        }
        // While a bounded rescan is incomplete show the last completed
        // counts with coverage warnings. Never publish a partial subtotal.
        $totals=$s['file_totals']??null;
        if($totals&&in_array('store',$sales,true)){
            $metrics['open_orders']=$totals['open'];
            if($v2)$metrics['item_units']=$totals['items'];
        }
        if(in_array('vinyl',$sales,true)){
            if($totals){
                $metrics['production_open']=$totals['pressing'];
                if($v2)$metrics+=['vinyl_units'=>$totals['vinyl'],'paid_blocked'=>$totals['blocked']];
            }
            if($v2&&isset($metrics['requests_open'])){
                try{sf_vp3_ops_releases($s,$metrics);}catch(Throwable){
                    unset($metrics['requests_verified'],$s['release_set'],$s['release_next'],$s['releases']);
                    $incomplete[]='vinyl';
                }
            }
        }
        unset($s['demand']);
    }
    $gap=sf_vp3_ops_path().'.gap';
    if(is_file($gap)){
        unset($metrics['requests_verified'],$metrics['archive_pending']);
        $captured=array_intersect(['store','audience','vinyl'],$s['scopes']);
        if(!array_intersect($incomplete,$captured)&&filemtime($gap)<($s['last_attempt']??0))@unlink($gap);
        else $incomplete=array_merge($incomplete,$captured);
    }
    return [$metrics,array_values(array_unique($incomplete))];
}
