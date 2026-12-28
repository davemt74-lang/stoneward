<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** A one-step offer remains the default. Only multi-step or inventory-limited
 * campaigns need a separate hold. The offer payload is versioned by Admin. */
const SF_PARTNER_STORY_DEFAULTS=['appearances'=>1,'spacingDays'=>1,'objective'=>'','beats'=>[],'voucherLimit'=>0];

function sf_partner_reward_now(mixed $offer): bool {
    if(!$offer)return false;
    return ($offer['decision']['campaign']['rewardNow']??true)===true;
}

function sf_partner_story_limited(array $campaign): bool {
    return ($campaign['appearances']??1)>1||($campaign['voucherLimit']??0)>0;
}

function sf_partner_story_schema(): void {
    $db=sf_db();
    $mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
    $index=$mysql?', INDEX partner_story_audience (partner_id,audience,shown_at)':'';
    $db->exec("CREATE TABLE IF NOT EXISTS video_partner_steps (
        render_id CHAR(32) PRIMARY KEY, partner_id CHAR(32) NOT NULL, revision CHAR(32) NOT NULL,
        audience CHAR(64) NOT NULL, chapter INTEGER NOT NULL, finale INTEGER NOT NULL,
        deadline BIGINT NOT NULL, shown_at BIGINT NOT NULL DEFAULT 0, skipped INTEGER NOT NULL DEFAULT 0,
        FOREIGN KEY(partner_id) REFERENCES video_partners(id) $index
    )".($mysql?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin':''));
    if(!$mysql)$db->exec('CREATE INDEX IF NOT EXISTS partner_story_audience ON video_partner_steps(partner_id,audience,shown_at)');
}

/** Count each reserved finale OR delivered voucher once. Pending clips age
 * out after one day. A shown finale keeps its slot for a failed Inbox retry.
 * Query only, so this is also safe to call from rehearsal. */
function sf_partner_story_inventory(string $id=''): array {
    if(!sf_migration_table_exists('video_vouchers'))return [];
    $db=sf_db();
    $q=$db->prepare('SELECT partner_id,COUNT(*) FROM video_vouchers'.
        ($id!==''?' WHERE partner_id=?':'').' GROUP BY partner_id');
    $q->execute($id!==''?[$id]:[]);
    $used=array_map('intval',$q->fetchAll(PDO::FETCH_KEY_PAIR));
    if(!sf_migration_table_exists('video_partner_steps'))return $used;
    $q=$db->prepare("SELECT s.partner_id,COUNT(*) FROM video_partner_steps s
        JOIN video_partners p ON p.id=s.partner_id AND p.revision=s.revision
        JOIN video_partner_costs c ON c.render_id=s.render_id AND c.partner_id=s.partner_id
        LEFT JOIN video_vouchers v ON v.job_id=s.render_id
        WHERE s.finale=1 AND (s.deadline>? OR s.shown_at>0) AND c.state NOT IN ('failed','expired')
        AND v.id IS NULL".($id!==''?' AND s.partner_id=?':'').' GROUP BY s.partner_id');
    $q->execute($id!==''?[time(),$id]:[time()]);
    foreach($q->fetchAll(PDO::FETCH_KEY_PAIR) as $key=>$count)$used[$key]=($used[$key]??0)+(int)$count;
    return $used;
}

/** Same selection rules for a verified session and a fictional storyboard.
 * The caller supplies timestamps and counts, never a listener identifier. */
function sf_partner_story_next(array $p,array $context): ?array {
    $c=($p['campaign']??[])+SF_PARTNER_STORY_DEFAULTS;
    $id=$p['id'];
    $now=$context['now']??$context['at']??time();
    if(!empty($context['sponsorFatigue'])||($p['expires']!==''&&$p['expires']<gmdate('Y-m-d',$now)))return null;
    if($c['voucherLimit']&&($context['inventory'][$id]??0)>=$c['voucherLimit'])return null;
    $prior=$context['campaigns'][$id]??[];
    $shown=max(0,(int)($prior['step']??$prior['shown']??0));
    $last=(int)($prior['time']??$prior['last']??0);
    $skips=max(0,(int)($prior['skips']??0));
    $total=$c['appearances'];
    if($shown>=$total||$skips>=2)return null;
    if($total===1)return [];
    if(($context['memory']??true)!==true)return null;
    if($shown&&($last<1||$now-$last<$c['spacingDays']*86400*($skips?2:1)))return null;
    $step=$shown+1;
    return ['step'=>$step,'total'=>$total,'objective'=>$c['objective'],'beat'=>$c['beats'][$shown],
        'rewardNow'=>$step===$total];
}

/** A listener may not be concurrently scheduled twice. The locked budget
 * transaction rechecks pace, exposure and reward inventory before spending.
 * History rows are anonymous campaign limits, never used as creative memory. */
function sf_partner_story_reserve(array $offer,array $c,string $job,string $audience): bool {
    if(!sf_partner_story_limited($c))return true;
    if(!preg_match('/^[a-f0-9]{64}$/D',$audience)||!preg_match('/^[a-f0-9]{32}$/D',$job))return false;
    $id=$offer['id'];
    $db=sf_db();
    $q=$db->prepare("SELECT
        SUM(CASE WHEN s.shown_at>0 THEN 1 ELSE 0 END) AS appearances, MAX(s.shown_at) AS last_shown,
        SUM(s.skipped) AS skips, SUM(CASE WHEN s.revision=? AND s.shown_at=0 AND s.deadline>? THEN 1 ELSE 0 END) AS pending
        FROM video_partner_steps s JOIN video_partner_costs c ON s.partner_id=c.partner_id AND s.render_id=c.render_id
        WHERE s.partner_id=? AND s.audience=? AND c.state NOT IN ('failed','expired')");
    $now=time();
    $q->execute([$offer['revision'],$now,$id,$audience]);
    $r=$q->fetch();
    if((int)$r['pending']>0)return false;
    $next=sf_partner_story_next(['id'=>$id,'campaign'=>$c,'expires'=>''],[
        'inventory'=>$c['voucherLimit']?sf_partner_story_inventory($id):[],
        'campaigns'=>[$id=>['shown'=>$r['appearances'],'last'=>$r['last_shown'],'skips'=>$r['skips']]]]);
    if($next===null||$next!==($offer['decision']['campaign']??[]))return false;
    $q=$db->prepare('INSERT INTO video_partner_steps
        (render_id,partner_id,revision,audience,chapter,finale,deadline) VALUES (?,?,?,?,?,?,?)');
    $q->execute([$job,$id,$offer['revision'],$audience,$next['step']??1,(int)sf_partner_reward_now($offer),$now+86400]);
    return true;
}

function sf_partner_story_delivery(array $p,int $uid,string $job,bool $reward=false): bool {
    if(!sf_partner_story_limited($p['campaign']??[]))return true;
    $q=sf_db()->prepare("SELECT s.finale,c.state FROM video_partner_steps s
        JOIN video_partner_costs c ON s.partner_id=c.partner_id AND c.render_id=s.render_id
        WHERE s.render_id=? AND s.partner_id=? AND s.revision=? AND s.audience=?
        AND (s.deadline>? OR s.shown_at>0) AND c.state NOT IN ('failed','expired')");
    $audience=hash_hmac('sha256','partnership-listener|'.$uid,sf_ai_secret_key());
    $q->execute([$job,$p['id'],$p['revision'],$audience,time()]);
    $r=$q->fetch();
    return $r&&(!$reward||($r['state']==='ready'&&(bool)$r['finale']));
}

function sf_partner_story_observe(string $event,string $id,string $partner,string $revision,string $audience): void {
    if(!in_array($event,['shown','answered','completed','skipped'],true))return;
    $db=sf_db();
    if(!sf_migration_table_exists('video_partner_steps'))return;
    $q=$db->prepare('UPDATE video_partner_steps SET shown_at=? WHERE render_id=? AND partner_id=? AND revision=?
        AND audience=? AND shown_at=0 AND deadline>?');
    $q->execute([time(),$id,$partner,$revision,$audience,time()]);
    if($event==='skipped'){
        $q=$db->prepare("UPDATE video_partner_steps SET skipped=1 WHERE render_id=? AND partner_id=? AND revision=?
            AND audience=? AND shown_at>0 AND EXISTS (SELECT 1 FROM video_partner_performance WHERE render_id=? AND outcome='skipped')");
        $q->execute([$id,$partner,$revision,$audience,$id]);
    }
}
