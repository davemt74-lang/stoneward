<?php
declare(strict_types=1);
// Optional two-repository test. Pass the path to VP3 Cloud. No network access beyond loopback.
if(PHP_SAPI!=='cli')exit;
$vp3=realpath(($argv[1]??dirname(__DIR__,2).'/vp3').'/tests/music-provider-publish-v1.php');
if(!$vp3){echo "Skip: pass the VP3 Cloud repository path to exercise both applications.\n";exit;}
$repo=dirname(__DIR__);
define('SF_ROOT',sys_get_temp_dir().'/sw-roundtrip-'.bin2hex(random_bytes(6)));
foreach(['data','config','assets/js','assets/audio'] as $dir)mkdir(SF_ROOT.'/'.$dir,0700,true);
register_shutdown_function(static function(){
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator(SF_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as $file)if($file->isLink()||!$file->isDir())unlink($file->getPathname());else rmdir($file->getPathname());
    rmdir(SF_ROOT);
});
symlink($repo.'/api',SF_ROOT.'/api');symlink($repo.'/admin',SF_ROOT.'/admin');
file_put_contents(SF_ROOT.'/config/database.php',"<?php return ['driver'=>'sqlite','path'=>':memory:'];");
copy($repo.'/config/store.default.php',SF_ROOT.'/config/store.default.php');
require $repo.'/admin/api/bootstrap.php';
require_once $repo.'/api/vp3-music-core.php';
require_once $repo.'/api/ai.php';
require_once $repo.'/api/streaming-catalog.php';
function verify(bool $ok,string $msg):void {if(!$ok)throw new RuntimeException($msg);echo "PASS $msg\n";}
require_once $repo.'/api/runway-hero.php';
function sf_vp3_music_runtime_context(): array{return $GLOBALS['ctx'];}
$server=proc_open([PHP_BINARY,$vp3,'--serve'],[['pipe','r'],['pipe','w'],STDERR],$pipes);
try{
    $fx=json_decode((string)fgets($pipes[1]),true,32,JSON_THROW_ON_ERROR);
    if(!preg_match('~^http://127\.0\.0\.1:[0-9]+$~D',$fx['base_url']))throw new RuntimeException('Invalid loopback address');
    $ctx=['site_base_url'=>$fx['site']['origin'],'transport'=>static function($url,$method,$body,$bearer,$upload)use($fx){
        if(!str_starts_with($url,$fx['canonical_url'].'/api/'))throw new RuntimeException('Unexpected URL');
        $ch=curl_init($fx['base_url'].parse_url($url,PHP_URL_PATH));
        $headers=['Authorization: Bearer '.$bearer];
        if(!$upload)$headers[]='Content-Type: application/json';
        $json=json_encode($body,JSON_THROW_ON_ERROR);
        curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_PROXY=>'',CURLOPT_TIMEOUT=>8,
            CURLOPT_HTTPHEADER=>$headers,CURLOPT_POSTFIELDS=>$upload?
            ['request'=>$json,'audio_file'=>new CURLFile($upload['path'],$upload['mime'],'listening.wav')]:$json]);
        $reply=curl_exec($ch);
        $status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);

        return ['body'=>json_decode($reply,true,64,JSON_THROW_ON_ERROR),'status'=>$status];
    }];
    sf_vp3_music_mutate(static function(&$state)use($fx){
        $state['connection']=['provider_url'=>$fx['canonical_url'].'/api/music-provider-v1.php','origin'=>$fx['site']['origin'],
            'credential_payload'=>sf_ai_encrypt($fx['credential']),'state'=>'ready','installation_id'=>$fx['installation_id'],
            'site_id'=>$fx['site']['site_id'],'selection_revision'=>0,'recording_ids'=>[]];
    });
    $_SERVER['HTTPS']='on';
    $_SERVER['HTTP_HOST']='artist.example.com';
    $_SERVER['SCRIPT_NAME']='/api/streaming-stage.php';
    $cloud=new PDO('sqlite:'.$fx['db_path']);
    sf_db()->exec('CREATE TABLE app_meta (meta_key TEXT PRIMARY KEY,meta_value TEXT)');
    $site=sf_film_bridge_connection();
    foreach(['ready','partial','replay','review','rejected','skip','late','exhausted','paused'] as $case){
        verify(sf_film_bridge_call($site,'rehearse',['case'=>$case])===sf_film_rehearse($case),'Same rehearsal for '.$case);
    }
    verify(!$cloud->query('SELECT COUNT(*) FROM music_film_receipts_v1')->fetchColumn(),'No receipts from rehearsal');
    sf_film_bridge_schema();sf_partner_budget_schema();
    $partner=bin2hex(random_bytes(16));$revision=bin2hex(random_bytes(16));$id=bin2hex(random_bytes(16));
    $offer=['id'=>$partner,'revision'=>$revision,'funding'=>$id];
    $cloud->prepare('INSERT INTO music_film_grants_v1
        (grant_id,funding_ref,site_id,site_revision,workspace_id,partner_id,creative_revision,cap_cents,quote_cents,price_cents,expires_at,created_at)
        VALUES(?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$id,hash('sha256','isolated-fixture'),$site['site_id'],$fx['site']['revision'],1,
            $partner,$revision,120,120,95,time()+600,time()]);
    sf_db()->prepare('INSERT INTO video_vp3_funding VALUES(?,?,?,?,?,1,1,?)')->execute([$partner,$revision,$id,$site['site_id'],$site['installation_id'],time()]);
    $eligible="SELECT COUNT(*) FROM (SELECT partner_id AS id,revision FROM video_vp3_funding) p WHERE 1=1".sf_partner_funding_filter();
    verify((int)sf_db()->query($eligible)->fetchColumn()===1,'Current linked creative remains selectable');
    sf_db()->exec('UPDATE video_vp3_funding SET enabled=0');
    verify((int)sf_db()->query($eligible)->fetchColumn()===0,'Paused placements are skipped in new decisions');
    sf_db()->exec('UPDATE video_vp3_funding SET enabled=1');
    verify((int)sf_db()->query(str_replace("id,revision FROM","id,'changed' AS revision FROM",$eligible))->fetchColumn()===0,'Changed creative needs reapproval');
    foreach(['failed','ready','denied'] as $state){
        $ref=bin2hex(random_bytes(16));
        $job=['experience'=>['offer'=>$offer],'id'=>$ref,'stage'=>'writing','spent'=>0];
        sf_db()->prepare('INSERT INTO video_partner_costs(partner_id,render_id,created,state,remaining_hold,runway,input_count,output_count) VALUES(?,?,?,?,0,?,500,350)')
            ->execute([$partner,$ref,time(),$state,$state==='ready'?27:0]);
        try{
            sf_film_bridge_authorize($job);
            verify($state!=='denied','Funded '.$state);
            sf_film_bridge_authorize($job);
            $q=$cloud->query('SELECT held_cents FROM music_film_grants_v1');
            verify((int)$q->fetchColumn()===120,'Retry keeps one hold');$q->closeCursor();
        }catch(SfRunwayRejected $e){
            verify($state==='denied','Exhausted grant blocks new work');continue;
        }
        sf_film_bridge_reconcile($ref);sf_film_bridge_reconcile($ref);
        verify((int)$cloud->query('SELECT held_cents FROM music_film_grants_v1')->fetchColumn()===0,'Final receipt released');
    }
    verify((int)$cloud->query('SELECT settled_cents FROM music_film_grants_v1')->fetchColumn()===95&&
        (int)$cloud->query('SELECT COUNT(*) FROM music_film_receipts_v1')->fetchColumn()===2,'No duplicate or stranded holds');
}finally{
    fwrite($pipes[0],"\n");fclose($pipes[0]);fclose($pipes[1]);proc_close($server);
}
