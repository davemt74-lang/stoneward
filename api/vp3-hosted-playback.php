<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/vp3-music-reference.php';
require_once __DIR__.'/vp3-music-core.php';

/** Mint one short-lived play for a previously authorized, private catalog row.
 * Only VP3 knows the byte ranges of the guest rendition. Never touch the retained audio. */
function sf_vp3_hosted_playback_source(array $track,array $state,array $descriptor,bool $preview,array $context=[],string $audience='site',bool $siteTest=false): array {
    $binding=$track['vp3_hosted']??null;
    $c=$state['connection']??null;
    $deny=static fn()=>sf_vp3_music_fail('source_unavailable','This VP3 recording is unavailable.',404);
    if(!is_array($binding)||!is_array($c)||($c['state']??null)!=='ready'||!sf_vp3_hosting_matches($binding,$c)
        ||!in_array($binding['recording_id']??null,$c['recording_ids']??[],true)
        ||in_array($binding['recording_id']??null,$c['unavailable_ids']??[],true)
        ||!isset($binding['site_revision'],$binding['workspace_id'])
        ||isset($state['hosting_pending'][$c['installation_id'].':'.($binding['recording_id']??'')])
        ||($descriptor['kind']??null)!=='vp3'||!in_array($audience,['site','chat'],true)
        ||($descriptor['provider_api']??null)!==($c['provider_url']??'')
        ||!sf_vp3_v2_hex($binding['sha256']??null))$deny();
    foreach(['installation_id','site_id','recording_id'] as $key){
        if(($descriptor[$key]??null)!==sf_vp3_music_uuid($binding[$key]??null))$deny();
        if($key!=='recording_id'&&($c[$key]??null)!==$descriptor[$key])$deny();
    }
    $mode=$preview?'preview':'full';
    $input=['action'=>'hosted.grant','installation_id'=>$c['installation_id'],'origin'=>$c['origin'],
        'recording_id'=>$descriptor['recording_id'],'asset_id'=>sf_vp3_music_uuid($binding['asset_id']??null),
        'sha256'=>$binding['sha256'],'mode'=>$mode,'expected_site_revision'=>$binding['site_revision'],
        'expected_workspace_id'=>$binding['workspace_id']];
    if($audience==='chat')$input['audience']='chat';
    // A server-side role check can mark a test. No account identifier is sent.
    if($siteTest&&!$preview&&$audience==='site')$input['site_test']=true;
    // The paired integration harness can supply the same server-side transport as catalog requests.
    if(!$context&&function_exists('sf_vp3_music_runtime_context'))$context=sf_vp3_music_runtime_context();
    $reply=sf_vp3_music_backend($c,$input,$context);
    sf_vp3_music_validate_site($reply,$c);
    $now=(int)floor(microtime(true)*1000);
    if(($reply['site']['workspace_id']??null)!==$binding['workspace_id']||$reply['site']['revision']!==$binding['site_revision']
        ||$reply['site']['selection_revision']<$c['selection_revision']||($reply['installation_id']??null)!==$c['installation_id']||($reply['mode']??null)!==$mode
        ||($reply['recording_id']??null)!==$input['recording_id']||($reply['asset_id']??null)!==$input['asset_id']
        ||!sf_vp3_v2_hex($reply['sha256']??null)||(!$preview&&!hash_equals($binding['sha256'],$reply['sha256']))
        ||!is_int($reply['byte_size']??null)||$reply['byte_size']<1||$reply['byte_size']>64*1024*1024
        ||!in_array($reply['mime']??null,['audio/mpeg','audio/wav','audio/x-wav','audio/vnd.wave'],true)
        ||!is_int($reply['expires_ms']??null)||$reply['expires_ms']<=$now||$reply['expires_ms']>$now+180000
        ||!is_string($reply['hosted_grant']??null)||!preg_match('/^mhg1\.[A-Za-z0-9_-]{1,1600}\.[a-f0-9]{64}$/D',$reply['hosted_grant']))$deny();
    sf_vp3_music_uuid($reply['play_id']??null);
    // A strict allowlist keeps local recovery data, credentials and the site's private state out of the response.
    return array_intersect_key($descriptor,array_flip(['kind','provider_api','installation_id','site_id','recording_id']))+
        array_intersect_key($reply,array_flip(['play_id','hosted_grant','asset_id','mode','sha256','byte_size','mime']));
}

/** Canvas and Jukebox call this only for a play, after checking scene or session scope.
 * Catalog and queue listings carry public identity only, never a playable grant. */
function sf_vp3_authorize_playable(array $playable,bool $preview,bool $siteTest=false): array {
    $track=sf_canvas_audio_public_track($playable['track_id']);
    if(!$track)sf_vp3_music_fail('source_unavailable','This recording is unavailable.',404);
    if(!sf_track_is_vp3_hosted($track)){
        if($preview)sf_vp3_music_fail('sign_in_required','Sign in to play this provider recording.',403);
        return $playable['source'];
    }
    $state=sf_vp3_music_read_state();
    $descriptor=sf_vp3_music_source_for_track($track,$state);
    if(!$descriptor||$descriptor!==$playable['source'])sf_vp3_music_fail('source_unavailable','This recording is unavailable.',404);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    return sf_vp3_hosted_playback_source($track,$state,$descriptor,$preview,siteTest:$siteTest);
}
