<?php
declare(strict_types=1);
require_once __DIR__.'/vp3-music-reference.php';
/**
 * 84B7: a read-only, account-scoped native playback contract.
 * Physical vinyl credits never create digital access.
 */
function sf_hs_music_authorized_track(int $userId,string $trackId,array $owned,array $catalog,bool $download):array {
    if($userId<1||!preg_match('/^[A-Za-z0-9._-]{1,100}$/D',$trackId))
        throw new RuntimeException('Invalid music request.');
    $permitted=false;
    foreach($owned as $row){
        if(is_array($row)&&hash_equals((string)($row['id']??''),$trackId)
           &&!empty($row[$download?'can_download':'can_stream'])){$permitted=true;break;}
    }
    if(!$permitted)throw new RuntimeException('Music entitlement unavailable.');
    $track=$catalog[$trackId]??null;
    if(!is_array($track))throw new RuntimeException('Music master unavailable.');
    if(sf_track_is_vp3_source($track))throw new RuntimeException('VP3 streaming does not grant a local download or HomeServer master.');
    return $track;
}

/** An explicit HomeServer opt-in receives the authenticated site player's scoped grant.
 * The fan bearer stays on this server. Only the artist site's own connection contacts VP3.
 */
function sf_hs_music_hosted_source(int $userId,string $trackId,array $owned,array $catalog):array {
    $track=sf_hs_music_authorized_track($userId,$trackId,$owned,$catalog,false);
    if(!sf_track_is_vp3_hosted($track)||!function_exists('sf_seo_public_track'))
        throw new RuntimeException('Hosted stream unavailable.');
    $public=sf_seo_public_track($trackId);
    if(!$public||($public['vp3_hosted']??null)!==$track['vp3_hosted'])
        throw new RuntimeException('Hosted recording changed.');
    require_once __DIR__.'/vp3-hosted-playback.php';
    $state=sf_vp3_music_read_state();
    $descriptor=sf_vp3_music_source_for_track($public,$state);
    if(!$descriptor)throw new RuntimeException('Hosted stream unavailable.');
    $source=sf_vp3_hosted_playback_source($public,$state,$descriptor,false);
    return ['ok'=>true,'protocol'=>SF_VP3_MUSIC_PROTOCOL,'source'=>$source,'origin'=>$state['connection']['origin']];
}

function sf_hs_music_audio_reference(int $userId,string $trackId,array $owned,array $catalog,bool $download=false):string {
    $track=sf_hs_music_authorized_track($userId,$trackId,$owned,$catalog,$download);
    // The legacy HomeServer binary route cannot represent a scoped VP3 session.
    // A paid download may still resolve its explicitly published private original.
    if(sf_track_is_vp3_hosted($track)&&!$download)throw new RuntimeException('Play this recording through VP3.');
    $original=(string)($track['private_master_audio']??'');
    if($original!==''&&preg_match('/^api\\/media\\.php\\?id=M[A-F0-9]{20}$/D',$original))
        return $original;
    // Preserve previously issued 84B7 legacy streams only until a song is
    // switched to explicit preview/private-master separation.
    if(sf_track_is_vp3_hosted($track)||($track['audio_publishing_mode']??'')==='preview_master_split')
        throw new RuntimeException('A private master has not been published.');
    if(!is_string($track['audio']??null)||$track['audio']==='')
        throw new RuntimeException('Music master unavailable.');
    return $track['audio'];
}
function sf_hs_music_range(?string $header,int $size):array {
    if($size<1)throw new RuntimeException('Empty music master.');
    $start=0;$end=$size-1;$partial=false;
    if($header!==null&&$header!==''){
        if(strlen($header)>100)throw new InvalidArgumentException('Invalid music range.');
        if(preg_match('/^bytes=([0-9]+)-([0-9]*)$/D',$header,$m)){
            $start=(int)$m[1];$end=$m[2]===''?$end:min((int)$m[2],$end);
        }elseif(preg_match('/^bytes=-([0-9]+)$/D',$header,$m) && (int)$m[1]>0){
            $start=max(0,$size-(int)$m[1]);
        }else throw new InvalidArgumentException('Invalid music range.');
        if($start>$end||$start>=$size)throw new InvalidArgumentException('Music range unavailable.');
        $partial=true;
    }
    return ['start'=>$start,'end'=>$end,'length'=>$end-$start+1,'partial'=>$partial,'size'=>$size];
}
function sf_hs_music_rights(array $tracks,array $balances,array $catalog):array {
    foreach($tracks as &$track){
        $id=(string)($track['id']??'');
        $balance=(array)($balances[$id]??[]);
        $t=(array)($catalog[$id]??[]);
        if(sf_track_is_vp3_source($t)){
            $track['can_stream']=false;$track['can_download']=false;
            $track['vinyl_print_rights']=['granted'=>0,'reserved_or_used'=>0,'available'=>0,'packages'=>[]];
            continue;
        }
        if(sf_track_is_vp3_hosted($t)){
            // Legacy clients may only use the binary audio_path. New clients must ask for JSON explicitly.
            $track['can_stream_vp3']=!empty($track['can_stream'])&&function_exists('sf_track_is_public')
                &&sf_track_is_public($t)&&sf_track_has_playable_source($t)&&preg_match('/^[A-Za-z0-9._-]{1,100}$/D',$id)===1;
            if($track['can_stream_vp3'])$track['vp3_source_path']='/api/homeserver-audio.php?id='.rawurlencode($id).'&source=vp3';
            $track['can_stream']=false;
            $track['stream_provider']='vp3';
            if(empty($t['private_master_audio']))$track['can_download']=false;
        }
        $packages=[];
        if(!empty($t['podEligible']))
            foreach((array)($t['vinyl_license_packages']??[]) as $p){
                if(!is_array($p))continue;
                $count=(int)($p['licenses']??0);$price=(int)($p['price_cents']??0);
                if(in_array($count,[1,2,3,5,10],true)&&$price>=50&&$price<=100000&&!array_key_exists($count,$packages))
                    $packages[$count]=['licenses'=>$count,'price_cents'=>$price];
            }
        ksort($packages,SORT_NUMERIC);
        $track['vinyl_print_rights']=[
            'granted'=>max(0,(int)($balance['granted']??0)),
            'reserved_or_used'=>max(0,(int)($balance['reserved_or_used']??0)),
            'available'=>max(0,(int)($balance['available']??0)),
            'packages'=>array_values($packages)
        ];
    }
    unset($track);
    return $tracks;
}

/** Open a validated private media range before any headers reach the caller. */
function sf_hs_music_open_range(string $path,array $range) {
    $stream=@fopen($path,'rb');
    if($stream===false)throw new RuntimeException('Music master unavailable.');
    if(fseek($stream,(int)$range['start'],SEEK_SET)!==0){
        fclose($stream);
        throw new RuntimeException('Music range could not be opened.');
    }
    return $stream;
}
