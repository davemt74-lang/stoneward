<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/runway-frame-check.php';

/** A production design is scoped to a provider project and public visual
 * directions. Private compositions are isolated by job and are never pooled. */
function sf_runway_design(array $state,array $job,?string $scope=null): array {
    $job['analysis']??=$state['references'][$job['sha']]??[];
    $cinema=$job['cinema']??sf_runway_atmosphere($job);
    $key=hash('sha256','scene-v1|'.($scope??sf_runway_balance_scope()).'|'.$cinema['key'].(!empty($job['experience'])?'|'.$job['id']:''));
    // An unreviewed cache entry can never stand in for a checked frame.
    if(!empty($job['frameCheck']['enabled'])&&!empty($job['play'])&&empty($job['autoAvatar']))
        $key=hash('sha256','review-v1|'.$key);
    return [$key,$cinema];
}

function sf_runway_art_file(string $key,string $part): string {
    if(!preg_match('/^[a-f0-9]{64}$/D',$key)||!in_array($part,['scene','portrait'],true))
        throw new SfRunwayError('Unknown image.');
    return SF_RUNWAY_DIR.'/art-'.$key.'-'.$part;
}

function sf_runway_art_exists(array $state,string $key,string $part): bool {
    if(empty($state['artwork'][$key][$part]))return false;
    $path=sf_runway_art_file($key,$part);
    return !is_link($path)&&is_file($path);
}

function sf_runway_art_bytes(string $path): array {
    if(is_link($path)||!is_file($path)||filesize($path)>3700000)
        throw new SfRunwayError('Generated reference unavailable or too large.');
    $data=file_get_contents($path);
    $info=$data?@getimagesizefromstring($data):false;
    if(!$info||$info[0]*$info[1]>16000000||min($info[0],$info[1])<128||
       !in_array($info['mime'],['image/png','image/jpeg','image/webp'],true))
        throw new SfRunwayError('Runway did not return a usable reference image.');
    return [$info['mime'],$data];
}

function sf_runway_art_uri(string $key,string $part): string {
    [$mime,$data]=sf_runway_art_bytes(sf_runway_art_file($key,$part));
    return 'data:'.$mime.';base64,'.base64_encode($data);
}

function sf_runway_art_links(array $state,string $id,string $key): array {
    $links=[];
    foreach(['scene','portrait'] as $part){
        $links['generated'.ucfirst($part)]=sf_runway_art_exists($state,$key,$part)?
            'api/runway-quality-image.php?id='.$id.'&part='.$part:'';
    }
    return $links;
}

function sf_runway_apply_design(array &$job,array $state,bool $avatar): void {
    $job['autoAvatar']=$avatar;
    [$key,$job['cinema']]=sf_runway_design($state,$job);
    $job['artKey']=$key;
    $job['artCosts']=[];
    foreach($avatar?['scene','portrait']:['scene'] as $part){
        if(isset($job['artCosts']['scene'])||!sf_runway_art_exists($state,$key,$part))$job['artCosts'][$part]=SF_RUNWAY_STILL;
    }
    if(!$avatar&&!empty($job['frameCheck']['enabled'])&&!empty($job['play'])&&isset($job['artCosts']['scene']))
        $job['artCosts']['retries']=sf_runway_frame_allowance($job);
}

function sf_runway_art_request(array $job,array $source,string $part): array {
    if($part==='casting'){
        // A live preset is required for registration. The rendered video
        // uses speech.type=audio with the actual selected recording.
        return ['avatars',[
            'name'=>'Studio '.substr($job['artKey'],0,12),
            'referenceImage'=>sf_runway_art_uri($job['artKey'],'portrait'),
            'personality'=>'A thoughtful recording artist addressing one listener warmly and conversationally.',
            'voice'=>['type'=>'runway-live-preset','presetId'=>'adrian'],
        ]];
    }
    $refs=[['uri'=>sf_runway_image($source),'tag'=>'artist']];
    if($part==='scene'&&isset($job['film']['priorArt'])){
        $key=$job['film']['priorArt'];
        if((sf_runway_read()['artwork'][$key]['scope']??'')!==sf_runway_balance_scope())
            throw new SfRunwayRejected('The earlier scene is no longer available for this production.');
        $refs[]=['uri'=>sf_runway_art_uri($key,'scene'),'tag'=>'previous'];
    }
    if($part==='portrait')$refs[]=['uri'=>sf_runway_art_uri($job['artKey'],'scene'),'tag'=>'scene'];
    $prompt=$job['cinema'][$part.'Prompt'];
    if($part==='scene'&&empty($job['film'])&&!empty($job['story']['previous'])&&($play=sf_runway_owner($job)))
        sf_runway_attach_previous($job,$play,$refs,$prompt);
    return ['text_to_image',['model'=>'gen4_image_turbo','ratio'=>$part==='scene'?'1680:720':'1024:1024',
        'referenceImages'=>$refs,'promptText'=>$prompt]];
}

/** One caller drives each still. Other jobs share the result and never
 * retry a peer's POST. Never hold the global index lock over network I/O. */
function sf_runway_art_claim(array $job,string $part): bool {
    return sf_runway_update(static function(&$state)use($job,$part){
        $art=&$state['artwork'][$job['artKey']];
        if($part==='casting'?!empty($art['avatar']):sf_runway_art_exists($state,$job['artKey'],$part))return false;
        $claim=$art['active']??null;
        if($claim&&$claim['id']!==$job['id']){
            $peer=$state[$claim['bucket']][$claim['id']]??null;
            if($peer&&!in_array($peer['state'],['ready','failed'],true))return false;
        }
        $art['active']=['bucket'=>sf_runway_job_bucket($job),'id'=>$job['id']];
        return true;
    });
}

function sf_runway_art_wait(array &$job): void {
    // Waiting on another job is a normal poll. Keep the browser off its
    // fast transition timer without implying the clip is ready to play.
    if($job['state']==='queued')$job['state']='preparing';
    $job['next']=microtime(true)+5;
    sf_runway_save_job($job);
}

/** Return true if preparation consumed this poll. Cached components are
 * skipped in the same pass, without delaying a short listener message. */
function sf_runway_art_step(array &$job,array $source): bool {
    $key=$job['artKey'];
    $state=sf_runway_read();
    if(sf_runway_design($state,$job)[0]!==$key)throw new SfRunwayRejected('The Runway project changed. Start a new production.');
    if(!isset($job['artTask'])){
        foreach($job['autoAvatar']?['scene','portrait','casting']:['scene'] as $part){
            if($part==='casting'&&!empty($state['artwork'][$key]['avatar'])){
                $job['avatarId']=sf_runway_avatar_id($state['artwork'][$key]['avatar']);
                continue;
            }
            if($part!=='casting'&&sf_runway_art_exists($state,$key,$part)){
                // A different job may have supplied the still during this reservation.
                $job['target']-=$job['artCosts'][$part]??0;
                unset($job['artCosts'][$part]);
                if($part==='scene')sf_runway_frame_release($job);
                continue;
            }
            $job['designStage']=$part;
            if($part!=='casting'&&empty($job['artCosts'][$part])){
                $leader=$state['productions'][$job['waitFor']??'']??null;
                if(!$leader||in_array($leader['state'],['failed','ready'],true))
                    throw new SfRunwayRejected('Shared reference unavailable. No video was submitted.');
                sf_runway_art_wait($job);
                return true;
            }
            $images=[];
            [$path,$body]=!empty($job['experience'])?sf_runway_gift_art_request($job,$source,$images):sf_runway_art_request($job,$source,$part);
            if($part==='scene'&&!empty($job['frameCheck']['enabled'])&&!empty($job['play'])&&!$job['autoAvatar']){
                sf_runway_frame_preflight($job);
                $body['promptText']=sf_runway_frame_correct($body['promptText'],$job['frameReviews']??[]);
            }
            if(!sf_runway_art_claim($job,$part)){
                sf_runway_art_wait($job);
                return true;
            }
            $job['state']='sending';
            $job['exposure']=$job['artCosts'][$part]??0;
            sf_runway_save_job($job);
            $result=sf_runway_request($path,$body);
            if($images)sf_runway_gift_record($job,'image',$images);
            $job['spent']+=$job['exposure'];
            $job['spentImages']=($job['spentImages']??0)+$job['exposure'];
            unset($job['exposure'],$job['artCosts'][$part]);
            $job['artTask']=$result['id'];
            $job['state']='pending';
            $job['errors']=0;
            sf_runway_art_wait($job);
            return true;
        }
        $job['artDone']=true;
        unset($job['designStage']);
        return false;
    }

    $part=$job['designStage'];
    $casting=$part==='casting';
    $result=sf_runway_request(($casting?'avatars/':'tasks/').$job['artTask']);
    $status=$result['status']??'';
    if(in_array($status,$casting?['PROCESSING']:['PENDING','THROTTLED','RUNNING'],true)){
        $job['errors']=0;
        sf_runway_art_wait($job);
        return true;
    }
    if($status!==($casting?'READY':'SUCCEEDED'))
        throw new SfRunwayError($casting?'Runway could not register the portrait. Check the reference face.':'Runway could not complete the reference image.');
    if($casting){
        $value=sf_runway_avatar_id($job['artTask']);
    }else{
        $url=$result['output'][0]??null;
        if(!is_string($url))throw new SfRunwayError('No generated reference was returned.');
        $path=sf_runway_art_file($key,$part);
        $temp=$path.'.'.bin2hex(random_bytes(8));
        try{
            sf_runway_download($url,$temp,3700000);
            sf_runway_art_bytes($temp);
            if($part==='scene'&&!sf_runway_frame_review($job,$source,$temp))return true;
            if(!rename($temp,$path))throw new SfRunwayError('Unable to keep the generated reference.');
        }finally{if(is_file($temp))@unlink($temp);}
        $value=true;
    }
    sf_runway_update(static function(&$state)use($key,$casting,$part,$value,$job){
        $art=&$state['artwork'][$key];
        if(($art['active']['id']??'')!==$job['id'])throw new SfRunwayError('The reference changed. Refresh the studio.');
        unset($art['active']);
        $art[$casting?'avatar':$part]=$value;
        // Replacing a missing file must invalidate any dependent portrait.
        if($part==='scene'){
            $art['scope']=sf_runway_balance_scope();
            unset($art['portrait'],$art['avatar']);
        }
        if($part==='portrait')unset($art['avatar']);
    });
    sf_runway_log($part,'ok',$casting?'The matching avatar is ready.':'Generated and verified the '.$part.' reference.');
    unset($job['artTask']);
    $job['errors']=0;
    $job['progress']=max($job['progress'],['scene'=>5,'portrait'=>10,'casting'=>15][$part]);
    $job['state']='queued';
    $job['next']=0;
    sf_runway_save_job($job);
    return true;
}
