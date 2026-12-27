<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** Keep the venue's wall time intact for display. A date without a start time
 * remains listed through that day. Legacy shows use the release-calendar zone. */
function sf_stream_show_is_upcoming(array $show,int $now): bool {
    if(($show['status']??'scheduled')!=='scheduled'||empty($show['id']))return false;
    if(!filter_var($show['public_visible']??true,FILTER_VALIDATE_BOOLEAN))return false;
    $date=$show['date']??null;
    if(!is_string($date)||str_contains($date,"\0"))return false;
    $format=strlen($date)===10?'Y-m-d':'Y-m-d\TH:i';
    try{$zone=new DateTimeZone($show['timezone']??$show['venue_timezone']??$show['zone']??'America/Phoenix');}
    catch(Throwable){return false;}
    $start=DateTimeImmutable::createFromFormat('!'.$format,$date,$zone);
    if(!$start||$start->format($format)!==$date)return false;
    return $format==='Y-m-d'?$start->modify('+1 day')->getTimestamp()>$now:$start->getTimestamp()>=$now;
}

/** Never offer a missing, archived or sold-out product, even via an old store URL. */
function sf_stream_ticket_product(string $key): ?array {
    if(!preg_match('/\A[A-Za-z0-9_-]{1,140}\z/',$key))return null;
    $product=sf_commerce_product($key,true);
    if(!$product||empty($product['available']))return null;
    $price=(int)$product['base_price_cents'];
    if($product['variants']){
        $prices=array_column(array_filter($product['variants'],static fn($v)=>$v['available']),'price_cents');
        if(!$prices)return null;
        $price=count(array_unique($prices))===1?(int)$prices[0]:null;
    }
    return ['type'=>'product','label'=>'Buy tickets','url'=>'?view=store&slug='.rawurlencode($product['slug']),
        'price_cents'=>$price];
}

/** Ticket URL supports official providers and this installation's product/cart routes.
 * Rebuild internal links without forwarding arbitrary parameters to the app. */
function sf_stream_ticket_link(string $raw,string $base): ?array {
    $url=trim($raw);
    if($url===''||str_starts_with($url,'//')||str_contains($url,'\\'))return null;
    $parts=parse_url($url);
    if(!$parts||isset($parts['user'])||isset($parts['pass']))return null;
    if(isset($parts['scheme'])||isset($parts['host'])){
        if(!sf_seo_web_url($url))return null;
        if(strcasecmp($parts['host'],(string)parse_url($base,PHP_URL_HOST))!==0){
            return sf_seo_https_url($url)?['type'=>'external','label'=>'Get tickets','url'=>$url,'price_cents'=>null]:null;
        }
    }
    $path=$parts['path']??'';
    $root=rtrim((string)parse_url($base,PHP_URL_PATH),'/');
    if($root!==''&&str_starts_with($path,$root.'/'))$path=substr($path,strlen($root));
    if(preg_match('~\A(?:\./|/)?store/([A-Za-z0-9_-]+)/?\z~',$path,$matches))
        return sf_stream_ticket_product($matches[1]);
    if(!in_array($path,['','/','./','index.php','/index.php','stonefellow-v120.php','/stonefellow-v120.php'],true))return null;
    parse_str($parts['query']??'',$query);
    return match($query['view']??''){
        'store'=>is_string($query['slug']??null)?sf_stream_ticket_product($query['slug']):null,
        'cart'=>['type'=>'cart','label'=>'View cart','url'=>'?view=cart','price_cents'=>null],
        default=>null
    };
}

function sf_stream_upcoming_tickets(?int $userId): array {
    $now=time();
    $base=sf_public_base_url();
    $shows=[];
    foreach(sf_live_public_shows() as $show){
        if(!sf_stream_show_is_upcoming($show,$now))continue;
        $id=(string)$show['id'];
        $poster=sf_seo_public_media('show',$id,['poster']);
        $links=[];
        $direct=sf_stream_ticket_link((string)($show['ticket_url']??''),$base);
        if($direct)$links[$direct['url']]=$direct;
        if(!empty($show['ticket_product_id'])){
            $product=sf_stream_ticket_product((string)$show['ticket_product_id']);
            if($product)$links[$product['url']]=$product;
        }
        $shows[$id]=['id'=>$id,'title'=>(string)($show['title']??''),'date'=>$show['date'],
            'venue'=>(string)($show['venue']??''),'location'=>sf_live_location($show),
            'poster'=>(string)($poster['thumb_url']??''),'tour'=>(string)($show['tour']??''),'links'=>$links];
    }
    // Only hand off to the existing checkout or reservation screen. Never send
    // membership, inventory counts or the listener's reservation history here.
    if($shows)foreach(sf_ticket_public_offers($userId) as $offer){
        $id=$offer['show_id'];
        if(!isset($shows[$id]))continue;
        $access=$offer['access'];
        if($offer['fulfillment_type']==='reservation'&&($access['allowed']||$access['reason']==='sign_in_required')){
            $link=['type'=>'reservation','label'=>$access['allowed']?'Reserve':'Sign in to reserve',
                'url'=>'?view=tickets&id='.rawurlencode($id),'price_cents'=>0];
        }elseif($offer['fulfillment_type']==='external'&&$access['allowed']){
            $link=sf_stream_ticket_link($offer['external_url'],$base);
            if(!$link)continue;
            $link['label']=$offer['title']?:$link['label'];
            if($link['type']==='external'&&$offer['price_cents']>0)$link['price_cents']=$offer['price_cents'];
        }else continue;
        $shows[$id]['links'][$link['url']]=$link;
    }
    foreach($shows as &$row)$row['links']=array_values($row['links']);
    unset($row);
    return ['ok'=>true,'currency'=>sf_store_config()['currency']??'USD','shows'=>array_values($shows)];
}
