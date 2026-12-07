<?php
declare(strict_types=1);
require_once __DIR__.'/canvas-gallery-core.php';
require_once __DIR__.'/canvas-library-core.php';

// The operator controls the verifier key; a submitter never supplies a trust anchor.
function sf_canvas_check_bundle(array $row):string {
    $scripts=['public-agent-canvas.js','canvas-audio-sdk.js','vendor/acorn.js','canvas-preview-guard.js','canvas-scene-tester.js','canvas-library-runtime.js'];
    $runtime=[];
    foreach($scripts as $name)$runtime[$name]=hash_file('sha256',dirname(__DIR__).'/assets/js/'.$name);
    $scene=json_decode($row['snapshot_json'],true,16,JSON_THROW_ON_ERROR);
    $locks=sf_canvas_library_declared($scene['js']??'')??[];
    $libraries=[];
    foreach(sf_canvas_library_registry() as $card)if(in_array($card['lock'],$locks,true))
        $libraries[]=array_intersect_key($card,array_flip(['id','version','sha256','bytes','path']));
    // Supply only the current binding schemas to the offline browser. Each dataset starts empty.
    if(str_contains($scene['html'],'sf-dataset-')){
        $declared=sf_canvas_access_declared($scene['html']);
        foreach(sf_agent_canvas_data_tools($scene['artist_inputs']['me_tools']??null) as $tool){
            $id=$tool['id'];if(!isset($declared[$id]))continue;
            $scene['datasets'][$id]=['rows'=>[],'current_rows'=>[],'personal'=>$tool['scope']==='signed_in_fan']
                +array_intersect_key($tool,array_flip(['fields','actions','filters']));
        }
    }
    return json_encode(['assets'=>json_decode($row['assets_json']??'[]',true,8,JSON_THROW_ON_ERROR),'libraries'=>$libraries,'policy'=>'canvas-publication-1','gallery_id'=>$row['id'],'snapshot_hash'=>$row['snapshot_hash'],
        'runtime'=>$runtime,'scene'=>$scene],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
}

function sf_canvas_check_required():bool {
    return (bool)getenv('STONEWARD_CANVAS_VERIFIER_PUBLIC_KEY')||is_file(SF_ROOT.'/config/canvas-verifier-public.pem');
}

function sf_canvas_check_verified(array $row,array $envelope):?array {
    $file=getenv('STONEWARD_CANVAS_VERIFIER_PUBLIC_KEY')?:SF_ROOT.'/config/canvas-verifier-public.pem';
    if(!is_readable($file)||!function_exists('openssl_verify'))return null;
    $payload=$envelope['payload']??null;$signature=$envelope['signature']??null;
    if(!is_string($payload)||strlen($payload)>4096||!is_string($signature)||strlen($signature)>2048)return null;
    $sig=base64_decode($signature,true);
    if(!$sig||openssl_verify($payload,$sig,file_get_contents($file),OPENSSL_ALGO_SHA256)!==1)return null;
    $data=json_decode($payload,true,5);
    if(!is_array($data)||($data['subject']??null)!==hash('sha256',sf_canvas_check_bundle($row))||
        !in_array($data['outcome']??null,['passed','failed','manual'],true)||!is_int($data['checks']??null)||
        $data['checks']<0||$data['checks']>96||!is_string($data['tested_at']??null)||strlen($data['tested_at'])>40)return null;
    $codes=$data['follow_up']??[];
    if(!is_array($codes)||count($codes)>24)return null;
    foreach($codes as $code)if(!is_string($code)||!preg_match('/^[a-zA-Z0-9_]{1,64}$/D',$code))return null;
    return array_intersect_key($data,array_flip(['outcome','checks','tested_at']))+['follow_up'=>$codes];
}

function sf_canvas_check_record(string $id,string $hash,array $receipt):array {
    sf_canvas_gallery_ensure_schema();$db=sf_db();$db->beginTransaction();
    try{
        $row=sf_canvas_gallery_row($id,true);
        if(!$row||$row['status']==='withdrawn'||!hash_equals($row['snapshot_hash'],$hash))throw new SfCanvasGalleryConflict('Reload the current submission.');
        $result=sf_canvas_check_verified($row,$receipt);
        if(!$result)throw new InvalidArgumentException('The report must match this version, verification policy and configured verifier key.');
        $db->prepare('UPDATE canvas_gallery_entries SET verification_receipt=? WHERE id=?')->execute([json_encode($receipt,JSON_THROW_ON_ERROR),$id]);
        $db->commit();return $result;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
