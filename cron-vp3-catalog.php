<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/api/bootstrap.php';
require_once __DIR__.'/api/vp3-catalog-sync.php';
require_once __DIR__.'/api/vp3-campaigns.php';
$reports=null;
if(is_file(SF_ROOT.'/storage/vp3-music/operations.json')){
    try{
        require_once __DIR__.'/api/vp3-operations-worker.php';
        $reports=sf_vp3_ops_run();
    }catch(Throwable){
        $reports=['outcome'=>'failed'];
        error_log('Stoneward site reports could not run.');
    }
}
try{sf_film_bridge_reconcile();}catch(Throwable){error_log('VP3 campaign receipts pending.');}
try{
    $result=sf_vp3_catalog_worker();
    if($reports!==null)$result['operations']=$reports['outcome'];
    echo json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL;
    exit(in_array($result['outcome']??'idle',['failed','retry'],true)?1:0);
}catch(Throwable $error){
    fwrite(STDERR,($error instanceof SfVp3MusicException?$error->getMessage():'VP3 catalog worker could not run.').PHP_EOL);
    exit(1);
}
