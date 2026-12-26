<?php
declare(strict_types=1);
/** Local translation-only fixture. No credentials, network or persistent database. */
require dirname(__DIR__).'/api/song-lyrics-editor.php';
final class SfProviderHttpError extends RuntimeException {}
$db=new PDO('sqlite::memory:');
$db->exec("CREATE TABLE users(id INTEGER, role TEXT, status TEXT);
    INSERT INTO users VALUES (1,'admin','active')");
function sf_db(): PDO { global $db;return $db; }
function sf_track_map(): array {return ['song'=>[]];}
function sf_can_use_ai(): array {return ['ok'=>true];}
function sf_ai_llm_candidates(string $workload): array {global $providers;return $providers;}
function sf_consume_ai(array $user,int $cost,array $usage,string $source): int {
    global $charges;$charges[]=[$cost,$usage['provider'],$source];return PHP_INT_MAX;
}
function checked(bool $pass,string $label): void {
    if(!$pass)throw new RuntimeException($label);
    echo "PASS $label\n";
}
$providers=[['provider'=>'anthropic','model'=>'test-a'],['provider'=>'openai','model'=>'test-b']];
$charges=$calls=[];
$mode=401;
$transport=static function(array $provider)use(&$calls,&$mode): array{
    $calls[]=$provider['provider'];
    if(is_int($mode)&&$provider['provider']==='anthropic')throw new SfProviderHttpError('private provider detail',$mode);
    if($mode==='timeout')throw new RuntimeException('private connection detail');
    return ['text'=>is_string($mode)?$mode:'{"L2":"Dos","L1":"Uno"}','input_tokens'=>7,'output_tokens'=>3];
};
$run=static fn()=>sf_song_editor_translate(1,'song',"One\n\nTwo",'Spanish',0,$transport);
$result=$run();
checked($result['text']==="Uno\n\nDos"&&$calls===['anthropic','openai']&&$charges===[[10,'openai','lyrics-translation']],
    'Rejected authentication uses the configured fallback once and preserves source order and stanza breaks');
foreach([429,500,'timeout'] as $mode){
    $charges=$calls=[];$error='';
    try{$run();}catch(SfLyricsTranslationFailure $e){$error=$e->getMessage();}
    checked($calls===['anthropic']&&!$charges&&str_contains($error,'part 1 of 1')&&!str_contains($error,'private'),
        'No duplicate call or private response content after '.$mode);
}
foreach(['{"L1":"One"}','{"L1":"One","L2":"\u00a0\u200b"}','{"L1":"One","L2":"Two\nThree"}','{"L1":"One","L3":"Two"}'] as $mode){
    $charges=$calls=[];$error='';
    try{$run();}catch(InvalidArgumentException $e){$error=$e->getMessage();}
    checked($calls===['anthropic']&&$charges===[[10,'anthropic','lyrics-translation']]&&str_contains($error,'No version was replaced'),
        'An incomplete or invalid translation is metered once and never returned for replacement');
}
array_pop($providers);
$mode=401;$charges=$calls=[];$error='';
try{$run();}catch(SfLyricsTranslationFailure $e){$error=$e->getMessage();}
checked($calls===['anthropic']&&!$charges&&str_contains($error,'401')&&!str_contains($error,'private'),
    'Disabled fallback leaves an actionable, sanitized key error');
