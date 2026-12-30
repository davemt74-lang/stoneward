<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

// The Stoneward database and private vault move together. Neither the request
// path, a storefront parameter nor a Connect login can select a merchant.
const SF_BUILDER_BOOK='vp3.builder.merchants.v1';

function sf_builder_account(array $user):string {
    vp3b_require((int)$user['id']>0 && is_string($user['created_at']) && $user['created_at']!=='',
        'Verify the administrator account.',403);
    return sf_builder_hash([(int)$user['id'],$user['created_at']]);
}

function sf_builder_book():array {
    $encoded=sf_meta_get(SF_BUILDER_BOOK);
    if($encoded==='')return [];
    $state=json_decode($encoded,true);
    vp3b_require(($state['version']??null)===1 && is_array($state['operators']??null) &&
        is_int($state['revision']??null) && preg_match('/\A[a-f0-9]{32}\z/',$state['installation']??''),
        'Restore the Stoneward merchant directory.',503);
    return $state;
}

function sf_builder_new_book():array {
    return ['version'=>1,'installation'=>vp3b_id(),'revision'=>0,'operators'=>[],'dispatch'=>null,'history'=>[]];
}

// One compare-and-swap covers both ends of a handover. Never delete, copy or
// re-key the old drafts, offers, issued units or support tokens.
function sf_builder_save_book(array $before,array $after):void {
    $after['revision']++;
    $db=sf_db();
    if(!$before){
        $q=$db->prepare('INSERT INTO app_meta (meta_value,updated_at,meta_key) VALUES (?,?,?)');
        try {
            $q->execute([vp3b_encode($after),gmdate('c'),SF_BUILDER_BOOK]);
            return;
        }catch(PDOException $e){
            if((string)$e->getCode()!=='23000')throw $e;
        }
    }else{
        $q=$db->prepare('UPDATE app_meta SET meta_value=?,updated_at=? WHERE meta_key=? AND meta_value=?');
        $q->execute([vp3b_encode($after),gmdate('c'),SF_BUILDER_BOOK,vp3b_encode($before)]);
        if($q->rowCount()===1)return;
    }
    throw new Vp3BuilderProblem('Merchant settings changed. Reopen the workspace or repeat the review.',409);
}

function sf_builder_vault(string $scope):string {
    $doc=realpath($_SERVER['DOCUMENT_ROOT']??'')?:SF_ROOT;
    $base=getenv('VP3_BUILDER_STORAGE')?:dirname($doc).'/.vp3-builder-'.substr(hash('sha256',$doc),0,16);
    vp3b_require(str_starts_with($base,'/') && !is_link($base),'Configure private storage.',503);
    $base=realpath(vp3b_dir($base));
    vp3b_require($base && $base!=='/' && !str_starts_with($base.'/',$doc.'/') &&
        !str_starts_with($base.'/',SF_ROOT.'/'),'Keep Builder storage outside web roots.',503);
    $dir=$base.'/'.vp3b_hash(['stoneward',vp3b_hex($scope,64)]);
    vp3b_require(!is_link($dir),'Restore the private Builder folder.',503);
    return $dir;
}

function sf_builder_check_vault(array $book,array $merchant,bool $enroll=false):void {
    $path=sf_builder_vault($merchant['scope']);
    $marker=$path.'/.stoneward-merchant';
    $expected=vp3b_hash([$book['installation'],$merchant]);
    if($enroll){
        vp3b_dir($path);
        // A stale site or second database cannot adopt a registered folder.
        if(!file_exists($marker)){
            $f=@fopen($marker,'xb');
            if($f){
                try{vp3b_require(fwrite($f,$expected)===64,'Could not register the private workspace.',507);}
                finally{fclose($f);}
            }
        }
    }
    vp3b_require(!is_link($marker) && is_file($marker) && hash_equals($expected,(string)@file_get_contents($marker)),
        'Restore the matching private Builder folder before continuing.',409);
}

// Bind the named test store to its actual issuer register. A changed site name
// or empty replacement register must never silently allocate a second store.
function sf_builder_register(?array $pinned):?array {
    if(!vp3d_enabled())return $pinned;
    require_once __DIR__.'/vp3-dispatch.php';
    $cfg=vp3d_config();
    $file=$cfg['dir'].'/dispatch-test.sqlite';
    $error='Restore the original test register and installation name.';
    vp3b_require(!is_link($file) && (!$pinned || ($pinned['site']===$cfg['site'] && is_file($file))),$error,409);
    try{
        return sf_builder_register_identity($cfg,$pinned,$error);
    }catch(PDOException $e){throw new Vp3BuilderProblem($error,409);}
}

function sf_builder_register_identity(array $cfg,?array $pinned,string $error):array {
    $db=Vp3Dispatch::database($cfg['dir']);
    if(!$pinned){
        $db->exec('CREATE TABLE IF NOT EXISTS dispatch_config (name TEXT PRIMARY KEY,value TEXT NOT NULL)');
        $db->prepare("INSERT OR IGNORE INTO dispatch_config VALUES('stoneward-register',?)")->execute([vp3b_id()]);
    }
    if($db->query("SELECT 1 FROM sqlite_master WHERE name='sealed_offers' AND type='table'")->fetchColumn() &&
        $db->query('SELECT 1 FROM sealed_offers LIMIT 1')->fetchColumn()){
        vp3b_require($db->query("SELECT 1 FROM dispatch_config WHERE name='test-key' AND length(value)=64")->fetchColumn(),
            $error,409);
    }
    $id=$db->query("SELECT value FROM dispatch_config WHERE name='stoneward-register'")->fetchColumn();
    vp3b_require(is_string($id) && preg_match('/\A[a-f0-9]{32}\z/',$id) &&
        (!$pinned || hash_equals($pinned['id'],$id)),$error,409);
    return ['site'=>$cfg['site'],'id'=>$id];
}

function sf_builder_merchant(array $user):array {
    $key=sf_builder_account($user);
    $before=sf_builder_book();
    $book=$before?:sf_builder_new_book();
    if(!array_key_exists($key,$book['operators'])){
        $legacy=sf_builder_hash([SF_ROOT,(int)$user['id'],$user['created_at']]);
        vp3b_require(!is_dir(sf_builder_vault($legacy)),
            'Have the server operator review the original workspace with the Stoneward migration tool.',409);
        $book['operators'][$key]=['scope'=>bin2hex(random_bytes(32)),'sellerActor'=>vp3b_id(),'legacy'=>false];
    }
    $merchant=$book['operators'][$key];
    vp3b_require($merchant,'The merchant was transferred. Reopen with the current administrator.',403);
    sf_builder_check_vault($book,$merchant,!isset($before['operators'][$key]));
    $book['dispatch']=sf_builder_register($book['dispatch']);
    if($book!==$before)sf_builder_save_book($before,$book);
    return $merchant;
}

function sf_builder_merchant_current(array $user,array $merchant):bool {
    $book=sf_builder_book();
    return ($book['operators'][sf_builder_account($user)]??null)===$merchant;
}
