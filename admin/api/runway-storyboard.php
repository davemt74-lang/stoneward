<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** Storyboards have no link to a customer record. Reconstruct each alternative
 * from fictional inputs on every request, then discard all simulated state. */
const SF_BOARD_PROFILES=[
    'dawn'=>['Alex',['acoustic','lyrics']],
    'echo'=>['Sam',['electric','chorus']],
    'tide'=>['Jo',['story','voice']]
];
const SF_BOARD_EVENTS=['auto','off','return','anniversary','album','discovery','milestone','release','birthday','revisit'];

/** Freeze public catalog and campaign inputs once. A 90-day comparison must
 * not do a ledger scan on every day or reserve any part of the live budget. */
function sf_board_campaigns(array $setlist,bool $sample): array {
    $empty=['rows'=>[],'inventory'=>[],'learning'=>[],'committed'=>[]];
    if($sample||!sf_migration_table_exists('video_vouchers'))return $empty;
    $q=sf_db()->prepare("SELECT * FROM video_partners WHERE active=1 AND (expires='' OR expires>=?)
        ORDER BY any_song ASC,created_at ASC,id ASC");
    $q->execute([gmdate('Y-m-d')]);
    $rows=$q->fetchAll();$q->closeCursor();
    if(!$rows)return $empty;
    $learning=[];
    if(count($rows)>1){
        foreach(array_unique($setlist) as $id)$learning[$id]=sf_partner_learning($id);
    }
    return compact('rows','learning')+['inventory'=>sf_partner_story_inventory(),'committed'=>sf_partner_committed()];
}

function sf_board_project(array $data,array $tracks,array $state,bool $sample): array {
    $pair=$data['pair']??['dawn','echo'];
    $days=$data['days']??7;
    $track=$data['track']??array_key_first($tracks);
    $model=$data['model']??sf_runway_routing($state)['activeModels'][0];
    $time=$data['daypart']??'morning';
    $event=$data['event']??'auto';
    $duo=$data['listener']??true;
    $repeat=$data['repeat']??false;
    $films=$data['film']??true;
    $choices=$data['choices']??[];
    if(!in_array($days,[1,7,30,90],true)||!is_array($pair)||!array_is_list($pair)||count($pair)!==2||
        !is_string($pair[0])||!is_string($pair[1])||!isset(SF_BOARD_PROFILES[$pair[0]],SF_BOARD_PROFILES[$pair[1]])||
        $pair[0]===$pair[1]||!is_string($track)||!isset($tracks[$track])||!is_string($model)||!isset(SF_RUNWAY_PICTURES[$model])||
        !in_array($time,SF_PARTNER_DAYPARTS,true)||!in_array($event,SF_BOARD_EVENTS,true)||!is_bool($duo)||!is_bool($repeat)||!is_bool($films)||
        !is_array($choices)||!array_is_list($choices)||count($choices)>$days*2)throw new InvalidArgumentException();
    $overrides=[];
    foreach($choices as $entry){
        if(!is_array($entry)||!in_array($entry['persona']??null,$pair,true))throw new InvalidArgumentException();
        $key=$entry['persona'];
        $day=sf_director_number($entry,'day',0,1,$days);
        $id=$entry['choice']??null;
        if(!is_string($id)||(!isset(SF_STORY_CHOICES[$id])&&!in_array($id,['song','skip'],true))||
            isset($overrides[$key][$day]))throw new InvalidArgumentException();
        $overrides[$key][$day]=$id;
    }
    $tokens=sf_director_number($data,'tokens',0,0,1000000);
    $retries=sf_director_number($data,'retries',1,0,2);
    $ids=array_keys($tracks);
    $index=array_search($track,$ids,true);
    $setlist=[];
    for($day=1;$day<=$days;$day++){
        // Same songs for both profiles. The first song recurs on days 3 and 7.
        $setlist[$day]=$repeat||in_array($day,[1,3,7],true)?$track:$ids[(++$index)%count($ids)];
    }
    $campaigns=sf_board_campaigns($setlist,$sample);
    $format=sf_runway_format($state['settings']['format']);
    $picture=sf_runway_picture_cost($model,$format['seconds']);
    $limit=max(0,$state['settings']['budget']-$state['reserved']);
    $settings=compact('duo','time','event','films','tokens','retries','format','picture','limit');
    $paths=[];
    foreach($pair as $key)$paths[]=sf_board_path($key,$overrides[$key]??[],$settings,$campaigns,$setlist,$tracks);
    return compact('days','paths','limit','model','sample');
}

function sf_board_path(string $key,array $overrides,array $settings,array $campaigns,array $setlist,array $tracks): array {
    [$name,$profile]=SF_BOARD_PROFILES[$key];
    $owner=hash('sha256','board|'.$key);
    $state=['stories'=>[]];
    $format=$settings['format'];
    $daypart=$settings['time'];
    $picture=$settings['picture'];
    $tokens=$settings['tokens']/1000;
    $maximum=$picture+SF_RUNWAY_STILL*(1+$settings['retries'])+$format['voiceCost'];
    $heard=$days=$excluded=$spent=$places=$lines=[];
    $shows=$gifts=$repeats=$total=$charge=$films=0;
    $exceeds=null;
    $signals=$profile;
    $startDate=strtotime('today UTC');
    foreach($setlist as $day=>$id){
        $at=$startDate+($day-1)*86400;
        $memory=$state['stories'][$owner]??[];
        $track=$tracks[$id];
        $signals=sf_runway_dialogue_memory([...$signals,...sf_runway_dialogue_match(sf_runway_journey_terms($track))]);
        $brief=['daypart'=>$daypart,'song'=>$track['title'],'album'=>$track['release']??'',
            'liked_song'=>$id===$setlist[1]&&$day>1,'replay'=>in_array($id,$heard,true),
            'other_recent_songs'=>count($heard),'min_words'=>$format['minWords']-1,'max_words'=>$format['maxWords']-1,
            'max_characters'=>$format['maxCharacters']-7];
        if($day===1&&!in_array($settings['event'],['auto','off'],true))$brief['moment']=$settings['event'];
        elseif($settings['event']!=='off'&&in_array($day,[10,25,50],true))$brief['moment']='milestone';
        $digest=hash('sha256',json_encode([$heard,$id,$daypart,$brief['liked_song']]));
        $story=sf_story_compose($owner,$memory,$brief,$signals,$digest);
        $beat=$settings['films']?sf_film_plan($memory,$track,$story):null;
        if($beat)$story=sf_film_direct($story,$beat);
        $context=$brief+compact('signals','excluded','spent','at')+[
            'seed'=>$story['seed'],'chapter'=>$story['number'],'story'=>implode(' ',[$story['place'],$story['focus'],$story['goal']]),
            'memory'=>true,'previousBrand'=>$memory['previousBrand']??'','lastChoice'=>$memory['lastChoice']??'','finished'=>count($heard),
            'sponsorFatigue'=>in_array('space',sf_chapter_tastes($memory),true),'campaigns'=>$memory['campaigns']??[],'inventory'=>$campaigns['inventory'],'committed'=>$campaigns['committed'],
            'learning'=>$campaigns['learning'][$id]??[]];
        $offer=sf_partner_select($campaigns['rows'],$track,$daypart,$maximum+(int)ceil($tokens),$context);
        if($offer)$story['brand']=$offer['brand'];
        $experience=['photos'=>$settings['duo']?1:0]+($offer?['offer'=>$offer]:[]);
        $brief+=['story'=>$story]+sf_runway_gift_brief($experience,$offer);
        $writer='local';
        $line=$offer?sf_runway_gift_lines([],$brief,$name,$writer)[0]:sf_story_line($story,$brief);
        $voice=sf_runway_narration($name,$line);
        $speech=sf_runway_speech_cost($voice);
        $cost=$picture+SF_RUNWAY_STILL+$speech;
        $total+=$cost;
        if($exceeds===null&&$total>$settings['limit'])$exceeds=$day;
        $job=['id'=>'mock-'.$day,'interactive'=>true,'created'=>$at]+compact('story','experience');
        $ending=sf_story_view($state,$job);
        $choices=[...$ending['choices'],['id'=>'song','label'=>'Play song'],['id'=>'skip','label'=>'Skip video']];
        $ids=array_column($choices,'id');
        $choice=$overrides[$day]??null;
        // If an earlier edit changed today's endings, use a new valid choice.
        $manual=in_array($choice,$ids,true);
        if(!$manual){
            $choice=match(true){
                in_array('open',$ids,true)&&$key!=='echo'=>'open',
                $day%5===0=>'song',
                $key==='tide'&&in_array('surprise',$ids,true)=>'surprise',
                default=>$ids[$key==='echo'?1:0]
            };
        }
        $skipped=$choice==='skip';
        $partner=null;
        if($offer){
            $k=$offer['id'];
            $reward=sf_partner_reward_now($offer);
            $partner=['brand'=>$offer['brand'],'product'=>$offer['product'],'photo'=>$offer['photos'][0]??'',
                'reward'=>$reward&&!$skipped?$offer['reward']:'','beat'=>$offer['decision']['campaign']['beat']??'','objective'=>$offer['decision']['campaign']['objective']??'',
                'why'=>$offer['decision']['why']??[]];
            $shows++;
            if($partner['reward']!=='')$gifts++;
            if($reward)$excluded[]=$k;
            $charge+=$cost+$tokens;
            $spent[$k]=($spent[$k]??0)+$cost+$tokens;
        }
        $camera=['push','track','arc','steady','pull'][sf_story_hash($story['seed'],'camera',5)];
        $shot=sf_runway_experience_plan(['performance'=>['camera'=>$camera]],$brief);
        $flags=[];
        if(isset($lines[$line])&&$day-$lines[$line]<=7)$flags[]='Same dialogue as day '.$lines[$line];
        if(isset($places[$story['place']])&&$day-$places[$story['place']]<=3)$flags[]='Setting revisited from day '.$places[$story['place']];
        if($flags)$repeats++;
        $lines[$line]=$places[$story['place']]=$day;

        sf_story_observe($state,$job,$skipped?'skipped':'completed');
        $m=&$state['stories'][$owner];
        if(!$skipped&&$choice!=='song'){
            $m['lastChoice']=$choice;
            $m['history'][array_key_last($m['history'])]['choice']=$choice;
            if($choice==='open'&&$offer)$m['lastProduct']=$offer['product'];
            $m['path']=hash('sha256',$m['path'].'|'.$choice);
        }
        $relationship=sf_story_relationship($m);
        unset($m);
        $film=null;
        if($beat){
            $film=array_intersect_key($beat,array_flip(['number','total','title','detail','basis','action','at']));
            $film['seconds']=(int)round(($track['duration']??180)*$beat['at']);
            $film['action']=$shot['performance']['movement'];
            if($beat['number']===$beat['total'])$films++;
        }
        $heard[]=$id;
        $days[]=compact('day','voice','choices','choice','manual','partner','speech','cost','flags','film','relationship')+[
            'song'=>$track['title'],'question'=>$ending['question'],'place'=>$ending['place'],'motif'=>$story['motif'],
            'arc'=>array_intersect_key($story['arc'],array_flip(['name','step','total','goal','callback'])),
            'set'=>array_intersect_key($story['set'],array_flip(['name','visits','detail','light'])),
            'moment'=>$story['moment']??'','collectible'=>$skipped?'':sf_collection_design($story)['name'],
            'motion'=>$shot['prompt'],'image'=>$shot['cinema']['scenePrompt'].(!empty($offer['logo'])?SF_GIFT_LOGO_CUE:'')];
    }
    return compact('key','name','days','shows','gifts','repeats','total','exceeds','films','picture')+[
        'stills'=>SF_RUNWAY_STILL,'tokens'=>$tokens*count($days),'max'=>$maximum*count($days),'charge'=>round($charge,3)];
}
