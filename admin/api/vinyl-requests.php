<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/api/vinyl-request-core.php';
$method=$_SERVER['REQUEST_METHOD']??'GET';
$admin=sf_admin_require_auth($method!=='GET');
try{
    if($method==='POST'){
        $body=sf_request_json();
        if(($body['action']??'')!=='accept'||($body['confirmed']??null)!==true)
            sf_json_response(['ok'=>false,'message'=>'Confirm the waitlist entry.'],422);
        $item=sf_vinyl_request_accept((string)($body['id']??''),(int)($body['revision']??-1));
        sf_json_response(['ok'=>true,'request'=>$item,'csrf'=>sf_admin_csrf()]);
    }
    if($method!=='GET')sf_json_response(['ok'=>false,'message'=>'Method not allowed.'],405);
    $offset=max(0,(int)($_GET['offset']??0));
    $rows=sf_vinyl_requests_store();
    usort($rows,fn($a,$b)=>[$a['status']!=='requested',$b['updated_at'],$a['id']]<=>[$b['status']!=='requested',$a['updated_at'],$b['id']]);
    sf_json_response(['ok'=>true,'items'=>array_map('sf_vinyl_request_view',array_slice($rows,$offset,25)),
        'total'=>count($rows),'counts'=>array_count_values(array_column($rows,'status')),'csrf'=>sf_admin_csrf()]);
}catch(DomainException $e){sf_json_response(['ok'=>false,'message'=>$e->getMessage()],409);}
catch(Throwable){sf_json_response(['ok'=>false,'message'=>'Vinyl requests are currently unavailable.'],503);}
