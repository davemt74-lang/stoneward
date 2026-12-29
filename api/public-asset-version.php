<?php
declare(strict_types=1);

// Stamp only the static assets a template actually emits. Different releases can
// share SF_BUILD, and a deployment can preserve the previous modification times.
function sf_public_asset_stamp(string $path): string {
    static $stamps=[];
    if(isset($stamps[$path]))return $stamps[$path];
    if(!preg_match('~^assets/(?:css|js)/[a-zA-Z0-9_/-][a-zA-Z0-9_./-]*\.(?:js|css)$~D',$path)||str_contains($path,'..'))return '';
    $file=dirname(__DIR__).'/'.$path;
    $hash=is_file($file)&&is_readable($file)?hash_file('sha256',$file):false;
    return $stamps[$path]=$hash?'&amp;h='.substr($hash,0,16):'';
}
