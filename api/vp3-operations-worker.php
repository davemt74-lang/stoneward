<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/vp3-music-core.php';
require_once __DIR__.'/vp3-operations-snapshot.php';

function sf_vp3_ops_write(array $s):void {
    $path=sf_vp3_ops_path();
    $temp=$path.'.tmp.'.bin2hex(random_bytes(12));
    $bytes=sf_vp3_music_json($s);
    $stream=fopen($temp,'xb');
    if(!$stream)throw new RuntimeException('Storage unavailable.');
    try{
        chmod($temp,0600);
        if(fwrite($stream,$bytes)!==strlen($bytes)||!fflush($stream))throw new RuntimeException('Storage unavailable.');
        fclose($stream);
        if(!rename($temp,$path))throw new RuntimeException('Storage unavailable.');
    }finally{
        if(is_resource($stream))fclose($stream);
        if(is_file($temp))@unlink($temp);
    }
}

function sf_vp3_ops_binding(array $state,array $ctx):string {
    $c=sf_vp3_music_active_connection($state);
    if(($c['state']??'')!=='ready'||($c['provider_url']??'')!==SF_VP3_CONNECT_PROVIDER
        ||($c['environment']??'')!=='production'||empty($c['site_revision'])||empty($c['workspace_id']))
        sf_vp3_music_fail('connection_required','Refresh the production VP3 connection before enabling reports.',409);
    sf_vp3_v2_require_origin($c['origin'],$ctx);
    return hash('sha256',sf_vp3_music_json([$state['revision'],$c['installation_id'],$c['site_id'],
        $c['origin'],$c['site_revision'],$c['workspace_id']]));
}

function sf_vp3_ops_queue(array $s):array {
    $pending=[];
    $q=sf_db()->prepare('SELECT dataset,COUNT(*) AS n FROM sw_vp3_ops_v1 WHERE grant_id=? AND delivered=0 GROUP BY dataset');
    $q->execute([$s['grant']]);
    foreach($q as $row)if(in_array($row['dataset'],$s['scopes'],true))$pending[$row['dataset']]=(int)$row['n'];
    return $pending;
}

function sf_vp3_ops_status():array {
    $s=sf_vp3_ops_read();
    $state=sf_vp3_music_read_state();
    $pending=[];$configured=false;
    if(!empty($s['enabled'])){
        try{$pending=sf_vp3_ops_queue($s);}catch(Throwable){$pending=null;}
        try{
            $url=sf_ai_meta_get('site.base_url','');
            $configured=$url!==''&&sf_vp3_music_origin($url)===($state['connection']['origin']??'');
        }catch(Throwable){}
    }
    return ['ok'=>true,'revision'=>$state['revision'],'workspace'=>$state['connection']['workspace_id']??null,
        'pending'=>$pending===null?null:array_sum($pending),'pending_by_scope'=>$pending,'origin_ready'=>$configured,
        'version'=>$s['version']??0,'enabled'=>$s['enabled']??false,'vinyl_threshold'=>$s['vinyl_threshold']??0,
        'access'=>$s['access']??'disabled','scopes'=>$s['scopes']??[]]+array_intersect_key($s??[],array_flip([
        'since','last_attempt','last_worker','last_manual','last_worker_sent','last_sent','first_verified','last_manual_sent','approved_at','incomplete','issue','paused',
        'next','sent','retry_after','requested_scopes','change_result','ops_version','http'
    ]));
}

/** Interleave oldest-first queues. A large audience import cannot starve a
 * pressing problem or sale. Reserve space for the public demand summary. */
function sf_vp3_ops_batch(array $s,int $budget):array {
    $pending=sf_vp3_ops_queue($s);
    $q=sf_db()->prepare('SELECT event_id,occurred,observation FROM sw_vp3_ops_v1
        WHERE grant_id=? AND dataset=? AND delivered=0 ORDER BY occurred,event_id LIMIT 51');
    $queues=[];
    foreach(array_keys(SF_VP3_OPS_TYPES) as $scope){
        if(empty($pending[$scope]))continue;
        $q->execute([$s['grant'],$scope]);
        $queues[$scope]=$q->fetchAll(PDO::FETCH_ASSOC);
        $pending[$scope]=max($pending[$scope],count($queues[$scope]));
    }
    $events=[];$oldest=0;
    for($n=0;$n<=50;$n++){
        foreach($queues as $scope=>$rows){
            if(!isset($rows[$n]))continue;
            $row=$rows[$n];
            $size=strlen($row['observation'])+1;
            if($size>2048)throw new RuntimeException('Queue needs review.');
            if(count($events)>=50||$size>$budget){
                $oldest=$oldest?min($oldest,(int)$row['occurred']):(int)$row['occurred'];
                unset($queues[$scope]);
                continue;
            }
            $e=json_decode($row['observation'],true,8,JSON_THROW_ON_ERROR);
            if(!is_array($e)||$row['event_id']!==($e['id']??null)||($e['at']??null)!==(int)$row['occurred']
                ||!in_array($e['type']??null,SF_VP3_OPS_TYPES[$scope],true)
                ||array_diff(array_keys($e),['id','at','type','ref','amount','currency','label']))
                throw new RuntimeException('Queue needs review.');
            $events[]=$e;
            $budget-=$size;
            $pending[$scope]--;
        }
    }
    return [$events,array_filter($pending),$oldest];
}

function sf_vp3_ops_reset_quality():void {
    try{
        require_once __DIR__.'/vp3-stream-quality.php';
        sf_vp3_stream_quality_reset();
    }catch(Throwable){error_log('Stoneward music measurement cleanup pending.');}
}

function sf_vp3_ops_purge():void {
    sf_vp3_ops_reset_quality();
    // Retired grants can never be resumed.
    // Delete only this optional integration's outbox, never underlying records.
    try{sf_db()->exec('DELETE FROM sw_vp3_ops_v1');}catch(Throwable){error_log('Stoneward operations cleanup pending.');}
}

/** Removed datasets are blocked before any network attempt. Retain receipts
 * and the original grant for scopes that still have both parties' consent. */
function sf_vp3_ops_restrict(array &$s,array $scopes):void {
    unset($s['album_page_cursor'],$s['album_retry'],$s['files']['album_ledger'],$s['files']['album_scanned'],$s['file_totals']['album_ledger'],$s['file_totals']['album_scanned']);
    $dropMusic=in_array('music',$s['scopes'],true)&&!in_array('music',$scopes,true);
    if(array_intersect(['store','vinyl'],$scopes)!==array_intersect(['store','vinyl'],$s['scopes']))
        unset($s['album_page_cursor'],$s['album_retry'],$s['files'],$s['file_totals'],$s['release_cursor'],$s['release_next'],$s['release_set'],$s['releases']);
    if($dropMusic)unset($s['releases'],$s['release_cursor'],$s['release_next'],$s['release_set']);
    $s['scopes']=$scopes;
    $s['incomplete']=array_values(array_intersect($s['incomplete']??[],$scopes));
    if(!in_array('audience',$scopes,true))
        foreach(['signup','trial','verified','canceled','cancel_log','activation','resumed'] as $name)unset($s['cursor'][$name],$s['window'][$name]);
    if(!in_array('store',$scopes,true))unset($s['cursor']['invoice']);
    sf_vp3_ops_write($s);
    if($dropMusic)sf_vp3_ops_reset_quality();
    $q=sf_db()->prepare('DELETE FROM sw_vp3_ops_v1 WHERE grant_id=? AND dataset=? AND delivered=0');
    foreach(array_diff(SF_VP3_OPS_DATASETS,$scopes) as $scope)$q->execute([$s['grant'],$scope]);
}

function sf_vp3_ops_exchange(array &$s,array $state,array $ctx,string $source,?array &$snapshot):bool {
    $c=$state['connection'];
    $metrics=$events=$incomplete=$pendingByScope=$releases=[];$pending=$oldest=0;
    $v2=($s['ops_version']??1)===2;
    $probe=!$v2&&!empty($s['request_unacked']);
    $extension=null;$clock=time();
    $send=$s['enabled']&&$s['access']==='active'&&!$probe&&$s['scopes'];
    if($send){
        $snapshot??=sf_vp3_ops_snapshot($s,$state);
        [$metrics,$incomplete]=$snapshot;
        if($v2&&in_array('vinyl',$s['scopes'],true))$releases=$s['releases']??[];
        $clock=time();
        $budget=27500-strlen(sf_vp3_music_json($releases));
        if($v2&&!empty($s['album_contract'])){
            try{$extension=sf_vp3_album_snapshot_v3($s,$clock,$incomplete);}
            catch(Throwable){$extension=null;}
            if($extension){
                $cost=strlen(sf_vp3_music_json($extension))+30;
                if($cost<=$budget-1500)$budget-=$cost;
                else $extension=null;
            }
        }
        [$events,$pendingByScope,$oldest]=sf_vp3_ops_batch($s,$budget);
        $pending=array_sum($pendingByScope);
    }
    $s['seq']++;
    $s['last_attempt']=time();
    if(sf_vp3_ops_binding(sf_vp3_music_read_state(),$ctx)!==$s['binding'])
        sf_vp3_music_fail('connection_conflict','Refresh the VP3 connection and approve a new grant.',409);
    $request=['action'=>'operations.sync','installation_id'=>$c['installation_id'],'origin'=>$c['origin'],
        'expected_site_revision'=>$c['site_revision'],'expected_workspace_id'=>$c['workspace_id'],
        'instance'=>$s['instance'],'grant'=>$s['grant'],'enabled'=>$s['enabled'],'scopes'=>$s['wire_scopes']??$s['scopes'],
        'seq'=>$s['seq'],'through'=>$clock,'metrics'=>$metrics,'events'=>$events,'pending'=>$pending,
        'oldest'=>$oldest,'incomplete'=>$incomplete];
    if($v2){
        $request+=['ops_version'=>2,'run_source'=>$source,'pending_by_scope'=>$pendingByScope];
        if($send&&in_array('vinyl',$s['scopes'],true))$request['releases']=$releases;
        if($releases&&isset($s['release_set'])&&!empty($s['decision_evidence']))$request['release_set']=$s['release_set'];
        if($s['enabled']&&!empty($s['request_unacked']))
            $request+=['requested_scopes'=>$s['requested_scopes'],'request_seq'=>$s['request_seq']];
    }
    if($extension&&!$pending){
        $request['album_v3']=$extension;
        sf_vp3_album_prepare_v3($s,$request);
    }else unset($s['album_retry']);
    sf_vp3_ops_write($s);
    $result=sf_vp3_album_send_v3($s,$request,static fn($body)=>sf_vp3_music_backend($c,$body,$ctx));
    $site=sf_vp3_music_validate_site($result,$c);
    $accepted=$result['accepted']??null;$access=$result['access']??null;
    if(($result['grant']??null)!==$s['grant']||($result['installation_id']??null)!==$c['installation_id']
        ||($result['site']['workspace_id']??null)!==$c['workspace_id']||$site['revision']!==$c['site_revision']
        ||$site['environment']!=='production'||!is_array($accepted)||!array_is_list($accepted)
        ||!in_array($access,['active','disabled','pending','revoked'],true)
        ||(!$s['enabled']&&!in_array($access,['disabled','revoked'],true))
        ||($accepted&&$access!=='active')||count($accepted)>count($events))
        sf_vp3_music_fail('provider_identity_mismatch','Check the VP3 site and report approval.',409);
    $sentIds=array_column($events,'id');
    foreach($accepted as $id)if(!in_array($id,$sentIds,true))
        sf_vp3_music_fail('receipt_invalid','VP3 sent an invalid receipt.',409);
    // Only advertise new release keys after VP3 confirms protocol support.
    $s['album_contract']=($result['album_contract']??0)===1;
    $s['album_pages']=$s['album_contract']&&($result['album_pages']??false)===true;
    if(!$s['album_pages'])unset($s['album_page_cursor']);
    unset($s['album_retry']);
    $s['album_keys']=($result['album_keys']??false)===true;
    $s['quality_progress']=($result['quality_progress']??false)===true;
    $s['decision_evidence']=($result['decision_evidence']??false)===true;
    if($access==='active')$s['approved_at']??=time();
    $changed=false;
    if(($result['ops_version']??1)===2){
        $s['ops_version']=2;
        if($access==='active'&&!$probe&&$v2){
            $effective=$result['effective_scopes']??null;
            $waiting=$result['pending_scopes']??null;
            $allowed=$s['requested_scopes']??$s['scopes'];
            if(!is_array($effective)||!array_is_list($effective)||!is_array($waiting)||!array_is_list($waiting)
                ||array_filter([...$effective,...$waiting],static fn($scope)=>!in_array($scope,$allowed,true))
                ||count(array_unique($effective))!==count($effective)
                ||($waiting&&(!isset($s['requested_scopes'])||count($waiting)!==count($allowed)
                ||array_diff($allowed,$waiting))))
                sf_vp3_music_fail('receipt_invalid','Check report permissions in VP3.',409);
            // An earlier expansion can be approved between two local edits.
            // Keep the local intersection until the newest request is decided.
            if($waiting)$effective=array_values(array_intersect($s['scopes'],$effective));
            unset($s['request_unacked']);
            if(isset($s['requested_scopes'])&&!$waiting){
                $s['change_result']=array_diff($allowed,$effective)?'declined':'approved';
                unset($s['requested_scopes']);
                $s['version']++;
            }
            if(!$waiting)$s['wire_scopes']=$effective;
            if(array_diff($effective,$s['scopes'])||array_diff($s['scopes'],$effective)){
                $changed=true;
                sf_vp3_ops_restrict($s,$effective);
            }
        }
    }elseif(($probe||$v2)&&$s['enabled']){
        sf_vp3_music_fail('upgrade_required','Update VP3 before changing these site reports.',409);
    }
    $accepted=array_values(array_unique($accepted));
    if($accepted){
        // A compact receipt prevents rescans from re-emitting old transitions.
        $marks=implode(',',array_fill(0,count($accepted),'?'));
        sf_db()->prepare("UPDATE sw_vp3_ops_v1 SET delivered=?,observation='' WHERE grant_id=? AND delivered=0 AND event_id IN ($marks)")
            ->execute([time(),$s['grant'],...$accepted]);
    }
    $s['access']=$access;
    if(in_array($access,['disabled','revoked'],true)){
        $s['enabled']=false;$s['version']++;
        unset($s['album_page_cursor'],$s['album_retry'],$s['files'],$s['file_totals'],$s['release_cursor'],$s['release_next'],$s['release_set'],$s['releases'],$s['requested_scopes'],$s['request_unacked']);
        sf_vp3_ops_write($s);
        sf_vp3_ops_purge();
    }elseif($send&&$access==='active'){
        $s['sent']=($s['sent']??0)+count($accepted);
        $s['incomplete']=array_values(array_intersect($incomplete,$s['scopes']));
        if(count($accepted)!==count($events))
            sf_vp3_music_fail('receipt_partial','Some events still need receipts.',503,true);
        $s['last_sent']=time();
        if(!$changed&&$s['album_pages']&&isset($request['album_v3']['sales_page'])&&!empty($request['album_v3']['sales'])){
            $sent=$request['album_v3']['sales'];
            $s['album_page_cursor']=end($sent)['source'];
        }
        if(!in_array('vinyl',$incomplete,true))$s['release_cursor']=$s['release_next']??'';
        if($source==='worker')$s['last_worker_sent']=$s['last_sent'];
        if($source==='manual')$s['last_manual_sent']=$s['last_sent'];
        if(!$pending&&!$incomplete&&!$changed)$s['first_verified']??=$s['last_sent'];
    }
    // A manual refresh must never consume a scheduled worker's slot.
    // Preserve a pending earlier wake. Transport backoff is shared below.
    $due=time()+(($pending||$changed||$incomplete)?60:300);
    $s['next']=$source==='worker'?$due:min($due,(int)($s['next']??0));
    $s['failures']=0;
    unset($s['issue'],$s['paused'],$s['retry_after'],$s['failed_expiry'],$s['http']);
    sf_vp3_ops_write($s);
    if($changed||$probe)$snapshot=null;
    return $access==='active'&&($pending>0||$changed||$probe||!$send&&$s['scopes']);
}

/** CLI and the authenticated admin both use a separate nonblocking worker
 * lock. No checkout, connection writer or session lock spans the HTTP call. */
function sf_vp3_ops_run(array $input=[],array $ctx=[]):array {
    $action=$input['action']??'worker';
    if($action==='worker'&&!is_file(sf_vp3_ops_path()))return ['outcome'=>'idle'];
    $path=sf_vp3_ops_path().'.lock';
    if(!is_dir(dirname($path))||is_link(dirname($path))||is_link($path))
        sf_vp3_music_fail('storage_unavailable','Check the VP3 connection storage.',503);
    $lock=fopen($path,'c');
    if(!$lock||!flock($lock,$action==='detach'?LOCK_EX:LOCK_EX|LOCK_NB)){
        if($lock)fclose($lock);
        if($action==='worker')return ['outcome'=>'busy'];
        sf_vp3_music_fail('busy','A site sync is in progress. Refresh in a moment.',409);
    }
    try{
        $s=sf_vp3_ops_read();
        if($action==='detach'){
            $current=sf_vp3_music_read_state();
            if(!$current['connection']&&$current['revision']===$input['expected_revision']&&$s){
                $s['enabled']=false;$s['access']='disabled';$s['version']++;
                unset($s['album_page_cursor'],$s['album_retry'],$s['files'],$s['file_totals'],$s['release_cursor'],$s['release_next'],$s['release_set'],$s['releases'],$s['requested_scopes'],$s['request_unacked']);
                sf_vp3_ops_write($s);
                sf_vp3_ops_purge();
            }
            return ['outcome'=>'idle'];
        }
        if($action==='worker'){
            if(!$s||(!$s['enabled']&&$s['access']!=='disabling'))return ['outcome'=>'idle'];
            if(!empty($s['paused'])){
                // Only an observable repair can resume a paused worker. Never
                // hammer an origin challenge or a rejected credential.
                $current=sf_vp3_music_read_state();
                try{$binding=sf_vp3_ops_binding($current,$ctx);}catch(Throwable){return ['outcome'=>'paused'];}
                if($binding!==$s['binding']||($s['issue']!=='origin_changed'&&
                    !($s['issue']==='connection_unavailable'&&isset($s['failed_expiry'])&&
                      ($current['connection']['expires_ms']??0)>$s['failed_expiry'])))return ['outcome'=>'paused'];
            }elseif(($s['next']??0)>time())return ['outcome'=>'idle'];
            $s['last_worker']=time();
        }else{
            sf_vp3_music_fields($input,['action','expected_revision','expected_version','scopes','confirmed','vinyl_threshold']);
            if(($input['expected_version']??null)!==($s['version']??0))
                sf_vp3_music_fail('version_conflict','The report settings changed. Refresh first.',409);
            if($action==='disable'&&$s){
                // Stop capture immediately, even when disconnected or VP3 is unavailable.
                $s['enabled']=false;$s['access']='disabling';$s['version']++;
                unset($s['album_page_cursor'],$s['album_retry'],$s['files'],$s['file_totals'],$s['release_cursor'],$s['release_next'],$s['release_set'],$s['releases'],$s['requested_scopes'],$s['request_unacked']);
                sf_vp3_ops_write($s);
                sf_vp3_ops_purge();
            }elseif($action==='configure'){
                $state=sf_vp3_music_read_state();
                sf_vp3_music_expect_revision($state,sf_vp3_music_int($input['expected_revision']??null));
                $binding=sf_vp3_ops_binding($state,$ctx);
                $scopes=$input['scopes']??null;
                if(($input['confirmed']??false)!==true||!is_array($scopes)||!array_is_list($scopes)||!$scopes
                    ||array_filter($scopes,static fn($k)=>!in_array($k,SF_VP3_OPS_DATASETS,true))
                    ||count(array_unique($scopes))!==count($scopes))
                    sf_vp3_music_fail('approval_required','Choose the site details you want to share.',422);
                $threshold=$input['vinyl_threshold']??($s['vinyl_threshold']??0);
                if(!is_int($threshold)||$threshold<0||$threshold>1000000)
                    sf_vp3_music_fail('invalid_request','Choose a vinyl threshold from 0 to 1,000,000.',422);
                sf_vp3_ops_install();
                if(!empty($s['enabled'])&&$s['binding']===$binding&&$s['access']==='active'){
                    $s['version']++;
                    $s['vinyl_threshold']=$threshold;
                    if(array_diff($scopes,$s['scopes'])||array_diff($s['scopes'],$scopes)||isset($s['requested_scopes'])){
                        $s['wire_scopes']??=$s['scopes'];
                        $s['requested_scopes']=$scopes;
                        $s['request_seq']=($s['request_seq']??0)+1;
                        $s['request_unacked']=true;
                        unset($s['change_result']);
                        foreach(array_diff($scopes,$s['scopes']) as $scope)$s['scope_since'][$scope]=time();
                        sf_vp3_ops_restrict($s,array_values(array_intersect($s['scopes'],$scopes)));
                    }
                    sf_vp3_ops_write($s);
                }else{
                    if(!empty($s['enabled'])&&$s['binding']===$binding)
                        sf_vp3_music_fail('approval_pending','Wait for the first approval or stop sharing before starting again.',409);
                    $s=['enabled'=>true,'scopes'=>$scopes,'binding'=>$binding,'version'=>($s['version']??0)+1,
                        'instance'=>$s['instance']??bin2hex(random_bytes(16)),'grant'=>bin2hex(random_bytes(16)),
                        'key'=>bin2hex(random_bytes(32)),'seq'=>0,'since'=>time(),'access'=>'pending','vinyl_threshold'=>$threshold];
                    sf_vp3_ops_write($s);
                    sf_db()->prepare('DELETE FROM sw_vp3_ops_v1 WHERE grant_id<>?')->execute([$s['grant']]);
                    if(is_file(sf_vp3_ops_path().'.gap'))@unlink(sf_vp3_ops_path().'.gap');
                }
            }elseif($action!=='sync'||!$s||(!$s['enabled']&&$s['access']!=='disabling'))
                sf_vp3_music_fail('approval_required','Enable site reports first.',409);
        }
        try{
            $state=sf_vp3_music_read_state();
            if($s['binding']!==sf_vp3_ops_binding($state,$ctx))
                sf_vp3_music_fail('connection_conflict','The site changed. Reapprove report permissions.',409);
            if(($s['retry_after']??0)>time())return ['outcome'=>'waiting'];
            $source=$action==='worker'?'worker':'manual';
            if($source==='manual')$s['last_manual']=time();
            $snapshot=null;$deadline=microtime(true)+6;
            $refreshed=false;
            for($i=0;$i<4;$i++){
                try{
                    if(!sf_vp3_ops_exchange($s,$state,$ctx,$source,$snapshot)||microtime(true)>$deadline)break;
                }catch(SfVp3MusicException $e){
                    // Only a recognized sequence collision merits one fresh
                    // snapshot. Never retry a different event or identity.
                    if($e->publicCode!=='stale_operations'||$i===3||$refreshed||microtime(true)>$deadline)throw $e;
                    unset($s['album_retry']);
                    $refreshed=true;
                    $snapshot=null;
                }
            }
            return ['outcome'=>$s['access']];
        }catch(Throwable $error){
            $s['failures']=min(8,($s['failures']??0)+1);
            $e=$error instanceof SfVp3MusicException?$error:null;
            $s['issue']=$e?->publicCode??'storage_unavailable';
            $s['paused']=$e&&!$e->retryable;
            $s['http']=array_intersect_key($e?->provider??[],array_flip(['status','utc','ray_id','challenge']));
            if($s['issue']==='connection_unavailable')$s['failed_expiry']=$state['connection']['expires_ms']??0;
            $s['retry_after']=time()+(int)($e?->provider['retry_after']??0);
            $s['next']=max($s['retry_after'],time()+min(21600,60*(2**($s['failures']-1))));
            sf_vp3_ops_write($s);
            return ['outcome'=>$s['paused']?'paused':'retry'];
        }
    }finally{flock($lock,LOCK_UN);fclose($lock);}
}
