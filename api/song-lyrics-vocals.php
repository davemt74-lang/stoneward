<?php
declare(strict_types=1);

/** Editor only. The input is a verified private excerpt, never a client file or URL. */
function sf_song_vocal_options(array $body): array {
    $mix=$body['mix']??'focus';
    $language=$body['sung_language']??'';
    if(!in_array($mix,['focus','original'],true)||
        !in_array($language,['','en','es','fr','pt','it','de','nl','hi','ja','ko','zh'],true))
        throw new InvalidArgumentException('Choose a recording mix and the language being sung.');
    return compact('mix','language');
}

/** Streaming PCM processing for shared hosts. Keep the original sample clock.
 * Favor centered sound, attenuate bass and cymbals, lift consonants, and limit
 * peaks. This is an EQ pass, not source separation. No padding or silence cuts. */
function sf_song_vocal_pcm($in,$out,int $expectedMs): void {
    $w=sf_song_audio_wav_info($in);
    $rate=$w['rate'];$frames=$w['samples'];$bytes=$frames*2;
    if(abs($frames*1000/$rate-$expectedMs)>2||$bytes+44>SF_SONG_CATALOG_CLIP_LIMIT)
        throw new RuntimeException('Cannot preserve the excerpt length.');
    sf_song_audio_write($out,'RIFF'.pack('V',36+$bytes).'WAVEfmt '.pack('VvvVVvv',16,1,1,$rate,$rate*2,2,16).'data'.pack('V',$bytes));
    if(fseek($in,$w['offset'])!==0)throw new RuntimeException('Cannot read the excerpt.');
    $channels=$w['channels'];$bits=$w['bits'];$scale=1<<($bits-1);
    $format=match($bits){8=>'C*',16=>'v*',24,32=>'V*'};
    $bass=1-exp(-2*M_PI*135/$rate);
    $presence=1-exp(-2*M_PI*1450/$rate);
    $treble=1-exp(-2*M_PI*min(6500,$rate*0.42)/$rate);
    $release=exp(-1/($rate*.26));
    $low=$low2=$middle=$high=0.;$peak=.25;
    for($remaining=$frames;$remaining>0;$remaining-=$n){
        $n=min(4096,$remaining);
        $buffer=sf_song_audio_read($in,$n*$w['align']);
        if($bits===24)$buffer=preg_replace('/(.{3})/s','$1'."\0",$buffer);
        $samples=unpack($format,$buffer);
        $mono=[];
        for($i=1;$i<=$n*$channels;$i+=$channels){
            $l=$samples[$i];$r=$samples[$i+$channels-1];
            if($bits===8){$l-=128;$r-=128;}
            else{
                if($l>=$scale)$l-=2*$scale;
                if($r>=$scale)$r-=2*$scale;
            }
            // Slight asymmetry keeps out-of-phase stereo from cancelling entirely.
            $x=(.56*$l+.44*$r)/$scale;
            $low+=$bass*($x-$low);
            $low2+=$bass*($x-$low-$low2);
            $high+=$treble*($x-$low-$low2-$high);
            $middle+=$presence*($high-$middle);
            $v=$high+.85*($high-$middle);
            $peak=max(.15,abs($v),$peak*$release);
            $mono[]=(int)round(29000*$v/$peak);
        }
        sf_song_audio_write($out,pack('v*',...$mono));
    }
}

/** If MP3 decoding isn't installed or the output fails validation, send the
 * existing bounded mix once. Never run a second provider request as fallback. */
function sf_song_vocal_excerpt(array $clip,array $chunk,array $options): array {
    $clip['sung_language']=$options['language'];
    $clip['mix']='original';
    if($options['mix']==='original')return $clip;
    $decoded=$processed=$input=$out=null;
    try{
        $path=$clip['path'];
        if($clip['extension']==='mp3'){
            if(!function_exists('proc_open'))throw new RuntimeException('Local MP3 decoding unavailable.');
            require_once __DIR__.'/story-render-worker-core.php';
            [$decoded,$handle]=sf_song_audio_temp();fclose($handle);
            sf_render_exec([sf_render_ffmpeg(),'-nostdin','-v','error','-xerror','-y','-threads','1',
                '-protocol_whitelist','file','-f','mp3','-i',$path,'-map','0:a:0','-map_metadata','-1',
                '-t','66','-ar','22050','-ac','2','-c:a','pcm_s16le','-f','wav',$decoded],10);
            $path=$decoded;
        }
        $input=sf_song_audio_open($path,'wav');
        [$processed,$out]=sf_song_audio_temp();
        sf_song_vocal_pcm($input,$out,$clip['audio_duration_ms']);
        if(!fflush($out))throw new RuntimeException('Could not finish the vocal mix.');
        $focused=array_replace($clip,['path'=>$processed,'mime'=>'audio/wav','extension'=>'wav','mix'=>'focus']);
        sf_song_catalog_check_excerpt($focused,$chunk);
        if(!@unlink($clip['path']))throw new RuntimeException('Could not rotate the temporary audio.');
        $processed=null;
        return $focused;
    }catch(Throwable $e){
        $clip['mix']='fallback';
        return $clip;
    }finally{
        if(is_resource($out))fclose($out);
        if(is_resource($input))fclose($input);
        if($decoded!==null)@unlink($decoded);
        if($processed!==null)@unlink($processed);
    }
}
