<?php
declare(strict_types=1);

use VP3\Ownership\Policy;

require_once __DIR__.'/vp3-edition-store.php';
require_once __DIR__.'/vp3-music-reference.php';
require_once __DIR__.'/store-order-visibility.php';

/**
 * Status is advisory. Connect, publishing, and rehearsal never confer sales,
 * manufacturing or issuer authority, even if a provider sends those flags.
 * Only process a validated connect.status for the current site.
 */
function sf_vp3_edition_policy(array $connection=[],array $status=[]):array {
    $policy=$status['edition_policy']??null;
    $site=$status['site']??[];
    $bound=is_array($policy)&&($policy['item_type']??null)===Policy::ITEM&&($policy['issuer']??null)==='vp3'
        &&($connection['state']??null)==='ready'
        &&($connection['installation_id']??null)===($status['installation_id']??false)
        &&($connection['site_id']??null)===($site['site_id']??false)
        &&($connection['origin']??null)===($site['origin']??false)
        &&($connection['workspace_id']??null)===($site['workspace_id']??false)
        &&($connection['site_revision']??null)===($site['revision']??false)
        &&($connection['environment']??null)==='production'&&($site['environment']??null)==='production';
    $domain=$bound&&in_array($connection['security']??null,['https','dns','managed'],true)
        &&($policy['domain_verified']??null)===true&&($site['domain_verified']??true)===true
        &&is_int($site['verified_ms']??null)&&$site['verified_ms']>0;
    $publish=$bound&&($status['enabled']??null)===true&&($policy['publishing_enabled']??null)===true;
    return Policy::availability()+[
        'draft_enabled'=>$bound&&($policy['draft_enabled']??null)===true,
        'domain_verified'=>$domain,'publishing_enabled'=>$publish,
        'rehearsal_enabled'=>$domain&&$publish&&($policy['rehearsal_enabled']??null)===true,
    ];
}

/** Local metadata only. No media resolution, migration, network or issuance. */
function sf_vp3_edition_inventory(array $input):array {
    sf_vp3_music_fields($input,['action','order_id']);
    $counts=['local'=>0,'local_vp3_hosted'=>0,'imported_stream_only'=>0,
        'private_master_reference'=>0,'digital_sale_disabled'=>0,'requires_review'=>0];
    foreach(sf_vp3_music_catalog_snapshot()['rows'] as $track){
        if(!is_array($track)||!is_string($track['id']??null)||$track['id']===''){
            $counts['requires_review']++;
            continue;
        }
        if(sf_track_is_vp3_source($track)){
            $counts['imported_stream_only']++;
            continue;
        }
        $counts[sf_track_is_vp3_hosted($track)?'local_vp3_hosted':'local']++;
        if(is_string($track['private_master_audio']??null)&&trim($track['private_master_audio'])!=='')
            $counts['private_master_reference']++;
        if(array_key_exists('digital_purchase_enabled',$track)&&!$track['digital_purchase_enabled'])
            $counts['digital_sale_disabled']++;
    }
    $result=['ok'=>true,'catalog'=>$counts,'edition_policy'=>Policy::availability()];
    if(!array_key_exists('order_id',$input))return $result;
    $id=$input['order_id'];
    if(!is_string($id)||!preg_match('/^SF-[A-Z0-9-]{1,96}$/D',$id))
        sf_vp3_music_fail('invalid_order','Choose a valid order.');
    $order=sf_read_order($id);
    if(!$order||($order['id']??null)!==$id||!sf_store_customer_order_visible($order))
        sf_vp3_music_fail('order_unavailable','Customer order unavailable.',404);

    // These are the original product families, never new rights or balances.
    $lines=['digital'=>0,'print_credits'=>0,'physical'=>0,'other'=>0,'protected'=>0,'requires_review'=>0];
    foreach((array)($order['quote']['items']??[]) as $line){
        if(!is_array($line)){$lines['requires_review']++;continue;}
        $kind=Policy::protectedLine($line)?'protected':match($line['type']??null){
            'track','release'=>'digital',
            'vinyl_license_pack','album_vinyl_license_pack'=>'print_credits',
            'album_vinyl','custom_media'=>'physical',
            'merch','turntable_module'=>'other',
            default=>'requires_review'
        };
        $lines[$kind]++;
    }
    require_once __DIR__.'/kunaki-publishing-jobs.php';
    $result['order']=['lines'=>$lines,'guest'=>empty($order['user_id']),
        'requires_review'=>!array_sum($lines)||$lines['requires_review']>0
            ||sf_vp3_edition_in_quote((array)($order['quote']??[]))
            ||!sf_kunaki_live_purchase_confirmed($order)];
    return $result;
}
