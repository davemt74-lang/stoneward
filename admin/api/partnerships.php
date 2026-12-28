<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/api/partnerships.php';
header('Cache-Control: private, no-store');

final class SfPartnerConflict extends RuntimeException {}

function sf_partner_admin_rows(): array {
    if(!sf_migration_table_exists('video_vouchers'))return [];
    $q=sf_db()->query("SELECT p.*,COALESCE(t.issued,0) AS issued,COALESCE(t.redeemed,0) AS redeemed
        FROM video_partners p LEFT JOIN
        (SELECT partner_id,COUNT(*) AS issued,SUM(CASE WHEN redeemed_at<>'' THEN 1 ELSE 0 END) AS redeemed
         FROM video_vouchers GROUP BY partner_id) t ON t.partner_id=p.id
        ORDER BY p.active DESC,p.updated_at DESC,p.id DESC");
    $partners=[];
    $rows=$q->fetchAll();
    $q->closeCursor();
    $inventory=sf_partner_story_inventory();
    foreach($rows as $row){
        $partner=sf_partner_details($row);
        $costs=sf_partner_budget_totals($partner['id'],$partner['budget']);
        $partners[]=$partner+['allocated'=>$inventory[$partner['id']]??0,'issued'=>(int)$row['issued'],'redeemed'=>(int)$row['redeemed'],
            'remaining'=>$costs['remaining'],'spent'=>$costs['spent'],'held'=>$costs['held']];
    }
    return $partners;
}

function sf_partner_field(mixed $value,int $max,string $name,bool $required=false): string {
    if(!is_string($value))throw new InvalidArgumentException('Review the '.$name.'.');
    $text=trim(preg_replace('/\s+/u',' ',$value)??'');
    if(($required&&$text==='')||preg_match('/[\x00-\x1F\x7F]/u',$text)||preg_match_all('/./u',$text)>$max)
        throw new InvalidArgumentException('Enter '.$name.' of up to '.$max.' characters.');
    return $text;
}

/** Browser normalizes selected files to PNG or JPEG. Reject paths, external
 * references and previously saved assets belonging to any other partnership. */
function sf_partner_admin_image(mixed $value,array $allowed,array &$new): string {
    if(!is_string($value))throw new InvalidArgumentException('Choose an image.');
    if($value!==''&&in_array($value,$allowed,true))return $value;
    if(strlen($value)>1398150||!preg_match('~^data:(image/(?:png|jpeg));base64,~D',$value,$m))
        throw new InvalidArgumentException('Use a PNG or JPEG image up to 1 MB after resizing.');
    $bytes=base64_decode(substr($value,strlen($m[0])),true);
    $info=$bytes?@getimagesizefromstring($bytes):false;
    if(!$info||strlen($bytes)>1048576||$info['mime']!==$m[1]||min($info[0],$info[1])<1||max($info[0],$info[1])>1200
        ||!str_ends_with($bytes,$m[1]==='image/png'?"\x00\x00\x00\x00IEND\xAE\x42\x60\x82":"\xFF\xD9"))
        throw new InvalidArgumentException('Use a valid product photo or logo no larger than 1,200 pixels.');
    $id=bin2hex(random_bytes(16));
    $new[$id]=$m[0].base64_encode($bytes);
    return 'api/partner-image.php?id='.$id;
}

function sf_partner_admin_story(mixed $config): array {
    if(!is_array($config)||array_diff_key($config,SF_PARTNER_STORY_DEFAULTS))
        throw new InvalidArgumentException('Review the campaign story settings.');
    $c=$config+SF_PARTNER_STORY_DEFAULTS;
    $appearances=$c['appearances'];
    $spacingDays=$c['spacingDays'];
    $voucherLimit=$c['voucherLimit'];
    if(!is_int($appearances)||$appearances<1||$appearances>8)
        throw new InvalidArgumentException('Choose one to eight appearances per listener.');
    if(!is_int($spacingDays)||$spacingDays<1||$spacingDays>90)
        throw new InvalidArgumentException('Allow one to 90 days between appearances.');
    if(!is_int($voucherLimit)||$voucherLimit<0||$voucherLimit>1000000)
        throw new InvalidArgumentException('Choose a voucher limit up to 1,000,000. Zero means no limit.');
    $objective=sf_partner_field($c['objective'],160,'a campaign objective',$appearances>1);
    if(!is_array($c['beats'])||!array_is_list($c['beats'])||count($c['beats'])!==($appearances===1?0:$appearances))
        throw new InvalidArgumentException('Include a story direction for each chapter in a series.');
    $beats=[];
    foreach($c['beats'] as $value)$beats[]=sf_partner_field($value,180,'a chapter direction',true);
    if(count(array_unique($beats))!==count($beats))throw new InvalidArgumentException('Give each chapter a different direction.');
    if($appearances===1){$objective='';$spacingDays=1;}
    return compact('appearances','spacingDays','objective','beats','voucherLimit');
}

function sf_partner_save(array $input,bool $toggle=false): array {
    $db=sf_db();
    $id=$input['id']??'';
    $prior=[];
    if(!is_string($id)||($toggle&&$id===''))throw new InvalidArgumentException('Select a partnership.');
    if($id!==''){
        $q=$db->prepare('SELECT * FROM video_partners WHERE id=?');$q->execute([$id]);
        $row=$q->fetch();$q->closeCursor();
        if(!$row||$row['revision']!==($input['revision']??null)||(isset($input['version'])&&$input['version']!==$row['updated_at']))
            throw new SfPartnerConflict('This partnership changed. Refresh and try again.');
        $prior=sf_partner_details($row);
        if($toggle)$input=['active'=>$input['active']??null]+$prior;
    }
    $budget=$input['budget']??$prior['budget']??1000;
    if(!is_int($budget)||$budget<1||$budget>999999999)
        throw new InvalidArgumentException('Set a positive whole-number budget in credits.');
    $active=$input['active']??false;
    $any=$input['anySong']??true;
    $tracks=$input['tracks']??[];
    if(!is_bool($active)||!is_bool($any)||!is_array($tracks)||!array_is_list($tracks)||count($tracks)>500
        ||($any&&$tracks)||(!$any&&!$tracks))throw new InvalidArgumentException('Choose Any song or tag up to 500 songs.');
    if(!$any&&(!$toggle||$active)){
        $catalog=sf_partner_catalog();
        foreach($tracks as $track)if(!is_string($track)||!isset($catalog[$track]))
            throw new InvalidArgumentException('Remove any unavailable song tags and try again.');
    }
    $tracks=array_values(array_unique($tracks));
    $dayparts=$input['dayparts']??[];
    $genres=$input['genres']??[];
    if(!is_array($dayparts)||!array_is_list($dayparts)||count($dayparts)>4||!is_array($genres)||!array_is_list($genres)||count($genres)>100)
        throw new InvalidArgumentException('Review the genre and time filters.');
    foreach($dayparts as $daypart)if(!in_array($daypart,SF_PARTNER_DAYPARTS,true))
        throw new InvalidArgumentException('Choose an available time of day.');
    $dayparts=array_values(array_unique($dayparts));
    if($genres&&(!$toggle||$active)){
        $allowed=sf_partner_genres($catalog??sf_partner_catalog());
        foreach($genres as $genre)if(!is_string($genre)||!in_array($genre,$allowed,true))
            throw new InvalidArgumentException('Choose an available genre from the catalog.');
    }
    $genres=array_values(array_unique($genres));
    if($active&&!$any&&$genres&&!array_filter($tracks,static fn($id)=>sf_partner_eligible(
        ['anySong'=>true,'genres'=>$genres,'dayparts'=>[]],$catalog[$id],'')))
        throw new InvalidArgumentException('None of the tagged songs matches the selected genres.');

    $brand=sf_partner_field($input['brand']??'',48,'a brand name',true);
    $product=sf_partner_field($input['product']??'',60,'a product name',$active);
    $description=sf_partner_field($input['description']??'',320,'a brand description');
    $reward=sf_partner_field($input['reward']??'',80,'a partner reward',true);
    $mission=sf_partner_field($input['mission']??'',360,'a partnership mission');
    $instructions=sf_partner_field($input['instructions']??'',480,'redemption instructions');
    $url=sf_partner_field($input['url']??'',500,'a redemption URL');
    if($url!==''&&(!filter_var($url,FILTER_VALIDATE_URL)||parse_url($url,PHP_URL_SCHEME)!=='https'
        ||parse_url($url,PHP_URL_USER)!==null||parse_url($url,PHP_URL_PASS)!==null||str_contains($url,'\\')))
        throw new InvalidArgumentException('Use a valid HTTPS redemption link without credentials.');
    $expires=sf_partner_field($input['expires']??'',10,'an expiration date');
    if($expires!==''&&(!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$expires,$parts)
        ||!checkdate((int)$parts[2],(int)$parts[3],(int)$parts[1])||($active&&$expires<gmdate('Y-m-d'))))
        throw new InvalidArgumentException('Choose an expiration date today or later for an active offer.');
    $new=[];
    $logo=$prior['logo']??'';
    if(array_key_exists('logoData',$input)){
        $logo=$input['logoData']===''?'':sf_partner_admin_image($input['logoData'],[$logo],$new);
    }
    $images=$input['photos']??$prior['photos']??[];
    if(!is_array($images)||!array_is_list($images)||count($images)>3||($active&&!$images))
        throw new InvalidArgumentException('Add one to three product photos before activating this partnership.');
    $photos=[];
    foreach($images as $image)$photos[]=sf_partner_admin_image($image,$prior['photos']??[],$new);
    $payload=compact('brand','description','product','reward','mission','instructions','url','tracks','photos','logo','genres','dayparts');
    $campaign=sf_partner_admin_story($input['campaign']??$prior['campaign']??[]);
    if($campaign!==SF_PARTNER_STORY_DEFAULTS||isset($prior['campaign']))$payload['campaign']=$campaign;
    // Budget adjustments change the edit token while honoring existing render holds.
    $terms=$payload+['active'=>$active,'anySong'=>$any,'expires'=>$expires];
    $unchanged=$prior&&($prior['campaign']??SF_PARTNER_STORY_DEFAULTS)===$campaign
        &&array_replace($terms,array_intersect_key($prior,$terms))===$terms;
    $revision=$unchanged?$prior['revision']:bin2hex(random_bytes(16));
    $payload['budget']=$budget;
    $now=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
    $args=[$revision,json_encode($payload,JSON_THROW_ON_ERROR),(int)$active,(int)$any,$expires,$now];
    $db->beginTransaction();
    try{
        if($new){
            $q=$db->prepare('INSERT INTO video_partner_images(id,image_data) VALUES(?,?)');
            foreach($new as $imageId=>$uri)$q->execute([$imageId,$uri]);
        }
        if($prior){
            $q=$db->prepare('UPDATE video_partners SET revision=?,payload=?,active=?,any_song=?,expires=?,updated_at=? WHERE id=? AND revision=? AND updated_at=?');
            $q->execute([...$args,$id,$prior['revision'],$prior['version']]);
            if(!$q->rowCount())throw new SfPartnerConflict('This partnership changed. Refresh and try again.');
        }else{
            $id=bin2hex(random_bytes(16));
            $q=$db->prepare('INSERT INTO video_partners(revision,payload,active,any_song,expires,updated_at,id,created_at) VALUES (?,?,?,?,?,?,?,?)');
            $q->execute([...$args,$id,$now]);
        }
        // Keep images referenced by issued vouchers. Discard replaced draft and unused images.
        $removed=array_diff(array_merge([$prior['logo']??''],$prior['photos']??[]),[$logo],$photos);
        foreach(array_filter($removed) as $ref){
            $old=sf_partner_image_id($ref);
            $q=$db->prepare('DELETE FROM video_partner_images WHERE id=? AND NOT EXISTS (SELECT 1 FROM video_vouchers WHERE partner_id=? AND details LIKE ?)');
            $q->execute([$old,$id,'%'.$old.'%']);
        }
        $db->commit();
    }catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        throw $e;
    }
    return compact('id','revision','active','expires')+['anySong'=>$any,'version'=>$now]+$payload;
}

/** Redemption verifies one exact code, never lists private codes or listeners. */
function sf_partner_inspect(array $body,bool $redeem,int $admin): array {
    $code=$body['code']??null;
    $key=is_string($code)?strtoupper(str_replace([' ','-'],'',trim($code))):'';
    if(!preg_match('/^[A-HJ-NP-Z2-9]{16}$/D',$key))throw new InvalidArgumentException('Enter the complete 16-character voucher code.');
    if(!sf_migration_table_exists('video_vouchers'))throw new InvalidArgumentException('Voucher not found.');
    $db=sf_db();
    if($redeem){
        if(($body['confirm']??null)!==true||!is_string($body['id']??null))
            throw new InvalidArgumentException('Look up the code before confirming redemption.');
        $q=$db->prepare("UPDATE video_vouchers SET redeemed_at=?,redeemed_by=?,seen=1
            WHERE id=? AND code=? AND redeemed_at='' AND (expires='' OR expires>=?)");
        $q->execute([gmdate('c'),$admin,$body['id'],$key,gmdate('Y-m-d')]);
        if(!$q->rowCount())throw new SfPartnerConflict('This voucher is unavailable or already redeemed. Look it up again.');
    }
    $q=$db->prepare('SELECT * FROM video_vouchers WHERE code=?');$q->execute([$key]);
    $row=$q->fetch();
    if(!$row)throw new InvalidArgumentException('Voucher not found.');
    return array_intersect_key(sf_partner_voucher($row),array_flip(['id','brand','reward','product','issuedAt','redeemedAt','expires','status','instructions']));
}

$method=$_SERVER['REQUEST_METHOD']??'GET';
if(!in_array($method,['GET','POST'],true))sf_json_response(['ok'=>false],405);
$admin=sf_admin_require_auth($method==='POST');
$uid=(int)$admin['id'];
if((int)($_SERVER['CONTENT_LENGTH']??0)>6000000)sf_json_response(['ok'=>false,'message'=>'Reduce the size of the uploaded images.'],413);
session_write_close();
try{
    if($method==='GET'){
        $catalog=sf_partner_catalog();
        sf_json_response(['ok'=>true,'partners'=>sf_partner_admin_rows(),'songs'=>array_values($catalog),
            'genres'=>sf_partner_genres($catalog),'today'=>gmdate('Y-m-d')]);
    }
    $body=sf_request_json();
    $action=$body['action']??'';
    if(in_array($action,['save','toggle'],true)&&is_array($body['partner']??null)){
        sf_partner_schema();
        $result=['partner'=>sf_partner_save($body['partner'],$action==='toggle')];
    }elseif(in_array($action,['lookup','redeem'],true)){
        $result=['voucher'=>sf_partner_inspect($body,$action==='redeem',$uid)];
    }else throw new InvalidArgumentException('Choose a partnership action.');
    if($action!=='lookup'){
        try{sf_log_admin_action($uid,'partnership_'.$action,$action==='redeem'?'voucher':'partnership',($result['partner']??$result['voucher'])['id']);}
        catch(Throwable){error_log('Partnership audit log unavailable');}
    }
    sf_json_response(['ok'=>true]+$result);
}catch(SfPartnerConflict $e){sf_json_response(['ok'=>false,'message'=>$e->getMessage()],409);}
catch(InvalidArgumentException $e){sf_json_response(['ok'=>false,'message'=>$e->getMessage()],422);}
catch(Throwable){sf_json_response(['ok'=>false,'message'=>'Partnership storage is unavailable. Check the database and try again.'],503);}
