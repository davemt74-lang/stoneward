<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/runway-avatar.php';

require_once __DIR__.'/runway-models.php';

const SF_RUNWAY_QUALITY=['mode'=>'cinematic','avatarId'=>'','interactions'=>true,'videoReplies'=>false,'adaptive'=>true,'pictureModel'=>'gen4_turbo','autoScene'=>false];

function sf_runway_quality_settings(array $user,array $body): void {
    foreach(['videoReplies','adaptive'] as $flag){
        if(array_key_exists($flag,$body)&&!is_bool($body[$flag]))throw new SfRunwayError('Review the conversation settings.');
    }
    if(!empty($body['videoReplies'])&&(($body['confirmVideoReplies']??false)!==true||empty($body['interactions'])))
        throw new SfRunwayError('Enable interactions and confirm the additional paid video.');
    $mode=$body['mode']??null;
    $avatar=$body['avatarId']??'';
    if($avatar!=='')$avatar=sf_runway_avatar_id($avatar);
    $autoScene=$body['autoScene']??false;
    $model=$body['pictureModel']??'gen4_turbo';
    $active=$body['activeModels']??[$model];
    if(!is_array($active)||!array_is_list($active)||!$active||count($active)>count(SF_RUNWAY_PICTURES))
        throw new SfRunwayError('Choose one or more active cinematic models.');
    $seen=[];
    foreach($active as $name){
        if(!is_string($name)||!isset(SF_RUNWAY_PICTURES[$name])||isset($seen[$name]))
            throw new SfRunwayError('Choose each supported model once.');
        $seen[$name]=true;
    }
    if(!is_string($model)||!isset(SF_RUNWAY_PICTURES[$model])||!is_bool($autoScene)
        ||!in_array($mode,['cinematic','avatar','hybrid','auto'],true)||!is_bool($body['interactions']??null)
        ||!is_string($body['pronunciation']??'')||($mode!=='cinematic'&&$avatar===''&&!$autoScene))
        throw new SfRunwayError('Review the playback method, avatar ID and voice settings.');
    if(($mode!=='cinematic'||$avatar!==''||$autoScene)&&($body['confirmed']??false)!==true)
        throw new SfRunwayError('Confirm permission to use this custom avatar and voice.');
    sf_runway_save_pronunciation((int)$user['id'],sf_runway_first_name($user['display_name']??''),$body['pronunciation']??'');
    sf_runway_update(static function(&$state)use($mode,$avatar,$body,$autoScene,$active){
        if(sf_runway_routing($state)['activeModels']!==$active)$state['modelCursor']=0;
        $state['quality']=['mode'=>$mode,'avatarId'=>$avatar,'interactions'=>$body['interactions'],'autoScene'=>$autoScene,
            'adaptive'=>$body['adaptive']??$state['quality']['adaptive']??true,
            'videoReplies'=>$body['interactions']&&($body['videoReplies']??$state['quality']['videoReplies']??false),
            'pictureModel'=>$active[0],'activeModels'=>$active];
        $state['heroUpdated']=time();
    });
    sf_runway_log('settings','ok','Saved production preferences for future messages.');
}

function sf_runway_scene_allowed(array $item): bool {
    // Embedded audio may contain a name. Only a dedicated visual from a private Admin catalog
    // can be opted in. Listener deliveries and archives never enter this code path.
    return ($item['kind']??'cinematic')==='cinematic'&&!$item['archived']&&isset($item['owner'])
        &&in_array($item['audio'],['mp3','wav'],true);
}

function sf_runway_review(int $uid,string $id,array $body): void {
    $item=sf_runway_catalog_owned(sf_runway_read(),$uid,$id);
    $review=$body['review']??null;
    $face=$body['face']??null;
    $sync=$body['sync']??null;
    $sceneLabel=$body['sceneLabel']??'';
    $shared=$body['shared']??null;
    $ratings=['pending','pass','fail'];
    if($item['archived']||!is_bool($shared)||!in_array($review,['pending','approved','rejected'],true)
        ||!in_array($face,$ratings,true)||!in_array($sync,$ratings,true)||!is_string($sceneLabel))
        throw new SfRunwayError('Choose an active video and review status.');
    if($review==='approved'&&($face==='fail'||$sync==='fail'||
        (($item['kind']??'')==='avatar'&&($face!=='pass'||$sync!=='pass'))))
        throw new SfRunwayError('Check the face and speech before approving this take.');
    $sceneLabel=trim($sceneLabel);
    if($sceneLabel!=='')$sceneLabel=sf_runway_production_text($sceneLabel,1,64,'scene name');
    if($shared&&(!sf_runway_scene_allowed($item)||$review!=='approved'||$sceneLabel===''))
        throw new SfRunwayError('Only a named, approved scene with a separate silent picture can be shared.');
    $fields=compact('review','face','sync','sceneLabel','shared');
    $temp=null;
    if($shared){
        $source=sf_runway_source($item['source']);
        if(!sf_runway_valid($item,$source))throw new SfRunwayError('The original reference image changed.');
        // Detach the silent file from the catalog. Existing deliveries survive revocation or deletion.
        if(empty($item['sceneKey'])||!is_file(SF_RUNWAY_DIR.'/'.$item['sceneKey'].'.mp4'))
            $temp=sf_runway_remix_copy($item,'video');
    }
    try{
        sf_runway_update(static function(&$state)use($uid,$id,$fields,$item,$temp){
            if(sf_runway_catalog_owned($state,$uid,$id)!==$item)throw new SfRunwayError('This video changed. Refresh and try again.');
            if($temp){
                $key=bin2hex(random_bytes(16));
                if(!rename($temp,SF_RUNWAY_DIR.'/'.$key.'.mp4'))throw new SfRunwayError('Unable to save this scene.');
                $fields['sceneKey']=$key;
            }
            $state['catalog'][$id]=$fields+$item;
        });
    }finally{if($temp&&is_file($temp))@unlink($temp);}
}

function sf_runway_quality_studio(array $user): array {
    $uid=(int)$user['id'];
    $first=sf_runway_first_name($user['display_name']??'');
    $state=sf_runway_read();
    $settings=($state['quality']??[])+SF_RUNWAY_QUALITY;
    $settings['activeModels']??=[$settings['pictureModel']];
    $settings['pronunciation']=sf_runway_pronunciation($uid,$first);
    $scope=sf_runway_balance_scope();
    $spec=sf_runway_format($state['settings']['format']);
    $format=['voiceCost'=>$spec['voiceCost'],'quote'=>sf_runway_quote($spec['seconds'],sf_runway_avatar_limit($spec),SF_RUNWAY_STILL,SF_RUNWAY_STILL)];
    $items=[];$jobs=[];$sources=sf_runway_sources();
    $metrics=sf_runway_engagement_summary($state)+['credits'=>$state['qualityCredits']??0,'saved'=>$state['qualitySavings']??0,'scenes'=>0];
    foreach(array_reverse($state['catalog']??[]) as $item){
        if($item['owner']!==$uid||$item['archived'])continue;
        $reason='';$estimate=0;
        try{
            if(!isset($sources[$item['source']])||!sf_runway_valid($item,$sources[$item['source']]))
                throw new SfRunwayError('The published reference changed.');
            if(!$item['audio'])throw new SfRunwayError('Use a catalog take with separate narration.');
            $estimate=sf_runway_take(sf_runway_catalog_dir($item).'/audio',$item['audio'])['credits'];
        }catch(SfRunwayError $e){$reason=$e->getMessage();}
        if(!empty($item['shared']))++$metrics['scenes'];
        $items[]=sf_runway_catalog_view($item)+sf_runway_model_options($state,$item,$estimate,$scope)+array_intersect_key($item,array_flip(['review','face','sync','sceneLabel','shared']))
            +['kind'=>'cinematic','review'=>'pending','face'=>'pending','sync'=>'pending','sceneLabel'=>'','shared'=>false,
                'canShare'=>sf_runway_scene_allowed($item),'estimate'=>$estimate,'reason'=>$reason];
    }
    foreach(array_reverse($state['productions']??[]) as $job){
        if($job['catalogOwner']!==$uid||(empty($job['group'])&&($job['kind']??'')!=='avatar')||time()-$job['created']>86400)continue;
        $links=isset($job['artKey'])?sf_runway_art_links($state,$job['id'],$job['artKey']):[];
        $jobs[]=$links+['savedId'=>sf_runway_catalog_existing($state,$uid,$job['id'])['id']??'',
            'model'=>$job['model']??SF_RUNWAY_AVATAR,'stage'=>$job['designStage']??$job['stage'],
            'message'=>sf_runway_debug_message($job['message']??'')]+
            array_intersect_key($job,array_flip(['id','title','parent','group','state','progress']));
    }
    $outcomes=sf_runway_outcomes($state);
    $intelligence=sf_runway_insights($state['insights']??[]);
    $draft=sf_runway_compare_draft($state,$user,$scope);
    return compact('settings','items','jobs','metrics','first','format','outcomes','draft','intelligence')+sf_runway_counters($state);
}

/** Match a director-approved opening to the current published image, genre, time and engagement.
 * Keep catalog titles, text, prompts and audio private. Never place a talking shot into visuals. */
function sf_runway_select_scene(array $state,array $plan,array $brief,array $memory,bool $opening): ?string {
    $scores=[];
    $terms=match($brief['daypart']??''){
        'morning'=>'morning|dawn|sunrise','afternoon'=>'afternoon|daylight|sunny',
        'evening'=>'evening|sunset|golden','night'=>'night|campfire|moon|late',default=>''
    };
    foreach($state['catalog']??[] as $item){
        if(($item['filmKey']??'')!==($plan['filmKey']??''))continue;
        if(empty($item['shared'])||($item['review']??'')!=='approved'||!sf_runway_scene_allowed($item)||
            $item['sha']!==$plan['sha']||empty($item['sceneKey']))continue;
        $key=$item['sceneKey'];
        $path=SF_RUNWAY_DIR.'/'.$key.'.mp4';
        if(!is_file($path)||is_link($path))continue;
        $match=$item['scene']===$plan['scene'];
        $direction=$plan['direction'];
        $p=$item['performance']??[];
        $topic=isset($p['topic'])&&$p['topic']===$plan['performance']['topic'];
        if($opening&&!empty($brief['requiresPortrait'])&&($item['cinema']['key']??null)!==($plan['cinema']['key']??''))continue;
        if(!$opening){
            if(($item['model']??'gen4_turbo')!==($plan['model']??'gen4_turbo'))continue;
            if(!$match||($item['seconds']??5)!==$plan['seconds'])continue;
            if(!empty($p)&&!$topic&&($direction['topic']!=='auto'||!str_starts_with($p['variant']??'','scenery-')))continue;
            if($direction['camera']!=='auto'&&($p['camera']??'')!==$plan['performance']['camera'])continue;
            if($direction['tone']!=='auto'&&($p['tone']??'')!==$plan['performance']['tone'])continue;
            if(isset($p['intensity'])&&$p['intensity']!==$direction['intensity'])continue;
        }
        $score=($match?30:0)+($topic?18:0)+($terms&&preg_match('/'.$terms.'/i',$item['sceneLabel'])?8:0);
        foreach(array_slice($memory,0,6) as $offset=>$entry)if($entry['shot']===$key)$score-=max(1,36-7*$offset);
        $scores[$key]=$score;
    }
    arsort($scores);
    return array_key_first($scores);
}

function sf_runway_cast_plan(array $state,array $plan,array $brief,array $memory): ?array {
    if(isset($brief['avatarMode'])){
        if($brief['avatarMode']==='hybrid')$plan['leadId']=sf_runway_select_scene($state,$plan,$brief,$memory,true);
        $plan['kind']='avatar';
        $plan['loop']=false;
        $plan['prompt']='Custom Runway avatar synchronized to the selected private narration.';
        return $plan;
    }
    if($plan['direction']['sourcing']==='new')return null;
    $id=sf_runway_select_scene($state,$plan,$brief,$memory,false);
    if(!$id)return null;
    $plan['reuse']=$id;
    foreach($state['catalog']??[] as $item){
        if(($item['sceneKey']??'')===$id&&!empty($item['cinema']))$plan['cinema']=$item['cinema'];
    }
    $plan['approvedScene']=true;
    return $plan;
}

function sf_runway_analysis_file(array $record,bool $catalog): array {
    if(($record['kind']??'')!=='avatar'||!in_array($record['analysisExt']??'', ['mp3','wav'],true))
        throw new SfRunwayError('No caption track available.');
    $record['audio']=$record['analysisExt'];
    return sf_runway_library_file($record,$catalog,'audio');
}

function sf_runway_opening_file(array $job): array {
    if(($job['kind']??'')!=='avatar'||empty($job['leadId'])||!preg_match('/^[a-f0-9]{32}$/D',$job['leadId']))
        throw new SfRunwayError('No opening available.');
    $path=SF_RUNWAY_DIR.'/'.$job['leadId'].'.mp4';
    if(is_link($path)||!is_file($path))throw new SfRunwayError('Opening unavailable.');
    return [$path,'video/mp4'];
}
