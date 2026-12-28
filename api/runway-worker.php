<?php
declare(strict_types=1);
/** Optional one-shot recovery for submitted jobs when the browser closes mid-render. */
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/bootstrap.php';
require_once __DIR__.'/runway-hero.php';
try{
    $state=sf_runway_read();
    $jobs=array_merge($state['jobs'],$state['productions']??[]);
    if(!$jobs||!sf_runway_enabled())exit;
    $until=time()+45;
    $count=0;
    foreach($jobs as $job){
        if(isset($job['catalogOwner'])&&time()-$job['created']>86400)continue;
        if(in_array($job['state'],['ready','failed'],true)||$job['next']>microtime(true))continue;
        if($job['auto']&&$state['settings']['mode']!=='auto')continue;
        if(time()>=$until||$count>=8)break;
        try{
            $id=$job['id'];
            $preview=!$job['auto'];
            $personal=isset($job['play']);
            $advance=static fn($item)=>isset($item['catalogOwner'])?sf_runway_process($item,null):sf_runway_step($id,$preview,null,$personal);
            $job=$advance($job);
            // If the video just finished, submit its already-reserved voiceover.
            if($job['state']==='queued'&&in_array($job['stage'],['video','voice','avatar'],true)&&time()<$until)
                $job=$advance($job);
            echo $id.' '.$job['state'].PHP_EOL;
            $count++;
        }catch(SfRunwayError){continue;} // Removed or unpublished while pending.
    }
}catch(Throwable){fwrite(STDERR,"Check the Runway key and media cache in Admin.\n");exit(1);}
