<?php
declare(strict_types=1);
// php tests/vp3-managed-full-copy.php /path/to/matching/VP3
// Real managed Stoneward intake, Connect approval, multipart upload and media playback.
// All files and databases are disposable. Only the loopback VP3 server receives requests.
if(PHP_SAPI!=='cli')exit;
ini_set('zend.exception_ignore_args','1');
$cloud=realpath($argv[1]??dirname(__DIR__,2).'/vp3');
if(!$cloud||!is_file($cloud.'/includes/music-connect-v2.php'))throw new RuntimeException('Pass the matching VP3 Cloud checkout.');
$repo=dirname(__DIR__);
define('SF_ROOT',sys_get_temp_dir().'/sf-managed-vp3-'.bin2hex(random_bytes(8)));
foreach(['data','config','assets/js','storage/media'] as $dir)mkdir(SF_ROOT.'/'.$dir,0700,true);
register_shutdown_function(static function(){
    $all=new RecursiveIteratorIterator(new RecursiveDirectoryIterator(SF_ROOT,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($all as $file)if($file->isLink()||!$file->isDir())unlink($file->getPathname());else rmdir($file->getPathname());
    rmdir(SF_ROOT);
});
symlink($repo.'/api',SF_ROOT.'/api');
symlink($repo.'/admin',SF_ROOT.'/admin');
copy($repo.'/config/store.default.php',SF_ROOT.'/config/store.default.php');
file_put_contents(SF_ROOT.'/config/database.php',"<?php return ['driver'=>'sqlite','path'=>':memory:'];");
require $repo.'/admin/api/bootstrap.php';
require_once $repo.'/api/media-catalog-intake.php';
require_once $repo.'/api/vp3-music-export-source.php';
require_once $repo.'/api/vp3-catalog-sync.php';

function managedCheck(bool $ok,string $message):void {
    if(!$ok)throw new RuntimeException('FAIL '.$message);
    echo "PASS $message\n";
}
function managedReject(callable $call,string $code):void {
    try{$call();}
    catch(SfVp3MusicException $e){
        if($e->publicCode===$code)return;
        throw new RuntimeException("Expected $code, got ".$e->publicCode);
    }
    throw new RuntimeException("Expected $code");
}
function managedAudio(int $n,int $seconds):array {
    // Unique lengths give the fixture recordings different digests without using real songs.
    $size=16000*$seconds+2*$n;
    $path='storage/media/fixture-'.$n.'.wav';
    file_put_contents(SF_ROOT.'/'.$path,pack('a4Va4a4VvvVVvva4V','RIFF',$size+36,'WAVE','fmt ',16,1,1,8000,16000,2,16,'data',$size).str_repeat("\0",$size));
    return sf_media_register_existing_file($path,'fixture-'.$n.'.wav');
}
function managedCandidate(int $n,array $source,?array $master=null):array {
    $draft=['request_key'=>substr(hash('sha256','request-'.$n),0,32),'payload_hash'=>hash('sha256','draft-'.$n),
        'title'=>'Managed song '.$n,'release'=>'Local collection','year'=>2026,
        'words_by'=>'Writer','music_by'=>'Composer','artist_display'=>'Test artist','master_owner'=>'Owner',
        'composition_owner'=>'Owner','genre'=>'Acoustic','isrc'=>'','release_date'=>'','explicit'=>false,
        'pod_eligible'=>true,'digital_purchase_enabled'=>true,'template_metadata'=>['price'=>3.5]];
    $row=sf_media_catalog_candidate($draft,$source,$master,null);
    sf_media_attach((int)$source['id'],'track',$row['id'],'primary_audio',['public_visible'=>true,'download_allowed'=>false]);
    if($master)sf_media_attach((int)$master['id'],'track',$row['id'],'master_audio',['public_visible'=>false,'download_allowed'=>false]);
    return $row;
}
$db=sf_db();
$db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, role TEXT, status TEXT)");
$db->exec("INSERT INTO users VALUES (1,'admin','active')");
$singles=[];
for($n=1;$n<=42;$n++){
    $public=managedAudio($n,5);
    if($n===1)$firstAsset=$public;
    $single=managedCandidate($n,$public);
    if($single['audio_publishing_mode']!=='preview_only'||!$single['public_visible']||$single['state']!=='published'
        ||!empty($single['private_master_audio'])||$single['digital_purchase_enabled']||$single['podEligible'])
        throw new RuntimeException('Unexpected managed single-file intake contract.');
    $singles[]=$single;
}
$mapping=in_array('--mapping',$argv,true);
if($mapping){
    function managedImage(int $n):string{
        $chunk=static fn($kind,$data)=>pack('N',strlen($data)).$kind.$data.pack('N',crc32($kind.$data));
        return "\x89PNG\r\n\x1a\n".$chunk('IHDR',pack('NNCCCCC',8,8,8,2,0,0,0))
            .$chunk('IDAT',gzcompress(str_repeat("\0".str_repeat(chr($n)."\x34\x56",8),8))).$chunk('IEND','');
    }
    mkdir(SF_ROOT.'/assets/images/catalog',0700,true);
    file_put_contents(SF_ROOT.'/assets/images/catalog/album.png',managedImage(25));
    file_put_contents(SF_ROOT.'/storage/media/direct.png',managedImage(80));
    $art=sf_media_register_existing_file('storage/media/direct.png','direct.png');
    sf_media_attach((int)$art['id'],'track',$singles[0]['id'],'primary_artwork',['public_visible'=>true]);
    $singles[0]['artwork']=sf_media_managed_url($art,'large');
    $singles[0]['story']='A public description.';
    foreach([0,1] as $n)$singles[$n]['release_id']='album-a';
    $releases=[['id'=>'album-a','title'=>'Mapped release','state'=>'published','public_visible'=>true,
        'release_date'=>'2024-02-29','description'=>'Our album description','genre'=>'Folk','type'=>'album',
        'artwork'=>['cover'=>'assets/images/catalog/album.png'],'track_ids'=>[$singles[1]['id'],$singles[0]['id']]]];
}
$track=$singles[0];
$legacy=managedCandidate(43,managedAudio(43,5),managedAudio(143,5));
$db->prepare('UPDATE media_assets SET duration_seconds=0 WHERE id IN (?,?)')->execute([$legacy['media_primary_asset'],$legacy['media_private_master_asset']]);
$explicitPreview=['public_stream_kind'=>'preview']+managedCandidate(44,managedAudio(44,5));
$short=managedCandidate(45,managedAudio(45,3),managedAudio(145,20));
$broken=managedCandidate(46,managedAudio(46,5));
$db->prepare('UPDATE media_links SET public_visible=0 WHERE asset_id=?')->execute([$broken['media_primary_asset']]);
$masterAlias=['audio'=>$short['private_master_audio'],'media_primary_asset'=>$short['media_private_master_asset']]+managedCandidate(47,managedAudio(47,5));
$embargoed=['release_date'=>'2099-01-01']+managedCandidate(48,managedAudio(48,5));
$territory=['territories'=>['US']]+managedCandidate(49,managedAudio(49,5));
$invalid=[$explicitPreview,$short,$broken,$masterAlias,$embargoed,$territory];
$catalog=[...$singles,$legacy,...$invalid];
sf_write_json(SF_ROOT.'/data/catalog.json',$catalog);
sf_write_json(SF_ROOT.'/data/releases.json',$releases??[]);
managedCheck(count(sf_streaming_catalog(false)['tracks'])>=42,'42 managed single-file songs are published in the public catalog');
$server=proc_open([PHP_BINARY,$cloud.'/tests/music-provider-publish-v1.php','--serve'],[['pipe','r'],['pipe','w'],STDERR],$pipes);
try{
    $fx=json_decode((string)fgets($pipes[1]),true,32,JSON_THROW_ON_ERROR);
    if(!preg_match('~^http://127\.0\.0\.1:[0-9]+$~D',$fx['base_url']))throw new RuntimeException('Expected loopback');
    define('STONEFELLOW_ROOT',dirname($fx['db_path']));
    putenv('MUSIC_LISTENING_TEST_DB='.$fx['db_path']);
    define('MUSIC_PROVIDER_PLAYBACK_TEST_LIBRARY_ONLY',true);
    require $cloud.'/tests/music-provider-playback-v1.php';
    require_once $cloud.'/includes/music-site-connect-v1.php';
    $pdo=db();
    music_connect_install($pdo);
    // Both modes need a private owner feed before a review can be cleared.
    $installOwnerFeed=static function()use($pdo,$cloud):void{
        require_once $cloud.'/includes/music-hosting-activity-v1.php';
        $pdo->exec('CREATE TABLE chat_conversations(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INT,user_agent_id INT,is_shared INT)');
        $pdo->exec('INSERT INTO chat_conversations(user_id,user_agent_id,is_shared) VALUES(11,NULL,1),(11,NULL,0)');
        $pdo->exec('CREATE TABLE chat_messages(id INTEGER PRIMARY KEY AUTOINCREMENT,conversation_id INT,user_id INT NULL,role TEXT,message TEXT,context_json TEXT,created_at DATETIME)');
    };
    if($mapping)$installOwnerFeed();
    $origin='https://managed.example.com';
    $uploads=0;$albumTransfers=0;
    $http=static function(string $path,?array $body=null,?string $token=null,?array $upload=null,bool $public=false)use($fx,$origin):array {
        $ch=curl_init($fx['base_url'].$path);
        $headers=[];
        if($public)$headers[]='Origin: '.$origin;
        if($token)$headers[]='Authorization: Bearer '.$token;
        if($body){
            $payload=json_encode($body,JSON_THROW_ON_ERROR);
            if(!$upload)$headers[]='Content-Type: application/json';
            curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$upload?
                sf_vp3_music_multipart($payload,$upload):$payload]);
        }
        curl_setopt_array($ch,[CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>true,CURLOPT_PROXY=>'',CURLOPT_TIMEOUT=>12]);
        $reply=curl_exec($ch);
        $status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
        if(!is_string($reply))throw new RuntimeException('Loopback transport failed '.curl_error($ch));
        if(str_starts_with($path,'/api/music-provider-media-v1.php?'))return ['status'=>$status,'body'=>$reply];
        $data=json_decode($reply,true,64,JSON_THROW_ON_ERROR);
        if($status!==200)throw new RuntimeException(($body['action']??'discovery').' returned HTTP '.$status.' '.($data['code']??''));
        return ['status'=>$status,'body'=>$data];
    };
    $ctx=['site_base_url'=>$origin,'transport'=>static function($url,$method,$body,$token,$upload)use($http,$fx,&$uploads,&$albumTransfers){
        if(!str_starts_with($url,'https://vp3.me/api/'))throw new RuntimeException('Unexpected provider');
        if(isset($upload['path']))$uploads++;
        if(isset($upload['album_cover_file']))$albumTransfers++;
        $reply=$http(parse_url($url,PHP_URL_PATH),$body,$token,$upload);
        // The disposable provider advertises vp3.example.com. The real Stoneward client pins vp3.me.
        if($method==='GET'&&$reply['body']['api_url']===$fx['canonical_url'].'/api/music-provider-v1.php')
            $reply['body']['api_url']=SF_VP3_CONNECT_PROVIDER;
        if(isset($reply['body']['items'])){
            foreach($reply['body']['items'] as &$item)foreach(['artwork','album_artwork'] as $field){
                if(isset($item[$field]['url']))$item[$field]['url']=str_replace($fx['canonical_url'].'/api/','https://vp3.me/api/',$item[$field]['url']);
            }
            unset($item);
        }
        return $reply;
    }];
    $post=static fn($action,$args=[])=>sf_vp3_music_action(['action'=>$action,
        'expected_revision'=>sf_vp3_music_read_state()['revision']]+$args,1,$ctx);
    $pair=$post('pair_start');
    parse_str(parse_url($pair['approval_url'],PHP_URL_QUERY),$query);
    $request=music_site_connect_v1_start($query,time());
    $review=music_site_connect_v1_review($pdo,['id'=>11,'role'=>'customer'],$request,music_provider_v1_now());
    music_site_connect_v1_approve($pdo,11,$review,['form_id'=>$review['form_id'],'action'=>'connect',
        'workspace_id'=>'1','confirm'=>'1','publish'=>'1']);
    $site=$post('pair_poll',['pair_id'=>$pair['pair_id']])['connection'];
    $list=$post('publish_catalog');
    managedCheck($site['security']==='standard'&&$list['enabled'],'Standard manager approval permits publishing with no inbound verification');
    $shown=array_column($list['tracks'],null,'track_id');
    if($mapping){
        $a=$shown[$singles[0]['id']];$b=$shown[$singles[1]['id']];
        managedCheck($list['catalog_sync']===1&&$a['track_number']===2&&$b['track_number']===1&&$a['album']===$b['album']
            &&$a['album']['title']==='Mapped release'&&$a['artwork_source']==='song'&&$b['artwork_source']==='album'
            &&$b['artwork']===$a['album']['artwork']&&$b['artwork']!==$a['artwork'],'Direct song art and album fallback follow the saved release order');
    }
    $excluded=array_column($list['excluded']??[],null,'track_id');
    foreach([...$singles,$legacy] as $song){
        $item=$shown[$song['id']]??null;
        if(($item['requires_full_confirmation']??false)!==true||$item['title']!==$song['title']||!isset($item['revision']))
            throw new RuntimeException('Missing review candidate '.$song['title']);
    }
    managedCheck(count($shown)===43,'All singles and an unclassified split with missing duration metadata need full-copy confirmation');
    foreach($invalid as $song){
        $item=$excluded[$song['id']]??null;
        if(!is_string($item['reason']??null)||trim($item['reason'])===''||$item['title']!==$song['title']||$item['release']!==$song['release']
            ||isset($shown[$song['id']]))throw new RuntimeException('Expected exclusion reason for '.$song['title']);
    }
    $json=json_encode($list,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
    foreach(['api/media.php','storage/media','fixture-',$firstAsset['uuid'],'sha256',$short['private_master_audio']] as $sensitive)
        if(str_contains($json,$sensitive))throw new RuntimeException('Exposed private media details');
    managedCheck(count($excluded)===count($invalid),'Explicit previews, short files, inactive links, protected masters, embargoes and territory restrictions have safe reasons');
    $input=['confirmed'=>true,'track_id'=>$track['id'],'revision'=>$shown[$track['id']]['revision']];
    managedReject(fn()=>$post('publish',$input),'confirmation_required');
    foreach([false,1,'true'] as $flag)
        managedReject(fn()=>$post('publish',$input+['full_copy_confirmed'=>$flag]),'confirmation_required');
    managedReject(fn()=>$post('publish',['track_id'=>$legacy['id'],'revision'=>$shown[$legacy['id']]['revision']]+$input),'confirmation_required');
    managedReject(fn()=>$post('publish',['revision'=>str_repeat('0',64),'full_copy_confirmed'=>true]+$input),'song_changed');
    foreach($invalid as $song){
        try{$post('publish',['track_id'=>$song['id'],'full_copy_confirmed'=>true]+$input);}
        catch(SfVp3MusicException $e){continue;}
        throw new RuntimeException('Manual approval bypassed an exclusion.');
    }
    managedCheck(!$uploads,'Missing consent, excluded files and stale reviews never upload');
    sf_rights_ensure_schema();
    $db->prepare("INSERT INTO rights_works (id,track_id,title,created_at,updated_at) VALUES (1,?,?,'2026','2026')")->execute([$track['id'],$track['title']]);
    $db->exec("INSERT INTO rights_parties (id,name,created_at,updated_at) VALUES (1,'Owner','2026','2026')");
    foreach(['composition','master'] as $kind)
        $db->exec("INSERT INTO rights_splits (work_id,party_id,split_type,percent_bp,created_at,updated_at) VALUES (1,1,'$kind',10000,'2026','2026')");
    $rights=sf_rights_work($track['id']);
    $inventory=$post('sync_inventory');
    $inventoryById=array_column($inventory['items'],null,'id');
    managedCheck(!empty($rights['readiness']['ready'])&&($inventoryById[$track['id']]['eligible']??null)===false
        &&($inventoryById[$legacy['id']]['eligible']??null)===false,
        'Even a rights-cleared single cannot be automatically published');
    $preview=$post('sync_preview',['mode'=>'all','excluded'=>[],'version'=>$inventory['version']]);
    $policy=$post('sync_configure',['mode'=>'all','confirmed'=>true,'version'=>$preview['version'],'review'=>$preview['review']]);
    $sync=$post('sync_run',['version'=>$policy['version']]);
    managedCheck($sync['outcome']==='idle'&&$sync['pending']===0&&!$uploads,'All-songs sync queues and sends no unconfirmed copies');
    $post('sync_configure',['mode'=>'manual','version'=>$sync['version']]);
    $verifiedSplit=sf_vp3_music_export_source($legacy['id'],true);
    managedCheck(isset($verifiedSplit['copy_review'])&&$verifiedSplit['duration_ms']>=5000
        &&$verifiedSplit['sha256']===sf_media_asset((int)$legacy['media_primary_asset'])['sha256'],
        'Approved legacy split is measured from the public file, never the private original');
    $published=$post('publish',$input+['full_copy_confirmed'=>true])['published'];
    $recording=$published['recording_id'];
    if($mapping){
        $unselected=sf_vp3_music_action(['action'=>'catalog','offset'=>0,'search'=>'Managed song 1'],1,$ctx);
        $incoming=array_column($unselected['items'],null,'recording_id')[$recording];
        $readPreview=static function($url,$bearer)use($fx){
            if(!str_starts_with($url,'https://vp3.me/api/music-provider-artwork-v1.php?'))throw new RuntimeException('Untrusted image destination');
            $ch=curl_init($fx['base_url'].substr($url,strlen('https://vp3.me')));
            curl_setopt_array($ch,[CURLOPT_PROXY=>'',CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>5,
                CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$bearer]]);
            $bytes=curl_exec($ch);
            return [curl_getinfo($ch,CURLINFO_RESPONSE_CODE),curl_getinfo($ch,CURLINFO_CONTENT_TYPE),$bytes];
        };
        foreach(['artwork'=>80,'album_artwork'=>25] as $field=>$n){
            $url=$incoming[$field]['url'];
            managedCheck(!$incoming['selected']&&str_starts_with($url,'api/vp3-music.php?action=provider_artwork&'),
                'Unselected artwork previews are private to Admin');
            parse_str(parse_url($url,PHP_URL_QUERY),$query);
            $previewContext=$ctx+['preview_transport'=>$readPreview];
            managedCheck(sf_vp3_preview_read($query,$previewContext)===['image/png',managedImage($n)],'Signed-in preview resolves the exact VP3 image');
            managedReject(fn()=>sf_vp3_preview_read(['stamp'=>str_repeat('f',64)]+$query,$previewContext),'artwork_missing');
            managedReject(fn()=>sf_vp3_preview_read($query,['preview_transport'=>fn()=>[200,'image/png','<svg/>']]+$ctx),'artwork_missing');
            managedReject(fn()=>sf_vp3_preview_read($query+['url'=>'https://invalid.example.test/'],$previewContext),'invalid_request');
        }
    }
    managedCheck($uploads===1&&$published['status']==='published'&&$post('dashboard')['stats']['linked']===0
        &&!sf_vp3_music_source_for_track($track),
        'Confirmed full copy uploads by multipart without switching playback');
    $status=sf_vp3_music_status();
    $post('import',['request_id'=>music_song_metadata_v1_uuid(),'catalog_hash'=>$status['catalog_hash'],
        'expected_selection_revision'=>$status['connection']['selection_revision'],'recording_ids'=>[$recording]]);
    $rows=sf_vp3_music_catalog_snapshot()['rows'];
    managedCheck($rows===$catalog&&$rights===sf_rights_work($track['id']),
        'Import keeps one original song, local audio, store eligibility, prices, private masters and rights unchanged');
    $stream=array_column(sf_streaming_catalog(false)['tracks'],null,'id')[$track['id']];
    managedCheck($stream['audio']===''&&($stream['audio_source']['recording_id']??null)===$recording
        &&(sf_vp3_music_source_for_track($track)['recording_id']??null)===$recording,'Local song resolves to its verified VP3 recording');
    $stale=sf_vp3_music_read_state();
    $importKey=$site['installation_id'].':'.$recording;
    unset($stale['imports'][$importKey]['copy_review']);
    managedCheck(!sf_vp3_music_source_for_track($track,$stale),'Losing the saved full-copy approval disables the VP3 link');
    $stale['imports'][$importKey]['copy_review']=$verifiedSplit['copy_review'];
    managedCheck(!sf_vp3_music_source_for_track($track,$stale),'Another song’s approval cannot activate this recording');
    require_once $repo.'/api/vp3-listening-report.php';
    $listen=static fn($fields)=>sf_vp3_listening_action(['action'=>'recovery_policy',
        'expected_revision'=>sf_vp3_music_read_state()['revision']]+$fields,1,$ctx);
    managedCheck(!$listen([])['options'][0]['enabled'],'Full-copy review never enables local recovery automatically');
    $listen(['recording_id'=>$recording,'enabled'=>true,'confirmed'=>true]);
    $liveState=sf_vp3_music_read_state();
    managedCheck(sf_vp3_recovery_source($track['id'],$liveState['imports'][$importKey])['sha256']===$firstAsset['sha256'],
        'Separate recovery approval can resolve the same listening copy');
    managedReject(fn()=>sf_vp3_recovery_source($track['id'],$stale['imports'][$importKey]),'source_changed');
    $listen(['recording_id'=>$recording,'enabled'=>false]);
    $begin=provider_playback_test_begin($site,$recording);
    $played=$http('/api/music-provider-v1.php',$begin,null,null,true)['body'];
    $url=$played['media']['url'];
    if(!str_starts_with($url,$fx['canonical_url'].'/api/music-provider-media-v1.php?ticket='))throw new RuntimeException('Unexpected playback provider');
    $audio=$http(substr($url,strlen($fx['canonical_url'])),null,null,null,true);
    managedCheck($audio['status']===200&&hash_equals($firstAsset['sha256'],hash('sha256',$audio['body'])),
        'VP3 playback returns the exact approved public listening bytes');
    managedCheck(!sf_vp3_music_source_for_track(['public_stream_kind'=>'preview']+$track)
        &&!sf_vp3_music_source_for_track(['audio'=>$short['private_master_audio']]+$track),'Preview and master substitutions invalidate the link');
    // Exercise an entire library. Keep the existing selection and verify every returned song separately.
    $batch=[$track['id']=>$recording];
    $reviewed=[...array_slice($singles,1),$legacy];
    $order=array_map(static fn($row)=>[$row['id'],$shown[$row['id']]['revision']],$reviewed);
    $reviewId=music_song_metadata_v1_uuid();
    foreach($reviewed as $index=>$candidate){
        $id=$candidate['id'];
        $info=['id'=>$reviewId,'workspace'=>1,'position'=>$index+1,'count'=>count($order)];
        if(!$index)$info['manifest']=$order;
        $reply=$post('publish',['track_id'=>$id,'revision'=>$shown[$id]['revision'],'confirmed'=>true,'full_copy_confirmed'=>true,'batch'=>$info]);
        if($index===6){
            // Simulate a tab that never received the acknowledgement for the seventh transfer.
            if(!$mapping){
                $pending=$post('publish_catalog')['manual_batch'];
                managedCheck($pending['activity_pending']&&$pending['confirmed']===7&&$pending['id']===$reviewId,
                    'Missing owner feed retains the reviewed order and all seven receipts');
                $installOwnerFeed();
            }
            $pdo->prepare('DELETE FROM music_hosting_batches_v1 WHERE batch_id=? AND slot_number=2')->execute([$reviewId]);
            $restore=$post('publish_catalog')['manual_batch'];
            $repaired=$pdo->prepare('SELECT COUNT(*) FROM music_hosting_batches_v1 WHERE batch_id=?');
            $repaired->execute([$reviewId]);
            managedCheck((int)$repaired->fetchColumn()===7&&!$restore['activity_pending'],'Missing legacy slot is repaired from the reviewed order without another upload');
            $repaired->closeCursor();
            managedCheck($restore['confirmed']===7&&$restore['remaining'][0]['position']===8&&count($restore['remaining'])===35&&$restore['id']===$reviewId,
                'After a lost response, restore only unconfirmed songs in the original review');
        }
        if($reply['published']['status']!=='published')throw new RuntimeException('Missing publication receipt');
        $batch[$id]=$reply['published']['recording_id'];
    }
    $reloaded=$post('publish_catalog');
    $q=$pdo->prepare('SELECT recording_id FROM music_hosting_batches_v1 WHERE batch_id=? ORDER BY slot_number');
    $q->execute([$reviewId]);
    managedCheck(!$reloaded['manual_batch']&&$q->fetchAll(PDO::FETCH_COLUMN)===array_slice(array_values($batch),1),
        'One receipt per reviewed slot in order on VP3 and no outstanding manual approval');
    $live=array_filter($reloaded['tracks'],static fn($t)=>($t['published']['status']??'')==='published');
    managedCheck(count(array_unique($batch))===43&&$uploads===43&&count($live)===43,
        '43 distinct recordings published once, stable after reload');
    if($mapping)managedCheck($albumTransfers===1,'The album cover is sent once across multiple songs');
    $status=sf_vp3_music_status();
    $post('import',['request_id'=>music_song_metadata_v1_uuid(),'catalog_hash'=>$status['catalog_hash'],
        'expected_selection_revision'=>$status['connection']['selection_revision'],'recording_ids'=>array_values($batch)]);
    $stats=$post('dashboard')['stats'];
    $streams=array_column(sf_streaming_catalog(false)['tracks'],null,'id');
    managedCheck($stats['linked']===43&&$stats['ready']===43&&sf_vp3_music_catalog_snapshot()['rows']===$catalog,
        '43 linked and ready for playback with the original catalog intact');
    $snapshot=$post('sync_inventory');
    $ready=array_filter($snapshot['items'],static fn($item)=>$item['ready']&&$item['linked']
        &&!$item['eligible']&&str_starts_with($item['status'],'Published'));
    managedCheck(count($ready)===43,'Song status reflects 43 manually published songs without automatic enrollment');
    foreach([...$singles,$legacy] as $candidate){
        $id=$candidate['id'];
        if($streams[$id]['audio']!==''||($streams[$id]['audio_source']['recording_id']??null)!==$batch[$id])
            throw new RuntimeException('The public player did not select the linked recording');
        $ticket=$http('/api/music-provider-v1.php',provider_playback_test_begin($site,$batch[$id]),null,null,true)['body'];
        if(!str_starts_with($ticket['media']['url'],$fx['canonical_url'].'/api/music-provider-media-v1.php?ticket='))
            throw new RuntimeException('Unexpected playback provider');
        $streamed=$http(substr($ticket['media']['url'],strlen($fx['canonical_url'])),null,null,null,true);
        $expected=sf_media_asset((int)$candidate['media_primary_asset'])['sha256'];
        if($streamed['status']!==200||!hash_equals($expected,hash('sha256',$streamed['body'])))
            throw new RuntimeException('Wrong audio in batch');
    }
    managedCheck(true,'43 of 43 VP3 streams matched the approved public audio byte for byte');
    if(in_array('--hosted',$argv,true))require __DIR__.'/vp3-inaccessible-batch.inc.php';
}finally{
    fwrite($pipes[0],"\n");fclose($pipes[0]);fclose($pipes[1]);proc_close($server);
}
