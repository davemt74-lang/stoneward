<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/vp3-music-connect.php';
require_once __DIR__.'/vp3-music-export-source.php';

/** Keep the dashboard and worker journal out of the streaming player path.
 * Reconnecting, rotating or moving the site never inherits a previous opt-in. */
function sf_vp3_sync_file(array $state,callable $change): mixed {
    $c=sf_vp3_music_active_connection($state);
    $scope=hash('sha256',sf_vp3_music_json([$c['installation_id'],$c['site_id'],$c['origin'],$state['revision']]));
    $dir=dirname(sf_vp3_music_state_path());$file=$dir.'/sync-'.$scope.'.json';
    $fail=static fn()=>sf_vp3_music_fail('storage_unavailable','The private catalog queue is unavailable.',503);
    if(is_link($dir)||is_link($file)||is_link($file.'.lock'))$fail();
    $lock=@fopen($file.'.lock','c');
    if(!$lock||!flock($lock,LOCK_EX))$fail();
    try{
        sf_vp3_music_expect_revision(sf_vp3_music_read_state(),$state['revision']);
        $j=['version'=>0,'mode'=>'manual','actor'=>0,'excluded'=>[],'baseline'=>[],'jobs'=>[],'last_run'=>null];
        if(is_file($file)){
            $j=json_decode((string)file_get_contents($file),true);
            if(!is_array($j)||!isset($j['mode'],$j['version'],$j['jobs'],$j['baseline'],$j['excluded']))$fail();
        }
        $before=$j;$out=$change($j);
        if($j!==$before){
            $data=sf_vp3_music_json($j);
            $tmp=$file.'.'.bin2hex(random_bytes(12));$h=@fopen($tmp,'xb');
            if(!$h)$fail();
            try{
                chmod($tmp,0600);
                if(fwrite($h,$data)!==strlen($data)||!fflush($h))$fail();
                fclose($h);
                if(!rename($tmp,$file))$fail();
            }finally{if(is_resource($h))fclose($h);if(is_file($tmp))unlink($tmp);}
        }
        return $out;
    }finally{flock($lock,LOCK_UN);fclose($lock);}
}

function sf_vp3_sync_inventory(array $c,array $ctx): array {
    $offset=0;$rows=[];$anchor=null;
    do{
        $fields=['action'=>'publish.inventory','site_id'=>$c['site_id'],'offset'=>$offset];
        if($anchor)$fields['snapshot']=$anchor['snapshot'];
        $page=sf_vp3_connect_provider($c,$fields,$ctx);
        $a=['snapshot'=>$page['snapshot']??null,'total'=>sf_vp3_music_int($page['total']??null,0,1000000),
            'workspace'=>$page['site']['workspace_id'],'remote_revision'=>$page['site']['revision'],
            'selection'=>$page['site']['selection_revision'],'grant'=>empty($page['enabled'])?null:sf_vp3_music_uuid($page['grant_id']??null),
            'max_bytes'=>sf_vp3_music_int($page['max_bytes']??null,0,67108864)];
        if($anchor!==null&&$a!==$anchor)sf_vp3_music_fail('inventory_changed','The VP3 selection changed. Refresh to continue.',409);
        $anchor=$a;
        if(!is_string($a['snapshot'])||!preg_match('/^[0-9a-f]{64}$/D',$a['snapshot'])||!is_array($page['items']??null)
            ||!array_is_list($page['items'])||count($page['items'])>100||!array_key_exists('next_offset',$page))
            sf_vp3_music_fail('provider_response_invalid','Incomplete VP3 catalog page.',502);
        foreach($page['items'] as $row){
            $rid=sf_vp3_music_uuid($row['id']??null);
            if(isset($rows[$rid])||!is_bool($row['selected']??null)||!in_array($row['status']??null,['ready','changed','unavailable','temporarily_unavailable'],true))
                sf_vp3_music_fail('provider_response_invalid','Invalid VP3 catalog entry.',502);
            foreach(['key','sha','revision','hosting_proof'] as $k)if(isset($row[$k])&&(!is_string($row[$k])||!preg_match('/^[a-f0-9]{64}$/D',$row[$k])))
                sf_vp3_music_fail('provider_response_invalid','Invalid VP3 recording identity.',502);
            $rows[$rid]=$row;
        }
        $offset=$page['next_offset'];
        if($offset!==null&&(!$page['items']||$offset!==count($rows)||$offset>=$a['total']))
            sf_vp3_music_fail('provider_response_invalid','VP3 catalog pagination changed.',502);
    }while($offset!==null);
    if(count($rows)!==$a['total'])sf_vp3_music_fail('provider_response_invalid','Incomplete VP3 catalog.',502);
    return $anchor+['items'=>$rows];
}

function sf_vp3_sync_access(int $actor): void {
    $query=sf_db()->prepare("SELECT 1 FROM users WHERE id=? AND role='admin' AND status='active'");
    $query->execute([$actor]);
    if(!$query->fetchColumn())sf_vp3_music_fail('forbidden','An active Stoneward administrator must authorize publishing.',403);
}

/** The operator's opt-in is additional to the title and release rights gates. */
function sf_vp3_sync_blocker(array $t,?array $row,array $albums,int $max): string {
    if($reason=sf_vp3_release_blocker($t,$albums,$restricted))return $reason;
    $id=(string)$t['id'];
    if(!$row)return 'Needs a full public MP3 or PCM WAV, up to 64 MiB';
    if(!empty($row['mapping_block']))return $row['mapping_block'];
    if($row['size']>$max)return 'Exceeds the VP3 upload limit';
    if(mb_strlen((string)($t['title']??''))>190||mb_strlen($row['artist'])>190)return 'Title or artist exceeds 190 characters';
    if($row['artist']==='')return 'Add the performing artist';
    foreach($row['metadata'] as $name=>$value){
        $limit=match($name){'composition_copyright','master_copyright'=>500,'language','release_date'=>40,default=>190};
        if(mb_strlen((string)($t['metadata'][$name]??$value))>$limit)return 'Shorten the credits before publishing';
    }
    if($row['rights_review']??true)return 'Complete composition and master rights';
    return '';
}

/** Never send a digest or connected site secret back to the dashboard. */
function sf_vp3_sync_scan(array $state,array $remote,array $cache=[]): array {
    $fingerprints=[];$now=time();
    $c=$state['connection'];$items=$remote['items'];$source=[];$hashes=[];$isrc=[];$matched=[];
    foreach($items as $rid=>$x){
        if(!empty($x['key']))$source[$x['key']]=$rid;
        if(!empty($x['sha']))$hashes[$x['sha']][]=$rid;
        if(!empty($x['isrc']))$isrc[$x['isrc']][]=$rid;
    }
    $list=[];$albums=sf_seo_release_rows();
    $catalog=sf_vp3_music_catalog_snapshot();
    $eligible=[];$ignored=null;
    // Show the remote status of manually approved songs, without enrolling them in automatic sync.
    foreach(sf_vp3_music_export_entries(null,$ignored,true,true) as $entry)$eligible[$entry[0]['track_id']]=$entry;
    foreach($catalog['rows'] as $t){
        $id=(string)($t['id']??'');if($id==='')continue;
        $key=sf_vp3_publication_key($id);
        if(isset($t['vp3_hosted'])){
            $h=$t['vp3_hosted'];
            $rid=is_array($h)&&($h['site_id']??null)===$c['site_id']&&($h['installation_id']??null)===$c['installation_id']?($h['recording_id']??null):null;
            if($rid)$matched[$rid]=true;
            $healthy=$rid&&sf_vp3_hosting_matches($h,$c)&&!isset($state['hosting_pending'][$c['installation_id'].':'.$rid])
                &&($remote['remote_revision']??null)===($h['site_revision']??null)&&($remote['workspace']??null)===($h['workspace_id']??null)
                &&!empty($items[$rid]['selected'])&&($items[$rid]['status']??'')==='ready'&&($items[$rid]['sha']??null)===$h['sha256']
                &&($items[$rid]['asset_id']??null)===$h['asset_id']
                &&isset($items[$rid]['hosting_proof'])&&$items[$rid]['hosting_proof']===sf_vp3_hosting_fingerprint($h);
            $pending=!empty($h['activation_pending'])||isset($state['hosting_pending'][$c['installation_id'].':'.$rid]);
            $list[]=['id'=>$id,'title'=>sf_vp3_music_text($t['title']??$id),'rid'=>$rid,'attach'=>null,
                'hosting_verified'=>$healthy,'hosting_pending'=>$pending,'status'=>$pending?'Hosting confirmation pending':($healthy?(in_array($items[$rid]['metadata_state']??'',['native_changed','album_changed'],true)?
                    'VP3 hosted · edited in VP3':'VP3 hosted'):'VP3 hosting needs review'),'eligible'=>false,'public'=>false,'revision'=>null];
            continue;
        }
        $provider=isset($t['audio_source'])||isset($t['vp3_import']);
        $s=$t['audio_source']??[];
        $rid=$provider?(($s['site_id']??null)===$c['site_id']&&($s['installation_id']??null)===$c['installation_id']?($s['recording_id']??null):null):($source[$key]??null);
        $candidate=$eligible[$id][0]??null;
        $block=$provider?'VP3 import':sf_vp3_sync_blocker($t,$candidate,$albums,$remote['max_bytes']);
        $manual=!empty($candidate['requires_full_confirmation']);
        if($manual&&!$rid&&!$block)$block='Confirm full recording in Publish to VP3';
        $status=$block===''?'Local only':$block;
        $attach=$sha=null;
        if(!$provider&&$candidate&&($rid||!$block)){
            try{
                // Discovery only. A revision binds the file device, inode, size, mtime,
                // ctime, media digest, album, metadata and public listening-copy mode.
                // Never reuse a same-second file change or a stale verification.
                $file=$eligible[$id][1];
                $cached=$cache[$id]??[];
                if(($cached['revision']??null)===$candidate['revision']&&$cached['checked']<=$now
                    &&$cached['checked']>$now-3600&&sf_vp3_v2_hex($cached['sha']??null)){
                    $sha=$cached['sha'];
                    $fingerprints[$id]=$cached;
                }else{
                    $sha=sf_vp3_music_verify_entry(...$eligible[$id])['sha256'];
                    if(max($file['mtime'],$file['ctime'])<$now-1)
                        $fingerprints[$id]=['revision'=>$candidate['revision'],'checked'=>$now,'sha'=>$sha];
                }
                $same=$hashes[$sha]??[];$code=$candidate['isrc'];
                if($rid){
                    if($items[$rid]['status']==='unavailable')$status='Withdrawn on VP3';
                    elseif($items[$rid]['status']==='changed'||$items[$rid]['sha']!==$sha)$status='Recording changed';
                    elseif(in_array($items[$rid]['metadata_state']??'',['native_changed','album_changed'],true))$status='Published · edited in VP3';
                    elseif($items[$rid]['revision']!==$candidate['revision'])$status='Same audio · review changes';
                    else $status='Published';
                    if($block!=='')$status.=' · '.$block;
                }elseif($code!==''&&array_diff($isrc[$code]??[],$same)){
                    $status=$block='ISRC conflict';
                }elseif($same){
                    $hit=$items[$same[0]];
                    if(count($same)===1&&!$hit['key']&&$hit['status']==='ready'&&(!$code||!$hit['isrc']||$hit['isrc']===$code)){
                        $attach=$same[0];$status=$block='Match on VP3';
                    }else $status=$block='Duplicate audio · review placement';
                }
            }catch(SfVp3MusicException $e){$status=$block=$e->getMessage();}
        }
        if($rid)$matched[$rid]=true;
        $list[]=['id'=>$id,'title'=>sf_vp3_music_text($t['title']??$id),'rid'=>$rid,'status'=>$status,'attach'=>$attach,
            'bytes'=>($candidate['size']??0)+($eligible[$id][1]['cover_file']['size']??0)+($eligible[$id][1]['album_cover_file']['size']??0),
            'sha'=>$sha,'eligible'=>!$manual&&!$rid&&!$provider&&$block==='','revision'=>$candidate['revision']??null,
            'public'=>!$provider&&sf_track_is_public($t)&&($t['state']??'published')==='published'&&!sf_vp3_sync_embargo($t)
                &&$block!=='Release is private, scheduled or restricted'];
    }
    foreach($items as $rid=>$item)if(!isset($matched[$rid])){
        $list[]=['id'=>null,'title'=>sf_vp3_music_text($item['title'])?:'Unavailable recording','rid'=>$rid,
            'status'=>!empty($item['key'])?'Original no longer local':'VP3 only','attach'=>null,'eligible'=>false,'revision'=>null,'public'=>false];
    }
    $links=sf_vp3_music_local_links($state,true);$local=array_column($catalog['rows'],null,'id');
    foreach($list as &$r){
        $rid=$r['rid'];$item=$items[$rid]??null;$r['selected']=$item['selected']??false;
        $track=$local[$r['id']]??null;$entry=$state['imports'][$c['installation_id'].':'.$rid]??null;
        $s=$track?($track['audio_source']??sf_vp3_music_linked_source($track,$links,true)):null;
        $r['linked']=$r['selected']&&$track&&sf_track_is_public($track)&&sf_vp3_music_matches_import($track,$s,$entry,$c,$rid);
        // Keep display fields separate from eligibility and never expose local paths or audio hashes.
        $sourceRow=$eligible[$r['id']][0]??null;
        $provider=$item??($items[$r['attach']]??null);
        $r['metadata_conflict']=in_array($provider['metadata_state']??null,['native_changed','album_changed'],true);
        $r['mapping']=[
            'local_album'=>$sourceRow['album']['title']??'',
            'local_key'=>$sourceRow['album']['source_key']??'',
            'local_number'=>$sourceRow['track_number']??0,
            'local_source'=>$sourceRow['artwork_source']??'',
            'image'=>$sourceRow['artwork']??'','album_image'=>$sourceRow['album']['artwork']??'',
            'artist'=>$sourceRow['artist']??sf_vp3_music_text($provider['artist']??'',190),
            'album'=>sf_vp3_music_text($provider['album']??'',190),
            'album_id'=>(int)($provider['album_id']??0),
            'track_number'=>(int)($provider['track_number']??0),
            'artwork'=>in_array($provider['artwork_source']??null,['album','song','none'],true)?$provider['artwork_source']:'',
            'changed'=>$r['metadata_conflict']||$rid&&$sourceRow&&isset($provider['revision'])&&$provider['revision']!==$sourceRow['revision']
        ];
        $r['ready']=$r['linked']&&$item['status']==='ready'&&(!isset($track['vp3_hosted'])||!empty($r['hosting_verified']));$r['last']=$item['last']??null;
    }
    unset($r);
    $decision=array_map(static fn($row)=>array_diff_key($row,['last'=>true]),$list);
    return ['rows'=>$list,'fingerprints'=>$fingerprints,'digest'=>hash('sha256',sf_vp3_music_json([$catalog['hash'],$remote['snapshot'],$decision])),'time'=>gmdate('c')];
}

function sf_vp3_sync_active(array $j,array $row): bool {
    return $row['eligible']&&$j['mode']!=='manual'&&!in_array($row['id'],$j['excluded'],true)
        &&!($j['mode']==='new'&&isset($j['baseline'][$row['id']]));
}

function sf_vp3_sync_output(array $j,?string $stale=null): array {
    $snapshot=$j['snapshot']??['rows'=>[],'time'=>null];$pending=$failed=$ready=$selected=0;$items=[];
    foreach($snapshot['rows'] as $row){
        $id=$row['id'];$job=$j['jobs'][$id]??[];
        if($row['selected'])$selected++;
        if($row['ready'])$ready++;
        $row['excluded']=in_array($id,$j['excluded'],true);
        $row['job']=$job['state']??'';
        $row['error']=$job['error']??null;
        if($row['job']==='failed')$failed++;
        elseif(sf_vp3_sync_active($j,$row)&&!in_array($row['job'],['done','review'],true))$pending++;
        unset($row['sha'],$row['revision'],$row['public'],$row['bytes']);
        $items[]=$row;
    }
    return ['ok'=>true,'mode'=>$j['mode'],'version'=>$j['version'],'last_run'=>$j['last_run'],
        'time'=>$snapshot['time'],'stale'=>$stale,'enabled'=>!empty($j['enabled']),
        'pending'=>$pending,'failed'=>$failed,'ready'=>$ready,'selected'=>$selected,'items'=>$items];
}

function sf_vp3_sync_refresh_jobs(array &$j,array $scan):void {
    $j['snapshot']=$scan;
    foreach($scan['rows'] as $r){
        if($r['id']===null)continue;
        $k=$r['id'];$job=$j['jobs'][$k]??null;
        if($job&&$job['state']==='working'&&$job['until']>time())continue;
        if($r['rid']){
            if($job)$j['jobs'][$k]=['state'=>'done','rid'=>$r['rid']];
            continue;
        }
        if(!$job||$job['state']==='review')continue;
        if($job['state']==='done'||($r['eligible']&&($job['revision']!==$r['revision']||$job['sha']!==$r['sha']))){
            // A deleted publication or changed intent always needs an operator.
            $j['jobs'][$k]=['state'=>'review','error'=>'Recording changed or withdrawn. Review on VP3.'];
        }
    }
}

/** The journal is locked only for the lease, never across a provider call. */
// Site-wide limits apply before the next inventory read, even for a different song.
function sf_vp3_sync_hold(array $state,SfVp3MusicException $e):int {
    if(!$e->blocksBatch())return 0;
    $denied=in_array($e->provider['status']??$e->httpStatus,[401,403,406],true);
    $until=time()+max(1,(int)($e->provider['retry_after']??60));
    sf_vp3_sync_file($state,static function(&$j)use($denied,$until){
        if($denied)$j['denied']=true;
        $j['hold_until']=max($j['hold_until']??0,$until);
    });
    return $until;
}

function sf_vp3_sync_execute(array $state,array $j,array $ctx,?string $attachment=null,?int $budget=null):array {
    $c=$state['connection'];$job=null;$retry=null;
    foreach($j['snapshot']['rows'] as $r){
        $id=$r['id'];
        if($attachment!==null){
            if($id===$attachment&&$r['attach']){$job=$r;break;}
            continue;
        }
        if(!sf_vp3_sync_active($j,$r))continue;
        $pending=$j['jobs'][$id]??null;
        if(!$pending){$job=$r;break;}
        if(in_array($pending['state'],['working','retry'],true)&&$pending['until']<=time())$retry=$r;
    }
    $job??=$retry;
    if(!$job){
        if($attachment!==null)sf_vp3_music_fail('song_changed','This match needs a fresh review.',409);
        return sf_vp3_sync_output($j)+['outcome'=>'idle'];
    }
    if($budget!==null&&($job['bytes']??PHP_INT_MAX)>$budget)return sf_vp3_sync_output($j)+['outcome'=>'idle'];
    $id=$job['id'];$lease=bin2hex(random_bytes(16));
    $j=sf_vp3_sync_file($state,static function(&$latest)use($j,$id,$job,$lease){
        if($latest['version']!==$j['version'])sf_vp3_music_fail('inventory_changed','Another pass started. Refresh the catalog.',409);
        $entry=$latest['jobs'][$id]??[];
        if(($entry['state']??'')==='working'&&$entry['until']>time())sf_vp3_music_fail('busy','This recording is in progress.',409);
        $latest['jobs'][$id]=['revision'=>$job['revision'],'sha'=>$job['sha'],'state'=>'working','lease'=>$lease,
            'until'=>time()+240,'attempt'=>1+($entry['attempt']??0)];
        $latest['version']++;$latest['last_run']=gmdate('c');return $latest;
    });
    try{
        sf_vp3_sync_access($j['actor']);
        $key=sf_vp3_publication_key($id);$base=['site_id'=>$c['site_id']];
        $hint=[];
        if($attachment===null){
            foreach(sf_vp3_music_export_entries($id) as [$candidate,$file])
                if($candidate['revision']===$job['revision'])$hint=$candidate+$file;
        }
        $proof=sf_vp3_mapping_preflight($c,$key,$ctx,$hint);
        if(($proof['grant_id']??null)!==$j['grant']||empty($proof['enabled']))
            sf_vp3_music_fail('publishing_disabled','Publishing permission changed. Review in VP3.',403);
        if(isset($proof['publications'][$key])){
            $receipt=$proof['publications'][$key];
        }else{
            $song=sf_vp3_music_export_source($id);
            $t=sf_track_map()[$id]??null;
            if(!$t||$song['sha256']!==$job['sha']||$song['revision']!==$job['revision']
                ||sf_vp3_sync_blocker($t,$song,sf_seo_release_rows(),$j['max_bytes'])!=='')
                sf_vp3_music_fail('song_changed','The recording or its rights changed. Review it again.',409);
            $fresh=sf_vp3_music_read_state();
            if(!empty($fresh['pending'])||($fresh['pairing']['proof']['expires_at']??0)>time()
                ||sf_vp3_sync_file($state,static fn($latest)=>$latest['version'])!==$j['version'])
                sf_vp3_music_fail('sync_changed','Settings changed during the pass. Check the latest status.',409);
            $base+=['grant_id'=>$j['grant'],'confirmed'=>true];
            if($attachment!==null){
                $result=sf_vp3_connect_provider($c,$base+['action'=>'publish.attach','recording_id'=>$job['attach'],
                    'source_key'=>$key,'revision'=>$song['revision'],'sha256'=>$song['sha256'],'isrc'=>$song['isrc']],$ctx);
            }else{
                $mapped=($proof['catalog_sync']??null)===1;
                $payload=sf_vp3_mapping_payload($song,$mapped);
                $song['album_cover_ready']=($proof['album_cover_ready']??false)===true;
                $files=sf_vp3_mapping_files($song,$mapped);
                require_once __DIR__.'/vp3-publishing-batch.php';
                sf_vp3_batch_capacity($proof,$files,$base+['song'=>$payload]);
                $result=sf_vp3_connect_provider($c,$base+['action'=>'publish.create','song'=>$payload],['upload'=>$files]+$ctx);
                if(($result['published']['status']??'')==='published')sf_vp3_mapping_remember($song,$c);
            }
            $receipt=$result['published']??[];
        }
        $published=sf_vp3_publication_view($receipt,$job['revision']);
        if($published['status']!=='published')sf_vp3_music_fail('song_changed','Review the existing publication on VP3.',409);
        $result=['state'=>'done','rid'=>$published['recording_id']];
    }catch(Throwable $e){
        $until=$e instanceof SfVp3MusicException?sf_vp3_sync_hold($state,$e):0;
        $attempt=$j['jobs'][$id]['attempt'];
        $retryable=$attempt<4&&(!($e instanceof SfVp3MusicException)||$e->retryable);
        $result=['state'=>$retryable?'retry':'failed','until'=>max($until,time()+min(3600,60*$attempt)),
            'error'=>$e instanceof SfVp3MusicException?$e->getMessage():'Delivery uncertain. Check the receipt before resending.'];
    }
    return sf_vp3_sync_file($state,static function(&$latest)use($id,$lease,$result,$job){
        $entry=&$latest['jobs'][$id];
        if(($entry['lease']??null)!==$lease)sf_vp3_music_fail('inventory_changed','A newer pass already took over.',409);
        $entry=$result+$entry;unset($entry['lease']);
        if($result['state']==='done'){
            foreach($latest['snapshot']['rows'] as &$r)if($r['id']===$id){
                $r['status']='Published · refresh for playback status';$r['rid']=$result['rid'];$r['eligible']=false;$r['attach']=null;
            }
            unset($r);
        }
        $latest['version']++;
        return sf_vp3_sync_output($latest)+['outcome'=>$result['state'],'transfer_bytes'=>$job['bytes']??0];
    });
}

function sf_vp3_catalog_action(array $input,int $actor,array $ctx):array {
    $state=sf_vp3_music_read_state();
    sf_vp3_music_expect_revision($state,sf_vp3_music_int($input['expected_revision']??null));
    $c=sf_vp3_music_active_connection($state);
    if(($c['state']??'')!=='ready'||$c['origin']!==sf_vp3_music_origin($ctx['site_base_url']??''))
        sf_vp3_music_fail('origin_changed','Verify this site before reviewing the catalog.',409);
    $action=$input['action'];
    $extra=match($action){
        'sync_inventory'=>[],
        'sync_run'=>['version'],
        'sync_preview'=>['version','mode','excluded'],
        'sync_configure'=>['version','mode','excluded','confirmed','review'],
        'sync_retry','sync_attach'=>['version','track_id','confirmed'],
        default=>sf_vp3_music_fail('invalid_request','Choose a valid catalog operation.')};
    sf_vp3_music_fields($input,['action','expected_revision',...$extra]);
    sf_vp3_sync_access($actor);
    $j=sf_vp3_sync_file($state,static fn($x)=>$x);
    $mode=$input['mode']??null;
    if($action!=='sync_inventory'&&($input['version']??null)!==$j['version'])
        sf_vp3_music_fail('inventory_changed','The queue was updated. Refresh to continue.',409);
    if($action==='sync_configure'&&$mode==='manual'){
        return sf_vp3_sync_file($state,static function(&$latest)use($j){
            if($latest['version']!==$j['version'])sf_vp3_music_fail('inventory_changed','Refresh the queue before stopping.',409);
            $latest['policy_reviewed']=true;
            $latest['mode']='manual';unset($latest['grant']);$latest['version']++;
            return sf_vp3_sync_output($latest)+['outcome'=>'stopped'];
        });
    }
    if(($j['hold_until']??0)>time()||(!empty($j['denied'])&&$action!=='sync_inventory')){
        $msg=!empty($j['denied'])?'Publishing paused. Check access, then refresh the inventory.':
            'VP3 asked to wait until '.gmdate('H:i:s',$j['hold_until']).' UTC.';
        if(in_array($action,['sync_run','sync_inventory'],true))return sf_vp3_sync_output($j,$msg)+['outcome'=>'paused'];
        sf_vp3_music_fail('provider_paused',$msg,429);
    }
    if($action!=='sync_inventory'){
        if(!empty($state['pending'])||($state['pairing']['proof']['expires_at']??0)>time())
            sf_vp3_music_fail('import_pending','Finish the import or sign-in first.',409);
    }
    try{
        $remote=sf_vp3_sync_inventory($c,$ctx);
        $scan=sf_vp3_sync_scan($state,$remote,$j['snapshot']['fingerprints']??[]);
    }catch(SfVp3MusicException $e){
        sf_vp3_sync_hold($state,$e);
        if($action==='sync_inventory'&&isset($j['snapshot'])&&($e->retryable||in_array($e->publicCode,
                ['inventory_changed','provider_response_invalid','provider_conflict','provider_unreachable'],true)))
            return sf_vp3_sync_output($j,'Last complete catalog. Refresh failed. '.$e->getMessage());
        throw $e;
    }
    if($action!=='sync_inventory'&&$remote['grant']===null)
        sf_vp3_music_fail('publishing_disabled','Enable publishing for this site in VP3.',403);
    $j=sf_vp3_sync_file($state,static function(&$latest)use($j,$scan,$remote,$action,$mode,$input,$actor){
        if($j['version']!==$latest['version'])sf_vp3_music_fail('inventory_changed','A newer scan completed first. Refresh to continue.',409);
        if($action==='sync_inventory')unset($latest['denied'],$latest['hold_until']);
        $latest['enabled']=$remote['grant']!==null;
        $latest['max_bytes']=$remote['max_bytes'];
        sf_vp3_sync_refresh_jobs($latest,$scan);
        if(in_array($action,['sync_preview','sync_configure'],true)){
            $excluded=$input['excluded']??[];
            if(!in_array($mode,['new','all'],true)||!is_array($excluded)||!array_is_list($excluded)||count($excluded)>2500)
                sf_vp3_music_fail('invalid_request','Choose a publishing scope.');
            foreach($excluded as $id)if(!is_string($id)||strlen($id)>100)sf_vp3_music_fail('invalid_request','Invalid exclusion.');
            $excluded=array_values(array_unique($excluded));sort($excluded,SORT_STRING);
            $review=hash('sha256',sf_vp3_music_json([$scan['digest'],$remote['grant'],$actor,$mode,$excluded]));
            if($action==='sync_preview'){
                $latest['preview']=$review;
            }else{
                if(($input['confirmed']??null)!==true||($input['review']??null)!==$review||($j['preview']??null)!==$review)
                    sf_vp3_music_fail('inventory_changed','Preview the current recording list before enabling publication.',409);
                $latest['policy_reviewed']=true;
                $latest['actor']=$actor;$latest['mode']=$mode;$latest['grant']=$remote['grant'];$latest['excluded']=$excluded;
                $latest['baseline']=[];
                if($mode==='new')foreach($scan['rows'] as $row)if($row['public'])$latest['baseline'][$row['id']]=true;
                unset($latest['preview']);
            }
        }elseif($action==='sync_retry'){
            $id=$input['track_id']??null;
            if(!is_string($id)||($input['confirmed']??false)!==true||($latest['jobs'][$id]['state']??null)!=='failed')
                sf_vp3_music_fail('invalid_request','Select a failed recording to retry.');
            unset($latest['jobs'][$id]);
        }elseif($action==='sync_attach'){
            if(($input['confirmed']??null)!==true||!is_string($input['track_id']??null)||($j['snapshot']['digest']??null)!==$scan['digest'])
                sf_vp3_music_fail('inventory_changed','Refresh and confirm the matching recording.',409);
        }
        $latest['version']++;
        return $latest;
    });
    if($action==='sync_preview')return sf_vp3_sync_output($j)+['review'=>$j['preview']];
    if($action==='sync_attach')return sf_vp3_sync_execute($state,['grant'=>$remote['grant'],'actor'=>$actor]+$j,$ctx,$input['track_id']);
    if($action==='sync_inventory'&&$j['mode']==='manual'&&empty($j['policy_reviewed'])
        &&($c['catalog_revisit']['actor']??null)===$actor&&($c['workspace_id']??null)===$remote['workspace'])
        return sf_vp3_sync_output($j)+['revisit'=>$c['catalog_revisit']['policy']??null];
    if($action!=='sync_run')return sf_vp3_sync_output($j);
    if($j['mode']==='manual')return sf_vp3_sync_output($j)+['outcome'=>'idle'];
    if(($j['grant']??null)!==$remote['grant'])sf_vp3_music_fail('publishing_disabled','Publishing access changed. Enable the policy again.',403);
    // One snapshot per pass. Each claim has a separate lease and a fresh
    // publication preflight, rights check and byte verification. Permit one
    // large file, then cap additional work by elapsed time and aggregate size.
    $deadline=hrtime(true)+12_000_000_000;
    $budget=24*1024*1024;
    $done=0;
    do{
        $step=sf_vp3_sync_execute($state,$j,$ctx,null,$done?$budget:null);
        if($done&&$step['outcome']==='idle')break;
        $result=$step;
        if($step['outcome']!=='done')break;
        ++$done;
        $budget-=$step['transfer_bytes'];
        if(!$step['pending']||$done>=4||$budget<=0||hrtime(true)>=$deadline)break;
        $j=sf_vp3_sync_file($state,static fn($latest)=>$latest);
        if($j['version']!==$step['version']||$j['mode']==='manual'||!empty($j['denied'])||($j['hold_until']??0)>time())break;
    }while(true);
    unset($result['transfer_bytes']);
    return $result+['processed'=>$done];
}

function sf_vp3_catalog_worker(array $ctx=[]):array {
    $state=sf_vp3_music_read_state();
    if(empty($state['connection']))return ['processed'=>0];
    if(isset($state['connection']['security'])){
        // Renewal is independent of publishing opt-in. Cron must have a configured public origin.
        $ctx['site_base_url']??=sf_public_base_url();
        $state=sf_vp3_v2_renew($state,$ctx);
    }
    require_once __DIR__.'/vp3-hosting.php';
    sf_vp3_hosting_retry($state,$ctx);
    $j=sf_vp3_sync_file($state,static fn($j)=>$j);
    if($j['mode']==='manual')return ['processed'=>0];
    $result=sf_vp3_catalog_action(['action'=>'sync_run','expected_revision'=>$state['revision'],'version'=>$j['version']],
        $j['actor'],['site_base_url'=>sf_public_base_url()?:$state['connection']['origin']]);
    return ['outcome'=>$result['outcome'],'processed'=>$result['processed']??0,'pending'=>$result['pending'],'failed'=>$result['failed']];
}
