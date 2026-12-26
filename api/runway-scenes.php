<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
require_once __DIR__.'/streaming-banners.php';
require_once __DIR__.'/streaming-catalog.php';
require_once __DIR__.'/runway-provider.php';

// Runway's ElevenLabs text-to-speech preset IDs. Keep the site's existing default independent of list order.
const SF_RUNWAY_VOICES=[
    'Arjun','Benjamin','Bernard','Billy','Brodie','Chad','Claudia',
    'Clint','Eleanor','Elias','Ella','Elliot','Frank','Grungle',
    'Jack','James','Katie','Kendrick','Kiana','Kirk','Kylie',
    'Lara','Leslie','Lisa','Mabel','Maggie','Malachi','Mariah',
    'Mark','Marlene','Martin','Maya','Miriam','Monster','Myrna',
    'Niki','Noah','Paula','Pip','Rachel','Ragnar','Rina',
    'Rusty','Sandra','Serene','Tom','Vincent','Wanda','Xylar',
];

/** Only currently published banners or the built-in background may leave this site. */
function sf_runway_sources(): array {
    $sources=[];
    foreach(sf_stream_published_banners() as $id=>$row){
        $key=sf_banner_source_key($row['sha256']);
        $sources[$key]=['id'=>$id,'sha'=>$row['sha256'],'label'=>$row['title']?:$row['original_name']];
    }
    if(!$sources){
        $sha=hash_file('sha256',SF_ROOT.'/assets/images/streaming-sunset.webp');
        $sources['default']=['id'=>0,'sha'=>$sha,'label'=>'Built-in streaming hero'];
    }
    return $sources;
}

/** Preview, vision and video generation all use the same verified, size-limited bytes. */
function sf_runway_reference_bytes(array $source): array {
    $path=SF_ROOT.'/assets/images/streaming-sunset.webp';
    if($source['id']){
        $asset=sf_media_asset($source['id']);
        $root=realpath(SF_ROOT.'/storage/media');
        $path=realpath(SF_ROOT.'/'.ltrim($asset['stored_path']??'','/'));
        if(!$root||!$path||!str_starts_with($path,$root.DIRECTORY_SEPARATOR))
            throw new SfRunwayError('Choose an available banner from the Media Library.');
    }
    if(!is_readable($path)||!is_file($path))throw new SfRunwayError('The banner image is unavailable.');
    if(filesize($path)>3700000){
        $dimensions=@getimagesize($path);
        if(!$dimensions||!function_exists('imagecreatefromstring')||!function_exists('imagejpeg')||$dimensions[0]*$dimensions[1]>16000000)
            throw new SfRunwayError('Use a banner smaller than 3.7 MB or enable GD image resizing.');
    }
    $raw=file_get_contents($path);
    if(!$raw||!hash_equals($source['sha'],hash('sha256',$raw)))
        throw new SfRunwayError('The hero image changed. Review the published banners.');
    $info=@getimagesizefromstring($raw);
    $mime=$info['mime']??'';
    if(!in_array($mime,['image/jpeg','image/webp','image/png'],true))
        throw new SfRunwayError('Use a JPEG, WebP or PNG banner.');
    // Runway limits the base64-encoded data URI to 5 MB.
    if(strlen($raw)>3700000){
        if(!function_exists('imagecreatefromstring')||!function_exists('imagejpeg')||$info[0]*$info[1]>16000000)
            throw new SfRunwayError('Use a banner smaller than 3.7 MB or enable GD image resizing.');
        $image=@imagecreatefromstring($raw);
        if(!$image)throw new SfRunwayError('This banner could not be resized.');
        $scaled=imagescale($image,min($info[0],2048));
        ob_start();
        try{imagejpeg($scaled,null,86);$raw=ob_get_contents();}
        finally{ob_end_clean();}
        $mime='image/jpeg';
    }
    if(!$raw||strlen($raw)>3700000)throw new SfRunwayError('Use a smaller banner for Runway.');
    return [$mime,$raw];
}

function sf_runway_image(array $source): string {
    try{[$mime,$raw]=sf_runway_reference_bytes($source);}
    catch(Throwable $e){sf_runway_problem('reference',$e);throw $e;}
    return 'data:'.$mime.';base64,'.base64_encode($raw);
}

/** Shared scene tags, lighting cues and public sample narration. */
function sf_runway_scenes(): array {
    return [
        'acoustic'=>['Acoustic','Warm side light sweeps across the foreground.','Stay a while. Let the next song unfold.',
            ['acoustic','folk','country','americana','calm','soft','gentle','warm','mellow','peaceful','roots']],
        'bright'=>['Golden hour','Golden light spreads across the frame from right to left.','A little sunshine for the next song.',
            ['happy','upbeat','pop','bright','playful','sunny','joyful','cheerful','uplifting','vibrant','reggae']],
        'electric'=>['Live stage','A band of stage light sweeps across the frame.','Turn it up. Here comes the next one.',
            ['rock','electric','metal','energetic','driving','intense','punk','blues','dance','powerful']],
        'reflective'=>['After hours','Cool light gives way to warm highlights.','One more song for the quiet hours.',
            ['dark','night','moody','reflective','melancholy','dreamy','ambient','wistful','sad','nostalgic','quiet']],
        'welcome'=>['Welcome','Warm light sweeps from the background into the foreground.','Welcome to Stonefellow. Settle in and listen.',[]]
    ];
}

/** Ground the action in the verified banner description. Never copy the description into the prompt. */
function sf_runway_motion_prompt(string $motion,string $description,string $scene,int $seconds): string {
    $visible=strtolower($description);
    // Absence and aspect ratio are not subject cues.
    $visible=preg_replace('/\b(?:no|without|lacks?|absent)\b[^.,;]*|\bportrait[- ](?:orientation|oriented|format|mode|aspect|layout|image of)\b/','',$visible);
    $people='/\b(?:man|woman|person|people|men|women|gentleman|singers?|musicians?|performers?|guitarists?|vocalists?|human face|portrait of (?:the |an? )?artist|portrait(?! of\b))\b/';
    $portrait=(bool)preg_match($people,$visible);
    if($portrait){
        $side='';
        foreach(preg_split('/[.;]|,(?=\s*(?:an?|the|with)\b)|\b(?:while|and|beside|with a second)\b/',$visible) as $part){
            if(!preg_match($people,$part))continue;
            if(preg_match('/\bright(?:most)?\b(?![- ]facing)/',$part)){$side=' on the right';break;}
            if(preg_match('/\bleft(?:most)?\b(?![- ]facing)/',$part))$side=' on the left';
        }
        $action='The person'.$side.' turns their head toward the camera, makes eye contact and nods once.';
        if($seconds===10)$action.=match($scene){
            'electric'=>' They shift their shoulders to the beat and lean toward the lens.',
            'bright'=>' A smile spreads across their face as they lean closer.',
            default=>' They glance away, then turn back with a small smile.'
        };
        $camera='The camera arcs closer as the background slides past. The same face stays in focus'.$side.'.';
    }else{
        $action=match(true){
            (bool)preg_match('/\b(?:vinyl record|vinyl disc|record on a turntable)\b/',$visible)=>'The record spins clockwise. Highlights travel across its grooves.',
            (bool)preg_match('/\b(?:abstract|geometric|patterns?)\b/',$visible)=>'The shapes flow across one another as their edges catch the light.',
            (bool)preg_match('/\b(?:ocean|sea|surf|breaking waves)\b/',$visible)=>'Waves roll towards the camera and break.',
            (bool)preg_match('/\b(?:water|lake|river|pond)\b/',$visible)=>'Ripples move across the water in widening rings.',
            (bool)preg_match('/\b(?:clouds?|cloudy)\b/',$visible)=>'Clouds move across the sky in a time lapse.',
            (bool)preg_match('/\b(?:trees?|foliage|leaves|grass)\b/',$visible)=>'A gust of wind bends the vegetation in a rolling wave.',
            default=>'',
        };
        $camera=$scene==='reflective'||$scene==='acoustic'
            ?'The camera tracks left and pulls back. Nearby details slide right faster than the background.'
            :'The camera glides forward and right. Foreground details sweep left against the distant background.';
    }
    // Keep compatible writing cues, dropping instructions that fight the primary movement.
    $motion=trim($motion);
    $cameraCue=preg_match('/\b(?:camera|pan|dolly|zoom|lens|push)\b/i',$motion);
    $lightingCue=preg_match('/\b(?:\w*light\w*|shadows?|reflections?|glow|colors?)\b/i',$motion);
    if((!$cameraCue&&!$lightingCue)||strlen($motion)>180||sf_runway_unsafe_text($motion)||
        preg_match('/\b(?:subtle|subtly|barely|still|static|fixed|motionless|locked|preserv\w*|composition|no|not|avoid|ignore|cut|cuts|text|words)\b/i',$motion)||
        preg_match($people,strtolower($motion)))$motion='';
    if($motion!==''&&!$portrait){
        // On scenery, allow unseen words for light and camera work only. New object names
        // from the song or a writing model must not add props or people to a landscape.
        $directions='a an the in across on to right left up down forward back closer and with of as over through into from toward '.
            'towards around past out against foreground background frame depth edges light lights lighting sunlight highlights '.
            'shadows reflection reflections reflected glow colors amber golden warm cool blue silver faint narrow bright band stage side '.
            'camera lens focus pan pans moves tracks slides pushes pulls sweeps drifts arcs spreads glides crosses brightens shifts '.
            'gives way steadily smoothly clearly';
        $words=static fn(string $s)=>preg_split('/[^a-z]+/',strtolower($s),-1,PREG_SPLIT_NO_EMPTY);
        if(array_diff($words($motion),$words($visible),explode(' ',$directions)))$motion='';
    }
    if($motion!==''&&$cameraCue){
        // Use a single camera move, keeping the parallax fallback for unrecognized scenes.
        if($action!=='')$camera=$motion.($portrait?' The same face stays in focus'.$side.'.':'');
        $motion='';
    }
    return implode(' ',array_filter([$action,$camera,$motion,"One continuous $seconds-second cinematic shot."]));
}

function sf_runway_direction(string $scene,string $description=''): array {
    [, $direction,$line]=sf_runway_scenes()[$scene];
    return ['scene'=>$scene,'line'=>$line,'prompt'=>sf_runway_motion_prompt($direction,$description,$scene,5)];
}

/** Score public tags only. Never take a user id, free-form prompt, voice script or media URL from the listener. */
function sf_runway_match(int $uid,array $body): array {
    $tracks=array_column(sf_streaming_catalog(false)['tracks'],null,'id');
    $current=$body['track']??null;
    if(!is_string($current)||!isset($tracks[$current]))throw new SfRunwayError('Track unavailable.');
    $weights=[$current=>($body['playing']??false)===true?9:2];
    $engaged=false;
    $privacy=$uid?sf_privacy_profile($uid):[];
    if(!empty($privacy['listening_history_enabled'])&&!empty($privacy['personalization_enabled'])){
        $seen=[];
        foreach(sf_personalization_history_page($uid,24)['rows'] as $event){
            $id=$event['track_id'];
            if(!isset($tracks[$id])||isset($seen[$id]))continue;
            $seen[$id]=true;
            $weights[$id]=($weights[$id]??0)+6-count($seen);
            if(count($seen)===5)break;
        }
        $favs=sf_personalization_favorites($uid);
        $albums=array_column($favs['releases'],'id');
        foreach(array_slice(array_column($favs['tracks'],'id'),0,8) as $id){
            if(!isset($tracks[$id]))continue;
            $weights[$id]=($weights[$id]??0)+3;
            $engaged=true;
        }
        $engaged=$engaged||(bool)$seen;
        $view=$body['view']??[];
        if(is_array($view)){
            foreach($tracks as $id=>$track){
                if(($view['page']??'')==='track'&&($view['id']??'')===$id){
                    $weights[$id]=($weights[$id]??0)+6;
                }elseif(($view['page']??'')==='album'&&$track['releaseId']!==''&&($view['id']??'')===$track['releaseId']){
                    $weights[$id]=($weights[$id]??0)+5;
                    break;
                }
            }
        }
        foreach($weights as $id=>$weight)if(in_array($tracks[$id]['releaseId'],$albums,true)){
            $weights[$id]+=2;
            $engaged=true;
        }
    }
    $scores=[];
    foreach(sf_runway_scenes() as $scene=>$info){
        $scores[$scene]=0;
        foreach($weights as $id=>$weight){
            $tags=sf_banner_terms([$tracks[$id]['moods'],$tracks[$id]['genres']]);
            if(array_intersect_key($tags,array_flip($info[3])))$scores[$scene]+=$weight;
        }
    }
    arsort($scores);
    $matches=array_keys(array_filter($scores));
    $matches[]='welcome';
    return [$matches,$engaged];
}
