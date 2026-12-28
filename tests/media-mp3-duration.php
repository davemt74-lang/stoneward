<?php
declare(strict_types=1);
/** Pure PHP silent frames. No external encoders, provider requests or database. */
require_once dirname(__DIR__).'/api/media-core.php';
require_once dirname(__DIR__).'/api/song-lyrics-import.php';

function check_media_duration(bool $pass,string $message): void {
    if(!$pass)throw new RuntimeException('FAIL '.$message);
    echo "PASS $message\n";
}

function inspect_mp3(string $bytes,?float $expected=null): array {
    $file=tmpfile();
    if(!$file)throw new RuntimeException('Temporary file unavailable.');
    try{
        if(fwrite($file,$bytes)!==strlen($bytes)||!fflush($file))throw new RuntimeException('Could not write fixture.');
        $path=stream_get_meta_data($file)['uri'];
        $result=sf_media_mp3_fallback($path);
        if($expected!==null){
            $plan=sf_song_lyrics_import_media_plan(['path'=>$path,'extension'=>'mp3']);
            if($result['technical']['duration_source']!=='sample_count'||abs($result['duration']-$expected)>.000001
               ||abs($result['duration']*1000-$plan['duration_ms'])>1){
                throw new RuntimeException('Media duration must match actual samples and the full-song import plan.');
            }
        }
        return $result;
    }finally{fclose($file);}
}

// MPEG-1 Layer III stereo, 48 kHz. Each audio frame carries 1,152 samples (24 ms).
$low=str_pad("\xff\xfb\x94\x00",384,"\0");
$high=str_pad("\xff\xfb\xe4\x00",960,"\0");
$id3='TAG'.str_pad('Sample title',30,"\0").str_repeat("\0",95);
$cbr=inspect_mp3(str_repeat($high,500),12.0);
check_media_duration($cbr['bitrate']===320000&&$cbr['sample_rate']===48000&&$cbr['channels']===2,
    '320 kbps without a trailing tag is measured from its real frames');
$bare=inspect_mp3(str_repeat($low.$high,250),12.0);
check_media_duration($bare['bitrate']===224000,'VBR without Xing uses the whole stream for duration and average bitrate');

$gapless=str_pad('LAME3.100',21,"\0").substr(pack('N',(576<<12)|960),1);
$xing=str_pad(substr($low,0,36).'Xing'.pack('NN',1,500).$gapless,384,"\0");
$ape='APETAGEX'.pack('VVVV',2000,32,0,0).str_repeat("\0",8);
$tagged=inspect_mp3("ID3\x04\x00\x00\0\0\0\0".$xing.str_repeat($high.$low,250).$ape.$id3,11.968);
check_media_duration($tagged['bitrate']===224000&&$tagged['technical']['normalized_tags']['title']==='Sample title',
    'VBR excludes Xing, encoder delay, padding and APE/ID3 while preserving tag text');
$pad=str_pad("\xff\xfb\x96\x00",385,"\0");
$padded=inspect_mp3(str_repeat($low.$pad,250),12.0);
check_media_duration($padded['bitrate']===128000,'per-frame padding bytes do not add playback time');

foreach([["\xf3",24000,192],["\xe3",12000,384]] as [$version,$rate,$size]){
    $mono=inspect_mp3(str_repeat(str_pad("\xff".$version."\x84\xc0",$size,"\0"),100),57600/$rate);
    check_media_duration($mono['bitrate']===64000&&$mono['channels']===1&&$mono['sample_rate']===$rate,
        'MPEG-2/2.5 mono at '.$rate.' Hz uses 576 samples per frame');
}

$layer2=inspect_mp3(str_pad("\xff\xfd\x84\x00",16000,"\0").$id3);
check_media_duration($layer2['codec']==='mpeg1_layer2'&&$layer2['bitrate']===128000&&$layer2['duration']==1.0
    &&$layer2['technical']['duration_source']==='bitrate_estimate','other MPEG layers retain their metadata estimate');
$truncated=inspect_mp3($xing.str_repeat($high,6));
check_media_duration($truncated['technical']['duration_source']==='bitrate_estimate',
    'a mismatched Xing count is never presented as a measured duration');
check_media_duration(inspect_mp3('ID3')['duration']==0.0&&inspect_mp3("ID3\x04\0\0\0\0\0\0")['duration']==0.0,
    'a truncated header or empty ID3-only file has no duration');
