<?php
declare(strict_types=1);
if(!defined('SF_ROOT'))exit;

/** Only the requesting account may supply its own phonetic spelling. Do not attach it to a
 * writer brief, shared preferences, archived transcript, diagnostic event or reusable scene. */
function sf_runway_save_pronunciation(int $uid,string $first,string $value): void {
    $value=trim($value);
    if($uid<1||($value!==''&&($first===''||$first!==sf_runway_first_name($first))))
        throw new SfRunwayError('Set your first name in your account before saving its pronunciation.');
    if($value!==''&&(strlen($value)>128||!preg_match("/^\\p{L}[\\p{L}\\p{M}]*(?:[- ’']\\p{L}[\\p{L}\\p{M}]*)*$/uD",$value)
        ||sf_runway_length($value)>32))
        throw new SfRunwayError('Use up to 32 letters, spaces, hyphens or apostrophes for your name.');
    sf_runway_update(static function(&$state)use($uid,$first,$value){
        if($value==='')unset($state['nameReadings'][$uid]);
        else $state['nameReadings'][$uid]=['for'=>hash('sha256',$uid.'|'.$first),'reading'=>$value];
    });
}

function sf_runway_pronunciation(int $uid,string $first): string {
    if($uid<1||$first==='')return '';
    $entry=sf_runway_read()['nameReadings'][$uid]??null;
    return $entry&&hash_equals($entry['for'],hash('sha256',$uid.'|'.$first))?$entry['reading']:'';
}

/** Change only the name sent to speech synthesis. Retain the original when the alternative
 * would change the reviewed credit amount or exceed the longest supported narration. */
function sf_runway_spoken(int $uid,string $first,string $line): string {
    $original=sf_runway_narration($first,$line);
    $reading=sf_runway_pronunciation($uid,$first);
    if($reading==='')return $original;
    $spoken=$reading.', '.$line;
    return sf_runway_length($spoken)<=510&&sf_runway_speech_cost($spoken)===sf_runway_speech_cost($original)?$spoken:$original;
}
