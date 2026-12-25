<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

function sf_stream_schedules(): array {
    $rows=json_decode((string)@file_get_contents(SF_ROOT.'/data/releases.json'),true);
    if(!is_array($rows))return [];
    return array_filter($rows,static fn($r)=>is_array($r)&&($r['state']??'')==='scheduled'&&!empty($r['stream_page']['enabled']));
}

// A countdown is a public announcement, never permission to publish a recording.
function sf_stream_announcement(array $release): ?array {
    $p=$release['stream_page']??null;
    if(!is_array($p)||($p['enabled']??false)!==true||($release['state']??'')!=='scheduled'
        ||empty($p['instant'])||empty($release['id']))return null;
    $id=(string)$release['id'];
    $songs=[];
    foreach($p['songs']??[] as $s){
        $url='';
        if(!empty($s['clip']))$url='api/release-preview.php?release='.rawurlencode($id).'&clip='.rawurlencode($s['clip']);
        $songs[]=['title'=>$s['title'],'audio'=>$url,'duration'=>(int)($s['duration']??0)];
    }
    return ['id'=>$id,'title'=>(string)$release['title'],'type'=>(string)($release['type']??'single'),
        'artwork'=>($p['cover']??'')?:($release['artwork']['cover']??''),'profile'=>$p['profile']??'',
        'artist'=>$p['artist']??'Stonefellow','note'=>$p['note']??'','instant'=>(int)$p['instant'],
        'zone'=>$p['zone'],'songs'=>$songs];
}

function sf_stream_announcements(): array {
    $out=[];
    foreach(sf_stream_schedules() as $row){
        $page=sf_stream_announcement($row);
        if($page)$out[]=$page;
    }
    usort($out,static fn($a,$b)=>$a['instant']<=>$b['instant']);
    return $out;
}

function sf_stream_spotlight(): array {
    $data=json_decode((string)@file_get_contents(SF_ROOT.'/data/streaming-features.json'),true);
    return ['track'=>(string)($data['track']??''),'album'=>(string)($data['album']??'')];
}

function sf_stream_clip_allowed(array $asset): bool {
    $id=(int)($asset['id']??0);
    if($id<1||($asset['category']??'')!=='audio'||!in_array($asset['extension']??'',['mp3','wav','wave'],true)
        ||sf_media_protected_master_asset($id))return false;
    foreach(sf_catalog() as $track){
        if((int)($track['media_private_master_asset']??0)===$id)return false;
    }
    return true;
}
