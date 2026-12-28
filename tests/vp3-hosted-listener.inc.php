<?php
declare(strict_types=1);
// Runs within vp3-managed-full-copy.php --hosted after all artist audio is offline.
if(PHP_SAPI!=='cli'||!defined('SF_ROOT')||!str_starts_with(SF_ROOT,sys_get_temp_dir().'/sf-managed-vp3-'))exit;
require_once $repo.'/api/stoneward-vp3-core.php';
require_once $repo.'/api/agent-song-catalog-core.php';
require_once $repo.'/api/homeserver-music-core.php';
require_once $repo.'/api/homeserver-link-core.php';
require_once $repo.'/api/track-media-publishing.php';
require_once $repo.'/admin/api/media-song-labels.php';
require_once $cloud.'/includes/connected-stoneward-v1.php';
if(!function_exists('sf_vp3_music_runtime_context')){
    function sf_vp3_music_runtime_context():array{return $GLOBALS['ctx'];}
}
(static function(PDO $pdo,string $origin,array $tracks,array $batch):void{
    $id=array_key_first($batch);
    $blocked=static function(callable $action):bool{
        try{$action();}catch(RuntimeException){return true;}
        return false;
    };
    foreach($batch as $trackId=>$recording){
        $metadata=sf_vp3_listener_playable($origin,$trackId);
        if(!$metadata||$metadata['hosted']['recording_id']!==$recording||isset($metadata['grant'])||isset($metadata['audioUrl'])
            ||sf_vp3_listener_source($trackId)!==null)
            throw new RuntimeException('A personal listener used an incorrect playback source');
        if(!$blocked(fn()=>sf_song_catalog_source($trackId,$tracks,['id'=>1])))
            throw new RuntimeException('A hosted archive was exposed for transcription');
        $owned=[['id'=>$trackId,'can_stream'=>true,'can_download'=>true]];
        $rights=sf_hs_music_rights($owned,[],$tracks);
        if($rights[0]['can_stream']||$rights[0]['stream_provider']!=='vp3'||!$rights[0]['can_stream_vp3']
            ||$rights[0]['vp3_source_path']!=='/api/homeserver-audio.php?id='.rawurlencode($trackId).'&source=vp3'
            ||!$blocked(fn()=>sf_hs_music_audio_reference(1,$trackId,$owned,$tracks)))
            throw new RuntimeException('A legacy stream was exposed');
        $master=$tracks[$trackId]['private_master_audio']??null;
        if($master){
            if(sf_hs_music_audio_reference(1,$trackId,$owned,$tracks,true)!==$master)
                throw new RuntimeException('A paid download entitlement was lost');
        }elseif($rights[0]['can_download']||!$blocked(fn()=>sf_hs_music_audio_reference(1,$trackId,$owned,$tracks,true)))
            throw new RuntimeException('A streaming copy became downloadable');
    }
    managedCheck(true,'43 listener sources stay on VP3, transcription and legacy HomeServer reads are blocked, paid masters remain separate');

    $issued=sf_homeserver_link_issue(1,'fan.library.read','admin');
    $authorization='Bearer '.$issued['token'];
    $fan=sf_homeserver_bearer($authorization,'fan.library.read');
    $library=[['source_order_id'=>'paid','item_type'=>'track','item_key'=>$id]];
    $orders=['paid'=>['user_id'=>$fan,'payment'=>['status'=>'paid'],'quote'=>['items'=>[['type'=>'track','track_id'=>$id]]]]];
    $paid=sf_homeserver_owned_tracks($fan,$library,$orders,$tracks);
    $foreign=sf_homeserver_owned_tracks(2,$library,$orders,$tracks);
    $orders['paid']['status']='refunded';
    $refunded=sf_homeserver_owned_tracks($fan,$library,$orders,$tracks);
    $noStream=[['id'=>$id,'can_download'=>true,'can_stream'=>false]];
    managedCheck($fan===1&&$blocked(fn()=>sf_hs_music_hosted_source(2,$id,$foreign,$tracks))
        &&$blocked(fn()=>sf_hs_music_hosted_source(1,$id,$refunded,$tracks))
        &&$blocked(fn()=>sf_hs_music_hosted_source(1,$id,$noStream,$tracks))
        &&!sf_hs_music_rights($noStream,[],$tracks)[0]['can_stream_vp3'],
        'HomeServer typed streams require an owned, paid song with streaming rights');
    $reply=sf_hs_music_hosted_source($fan,$id,$paid,$tracks);
    $src=$reply['source'];
    $begin=provider_playback_test_begin($GLOBALS['site'],$batch[$id]);
    $begin['play_id']=$src['play_id'];$begin['hosted_grant']=$src['hosted_grant'];
    $http=$GLOBALS['http'];
    $ticket=$http('/api/music-provider-v1.php',$begin,null,null,true)['body'];
    $streamed=$http(substr($ticket['media']['url'],strlen($GLOBALS['fx']['canonical_url'])),null,null,null,true);
    managedCheck($reply['origin']===$origin&&$src['mode']==='full'&&$src['kind']==='vp3'
        &&!str_contains(json_encode($reply,JSON_THROW_ON_ERROR),'sfhs_')
        &&$streamed['status']===200&&hash_equals($tracks[$id]['vp3_hosted']['sha256'],hash('sha256',$streamed['body'])),
        'An opted-in HomeServer receives only a site-scoped VP3 grant and streams the full verified recording');
    $linkId=sf_homeserver_link_owner($fan)[0]['id'];
    managedCheck(sf_homeserver_link_revoke($fan,$linkId)&&$blocked(fn()=>sf_homeserver_bearer($authorization,'fan.library.read')),
        'Revoked HomeServer links cannot request another hosted stream');

    $mediaAudit=sf_media_completeness();
    $assetId=(int)$tracks[$id]['media_primary_asset'];
    $label=sf_admin_audio_labels([sf_media_asset($assetId)],[])[0];
    $links=sf_media_links('track',$id);
    $linkId=(int)array_column($links,null,'asset_id')[$assetId]['id'];
    managedCheck(!array_intersect(array_column($mediaAudit['broken'],'asset_id'),array_column($tracks,'media_primary_asset'))
        &&!empty($label['vp3_archive'])&&sf_track_media_publication_status($id)['vp3_hosted']
        &&$blocked(fn()=>sf_media_catalog_authorized_asset(sf_media_asset($assetId),1))
        &&$blocked(fn()=>sf_media_publish_track_audio($id,$linkId)),
        'Admin Media excludes retained songs from broken-file checks, local previews and relinking');

    // A loopback listener transport exercises VP3 encryption, discovery, permissions, selectors
    // and actual site grant issuance. Only the listener exchange is simulated.
    if(!str_starts_with(STONEFELLOW_ROOT,sys_get_temp_dir().'/vp3-song-publish-'))throw new RuntimeException('Invalid VP3 fixture');
    if(!is_dir(ai_private_dir()))mkdir(ai_private_dir(),0700,true);
    if(!is_file(ai_master_key_file()))
        file_put_contents(ai_master_key_file(),'<?php return '.var_export(base64_encode(random_bytes(32)),true).';');
    vp3_stoneward_schema_v1($pdo);
    $identity=['ok'=>true,'schema'=>SF_VP3_LISTENER_SCHEMA,'origin'=>$origin,'instanceId'=>music_song_metadata_v1_uuid(),
        'connectionId'=>bin2hex(random_bytes(16))];
    $token='sw2_'.substr(bin2hex(random_bytes(24)),0,43);
    $request=static function(?array $args=null,?string $bearer=null)use($origin,$identity,$token):array{
        if(!$args)return $identity+['capabilities'=>[SF_VP3_HISTORY,SF_VP3_PLAY,SF_VP3_QUEUE],'siteName'=>'Fixture'];
        $action=$args['action'];unset($args['action']);
        if($action==='exchange')return $identity+['accessToken'=>$token,'tokenType'=>'Bearer','scopes'=>[SF_VP3_HISTORY]];
        if($bearer!==$token)throw new RuntimeException('Missing personal grant');
        $data=match($action){
            SF_VP3_PLAY=>sf_vp3_listener_play(['origin'=>$origin],$args,time()),
            SF_VP3_QUEUE=>sf_vp3_listener_queue($origin,$args),
        };
        return $identity+['asOf'=>gmdate('c'),'data'=>$data];
    };
    $link=vp3_stoneward_connect_v1($pdo,11,$origin,'swlink_'.str_repeat('t',43),'Fixture',$request);
    $connection=vp3_stoneward_connection_v1($pdo,11,$link['id']);
    $playback=vp3_stoneward_playable_v1($pdo,11,$link['id'],['publicTrackId'=>$id],$request);
    $queue=vp3_stoneward_catalog_queue_v1($pdo,11,$link['id'],$id,$request);
    $safe=json_encode([$playback,$queue],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    foreach(['hosted_grant','audioUrl','api/media.php','api/stoneward-vp3-audio.php','ticket=', $token,$connection['token_ciphertext']] as $secret)
        if(str_contains($safe,$secret))throw new RuntimeException('A playback descriptor leaked a credential or local URL');
    managedCheck(count($queue)===3&&vp3_stoneward_playback_track_id_v1($playback)===$id
        &&str_starts_with($playback['url'],VP3_STONEWARD_HOSTED_PATH.'?track_id='),
        'Listener Chat and all recommendations receive signed first-party URLs only');
    parse_str(parse_url($playback['url'],PHP_URL_QUERY),$params);
    $play=$params['play'];
    $binding=vp3_stoneward_hosted_verify_v1($connection,$id,$play,time());
    managedCheck($blocked(fn()=>vp3_stoneward_connection_v1($pdo,12,$connection['id']))
        &&$blocked(fn()=>vp3_stoneward_hosted_verify_v1(['owner_user_id'=>12]+$connection,$id,$play,time()))
        &&$blocked(fn()=>vp3_stoneward_hosted_verify_v1($connection,$id.'b',$play,time()))
        &&$blocked(fn()=>vp3_stoneward_hosted_verify_v1($connection,$id,$play,time()+7201))
        &&$blocked(fn()=>vp3_stoneward_hosted_verify_v1(['token_ciphertext'=>'changed']+$connection,$id,$play,time())),
        'Wrong owner, song changes, expiry and listener replacement invalidate Chat URLs');
    $ticket=vp3_stoneward_hosted_ticket_v1($pdo,11,$connection,$id,$binding,$request);
    managedCheck($ticket['expires']>time()&&$blocked(fn()=>music_provider_v1_media($pdo,$ticket['ticket'],['origin'=>$origin])),
        'A Chat media ticket is unusable as a public site ticket');
    $full=null;
    foreach([['HEAD',''],['GET',''],['GET','bytes=7-17'],['GET','bytes=-17'],['GET','bytes=0-3'],['GET','']] as [$method,$range]){
        $media=music_provider_v1_media($pdo,$ticket['ticket'],['hosted_audience'=>'chat','range'=>$range,'method'=>$method]);
        $plan=$media['range'];$sent='';
        if($method==='GET'){
            if(fseek($media['handle'],$plan['start'])!==0)throw new RuntimeException('Unable to seek in a Chat stream');
            $sent=stream_get_contents($media['handle'],$plan['length']);
            $full??=$sent;
            if($sent!==substr($full,$plan['start'],$plan['length']))throw new RuntimeException('Chat range returned incorrect audio');
        }
        if(is_resource($media['handle']??null))fclose($media['handle']);
        music_provider_v1_delivery_record($pdo,$media,$method,$plan['status'],strlen($sent));
    }
    managedCheck(hash_equals($tracks[$id]['vp3_hosted']['sha256'],hash('sha256',$full)),
        'Chat HEAD, full playback, forward seek, suffix seek, rewind and replay match the hosted original');
    $metadata=vp3_stoneward_hosted_authorize_v1($pdo,11,$connection,$id,$binding,false,$request);
    $revoked=static fn(?array $body=null)=>$body?['ok'=>false]:$request();
    $changed=static function(?array $body=null,?string $bearer=null)use($request):array{
        $reply=$request($body,$bearer);
        if($body)$reply['data']['track']['hosted']['mode']='preview';
        return $reply;
    };
    managedCheck(!isset($metadata['grant'])
        &&$blocked(fn()=>vp3_stoneward_hosted_authorize_v1($pdo,11,$connection,$id,$binding,false,$revoked))
        &&$blocked(fn()=>vp3_stoneward_hosted_authorize_v1($pdo,11,$connection,$id,$binding,false,$changed)),
        'Seeking rechecks remote listener consent and preview policy without creating another grant');
    $pdo->prepare('DELETE FROM vp3_stoneward_connections_v1 WHERE id=?')->execute([$link['id']]);
    managedCheck($blocked(fn()=>vp3_stoneward_hosted_ticket_v1($pdo,11,$connection,$id,$binding,$request)),
        'Disconnected listeners cannot reopen a signed stream');
})($pdo,$origin,$tracks,$batch);
