<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/partnerships.php';
require_once __DIR__.'/partner-performance.php';

/** Each live render advances once per stage. Keep no listener IDs, images,
 * voucher codes, account fields or prompts in the measurement tables. */
function sf_partner_usage_schema(): void {
    $db=sf_db();
    $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $storage=$mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin':'';
    $index=$mysql?', INDEX partner_usage_created (created_at,partner_id)':'';
    $db->exec("CREATE TABLE IF NOT EXISTS video_partner_usage (
        render_key CHAR(64) PRIMARY KEY, partner_id CHAR(32) NOT NULL,
        revision CHAR(32) NOT NULL, audience CHAR(64) NOT NULL, created_at BIGINT NOT NULL,
        did_brief INTEGER NOT NULL DEFAULT 0, did_image INTEGER NOT NULL DEFAULT 0,
        did_video INTEGER NOT NULL DEFAULT 0, did_ready INTEGER NOT NULL DEFAULT 0,
        did_shown INTEGER NOT NULL DEFAULT 0, did_failed INTEGER NOT NULL DEFAULT 0,
        FOREIGN KEY(partner_id) REFERENCES video_partners(id) $index
    )$storage");
    if(!$mysql)$db->exec('CREATE INDEX IF NOT EXISTS partner_usage_created ON video_partner_usage(created_at,partner_id)');
    $db->exec("CREATE TABLE IF NOT EXISTS video_partner_image_usage (
        render_key CHAR(64) NOT NULL, photo_id CHAR(32) NOT NULL, PRIMARY KEY(render_key,photo_id),
        FOREIGN KEY(render_key) REFERENCES video_partner_usage(render_key) ON DELETE CASCADE
    )$storage");
    sf_partner_performance_schema();
}

/** Only called from the server-side listener render lifecycle. The caller
 * isolates telemetry errors from rendering, delivery and voucher issuance. */
function sf_partner_record_usage(array $job,string $event,array $images=[]): void {
    if(!in_array($event,['brief','image','video','ready','shown','failed','answered','completed','skipped'],true)
        ||isset($job['testOwner'])||isset($job['catalogOwner'])||($job['auto']??true)!==true
        ||!empty($job['rehearsal'])||!empty($job['simulator']))return;
    $experience=$job['experience']??[];
    $partner=$experience['offer']['id']??'';
    $revision=$experience['offer']['revision']??'';
    $audience=$experience['audience']??'';
    $id=$job['id']??'';
    $created=$job['created']??0;
    foreach([$partner,$revision,$id] as $field)
        if(!is_string($field)||!preg_match('/^[0-9a-f]{32}$/D',$field))return;
    if(!is_string($audience)||!preg_match('/^[0-9a-f]{64}$/D',$audience)||!is_int($created)||$created<1)return;
    $db=sf_db();
    if(!sf_migration_table_exists('video_partner_performance')){
        if($db->inTransaction()||!sf_migration_table_exists('video_partners'))return;
        sf_partner_usage_schema();
    }
    $key=hash('sha256','partner-render|'.$id);
    $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $insert=$mysql?'INSERT IGNORE':'INSERT OR IGNORE';
    $own=!$db->inTransaction();
    if($own)$db->beginTransaction();
    try{
        $q=$db->prepare("$insert INTO video_partner_usage (render_key,partner_id,revision,audience,created_at)
            VALUES (?,?,?,?,?)");
        $q->execute([$key,$partner,$revision,$audience,$created]);
        $stage=in_array($event,['answered','completed','skipped'],true)?'shown':$event;
        $q=$db->prepare("UPDATE video_partner_usage SET did_$stage=1
            WHERE render_key=? AND partner_id=? AND revision=? AND audience=?");
        $args=[$key,$partner,$revision,$audience];
        $q->execute($args);
        sf_partner_measure($job,$args,$event,$images);
        sf_partner_story_observe($event,$id,$partner,$revision,$audience);
        if($event==='image'&&$images){
            // Record only submitted product and logo assets, never a listener photo.
            $q=$db->prepare('SELECT p.* FROM video_partner_usage u JOIN video_partners p ON p.id=u.partner_id
                WHERE u.render_key=? AND u.partner_id=? AND u.revision=? AND u.audience=?');
            $q->execute($args);
            $row=$q->fetch();
            $q->closeCursor();
            $details=$row?sf_partner_details($row):[];
            $allowed=array_map('sf_partner_image_id',[...($details['photos']??[]),$details['logo']??'']);
            $q=$db->prepare("$insert INTO video_partner_image_usage (render_key,photo_id) VALUES (?,?)");
            foreach($allowed as $photo)if($photo!==''&&in_array($photo,$images,true))$q->execute([$key,$photo]);
        }
        if($own)$db->commit();
    }catch(Throwable $e){
        if($own&&$db->inTransaction())$db->rollBack();
        throw $e;
    }
}

function sf_partner_usage_counts(): array {
    return ['brief'=>0,'image'=>0,'video'=>0,'ready'=>0,'shown'=>0,'recipients'=>0,'failed'=>0,'issued'=>0,'redeemed'=>0];
}

/** UTC cohorts by render creation and voucher issue date. Count listeners
 * across all campaigns separately so a listener in two campaigns counts once. */
function sf_partner_usage_report(int $days=0): array {
    if(!in_array($days,[0,7,30],true))throw new InvalidArgumentException('Choose 7 days, 30 days or all time.');
    $db=sf_db();
    $start=$days?intdiv(time(),86400)*86400-($days-1)*86400:0;
    $totals=sf_partner_usage_counts();
    $partners=[];
    if(sf_migration_table_exists('video_partner_usage')){
        $counts='SUM(did_brief) AS brief,SUM(did_image) AS image,SUM(did_video) AS video,
            SUM(did_ready) AS ready,SUM(did_shown) AS shown,SUM(did_failed) AS failed,
            COUNT(DISTINCT CASE WHEN did_shown=1 THEN audience END) AS recipients';
        $q=$db->prepare("SELECT partner_id,$counts FROM video_partner_usage WHERE created_at>=? GROUP BY partner_id
            UNION ALL SELECT NULL AS partner_id,$counts FROM video_partner_usage WHERE created_at>=?");
        $q->execute([$start,$start]);
        foreach($q as $row){
            $id=$row['partner_id'];
            unset($row['partner_id']);
            $values=array_map('intval',$row)+sf_partner_usage_counts();
            if($id===null)$totals=$values;
            else $partners[$id]=$values;
        }
        $q=$db->prepare('SELECT u.partner_id,i.photo_id,COUNT(*) AS image,SUM(u.did_video) AS video,
            SUM(u.did_ready) AS ready,SUM(u.did_shown) AS shown
            FROM video_partner_usage u JOIN video_partner_image_usage i ON u.render_key=i.render_key
            WHERE u.created_at>=? GROUP BY u.partner_id,i.photo_id');
        $q->execute([$start]);
        foreach($q as $row){
            $id=$row['partner_id'];
            $photo=$row['photo_id'];
            unset($row['partner_id'],$row['photo_id']);
            $partners[$id]['photos'][$photo]=array_map('intval',$row);
        }
    }
    if(sf_migration_table_exists('video_vouchers')){
        $q=$db->prepare("SELECT partner_id,COUNT(*) AS issued,
            SUM(CASE WHEN redeemed_at<>'' THEN 1 ELSE 0 END) AS redeemed FROM video_vouchers
            WHERE issued_at>=? GROUP BY partner_id");
        $q->execute([gmdate('c',$start)]);
        foreach($q as $row){
            $id=$row['partner_id'];
            $partners[$id]??=sf_partner_usage_counts();
            foreach(['issued','redeemed'] as $metric){
                $partners[$id][$metric]=(int)$row[$metric];
                $totals[$metric]+=(int)$row[$metric];
            }
        }
    }
    return compact('days','totals','partners');
}
