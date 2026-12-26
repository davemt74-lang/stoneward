<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** Runway avatar videos accept the already synthesized take. No second text-to-speech charge. */
function sf_runway_avatar_id(mixed $id): string {
    if(!is_string($id)||!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD',$id))
        throw new SfRunwayError('Enter a custom avatar ID from your Runway developer project.');
    return strtolower($id);
}

/** Bound both the file size and the duration. Measure provider MP3 frames, including VBR,
 * or PCM chunks without requiring ffprobe or shell access on the deployment host. */
function sf_runway_take_seconds(string $data): float {
    $size=strlen($data);
    if($size>=44&&substr($data,0,4)==='RIFF'&&substr($data,8,4)==='WAVE'){
        $rate=0;
        for($i=12;$i+8<=$size;$i+=8+$length+($length%2)){
            $type=substr($data,$i,4);
            $length=unpack('V',$data,$i+4)[1];
            if($type==='fmt '&&$length>=16&&$i+24<=$size)$rate=unpack('V',$data,$i+16)[1];
            if($type==='data'&&$rate>0)return min($length,$size-$i-8)/$rate;
        }
        return 0;
    }
    $pos=0;
    if($size>=10&&substr($data,0,3)==='ID3'){
        $tag=0;
        for($i=6;$i<10;$i++)$tag=($tag<<7)|(ord($data[$i])&127);
        $pos=10+$tag+((ord($data[5])&16)?10:0);
    }
    $duration=0;
    while($pos+4<=$size){
        if(substr($data,$pos,3)==='TAG'&&$size-$pos===128)break;
        $version=(ord($data[$pos+1])>>3)&3;
        $header=ord($data[$pos+2]);
        if(ord($data[$pos])!==255||(ord($data[$pos+1])&230)!==226||$version===1)return 0;
        $rate=[44100,48000,32000,0][($header>>2)&3]/[4,0,2,1][$version];
        $bitrate=($version===3?[0,32,40,48,56,64,80,96,112,128,160,192,224,256,320,0]:
            [0,8,16,24,32,40,48,56,64,80,96,112,128,144,160,0])[$header>>4];
        if($rate<1||!$bitrate)return 0;
        $length=(int)floor(($version===3?144000:72000)*$bitrate/$rate)+(($header>>1)&1);
        if($pos+$length>$size)return 0;
        $duration+=($version===3?1152:576)/$rate;
        $pos+=$length;
    }
    return $duration;
}

function sf_runway_take(string $path,string $ext): array {
    if(!in_array($ext,['mp3','wav'],true)||is_link($path)||!is_file($path)||filesize($path)>3932000)
        throw new SfRunwayError('Choose a separate MP3 or WAV take under 3.75 MB.');
    $bytes=@file_get_contents($path);
    $seconds=$bytes?sf_runway_take_seconds($bytes):0;
    if($seconds<=0||$seconds>60)throw new SfRunwayError('Choose a readable narration up to 60 seconds.');
    return ['seconds'=>$seconds,'credits'=>max(2,(int)ceil($seconds/3)),'bytes'=>$bytes];
}

function sf_runway_avatar_submit(array $job): string {
    try{
        $id=sf_runway_avatar_id($job['avatarId']);
        $take=sf_runway_take(sf_runway_base($job).'.'.$job['audio'],$job['audio']);
        if($take['credits']!==$job['avatarCost'])throw new SfRunwayError('The voice duration changed. Review the take again.');
    }catch(SfRunwayError $e){throw new SfRunwayRejected($e->getMessage());}
    $uri='data:audio/'.$job['audio'].';base64,'.base64_encode($take['bytes']);
    return sf_runway_request('avatar_videos',[
        'model'=>'gwm1_avatars','avatar'=>['type'=>'custom','avatarId'=>$id],
        'speech'=>['type'=>'audio','audio'=>$uri],
    ])['id'];
}

function sf_runway_avatar_limit(array $spec): int {
    // Allow slower delivery. A longer actual recording cannot trigger a purchase beyond this hold.
    return max(2,(int)ceil(($spec['targetSeconds']?:30)*1.5/3));
}

/** Private DDD lip-sync tests consume the existing voice, without regenerating either source track.
 * Derive everything billable on the server. A second click cannot queue a second pending test. */
function sf_runway_avatar_test(int $uid,string $id,array $body): string {
    $token=$body['token']??null;
    if(($body['confirmed']??null)!==true||!is_string($token)||!preg_match('/^[a-f0-9]{32}$/D',$token))
        throw new SfRunwayError('Confirm the avatar test and the use of this recorded voice.');
    $avatar=sf_runway_avatar_id($body['avatarId']??'');
    $jobId=substr(hash('sha256','avatar|'.$uid.'|'.$token),0,32);
    $guard=static function(array $state)use($uid,$id,$avatar,$jobId): ?string {
        if(($state['quality']['avatarId']??null)!==$avatar)throw new SfRunwayError('Save the selected avatar before testing.');
        $parent=sf_runway_catalog_owned($state,$uid,$id);
        if($parent['archived'])throw new SfRunwayError('Choose an active video.');
        foreach($state['productions']??[] as $job){
            if(($job['catalogOwner']??0)!==$uid||($job['kind']??'')!=='avatar'||$job['parent']!==$id||$job['avatarId']!==$avatar)continue;
            if($job['id']===$jobId||!in_array($job['state'],['ready','failed'],true))return $job['id'];
        }
        if(isset($state['remixConfirmations'][$jobId]))throw new SfRunwayError('Test already submitted. Check the catalog.');
        return null;
    };
    $state=sf_runway_read();
    if($existing=$guard($state))return $existing;
    $parent=sf_runway_catalog_owned($state,$uid,$id);
    if(!sf_runway_valid($parent,sf_runway_source($parent['source'])))throw new SfRunwayError('The published banner changed.');
    $take=sf_runway_take(sf_runway_catalog_dir($parent).'/audio',$parent['audio']);
    $cost=$take['credits'];
    if(($body['estimate']??0)!==$cost)throw new SfRunwayError('The estimate changed. Refresh and review the new cost.');
    if(!sf_runway_room($state,$cost))throw new SfRunwayError('The daily render limit or total budget has been reached.');
    sf_runway_trace('Remix',$jobId);
    if(sf_runway_refresh_balance(true)['balance']<$cost)throw new SfRunwayError('Insufficient Runway credits for this avatar test.');
    $temp=sf_runway_remix_copy($parent,'audio');
    try{
        $result=sf_runway_update(static function(&$state)use($guard,$jobId,$uid,$id,$parent,$take,$cost,$avatar,$temp){
            if($existing=$guard($state))return $existing;
            if(sf_runway_catalog_owned($state,$uid,$id)!==$parent)throw new SfRunwayError('The catalog entry changed. Refresh before testing.');
            $job=['id'=>$jobId,'catalogOwner'=>$uid,'parent'=>$id,'kind'=>'avatar','avatarId'=>$avatar,
                'title'=>sf_clean_text('Lip sync · '.$parent['title'],90),'regenerate'=>'avatar',
                'estimatedSeconds'=>(int)ceil($take['seconds']),'reservation'=>sf_runway_reserve($state,$cost)+['speech'=>0],
                'avatarCost'=>$cost,'state'=>'queued','stage'=>'avatar','progress'=>0,'next'=>0,'created'=>time(),'auto'=>false,
                'prompt'=>'Custom Runway avatar performing the original narration.']+
                array_intersect_key($parent,array_flip(['scene','sha','source','voice','line','audio','format','seconds','performance']));
            if(!@rename($temp,sf_runway_base($job).'.'.$job['audio']))throw new SfRunwayError('Could not keep the original narration.');
            $state['remixConfirmations'][$jobId]=true;
            return $state['productions'][$jobId]=$job;
        });
    }finally{if(is_file($temp))@unlink($temp);}
    if(is_string($result))return $result;
    sf_runway_process($result,null);
    return $jobId;
}
