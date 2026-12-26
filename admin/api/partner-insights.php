<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/api/partner-insights.php';
header('Cache-Control: private, no-store');
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET')sf_json_response(['ok'=>false],405);
sf_admin_require_auth();
session_write_close();
$days=$_GET['days']??'0';
$id=$_GET['partner']??'';
if(!in_array($days,['0','7','30'],true)||!is_string($id)||($id!==''&&!preg_match('/^[0-9a-f]{32}$/D',$id)))
    sf_json_response(['ok'=>false,'message'=>'Review the report filters.'],422);
try{
    $report=sf_partner_usage_report((int)$days);
    $report['performance']=sf_partner_intelligence((int)$days,$id);
    if($id!==''){
        $q=sf_db()->prepare('SELECT * FROM video_partners WHERE id=?');
        $q->execute([$id]);
        $row=$q->fetch();
        $q->closeCursor();
        if(!$row)sf_json_response(['ok'=>false,'message'=>'Refresh the list of partnerships.'],404);
        require_once SF_ROOT.'/api/partner-budget.php';
        $campaign=sf_partner_details($row);
        $report['budget']=sf_partner_budget_report($id,(int)$campaign['budget']);
        $report['forecast']=sf_partner_forecast($campaign,$report['budget']);
    }
    sf_json_response(['ok'=>true]+$report);
}catch(Throwable){sf_json_response(['ok'=>false,'message'=>'Partnership reporting is temporarily unavailable.'],503);}
