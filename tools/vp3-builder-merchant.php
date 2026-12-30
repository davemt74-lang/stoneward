<?php
declare(strict_types=1);

// Server operator only. Never accept an assignment, account or path from HTTP.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
umask(0077);
$_SERVER['DOCUMENT_ROOT']=dirname(__DIR__);
require dirname(__DIR__).'/api/bootstrap.php';
require_once SF_ROOT.'/includes/vp3-builder-core.php';
require_once SF_ROOT.'/includes/vp3-builder-recording.php';
require_once SF_ROOT.'/includes/vp3-builder-installation.php';
require_once SF_ROOT.'/includes/vp3-dispatch.php';

function sf_merchant_user(string $id,bool $active=true):array {
    vp3b_require(preg_match('/\A[1-9][0-9]*\z/',$id) && (string)(int)$id===$id,'Use a numeric account ID.');
    $q=sf_db()->prepare('SELECT id,role,status,created_at FROM users WHERE id=?');
    $q->execute([$id]);
    $user=$q->fetch();
    vp3b_require($user && (!$active || ($user['role']==='admin' && $user['status']==='active')),
        'Choose an existing active administrator.');
    return $user;
}

function sf_merchant_inventory(array $merchant,?array $pinned):array {
    $root=sf_builder_vault($merchant['scope']);
    vp3b_require(is_dir($root.'/drafts') && !is_link($root.'/drafts') &&
        is_dir($root.'/editions') && !is_link($root.'/editions'),'Original private folder unavailable.');
    $drafts=glob($root.'/drafts/*.json');
    vp3b_require($drafts!==false,'Cannot read the private inventory.');
    $editionIds=[];
    foreach($drafts as $draft){
        vp3b_require(!is_link($draft),'Review the private files before moving.');
        foreach(vp3b_read($draft)['editions'] as $row){
            if(!isset($row['inventory']['dispatch.private']))continue;
            $id=vp3b_hex($row['edition']);
            $file=$root.'/editions/'.$id.'/dispatch.private';
            vp3b_require(is_file($file) && !is_link($file) &&
                hash_file('sha256',$file)===$row['inventory']['dispatch.private'],'Restore the frozen issue material.');
            $editionIds[$id]=$row['inventory']['dispatch.private'];
        }
    }
    $inventory=['drafts'=>count($drafts),'distribution_editions'=>count($editionIds)];
    if(!vp3d_enabled()){
        vp3b_require(!$pinned && !$editionIds,'Verify the original private test register first.');
        return $inventory;
    }
    $cfg=vp3d_config();
    $site=$cfg['site'];
    $store=substr(vp3b_hash(['test',$site,'stoneward',$merchant['scope']]),0,32);
    $seller=substr(vp3b_hash([$store,$merchant['sellerActor']]),0,32);
    $inventory+=['site'=>$site,'merchant'=>'test-'.$store,'seller'=>$seller,'offers'=>0,'orders'=>0,'units'=>0];
    $file=$cfg['dir'].'/dispatch-test.sqlite';
    vp3b_require(!is_link($file) && (!$pinned || ($pinned['site']===$site && is_file($file))),
        'Use the original site and private register.');
    if(!is_file($file)){
        vp3b_require(!$editionIds,'Restore the original distribution register.');
        return $inventory;
    }
    $db=Vp3Dispatch::database($cfg['dir']);
    if($pinned)sf_builder_register($pinned);
    if(!$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='sealed_offers'")->fetchColumn()){
        vp3b_require(!$editionIds,'Original distribution register required.');
        return $inventory;
    }
    // Also reject an old offer under another site name. Matching only by
    // merchant could report an empty register and conceal existing stock.
    foreach(array_keys($editionIds) as $id){
        $q=$db->prepare('SELECT store FROM sealed_offers WHERE edition=? AND store<>?');
        $q->execute([$id,$store]);
        vp3b_require(!$q->fetchColumn(),'This edition belongs to another test site.');
    }
    $rows=$db->prepare('SELECT edition,offer FROM sealed_offers WHERE store=?');
    $rows->execute([$store]);
    foreach($rows as $row){
        $offer=json_decode($row['offer'],true,32,JSON_THROW_ON_ERROR);
        $digest=$editionIds[$row['edition']]??null;
        $archive=$cfg['dir'].'/offers/'.vp3b_hex($row['edition']);
        vp3b_require($digest && $offer['merchant']==='test-'.$store && $offer['seller']===$seller &&
            $offer['dispatchDigest']===$digest && !is_link($archive) && is_file($archive) &&
            hash_file('sha256',$archive)===$digest,'Original register, issuer and Builder inventory must agree.');
        ++$inventory['offers'];
    }
    vp3b_require($pinned || !$editionIds || $inventory['offers']>0,
        'Verify a frozen offer against the original register before enrollment.');
    foreach(['orders'=>'test_orders','units'=>'units'] as $label=>$table){
        $q=$db->prepare("SELECT COUNT(*) FROM $table WHERE store=?");
        $q->execute([$store]);
        $inventory[$label]=(int)$q->fetchColumn();
    }
    return $inventory;
}

function sf_merchant_run(array $args):array {
    $mode=array_shift($args);
    if($mode==='status'){
        vp3b_require(count($args)===1,'Choose the current administrator.');
        $key=sf_builder_account(sf_merchant_user($args[0]));
        $book=sf_builder_book();
        $merchant=$book['operators'][$key]??null;
        vp3b_require($merchant,'No current assignment.');
        sf_builder_check_vault($book,$merchant);
        return ['revision'=>$book['revision'],'workspace'=>substr($merchant['scope'],0,12),
            'inventory'=>sf_merchant_inventory($merchant,$book['dispatch'])];
    }
    $review=$mode==='apply'?array_shift($args):null;
    $op=array_shift($args);
    vp3b_require(in_array($mode,['plan','apply'],true) && isset(['adopt'=>2,'transfer'=>2,'rollback'=>0][$op]) &&
        count($args)===['adopt'=>2,'transfer'=>2,'rollback'=>0][$op],
        'Use plan or apply REVIEW followed by adopt ADMIN ORIGINAL_ROOT, transfer FROM TO, or rollback.');
    $before=sf_builder_book();
    $operators=$before['operators']??[];
    if($op==='rollback'){
        $undo=$before['undo'][array_key_last($before['undo']??[])]??null;
        vp3b_require($undo,'No pending handover or adoption to roll back.');
        $merchant=$undo['merchant'];
        sf_builder_check_vault($before,$merchant);
        $changes=$undo['restore'];
        $accounts=$undo['accounts'];
        foreach($accounts as $id=>$key){
            if(!empty($changes[$key])){
                vp3b_require(sf_builder_account(sf_merchant_user((string)$id,$changes[$key]===$merchant))===$key,
                    'Restore the original administrator before rollback.');
                sf_builder_check_vault($before,$changes[$key]);
            }
        }
    }else{
        $user=sf_merchant_user($args[0],$op==='adopt');
        $key=sf_builder_account($user);
        $accounts=[$args[0]=>$key];
        if($op==='adopt'){
            $path=$args[1];
            vp3b_require(str_starts_with($path,'/') && !str_ends_with($path,'/') && !array_key_exists($key,$operators),
                'Adopt an unassigned administrator using the exact previous absolute root.');
            $merchant=['scope'=>sf_builder_hash([$path,(int)$user['id'],$user['created_at']]),
                'sellerActor'=>$args[0],'legacy'=>true];
            foreach($operators as $other)vp3b_require($merchant!==$other,'This merchant already has an operator.');
            $marker=sf_builder_vault($merchant['scope']).'/.stoneward-merchant';
            if(file_exists($marker) || is_link($marker)){
                vp3b_require($before,'Restore the original Stoneward site database.');
                sf_builder_check_vault($before,$merchant);
            }
            $changes=[$key=>$merchant];
        }else{
            $dest=sf_builder_account(sf_merchant_user($args[1]));
            $accounts[$args[1]]=$dest;
            $merchant=$operators[$key]??null;
            vp3b_require($key!==$dest && $merchant,'Select a current merchant and a different administrator.');
            sf_builder_check_vault($before,$merchant);
            // Opening Builder once creates an empty workspace. Keep that
            // assignment for rollback, but never hide a working merchant.
            if(!empty($operators[$dest])){
                $prior=$operators[$dest];
                sf_builder_check_vault($before,$prior);
                $dir=sf_builder_vault($prior['scope']);
                vp3b_require(!$prior['legacy'] && is_dir($dir.'/drafts') && !is_link($dir.'/drafts') &&
                    array_diff(scandir($dir.'/drafts'),['.','..'])===[] &&
                    is_dir($dir.'/editions') && !is_link($dir.'/editions') &&
                    array_diff(scandir($dir.'/editions'),['.','..'])===[],
                    'That administrator already manages another workspace.');
            }
            $changes=[$key=>false,$dest=>$merchant];
        }
    }
    $inventory=sf_merchant_inventory($merchant,$before['dispatch']??null);
    $plan=['operation'=>$op,'accounts'=>array_keys($accounts),'revision'=>$before['revision']??0,
        'workspace'=>substr($merchant['scope'],0,12),'inventory'=>$inventory];
    $digest=vp3b_hash([$plan,$before,$changes,$accounts]);
    if($mode==='plan')return $plan+['review'=>$digest];
    vp3b_require(is_string($review) && hash_equals($digest,$review),'Review the current mapping before applying it.');
    // Initialize before enrollment so an interrupted adoption keeps the same
    // installation ID for a reviewed retry. No inventory is ever rewritten.
    if(!$before){
        sf_builder_save_book([],sf_builder_new_book());
        $before=sf_builder_book();
        vp3b_require($before['revision']===1 && !$before['operators'],'Review the latest account assignments.');
    }
    $book=$before;
    $book['dispatch']=sf_builder_register($book['dispatch']);
    if($op==='adopt')sf_builder_check_vault($book,$merchant,true);
    $restore=[];
    foreach($changes as $key=>$assignment){
        $restore[$key]=$operators[$key]??null;
        if($assignment===null)unset($book['operators'][$key]);
        else $book['operators'][$key]=$assignment;
    }
    if($op==='rollback')array_pop($book['undo']);
    else $book['undo'][]=compact('accounts','merchant','restore');
    $book['history'][]=['time'=>gmdate('c'),'review'=>$review]+$plan;
    sf_builder_save_book($before,$book);
    return $plan+['applied'=>true];
}

try{
    echo vp3b_encode(sf_merchant_run(array_slice($argv,1)))."\n";
}catch(Throwable $e){
    fwrite(STDERR,($e instanceof Vp3BuilderProblem?$e->getMessage():'Check the site database and private inventory.')."\n");
    exit(1);
}
