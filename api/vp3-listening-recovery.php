<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/vp3-music-core.php';

/** Local permission belongs to one site, song, recording and exact copy.
 * It is discarded on disconnect, changed audio or a new recording link. */
function sf_vp3_recovery_digest(array $state,array $source,string $trackId,?array $links=null): ?string {
    $c=$state['connection']??[];
    if(($c['state']??'')!=='ready'||$c['site_id']!==$source['site_id']||$c['installation_id']!==$source['installation_id'])return null;
    $link=($links??sf_vp3_music_local_links($state))[$trackId]??null;
    if(!empty($link['hosted'])||!empty($link['hosting_pending'])||
        array_key_exists($source['recording_id'],$c['hosting_proofs']??[]))return null;
    $digest=$link['audio_sha256']??'';
    if(($link['source']['recording_id']??null)!==$source['recording_id']||!is_string($digest)||!preg_match('/^[0-9a-f]{64}$/D',$digest))return null;
    return ($c['recovery'][$source['recording_id']]??'')===hash('sha256',$trackId.':'.$digest)?$digest:null;
}

/** Local recovery remains a separate opt-in. Reuse a saved review only for the exact imported audio. */
function sf_vp3_recovery_source(string $trackId,array $entry): array {
    require_once __DIR__.'/vp3-music-export-source.php';
    $review=$entry['copy_review']??null;
    $source=sf_vp3_music_export_source($trackId,$review!==null?true:null);
    if(($source['copy_review']??null)!==$review||$source['sha256']!==($entry['audio_sha256']??null))
        sf_vp3_music_fail('source_changed','Review this recording before enabling recovery.',409);
    return $source;
}
