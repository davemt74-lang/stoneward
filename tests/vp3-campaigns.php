<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
define('SF_ROOT',dirname(__DIR__));
require SF_ROOT.'/api/vp3-campaigns.php';
require SF_ROOT.'/api/partner-watch.php';
function checkFilm(bool $ok): void {if(!$ok)throw new RuntimeException('Unexpected simulation result');}
foreach(['ready','partial','replay','review','rejected','skip','late','exhausted','paused'] as $case){
    $r=sf_film_rehearse($case);
    checkFilm($r['charged']+$r['released']+$r['held']===($r['state']==='denied'?0:120));
    checkFilm($r['vouchers']===(int)in_array($case,['ready','replay'],true));
}
$s=sf_music_earnings_rehearsal();
checkFilm($s['artist']==618&&$s['disputed']===333&&$s['events']===2&&$s['posted']===0);
$sessions=[];
$first=sf_partner_watch($sessions,7,'demo',5,['step'=>0,'elapsed'=>150],1000);
checkFilm(!sf_partner_watch($sessions,7,'demo',5,['step'=>0,'elapsed'=>2400],1000));
$last=['step'=>2,'elapsed'=>2100,'watch'=>$first['watch']];
checkFilm(!sf_partner_watch($sessions,7,'demo',5,$last,2300));
$mid=['step'=>1,'elapsed'=>1100,'watch'=>$first['watch']];
checkFilm(!sf_partner_watch($sessions,8,'demo',5,$mid,1500));
checkFilm(!sf_partner_watch($sessions,7,'other',5,$mid,1500));
checkFilm(!sf_partner_watch($sessions,7,'demo',5,$mid,1001));
checkFilm((bool)sf_partner_watch($sessions,7,'demo',5,$mid,1600));
checkFilm((bool)sf_partner_watch($sessions,7,'demo',5,$last,2300));
checkFilm(!sf_partner_watch($sessions,7,'demo',5,$last,122000));
echo "PASS campaign simulation, split rounding and ordered handoff with ownership checks\n";
