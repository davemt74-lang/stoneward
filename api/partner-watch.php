<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** Account and film access must already have been checked. Three ordered samples
 * of the contiguous played range plus a server clock gate the reward handoff. */
function sf_partner_watch(array &$sessions,int $uid,string $job,int $seconds,array $input,int $now): ?array {
    foreach($sessions as $k=>$entry)if(($entry['at']??0)<$now-120000)unset($sessions[$k]);
    $key=hash('sha256',$uid.':'.$job);
    $step=$input['step']??null;
    $elapsed=$input['elapsed']??null;
    $duration=$seconds*1000;
    if(!is_int($step)||$step<0||$step>2||!is_int($elapsed)||$elapsed<0||$elapsed>$duration+1000)return null;
    if($step===0){
        if($elapsed>$duration*.22)return null;
        $sessions[$key]=['token'=>bin2hex(random_bytes(16)),'at'=>$now,'start'=>$elapsed,'step'=>0,'elapsed'=>$elapsed];
        if(count($sessions)>128)array_shift($sessions);
    }else{
        $s=$sessions[$key]??null;
        if(!$s||($input['watch']??null)!==$s['token'])return null;
        if($step===$s['step'])return ['watch'=>$s['token'],'step'=>$step];
        if($s['step']+1!==$step||$elapsed<($step===1?.2:.4)*$duration||
            $elapsed<=$s['elapsed']||$elapsed-$s['start']>2*($now-$s['at'])+450||
            ($step===2&&$now-$s['at']<$duration*.16))return null;
        $sessions[$key]['step']=$step;
        $sessions[$key]['elapsed']=$elapsed;
    }
    return ['watch'=>$sessions[$key]['token'],'step'=>$step];
}
