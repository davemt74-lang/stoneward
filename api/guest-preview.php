<?php
declare(strict_types=1);
require_once __DIR__.'/media-stream-range.php';

const SF_PREVIEW_SECONDS = 60;

/** Describe a virtual file. Offsets and HTTP ranges are relative to the excerpt only. */
function sf_preview_mp3($file, int $size): ?array {
    rewind($file);
    $head=fread($file,10);
    $start=0;
    if(str_starts_with($head,'ID3')){
        if(strlen($head)<10)return null;
        for($j=6;$j<10;++$j){
            $v=ord($head[$j]);
            if($v>127)return null;
            $start=$start*128+$v;
        }
        $start+=10+((ord($head[3])===4 && (ord($head[5])&16))?10:0);
    }
    if($start>=$size||fseek($file,$start)!==0)return null;
    // Even MPEG-1 at 320 kb/s fits here. Never load the entire original or trust catalog duration.
    $bytes=fread($file,min($size-$start,2500000));
    if(!is_string($bytes))return null;
    $available=strlen($bytes);
    $pos=0;$rate=null;$frames=[];$info='';$offset=0;
    while($pos+4<=$available){
        $a=ord($bytes[$pos+1]);$b=ord($bytes[$pos+2]);
        $version=($a>>3)&3;
        if(ord($bytes[$pos])!==255||($a&0xe6)!==0xe2||$version===1)break;
        $hz=[44100,48000,32000][($b>>2)&3]??0;
        $hz>>=($version===3?0:($version===2?1:2));
        $kbps=($version===3?[0,32,40,48,56,64,80,96,112,128,160,192,224,256,320,0]:
            [0,8,16,24,32,40,48,56,64,80,96,112,128,144,160,0])[$b>>4];
        if(!$hz||!$kbps||($rate!==null&&$rate!==$hz))break;
        $rate=$hz;$samples=$version===3?1152:576;
        $length=intdiv(($version===3?144000:72000)*$kbps,$rate)+(($b>>1)&1);
        if($pos+$length>$available)break;
        if($pos===0){
            $mono=(ord($bytes[3])>>6)===3;
            $xing=4+($version===3?($mono?17:32):($mono?9:17));
            // Never send full-track duration, seek table, cover tags or accidentally skip a music frame.
            if(in_array(substr($bytes,$xing,4),['Xing','Info'],true)||substr($bytes,36,4)==='VBRI'){
                if($length>=$xing+116)$info=substr($bytes,0,4).str_repeat("\0",$xing-4);
                $offset=$pos=$length;
                continue;
            }
        }
        if((count($frames)+1)*$samples>SF_PREVIEW_SECONDS*$rate)break;
        $frames[]=$pos;
        $pos+=$length;
    }
    $count=count($frames);
    if(!$count)return null;
    if($info!==''){
        // A fresh Xing table lets variable-bitrate readers seek inside the preview.
        $info.='Xing'.pack('NNN',7,$count,$pos);
        for($i=0;$i<100;++$i)$info.=chr($i===0?0:min(255,intdiv(256*$frames[intdiv($count*$i,100)],$pos)));
        $info=str_pad($info,$offset,"\0");
    }
    return ['prefix'=>$info,'offset'=>$start+$offset,'bytes'=>$pos-$offset,'mime'=>'audio/mpeg'];
}

function sf_preview_wav($file, int $size): ?array {
    rewind($file);
    $head=fread($file,12);
    if(substr($head,0,4)!=='RIFF'||substr($head,8,4)!=='WAVE')return null;
    $format=null;
    for($i=0;$i<128&&ftell($file)+8<=$size;$i++){
        $chunk=fread($file,8);
        if(strlen($chunk)!==8)return null;
        $n=unpack('V',substr($chunk,4))[1];
        $start=ftell($file);
        if($start+$n>$size)return null;
        if(substr($chunk,0,4)==='fmt '){
            if($n<16||$n>64)return null;
            $format=fread($file,$n);
        }elseif(substr($chunk,0,4)==='data'&&$format!==null){
            $f=unpack('vcode/vchannels/Vrate/Vspeed/vblock/vbits',$format);
            if(!in_array($f['code'],[1,3,65534],true)||$f['rate']<1||$f['rate']>384000||
               !$f['block']||$f['block']!==$f['channels']*intdiv($f['bits']+7,8)||$f['speed']!==$f['rate']*$f['block'])return null;
            $bytes=min($n-($n%$f['block']),SF_PREVIEW_SECONDS*$f['speed']);
            if($bytes<1)return null;
            $fmt='fmt '.pack('V',strlen($format)).$format;
            $prefix='RIFF'.pack('V',12+strlen($fmt)+$bytes).'WAVE'.$fmt.'data'.pack('V',$bytes);
            return ['prefix'=>$prefix,'offset'=>$start,'bytes'=>$bytes,'mime'=>'audio/wav'];
        }
        if(fseek($file,$start+$n+($n%2))!==0)return null;
    }
    return null;
}

/** Called only after normal authorization. Unsupported encodings fail closed. */
function sf_send_guest_preview($file,string $extension): never {
    header('Cache-Control: private, no-store, no-transform');
    header('X-Content-Type-Options: nosniff');
    if(session_status()===PHP_SESSION_ACTIVE&&!session_write_close()){
        http_response_code(503);exit;
    }
    $input=fstat($file);
    $clip=match(strtolower($extension)){
        'mp3'=>sf_preview_mp3($file,(int)$input['size']),
        'wav','wave'=>sf_preview_wav($file,(int)$input['size']),
        default=>null
    };
    if(!$clip){http_response_code(415);exit;}
    @ini_set('zlib.output_compression','0');
    if(function_exists('apache_setenv'))@apache_setenv('no-gzip','1');
    while(ob_get_level()>0 && (ob_get_status()['flags']&PHP_OUTPUT_HANDLER_REMOVABLE))@ob_end_clean();
    $prefix=$clip['prefix'];$size=strlen($prefix)+$clip['bytes'];
    header('Accept-Ranges: bytes');
    try{$range=sf_media_stream_range((string)($_SERVER['HTTP_RANGE']??''),$size);}
    catch(InvalidArgumentException){header('Content-Range: bytes */'.$size);http_response_code(416);exit;}
    http_response_code($range['partial']?206:200);
    header('Content-Type: '.$clip['mime']);
    header('Content-Length: '.$range['length']);
    if($range['partial'])header('Content-Range: bytes '.$range['start'].'-'.$range['end'].'/'.$size);
    if(($_SERVER['REQUEST_METHOD']??'GET')==='HEAD')exit;
    $left=$range['length'];
    if($range['start']<strlen($prefix)){
        $part=substr($prefix,$range['start'],$left);
        echo $part;$left-=strlen($part);
    }
    if(fseek($file,$clip['offset']+max(0,$range['start']-strlen($prefix)))!==0)exit;
    while($left>0&&!feof($file)&&!connection_aborted()){
        $part=fread($file,min($left,65536));
        if($part===false||$part==='')break;
        echo $part;$left-=strlen($part);
    }
    fclose($file);exit;
}
