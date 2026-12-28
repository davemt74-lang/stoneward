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

function sf_vp3_ops_pending(string $grant):int {
    $q=sf_db()->prepare('SELECT COUNT(*) FROM sw_vp3_ops_v1 WHERE grant_id=? AND delivered=0');
    $q->execute([$grant]);
    return (int)$q->fetchColumn();
}

function sf_vp3_ops_status():array {
    $s=sf_vp3_ops_read();
    $state=sf_vp3_music_read_state();
    $pending=0;
    if(!empty($s['enabled'])){
        try{$pending=sf_vp3_ops_pending($s['grant']);}catch(Throwable){$pending=null;}
    }
    return ['ok'=>true,'revision'=>$state['revision'],'workspace'=>$state['connection']['workspace_id']??null,
        'pending'=>$pending,'version'=>$s['version']??0,'enabled'=>$s['enabled']??false,
        'access'=>$s['access']??'disabled','scopes'=>$s['scopes']??[]]+array_intersect_key($s??[],array_flip([
        'since','last_attempt','last_worker','last_sent','incomplete','issue','paused','next','sent','retry_after'
    ]));
}

/** Only observations from the current approved grant can leave the site.
 * Hold a bounded batch and leave room for the provider envelope. */
function sf_vp3_ops_batch(array $s):array {
    $q=sf_db()->prepare('SELECT event_id,dataset,occurred,observation FROM sw_vp3_ops_v1
        WHERE grant_id=? AND delivered=0 ORDER BY occurred,event_id LIMIT 51');
    $q->execute([$s['grant']]);
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);
    $events=[];$size=0;$oldest=0;
    foreach($rows as $row){
        $size+=strlen($row['observation']);
        if(count($events)>=50||$size>27500){$oldest=(int)$row['occurred'];break;}
        $e=json_decode($row['observation'],true,8,JSON_THROW_ON_ERROR);
        if(!is_array($e)||$row['event_id']!==($e['id']??null)||!in_array($row['dataset'],$s['scopes'],true)
            ||!in_array($e['type']??null,SF_VP3_OPS_TYPES[$row['dataset']]??[],true)
            ||array_diff(array_keys($e),['id','at','type','ref','amount','currency','label']))
            throw new RuntimeException('Queue needs review.');
        $events[]=$e;
    }
    $pending=$oldest?max(1,sf_vp3_ops_pending($s['grant'])-count($events)):0;
    return [$events,$pending,$oldest];
}

function sf_vp3_ops_purge():void {
    // Retired grants can never be resumed, including after a scope reduction.
    // Delete only this optional integration's outbox, never underlying records.
    try{sf_db()->exec('DELETE FROM sw_vp3_ops_v1');}catch(Throwable){error_log('Stoneward operations cleanup pending.');}
}

function sf_vp3_ops_exchange(array &$s,array $state,array $ctx):void {
    $c=$state['connection'];
    $metrics=$events=$incomplete=[];$pending=$oldest=0;
    $send=$s['enabled']&&$s['access']==='active';
    if($send){
        [$metrics,$incomplete]=sf_vp3_ops_snapshot($s,$state);
        [$events,$pending,$oldest]=sf_vp3_ops_batch($s);
    }
    $s['seq']++;
    $s['last_attempt']=time();
    sf_vp3_ops_write($s);
    if(sf_vp3_ops_binding(sf_vp3_music_read_state(),$ctx)!==$s['binding'])
        sf_vp3_music_fail('connection_conflict','Refresh the VP3 connection and approve a new grant.',409);
    $request=['action'=>'operations.sync','installation_id'=>$c['installation_id'],'origin'=>$c['origin'],
        'expected_site_revision'=>$c['site_revision'],'expected_workspace_id'=>$c['workspace_id'],
        'instance'=>$s['instance'],'grant'=>$s['grant'],'enabled'=>$s['enabled'],'scopes'=>$s['scopes'],
        'seq'=>$s['seq'],'through'=>time(),'metrics'=>$metrics,'events'=>$events,'pending'=>$pending,
        'oldest'=>$oldest,'incomplete'=>$incomplete];
    $result=sf_vp3_music_backend($c,$request,$ctx);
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
        sf_vp3_ops_write($s);
        sf_vp3_ops_purge();
    }elseif($send&&$access==='active'){
        $s['sent']=($s['sent']??0)+count($accepted);
        $s['incomplete']=$incomplete;
        if(count($accepted)!==count($events))
            sf_vp3_music_fail('receipt_partial','Some events still need receipts.',503,true);
        $s['last_sent']=time();
    }
    $s['next']=time()+($pending?60:300);
    $s['failures']=0;
    unset($s['issue'],$s['paused'],$s['retry_after']);
    sf_vp3_ops_write($s);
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
                sf_vp3_ops_write($s);
                sf_vp3_ops_purge();
            }
            return ['outcome'=>'idle'];
        }
        if($action==='worker'){
            if(!$s||(!$s['enabled']&&$s['access']!=='disabling')||!empty($s['paused'])||($s['next']??0)>time())
                return ['outcome'=>'idle'];
            $s['last_worker']=time();
        }else{
            sf_vp3_music_fields($input,['action','expected_revision','expected_version','scopes','confirmed']);
            if(($input['expected_version']??null)!==($s['version']??0))
                sf_vp3_music_fail('version_conflict','The report settings changed. Refresh first.',409);
            if($action==='disable'&&$s){
                // Stop capture immediately, even when disconnected or VP3 is unavailable.
                $s['enabled']=false;$s['access']='disabling';$s['version']++;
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
                sf_vp3_ops_install();
                $s=['enabled'=>true,'scopes'=>$scopes,'binding'=>$binding,'version'=>($s['version']??0)+1,
                    'instance'=>$s['instance']??bin2hex(random_bytes(16)),'grant'=>bin2hex(random_bytes(16)),
                    'key'=>bin2hex(random_bytes(32)),'seq'=>0,'since'=>time(),'access'=>'pending'];
                sf_vp3_ops_write($s);
                sf_db()->prepare('DELETE FROM sw_vp3_ops_v1 WHERE grant_id<>?')->execute([$s['grant']]);
                if(is_file(sf_vp3_ops_path().'.gap'))@unlink(sf_vp3_ops_path().'.gap');
            }elseif($action!=='sync'||!$s||(!$s['enabled']&&$s['access']!=='disabling'))
                sf_vp3_music_fail('approval_required','Enable site reports first.',409);
        }
        try{
            $state=sf_vp3_music_read_state();
            if($s['binding']!==sf_vp3_ops_binding($state,$ctx))
                sf_vp3_music_fail('connection_conflict','The site changed. Reapprove report permissions.',409);
            if(($s['retry_after']??0)>time())return ['outcome'=>'waiting'];
            $pending=$s['access']==='pending';
            sf_vp3_ops_exchange($s,$state,$ctx);
            if($pending&&$s['access']==='active')sf_vp3_ops_exchange($s,$state,$ctx);
            return ['outcome'=>$s['access']];
        }catch(Throwable $error){
            $s['failures']=min(8,($s['failures']??0)+1);
            $e=$error instanceof SfVp3MusicException?$error:null;
            $s['issue']=$e?->publicCode??'storage_unavailable';
            $s['paused']=$e&&!$e->retryable;
            $s['retry_after']=time()+(int)($e?->provider['retry_after']??0);
            $s['next']=max($s['retry_after'],time()+min(21600,60*(2**($s['failures']-1))));
            sf_vp3_ops_write($s);
            return ['outcome'=>$s['paused']?'paused':'retry'];
        }
    }finally{flock($lock,LOCK_UN);fclose($lock);}
}
