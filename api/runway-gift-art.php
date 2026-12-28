<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;
const SF_GIFT_LOGO_CUE=' Last panel shows packaging logo.';

/** A private reference sheet occupies one named image slot regardless of the
 * number of views. Prefer in-memory processing. Hosts without image support
 * can still render from the primary angle. Record only what was submitted. */
function sf_runway_reference_sheet(array $photos,int &$used): string {
    $used=1;
    if(empty($photos[0]))throw new SfRunwayRejected('The reference photo is unavailable.');
    if(count($photos)===1)return $photos[0];
    $raw=[];
    foreach($photos as $uri){
        $bytes=base64_decode(explode(',',$uri,2)[1]??'',true);
        $info=$bytes?@getimagesizefromstring($bytes):false;
        if(!$info||$info[0]*$info[1]>12000000)return $photos[0];
        $raw[]=$bytes;
    }
    $count=count($raw);
    if(function_exists('imagecreatefromstring')&&function_exists('imagejpeg')){
        $canvas=imagecreatetruecolor(512*$count,640);
        imagefill($canvas,0,0,imagecolorallocate($canvas,120,120,120));
        foreach($raw as $i=>$data){
            $photo=@imagecreatefromstring($data);
            if(!$photo)return $photos[0];
            $w=imagesx($photo);$h=imagesy($photo);
            $k=min(512/$w,640/$h);
            $x=(int)round($k*$w);$y=(int)round($k*$h);
            imagecopyresampled($canvas,$photo,512*$i+intdiv(512-$x,2),intdiv(640-$y,2),0,0,$x,$y,$w,$h);
            unset($photo);
        }
        ob_start();
        try{imagejpeg($canvas,null,90);$sheet=ob_get_contents();}
        finally{ob_end_clean();}
    }else{
        $tmp=[];
        try{
            require_once __DIR__.'/story-render-worker-core.php';
            $args=[sf_render_ffmpeg(),'-nostdin','-v','error','-y','-filter_complex_threads','1'];
            $filters=[];$inputs='';
            foreach($raw as $i=>$data){
                $path=tempnam(sys_get_temp_dir(),'sfref');
                if(!$path)throw new RuntimeException();
                $tmp[]=$path;
                if(file_put_contents($path,$data)!==strlen($data))throw new RuntimeException();
                $codec=match(getimagesizefromstring($data)[2]){
                    IMAGETYPE_PNG=>'png',IMAGETYPE_JPEG=>'mjpeg',IMAGETYPE_WEBP=>'webp'
                };
                array_push($args,'-protocol_whitelist','file','-f','image2pipe','-c:v',$codec,'-i',$path);
                $filters[]="[{$i}:v]scale=512:640:force_original_aspect_ratio=decrease,pad=512:640:(ow-iw)/2:(oh-ih)/2:gray,setsar=1,format=yuvj420p[a$i]";
                $inputs.="[a$i]";
            }
            $filters[]=$inputs.'hstack=inputs='.$count;
            $out=tempnam(sys_get_temp_dir(),'sfsheet');
            if(!$out)throw new RuntimeException();
            $tmp[]=$out;
            sf_render_exec([...$args,'-filter_complex',implode(';',$filters),'-frames:v','1','-c:v','mjpeg','-q:v','2','-f','image2',$out],10);
            $sheet=file_get_contents($out);
        }catch(Throwable){return $photos[0];}
        finally{foreach($tmp as $path)@unlink($path);}
    }
    if(!$sheet||!str_starts_with($sheet,"\xff\xd8"))return $photos[0];
    $used=$count;
    return 'data:image/jpeg;base64,'.base64_encode($sheet);
}

/** Resolve an approved, still-replayable private predecessor through the same
 * account and consent checks used by My Videos. Never carry an old sponsor's
 * product into the next placement, even if the program is still active. */
function sf_runway_previous_source(array $job,array $play): ?string {
    $anchor=$job['story']['anchor']??'';
    $id=$anchor?:($job['story']['previous']??null);
    if(!is_string($id)||$id===$job['id']||!preg_match('/^[0-9a-f]{32}$/D',$id)
        ||empty($job['auto'])||!empty($job['autoAvatar']))return null;
    $state=sf_runway_read();
    $owner=sf_runway_memory_key($play);
    if(($job['story']['owner']??null)!==$owner||!sf_story_current($state,$job['story'])||
        empty(sf_story_settings($state,$play)['enabled']))return null;
    // Recover a saved environment only from its last authorized non-commercial
    // visit. Never accept a caller-supplied job ID as a location reference.
    $memory=$state['stories'][$owner]??[];
    $expected=$anchor?($memory['sets'][$job['story']['place']]['anchor']??''):($memory['last']??'');
    if($expected!==$id)return null;
    $prior=$state['jobs'][$id]??null;
    if(!$prior||($prior['story']['owner']??null)!==$owner||empty($prior['auto'])||isset($prior['avatarId'])||!empty($prior['experience']['offer'])||
        ($anchor&&($prior['story']['place']??'')!==$job['story']['place'])||
        ($prior['experience']['revision']??'')!==($job['experience']['revision']??'')||
        ($prior['sha']??'')!==$job['sha']||!empty($prior['reuse']))return null;
    $viewer=['id'=>(int)$play['user_id'],'display_name'=>$play['display_name'],'status'=>'active','role'=>'listener'];
    $row=sf_runway_library_records($state,$viewer,$id)[$id]??null;
    if(!$row||$row['bucket']!=='jobs')return null;
    $path=sf_runway_visual($prior);
    return is_file($path)&&!is_link($path)?$path:null;
}

/** Recover an opening frame transiently from private video already held for
 * the listener. Without FFmpeg, keep the script's continuity cues. */
function sf_runway_previous_frame(array $job,array $play): ?string {
    $file=null;
    try{
        $path=sf_runway_previous_source($job,$play);
        if(!$path)return null;
        require_once __DIR__.'/story-render-worker-core.php';
        $file=tempnam(sys_get_temp_dir(),'sfscene');
        if(!$file)return null;
        sf_render_exec([sf_render_ffmpeg(),'-nostdin','-v','error','-y','-protocol_whitelist','file','-f','mov',
            '-i',$path,'-an','-frames:v','1','-vf','scale=960:540:force_original_aspect_ratio=decrease',
            '-c:v','mjpeg','-threads','1','-q:v','3','-f','image2',$file],5);
        [$mime,$bytes]=sf_runway_art_bytes($file);
        if(sf_runway_previous_source($job,$play)!==$path)return null;
        return 'data:'.$mime.';base64,'.base64_encode($bytes);
    }catch(Throwable){return null;}
    finally{if($file)@unlink($file);}
}

function sf_runway_attach_previous(array $job,array $play,array &$refs,string &$prompt): void {
    if(count($refs)<3&&isset($job['story']['previous'])){
        $next=$prompt.(empty($job['story']['anchor'])?' Match @previous wardrobe and palette.':
            ' Restore the layout, furnishings, light and wardrobe of @previous.');
        if(preg_match_all('/./us',$next)+preg_match_all('/[\x{10000}-\x{10ffff}]/u',$next)<=1000
            &&($previous=sf_runway_previous_frame($job,$play))){
            $refs[]=['tag'=>'previous','uri'=>$previous];
            $prompt=$next;
        }
    }
}

function sf_runway_gift_art_request(array $job,array $source,array &$images): array {
    $play=sf_runway_owner($job);
    $x=$job['experience'];
    if(!$play||!sf_runway_experience_current($x,(int)$play['user_id'],$play['track_id'],$job['id'],$offer))
        throw new SfRunwayRejected('Private scene inputs changed.');
    $refs=[['tag'=>'artist','uri'=>sf_runway_image($source)]];
    $used=0;
    if(isset($x['revision'])){
        $photos=sf_likeness_references((int)$play['user_id'],$x['revision'],3);
        $refs[]=['tag'=>'listener','uri'=>sf_runway_reference_sheet($photos,$used)];
    }
    if($offer){
        $photos=array_map(static fn($i)=>sf_partner_product_uri($offer,$i),array_keys($offer['photos']));
        if(!empty($offer['logo']))$photos[]=sf_partner_logo_uri($offer);
        $refs[]=['tag'=>'product','uri'=>sf_runway_reference_sheet($photos,$used)];
        $images=array_map('sf_partner_image_id',array_slice([...$offer['photos'],$offer['logo']??''],0,$used));
    }
    $prompt=$job['cinema']['scenePrompt'];
    if($offer&&!empty($offer['logo'])&&$used>count($offer['photos']))$prompt.=SF_GIFT_LOGO_CUE;
    sf_runway_attach_previous($job,$play,$refs,$prompt);
    // A listener may withdraw consent during processing.
    if(!sf_runway_experience_current($x,(int)$play['user_id'],$play['track_id'],$job['id'],$current))
        throw new SfRunwayRejected('Private scene inputs changed while preparing photos.');
    return ['text_to_image',['model'=>'gen4_image_turbo','ratio'=>'1680:720','referenceImages'=>$refs,'promptText'=>$prompt]];
}
