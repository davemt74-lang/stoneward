<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** Scope cached organization data to this encrypted credential, including same-second replacements. */
function sf_runway_balance_scope(): string {
    $row=sf_ai_provider_row('runway');
    if(empty($row['enabled'])||empty($row['secret_payload']))return '';
    return hash('sha256',$row['secret_payload'].'|'.$row['updated_at']);
}

function sf_runway_balance_report(array $state,string $scope): array {
    $sample=$state['balance']??[];
    if($scope===''||($sample['scope']??'')!==$scope||!isset($sample['credits'],$sample['checkedAt']))
        return ['credits'=>null,'checkedAt'=>null,'stale'=>true];
    return ['credits'=>$sample['credits'],'checkedAt'=>$sample['checkedAt'],
        'stale'=>isset($sample['failedAt'])||$sample['checkedAt']<=time()-60
            ||($sample['started']??0)<($state['balanceChanged']??0)];
}

/** A delayed response must never overwrite a newer reading or erase an intervening render. */
function sf_runway_store_balance(string $scope,float $started,?float $credits,int $now): void {
    try{
        sf_runway_update(static function(&$state)use($scope,$started,$credits,$now){
            $old=$state['balance']??[];
            if(($old['started']??0)>$started)return;
            $sample=['scope'=>$scope,'started'=>$started];
            if($credits!==null)$sample+=['credits'=>$credits,'checkedAt'=>$now];
            else{
                $sample['failedAt']=$now;
                if(($old['scope']??'')===$scope)$sample+=array_intersect_key($old,['credits'=>true,'checkedAt'=>true]);
            }
            $state['balance']=$sample;
        });
    }catch(Throwable){
        // A cache problem must not turn a successful organization lookup into a credential error.
        sf_runway_log('storage','warning','Could not save the Runway balance. Check the local cache.');
    }
}

/** Explicit connection checks and private preflights always read Runway. Coalesce passive DDD requests only. */
function sf_runway_refresh_balance(bool $force=false): array {
    $lock=null;
    try{
        if(!$force){
            sf_runway_ensure_dir();
            $lock=@fopen(SF_RUNWAY_DIR.'/.balance-lock','c');
            if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))throw new SfRunwayError('A balance refresh is already in progress.');
        }
        $scope=sf_runway_balance_scope();
        if(!$force){
            $state=sf_runway_read();
            $view=sf_runway_balance_report($state,$scope);
            if(!$view['stale'])return ['balance'=>$view['credits'],'checkedAt'=>$view['checkedAt']];
            if(($state['balance']['scope']??'')===$scope&&($state['balance']['failedAt']??0)>time()-60)
                throw new SfRunwayError('Recent balance check failed. Use Check connection to try again.');
        }
        $started=microtime(true);
        try{$credits=sf_runway_balance();}
        catch(Throwable $e){
            if($scope!=='')sf_runway_store_balance($scope,$started,null,time());
            throw $e;
        }
        if($scope===''||$scope!==sf_runway_balance_scope())
            throw new SfRunwayError('Runway settings changed during the check. Check the connection again.');
        $now=time();
        sf_runway_store_balance($scope,$started,$credits,$now);
        return ['balance'=>$credits,'checkedAt'=>$now];
    }finally{if(is_resource($lock))fclose($lock);}
}
