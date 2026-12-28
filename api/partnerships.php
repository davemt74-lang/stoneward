<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/streaming-catalog.php';
require_once __DIR__.'/migrations.php';
require_once __DIR__.'/partner-story.php';
require_once __DIR__.'/partner-budget.php';
require_once __DIR__.'/partner-selection.php';

/** A site with no offers does not create tables during playback or rehearsal.
 * The admin save path initializes this feature on SQLite and MySQL. */
function sf_partner_schema(): void {
    $db=sf_db();
    $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $storage=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin':'';
    $text=$mysql?'MEDIUMTEXT':'TEXT';
    $user=$mysql?'BIGINT UNSIGNED':'INTEGER';
    $db->exec("CREATE TABLE IF NOT EXISTS video_partner_images (
        id CHAR(32) PRIMARY KEY, image_data $text NOT NULL
    )$storage");
    $db->exec("CREATE TABLE IF NOT EXISTS video_partners (
        id CHAR(32) PRIMARY KEY, revision CHAR(32) NOT NULL, payload $text NOT NULL,
        active INTEGER NOT NULL, any_song INTEGER NOT NULL, expires VARCHAR(10) NOT NULL,
        created_at VARCHAR(32) NOT NULL, updated_at VARCHAR(32) NOT NULL
    )$storage");
    $db->exec("CREATE TABLE IF NOT EXISTS video_vouchers (
        id CHAR(32) PRIMARY KEY, user_id $user NOT NULL, partner_id CHAR(32) NOT NULL,
        revision CHAR(32) NOT NULL, job_id VARCHAR(64) NOT NULL UNIQUE,
        code CHAR(16) NOT NULL UNIQUE, track_id VARCHAR(180) NOT NULL,
        details TEXT NOT NULL, issued_at VARCHAR(32) NOT NULL, expires VARCHAR(10) NOT NULL,
        seen INTEGER NOT NULL DEFAULT 0, redeemed_at VARCHAR(32) NOT NULL DEFAULT '',
        redeemed_by $user NULL, UNIQUE(user_id,partner_id),
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY(partner_id) REFERENCES video_partners(id)
    )$storage");
    require_once __DIR__.'/partner-insights.php';
    sf_partner_usage_schema();
    sf_partner_budget_schema();
    sf_partner_story_schema();
}

function sf_partner_catalog(): array {
    $list=[];
    foreach(sf_streaming_catalog(false)['tracks'] as $track)
        $list[$track['id']]=array_intersect_key($track,array_flip(['id','title','release','genres']));
    return $list;
}

const SF_PARTNER_DAYPARTS=['morning','afternoon','evening','night'];

function sf_partner_genres(array $catalog): array {
    $all=[];
    foreach($catalog as $song)foreach($song['genres']??[] as $genre)$all[strtolower($genre)]=$genre;
    natcasesort($all);
    return array_values($all);
}

function sf_partner_daypart(string $timezone='',?int $at=null): string {
    try{$zone=new DateTimeZone($timezone?:'UTC');}catch(Throwable){$zone=new DateTimeZone('UTC');}
    $hour=(int)(new DateTimeImmutable('@'.($at??time())))->setTimezone($zone)->format('G');
    return match(true){$hour<5=>'night',$hour<12=>'morning',$hour<17=>'afternoon',$hour<21=>'evening',default=>'night'};
}

function sf_partner_eligible(array $partner,array $track,string $daypart): bool {
    return ($partner['anySong']||in_array($track['id'],$partner['tracks'],true))
        &&(!$partner['dayparts']||in_array($daypart,$partner['dayparts'],true))
        &&(!$partner['genres']||array_intersect(array_map('strtolower',$partner['genres']),array_map('strtolower',$track['genres']??[])));
}

function sf_partner_details(array $row): array {
    $details=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
    return ['id'=>$row['id'],'version'=>$row['updated_at'],'revision'=>$row['revision'],'active'=>(bool)$row['active'],
        'anySong'=>(bool)$row['any_song'],'expires'=>$row['expires']]+$details+['genres'=>[],'dayparts'=>[],'budget'=>1000];
}

/** Exclude inactive approvals from new decisions, never from previously earned rewards. */
function sf_partner_funding_filter(): string {
    if(!sf_migration_table_exists('video_vp3_funding'))return '';
    return ' AND NOT EXISTS (SELECT 1 FROM video_vp3_funding f
        WHERE f.partner_id=p.id AND (f.enabled=0 OR f.revision<>p.revision))';
}

/** Targeted tags take priority over ANY SONG. Only server-supplied catalog
 * and playback identity can select a reward. Never return voucher codes here. */
function sf_partner_find(int $uid,string $trackId,string $id='',string $revision='',string $jobId='',string $matchedDaypart='',int $minimum=1,array $context=[]): ?array {
    if($uid<1||$trackId===''||!sf_migration_table_exists('video_vouchers'))return null;
    // A claimed finale must not hide introductory chapters in the private
    // video library. Validate the stored audience again before returning.
    $intro=$jobId!==''&&$id!==''&&sf_migration_table_exists('video_partner_steps');
    $replay=$intro?' OR EXISTS (SELECT 1 FROM video_partner_steps s WHERE s.render_id=?
        AND s.partner_id=p.id AND s.revision=p.revision AND s.finale=0 AND s.shown_at>0)':'';
    $sql="SELECT p.* FROM video_partners p
        JOIN users u ON u.id=? AND u.status='active'
        LEFT JOIN video_vouchers v ON v.partner_id=p.id AND v.user_id=u.id
        WHERE p.active=1 AND (p.expires='' OR p.expires>=?) AND (v.id IS NULL OR
          (v.job_id=? AND v.track_id=? AND v.revision=p.revision AND v.redeemed_at='')$replay)";
    $args=[$uid,gmdate('Y-m-d'),$jobId,$trackId];
    if($intro)$args[]=$jobId;
    if($id!==''){
        $sql.=' AND p.id=? AND p.revision=?';
        array_push($args,$id,$revision);
    }else $sql.=sf_partner_funding_filter();
    $q=sf_db()->prepare($sql.' ORDER BY p.any_song ASC,p.created_at ASC,p.id ASC');
    $q->execute($args);
    $rows=$q->fetchAll();$q->closeCursor();
    if(!$rows||!($track=sf_partner_catalog()[$trackId]??null))return null;
    if(!in_array($matchedDaypart,SF_PARTNER_DAYPARTS,true))
        $matchedDaypart=sf_partner_daypart(sf_privacy_profile($uid)['timezone']??'');
    if($id==='')return sf_partner_select($rows,$track,$matchedDaypart,$minimum,$context+['memory'=>false]);
    foreach($rows as $row){
        $p=sf_partner_details($row);
        if(sf_partner_eligible($p,$track,$matchedDaypart)&&($jobId===''||sf_partner_story_delivery($p,$uid,$jobId)))return $p+compact('matchedDaypart');
    }
    return null;
}

/** Admin simulator. Checks eligibility without an account, reservation or award. */
function sf_partner_preview_track(array $track,string $daypart='',int $minimum=1,array $context=[]): ?array {
    if(!isset($track['id'])||!sf_migration_table_exists('video_vouchers'))return null;
    $q=sf_db()->prepare("SELECT p.* FROM video_partners p WHERE active=1 AND (expires='' OR expires>=?)".
        sf_partner_funding_filter()." ORDER BY any_song ASC,created_at ASC,id ASC");
    $q->execute([gmdate('Y-m-d')]);
    $matchedDaypart=in_array($daypart,SF_PARTNER_DAYPARTS,true)?$daypart:sf_partner_daypart();
    return sf_partner_select($q->fetchAll(),$track,$matchedDaypart,$minimum,$context);
}

function sf_partner_preview(string $trackId,string $daypart='',int $minimum=1,array $context=[]): ?array {
    return sf_partner_preview_track(sf_partner_catalog()[$trackId]??[],$daypart,$minimum,$context);
}

function sf_partner_match(int $uid,string $trackId,int $minimum=1,array $context=[]): ?array {
    return sf_partner_find($uid,$trackId,minimum:$minimum,context:$context);
}

function sf_partner_current(int $uid,string $trackId,string $id,string $revision,string $jobId='',string $matchedDaypart=''): ?array {
    if(!preg_match('/^[a-f0-9]{32}$/D',$id)||!preg_match('/^[a-f0-9]{32}$/D',$revision))return null;
    return sf_partner_find($uid,$trackId,$id,$revision,$jobId,$matchedDaypart);
}

function sf_partner_image_id(string $url): string {
    return preg_match('~^api/partner-image\.php\?id=([a-f0-9]{32})$~D',$url,$m)?$m[1]:'';
}

function sf_partner_logo_uri(array $partner): string {
    return sf_partner_image_uri($partner['logo']??'');
}

function sf_partner_product_uri(array $partner,int $index=0): string {
    return sf_partner_image_uri($partner['photos'][$index]??'');
}

function sf_partner_image_uri(string $url): string {
    $id=sf_partner_image_id($url);
    if($id==='')return '';
    $q=sf_db()->prepare('SELECT image_data FROM video_partner_images WHERE id=?');
    $q->execute([$id]);
    return (string)$q->fetchColumn();
}

/** Snapshot terms and logo at delivery. Later edits or paused campaigns never
 * rewrite a reward that was already delivered to the listener. */
function sf_partner_voucher(array $row): array {
    $status=$row['redeemed_at']!==''?'redeemed':($row['expires']!==''&&$row['expires']<gmdate('Y-m-d')?'expired':'available');
    $code=implode('-',str_split($row['code'],4));
    return ['id'=>$row['id'],'code'=>$code,'issuedAt'=>$row['issued_at'],'expires'=>$row['expires'],
        'status'=>$status,'redeemedAt'=>$row['redeemed_at'],'track'=>$row['track_id'],
        'unread'=>!$row['seen']&&$status==='available']+json_decode($row['details'],true,16,JSON_THROW_ON_ERROR);
}

function sf_partner_issue(int $uid,string $trackId,string $id,string $revision,string $jobId,string $matchedDaypart=''): ?array {
    if($uid<1||!preg_match('/^[a-zA-Z0-9_-]{1,64}$/D',$jobId)||!sf_migration_table_exists('video_vouchers'))return null;
    $db=sf_db();
    $receipt=static function()use($db,$uid,$trackId,$id,$revision,$jobId){
        $q=$db->prepare('SELECT * FROM video_vouchers WHERE job_id=? AND user_id=? AND track_id=? AND partner_id=? AND revision=?');
        $q->execute([$jobId,$uid,$trackId,$id,$revision]);
        $row=$q->fetch();
        return $row?sf_partner_voucher($row):null;
    };
    $p=sf_partner_current($uid,$trackId,$id,$revision,'',$matchedDaypart);
    if(!$p||!sf_partner_story_delivery($p,$uid,$jobId,true))return $receipt();
    $snapshot=array_intersect_key($p,array_flip(['brand','description','reward','instructions','url','logo','product','photos']));
    $alphabet='ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $code='';
    for($i=0;$i<16;$i++)$code.=$alphabet[random_int(0,31)];
    // One conditional insert rechecks status and revision at the write. Both
    // uniqueness constraints are authoritative even for simultaneous first frames.
    $q=$db->prepare("INSERT INTO video_vouchers
        (id,user_id,partner_id,revision,job_id,code,track_id,details,issued_at,expires)
        SELECT ?,u.id,p.id,p.revision,?,?,?,?,?,p.expires
        FROM video_partners p JOIN users u ON u.id=? AND u.status='active'
        WHERE p.id=? AND p.revision=? AND p.active=1 AND (p.expires='' OR p.expires>=?)");
    try{
        $q->execute([bin2hex(random_bytes(16)),$jobId,$code,$trackId,
            json_encode($snapshot,JSON_THROW_ON_ERROR),gmdate('c'),$uid,$id,$revision,gmdate('Y-m-d')]);
    }catch(PDOException $error){
        if($error->getCode()!=='23000')throw $error;
    }
    return $receipt();
}

function sf_partner_inbox(int $uid): array {
    if($uid<1||!sf_migration_table_exists('video_vouchers'))return [];
    $q=sf_db()->prepare('SELECT * FROM video_vouchers WHERE user_id=? ORDER BY issued_at DESC,id DESC');
    $q->execute([$uid]);
    return array_map('sf_partner_voucher',$q->fetchAll());
}
