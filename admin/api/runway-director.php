<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
require_once SF_ROOT.'/api/runway-hero.php';
header('Cache-Control: private, no-store');
$method=$_SERVER['REQUEST_METHOD']??'GET';
if(!in_array($method,['GET','POST'],true))sf_json_response(['ok'=>false],405);
$user=sf_admin_require_auth($method==='POST');
$csrf=sf_admin_csrf();
session_write_close();
if((int)($_SERVER['CONTENT_LENGTH']??0)>24576)sf_json_response(['ok'=>false],413);

/** Restrict preview images to the published reference and the current
 * administrator's own existing stills. Never expose a listener job. */
function sf_director_images(array $state,array $user): array {
    $images=[];
    foreach(sf_runway_sources() as $id=>$source){
        $images[]=['name'=>$source['label'],'url'=>'api/runway-reference.php?source='.rawurlencode((string)$id).'&v='.$source['sha']];
    }
    foreach(['tests','catalog'] as $bucket){
        foreach(array_reverse($state[$bucket]??[]) as $id=>$item){
            if(!empty($item['play'])||!empty($item['archived'])||!empty($item['libraryHidden'])||
                (int)($item['testOwner']??$item['owner']??0)!==(int)$user['id']||empty($item['artKey']))continue;
            if(!sf_runway_art_exists($state,$item['artKey'],'scene'))continue;
            if($bucket==='tests'&&!sf_runway_test_valid($item,sf_runway_test_context($user)))continue;
            $images[]=['name'=>'Studio still · '.($item['title']??gmdate('M j H:i',$item['created'])),
                'url'=>'api/runway-quality-image.php?part=scene&id='.rawurlencode((string)$id)];
            if(count($images)>=30)break 2;
        }
    }
    return $images;
}

function sf_director_number(array $data,string $key,int $default,int $min,int $max): int {
    $v=$data[$key]??$default;
    if(!is_int($v)||$v<$min||$v>$max)throw new InvalidArgumentException();
    return $v;
}

/** All past scenes are replayed from bounded, fictional events. Nothing
 * in the request can select an account, deliver an offer or submit a job. */
function sf_director_preview(array $data,array $tracks,array $state,bool $sample): array {
    $persona=$data['persona']??'dawn';
    $history=$data['history']??[];
    if(!in_array($persona,['dawn','echo','tide'],true)||!is_array($history)||!array_is_list($history)||count($history)>24)
        throw new InvalidArgumentException();
    $model=$data['model']??sf_runway_routing($state)['activeModels'][0];
    if(!is_string($model)||!isset(SF_RUNWAY_PICTURES[$model]))throw new InvalidArgumentException();
    $retries=sf_director_number($data,'retries',1,0,2);
    $attempt=sf_director_number($data,'attempt',1,1,3);
    $issues=$data['issues']??[];
    if(!is_array($issues)||!array_is_list($issues)||count($issues)>5||array_filter($issues,static fn($i)=>!in_array($i,SF_RUNWAY_FRAME_AXES,true)))throw new InvalidArgumentException();
    $duo=($data['listener']??true)===true;
    $format=sf_runway_format($state['settings']['format']);
    $picture=sf_runway_picture_cost($model,$format['seconds']);
    $max=$picture+SF_RUNWAY_STILL*(1+$retries)+$format['voiceCost'];
    $owner=hash('sha256','rehearsal|'.$persona);
    $memory=$excluded=$timeline=$heard=[];
    $profiles=['dawn'=>['acoustic','lyrics'],'echo'=>['electric','chorus'],'tide'=>['story','voice']];
    $signals=$profiles[$persona];
    $priorBrand='';
    $data['track']??=array_key_first($tracks);
    foreach([...$history,$data] as $i=>$step){
        if(!is_array($step))throw new InvalidArgumentException();
        $id=$step['track']??null;
        $day=$step['daypart']??'morning';
        if(!is_string($id)||!isset($tracks[$id])||!in_array($day,SF_PARTNER_DAYPARTS,true))throw new InvalidArgumentException();
        $track=$tracks[$id];
        $brief=['daypart'=>$day,'song'=>$track['title'],'album'=>$track['release']??'',
            'liked_song'=>($step['favorite']??false)===true,'replay'=>in_array($id,$heard,true),
            'other_recent_songs'=>count($heard),'min_words'=>$format['minWords']-1,'max_words'=>$format['maxWords']-1,
            'max_characters'=>$format['maxCharacters']-7];
        $signals=sf_runway_dialogue_memory([...$signals,...sf_runway_dialogue_match(sf_runway_journey_terms($track))]);
        $story=sf_story_compose($owner,$memory,$brief,$signals,hash('sha256',json_encode([$heard,$id,$day,$brief['liked_song']])));
        $context=$brief+['signals'=>$signals,'seed'=>$story['seed'],'chapter'=>$story['number'],'story'=>implode(' ',[$story['place'],$story['focus'],$story['goal']]),
            'excluded'=>$excluded,'memory'=>true,'previousBrand'=>$priorBrand,'lastChoice'=>$memory['lastChoice']??'','finished'=>count($heard)];
        $match=$sample?null:sf_partner_preview_track($track,$day,$max,$context);
        if($i===count($history))break;
        $choice=$step['choice']??'';
        if(!is_string($choice)||(!isset(SF_STORY_CHOICES[$choice])&&$choice!=='song'))throw new InvalidArgumentException();
        $memory['last']='mock-'.$i;
        $memory['history'][]=['place'=>$story['place'],'light'=>$story['light'],'id'=>$memory['last'],
            'outcome'=>'completed','choice'=>$choice,'heard'=>$story['heard']];
        sf_chapter_remember($memory,$story,$match,time());
        $memory['chapters']=$story['number'];
        $memory['path']=hash('sha256',$story['seed'].'|'.$choice);
        $memory['motif']=$story['motif'];
        $memory['lastChoice']=$choice==='song'?'':$choice;
        if($match){$excluded[]=$match['id'];$priorBrand=$match['brand'];}
        $heard[]=$id;
        $timeline[]=['name'=>$track['title'],'place'=>SF_STORY_PLACES[$story['place']][0],
            'choice'=>SF_STORY_CHOICES[$choice][0]??'Play song','brand'=>$match['brand']??''];
    }
    $voice='local';
    $brief+=['story'=>$story]+sf_runway_gift_brief(['photos'=>$duo?1:0,'offer'=>$match],$match);
    $name=['dawn'=>'Alex','echo'=>'Sam','tide'=>'Jo'][$persona];
    $line=$match?sf_runway_gift_lines([],$brief,$name,$voice)[0]:sf_story_line($story,$brief);
    $job=['story'=>$story,'interactive'=>true,'id'=>'mock']+($match?['experience'=>['offer'=>$match]]:[]);
    $ending=sf_story_view([],$job);
    $shot=sf_runway_experience_plan(['performance'=>['camera'=>'push']],$brief);
    $axes=['artist','anatomy','framing'];
    if($duo)$axes[]='listener';
    if($match)$axes[]='product';
    $scores=array_fill_keys($axes,true);
    foreach($issues as $issue)if(isset($scores[$issue]))$scores[$issue]=false;
    $grade=sf_runway_frame_grade($scores,$attempt,$retries);
    $image=$shot['cinema']['scenePrompt'].(!empty($match['logo'])?SF_GIFT_LOGO_CUE:'');
    if($attempt>1&&isset($data['priorIssues'])&&is_array($data['priorIssues'])){
        $prior=array_values(array_filter($data['priorIssues'],static fn($a)=>in_array($a,$axes,true)));
        if($prior)$image=sf_runway_frame_correct($image,[['issues'=>$prior,'result'=>'retry']]);
    }
    $duration=sf_director_number($data,'duration',max(1,(int)($track['duration']??180)),1,86400);
    $seconds=sf_director_number($data,'example',0,0,900);
    $forecast=sf_director_forecast($state,$duration,$model,$seconds?:null);
    $optional=sf_director_number($data,'tokens',0,0,1000000);
    $quote=['image'=>$attempt*SF_RUNWAY_STILL,'video'=>$picture,'voice'=>sf_runway_speech_cost(sf_runway_narration($name,$line)),
        'tokens'=>$optional/1000,'maximum'=>$max,'retry'=>SF_RUNWAY_STILL];
    $partner=null;
    if($match){
        $partner=array_intersect_key($match,array_flip(['brand','product','reward','mission','decision']));
        $partner['photo']=$match['photos'][0]??'';
        $partner['available']=max(0,$match['budget']-(sf_partner_committed()[$match['id']]??0)/1000);
    }
    return compact('timeline','ending','grade','axes','image','forecast','quote','partner')+
        ['motion'=>$shot['prompt'],'voice'=>sf_runway_narration($name,$line),'notes'=>$story['notes'],'light'=>$story['light'],
         'why'=>array_map(static fn($key)=>SF_RUNWAY_DIALOGUE_CUES[$key][1],$signals),
         'next'=>$tracks[array_keys($tracks)[(array_search($id,array_keys($tracks),true)+1)%count($tracks)]]['id']];
}
try{
    $state=sf_runway_read();
    $tracks=sf_streaming_catalog(false)['tracks'];
    $sample=!$tracks;
    if($sample)$tracks=[['id'=>'example','title'=>'Demo listening session','release'=>'Acoustic','duration'=>180]];
    $tracks=array_column($tracks,null,'id');
    if($method==='POST'){
        $request=sf_request_json();
        if(($request['mode']??'')==='storyboard'){
            require_once __DIR__.'/runway-storyboard.php';
            sf_json_response(['ok'=>true,'board'=>sf_board_project($request,$tracks,$state,$sample)]);
        }
        sf_json_response(['ok'=>true,'preview'=>sf_director_preview($request,$tracks,$state,$sample)]);
    }
    $songs=[];
    foreach($tracks as $track)$songs[]=['id'=>$track['id'],'title'=>$track['title'],'duration'=>(int)($track['duration']??0)?:180];
    $models=[];
    foreach(SF_RUNWAY_PICTURES as $id=>$value)$models[]=['id'=>$id,'title'=>$value[0]];
    $routing=sf_runway_routing($state);
    sf_json_response(['ok'=>true,'csrf'=>$csrf,'songs'=>$songs,'models'=>$models,'model'=>$routing['activeModels'][0],
        'images'=>sf_director_images($state,$user),'active'=>$routing['activeModels'],'mode'=>$routing['mode'],
        'sample'=>$sample,'timings'=>array_values(array_reverse($state['productionTimes']??[]))]);
}catch(InvalidArgumentException){sf_json_response(['ok'=>false,'message'=>'Review the selected song and rehearsal values.'],422);}
catch(Throwable $e){sf_json_response(['ok'=>false,'message'=>'Unable to prepare the local rehearsal.'],503);}
