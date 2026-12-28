<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/vp3-music-core.php';
require_once __DIR__.'/runway-knowledge.php';
require_once __DIR__.'/streaming-tickets.php';
function sf_vp3_artist_fields(string $origin):array {
    $settings=sf_site_settings();
    if(!empty($settings['maintenance_enabled']))return [];
    $story=sf_story_list(true,'artist_about',1)[0]??[];
    $out=['bio'=>sf_seo_excerpt((string)(($story['summary']??'')?:($story['body_text']??'')),700)];
    $photo=(string)($settings['media_artist_photo']??'');
    if(preg_match('~^/?(?:api/media\.php\?id=M[A-F0-9]{20}|assets/images/[A-Za-z0-9_/-]+\.(?:jpg|jpeg|webp|png))$~D',$photo))
        $out['photo']=$origin.'/'.ltrim($photo,'/');
    $items=[];
    foreach(sf_seo_release_rows() as $r){
        if(!is_array($r)||($r['state']??'published')!=='published'||($r['public_visible']??true)!==true||!empty($r['territories']))continue;
        $date=$r['release_date']??'';
        if($date!==''&&(!strtotime((string)$date)||strtotime((string)$date)>time()))continue;
        $items[]=sf_seo_excerpt((string)($r['title']??''),80);
        if(count($items)===5)break;
    }
    $out['releases']=implode(' · ',array_filter($items));$items=[];
    foreach(sf_live_public_shows() as $s){
        if(!sf_stream_show_is_upcoming($s,time()))continue;
        $zone=$s['timezone']??$s['venue_timezone']??$s['zone']??'America/Phoenix';
        $link=sf_stream_ticket_link((string)($s['ticket_url']??''),$origin);
        if(!$link&&!empty($s['ticket_product_id']))$link=sf_stream_ticket_product((string)$s['ticket_product_id']);
        $items[]=sf_seo_excerpt(str_replace('T',' ',$s['date']).' '.$zone.' '.($s['venue']??'').' '.($s['city']??''),140)
            .($link?' · Tickets on artist site':'');
        if(count($items)===4)break;
    }
    $out['shows']=implode(' · ',$items);$items=[];
    foreach(sf_commerce_products(true) as $product){
        if(empty($product['available'])||($product['category']??'merch')!=='merch')continue;
        $prices=$product['variants']?array_column(array_filter($product['variants'],static fn($v)=>$v['available']),'price_cents'):[$product['base_price_cents']];
        if(!$prices)continue;
        $currency=sf_store_config()['currency']??'USD';
        $items[]=sf_seo_excerpt($product['title'],80).' · '.(min($prices)!==max($prices)?'from ':'').$currency.' '.number_format(min($prices)/100,2);
        if(count($items)===5)break;
    }
    $out['merch']=implode(' · ',$items);
    $tracks=array_slice(sf_public_catalog(),0,40);$notes=sf_runway_knowledge_map($tracks);
    foreach($tracks as $t){
        $id=$t['id']??'';
        if(empty($notes[$id]['story'])||!sf_seo_public_track($id))continue;
        $out['knowledge']=sf_seo_excerpt($t['title'].' · '.$notes[$id]['story'],400);break;
    }
    return array_filter($out,static fn($v)=>$v!=='');
}
function sf_vp3_artist_admin(array $c,array $input,array $ctx):array {
    sf_vp3_music_fields($input,['action','expected_revision','fields','review','version']);
    $action=substr($input['action'],7);
    $available=$action==='withdraw'?[]:sf_vp3_artist_fields($c['origin']);
    $review=hash('sha256',sf_vp3_music_json($available));
    $send=['action'=>'artist.'.($action==='preview'?'read':$action)];
    if($action!=='preview'){
        $send['version']=sf_vp3_music_int($input['version']??null);
        if($action==='submit'){
            $fields=$input['fields']??null;
            if(!is_array($fields)||!array_is_list($fields)||!$fields||!is_string($input['review']??null)||!hash_equals($review,$input['review']))
                sf_vp3_music_fail('artist_changed','Refresh and review the current public fields.',409);
            foreach($fields as $id){
                if(!is_string($id)||!isset($available[$id]))sf_vp3_music_fail('invalid_request','Choose a public field.');
                $send['snapshot'][$id]=$available[$id];
            }
        }
    }
    $result=sf_vp3_music_backend($c,$send,$ctx);
    sf_vp3_music_validate_site($result,$c);
    if(!is_array($result['artist']??null))sf_vp3_music_fail('provider_response_invalid','Refresh the artist details.',502);
    $remote=$result['artist'];
    if($action!=='preview'){
        sf_vp3_music_mutate(static function(&$state)use($input,$send,$remote){
            sf_vp3_music_expect_revision($state,$input['expected_revision']);
            if(($state['connection']['artist']['version']??-1)>$remote['version'])return;
            $state['connection']['artist']=['version'=>$remote['version'],'digests'=>array_map(static fn($v)=>hash('sha256',$v),$send['snapshot']??[])];
        });
    }
    return ['ok'=>true,'available'=>$available,'review'=>$review,'remote'=>$remote];
}
