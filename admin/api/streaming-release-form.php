<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once SF_ROOT.'/api/streaming-releases.php';
require_once SF_ROOT.'/api/media-catalog-intake.php';
require_once SF_ROOT.'/api/guest-preview.php';

function sf_stream_page_image(mixed $path): string {
    $value=trim((string)$path);
    if($value==='')return '';
    if(!preg_match('~^assets/images/catalog/[a-zA-Z0-9_-]+\.(?:png|jpg|webp)$~D',$value)||!is_file(SF_ROOT.'/'.$value))
        throw new InvalidArgumentException('Choose a saved cover or artist photo.');
    return $value;
}

function sf_stream_release_form(array $release,array $raw,array $old,int $owner): array {
    $input=$raw['stream_page']??null;
    if($input===null){
        $previous=$old['stream_page']??[];
        if(!empty($previous['enabled'])&&$release['state']==='scheduled'&&
            (($old['state']??'')!=='scheduled'||($old['release_date']??'')!==$release['release_date']))
            throw new InvalidArgumentException('Review the countdown time and preview rights in Releases before scheduling.');
        return $previous;
    }
    if(!is_array($input))throw new InvalidArgumentException('Invalid countdown settings.');
    if(!$input)return [];
    $enabled=($input['enabled']??false)===true;
    if(!$enabled&&!empty($old['stream_page'])){
        // Withdrawal must still work if a source was removed or marked as a private master.
        return ['enabled'=>false]+$old['stream_page'];
    }
    $zone=sf_clean_text($input['zone']??'America/Phoenix',80);
    $time=sf_clean_text($input['time']??'00:00',5);
    if(!in_array($zone,DateTimeZone::listIdentifiers(),true))throw new InvalidArgumentException('Select a valid time zone.');
    $when=$release['release_date'].' '.$time;
    $instant=DateTimeImmutable::createFromFormat('!Y-m-d H:i',$when,new DateTimeZone($zone));
    if($enabled&&(!$instant||$instant->format('Y-m-d H:i')!==$when))
        throw new InvalidArgumentException('Choose a release date and a valid local time for the countdown.');
    $page=['enabled'=>$enabled,'zone'=>$zone,'time'=>$time,'instant'=>$instant?$instant->getTimestamp():0,
        'cover'=>sf_stream_page_image($input['cover']??''),'profile'=>sf_stream_page_image($input['profile']??''),
        'artist'=>sf_clean_text($input['artist']??'',120)?:'Stonefellow','note'=>sf_clean_text($input['note']??'',600),'songs'=>[]];
    $items=$input['songs']??[];
    if(!is_array($items)||count($items)>50)throw new InvalidArgumentException('A release announcement accepts up to 50 songs.');
    $oldClips=[];
    foreach($old['stream_page']['songs']??[] as $song)if(!empty($song['asset_id']))$oldClips[$song['asset_id']]=$song;
    $seen=[];
    foreach($items as $item){
        $title=sf_clean_text($item['title']??'',180);
        $assetId=(int)($item['asset_id']??0);
        if(!$assetId&&$title==='')continue;
        if(!$title)throw new InvalidArgumentException('Add a song title for each preview.');
        $song=['title'=>$title];
        if($assetId){
            if(isset($seen[$assetId]))throw new InvalidArgumentException('Choose a different recording for each preview.');
            $seen[$assetId]=true;
            $asset=sf_media_asset($assetId);
            if(!$asset||!sf_stream_clip_allowed($asset))throw new InvalidArgumentException('Select a listening file. Private masters and stems cannot be previewed.');
            $asset=sf_media_catalog_authorized_asset($asset,$owner);
            $file=fopen(SF_ROOT.'/'.$asset['stored_path'],'rb');
            if(!$file)throw new InvalidArgumentException('Preview source unavailable.');
            try{
                $size=(int)fstat($file)['size'];
                $clip=$asset['extension']==='mp3'?sf_preview_mp3($file,$size):sf_preview_wav($file,$size);
            }finally{fclose($file);}
            if(!$clip)throw new InvalidArgumentException('Use a standard MP3 or PCM WAV for the preview.');
            $existing=$oldClips[$assetId]??null;
            $song+=['asset_id'=>$assetId,'sha256'=>$asset['sha256'],
                'duration'=>min(60,max(0,(int)round((float)$asset['duration_seconds']))),
                'clip'=>($existing['sha256']??null)===$asset['sha256']?$existing['clip']:bin2hex(random_bytes(16))];
        }
        $page['songs'][]=$song;
    }
    if($enabled&&$release['state']==='scheduled'&&$seen&&($input['preview_rights']??false)!==true)
        throw new InvalidArgumentException('Confirm your rights to share these previews before announcing this release.');
    return $page;
}
