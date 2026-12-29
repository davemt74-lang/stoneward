<?php
declare(strict_types=1);
// Temporary CLI fixture instrumentation only. Never install a wrapper in a web request.
if(PHP_SAPI!=='cli'||!defined('SF_ROOT')||!str_starts_with(SF_ROOT,sys_get_temp_dir().'/sf-managed-vp3-'))exit;

final class HostedAudioReadTrace {
    private static array $watched=[];
    private static array $hits=[];
    public $context;
    private $file;
    private static function install():void {
        if(!stream_wrapper_unregister('file')||!stream_wrapper_register('file',self::class))
            throw new RuntimeException('Could not install the local audio trace.');
    }
    private static function restore():void {
        if(!stream_wrapper_restore('file'))throw new RuntimeException('Could not restore the file handler.');
    }
    public static function start(array $files):void {
        foreach($files as $path){
            self::$watched[$path]=true;
            self::$watched[SF_ROOT.'/fixture-offline/'.basename($path)]=true;
        }
        self::install();
        // Positive control: all missing names must still be observable, even with @ suppression.
        clearstatcache(true);
        foreach($files as $path){@stat($path);@fopen($path,'rb');}
        if(count(self::$hits)!==2*count($files)){
            self::restore();
            throw new RuntimeException('The local audio trace failed its open/stat control.');
        }
        self::$hits=[];
        clearstatcache(true);
    }
    public static function stop():array {
        self::restore();
        return self::$hits;
    }
    private static function delegate(string $path,string $action,callable $run):mixed {
        $name=str_starts_with($path,'file://')?substr($path,7):$path;
        if(isset(self::$watched[$name])){
            $trace=debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,5);
            $caller=$trace[2]??[];
            self::$hits[]=$action.' '.basename($name).' '.basename($caller['file']??'unknown').':'.($caller['line']??0);
            return false;
        }
        // Let PHP itself perform all unrelated operations, including fixture JSON and locks.
        self::restore();
        try{return $run();}finally{self::install();}
    }
    public function url_stat($path,$flags){
        return self::delegate($path,'stat',static fn()=>($flags&STREAM_URL_STAT_LINK)?@lstat($path):@stat($path));
    }
    public function stream_open($path,$mode,$options,&$opened_path):bool {
        $this->file=self::delegate($path,'open',static function()use($path,$mode,$options,&$opened_path){
            $file=@fopen($path,$mode,(bool)($options&STREAM_USE_PATH));
            if($file)$opened_path=realpath($path)?:$path;
            return $file;
        });
        return is_resource($this->file);
    }
    public function stream_metadata($path,$option,$value){
        return self::delegate($path,'metadata',static fn()=>$option===STREAM_META_ACCESS&&chmod($path,$value));
    }
    public function mkdir($path,$mode,$options){return self::delegate($path,"mkdir",static fn()=>mkdir($path,$mode,(bool)($options&STREAM_MKDIR_RECURSIVE)));}
    public function rmdir($path,$options){return self::delegate($path,"rmdir",static fn()=>rmdir($path));}
    public function rename($from,$to){return self::delegate($from,'rename',static fn()=>rename($from,$to));}
    public function unlink($path){return self::delegate($path,'unlink',static fn()=>unlink($path));}
    public function stream_stat(){return fstat($this->file);}
    public function stream_lock($operation){return $operation===0||flock($this->file,$operation);}
    public function stream_cast($castAs){return $this->file;}
    public function stream_truncate($size){return ftruncate($this->file,$size);}
    public function stream_read($count){return fread($this->file,$count);}
    public function stream_write($data){return fwrite($this->file,$data);}
    public function stream_eof(){return feof($this->file);}
    public function stream_tell(){return ftell($this->file);}
    public function stream_seek($offset,$whence){return fseek($this->file,$offset,$whence)===0;}
    public function stream_flush(){return fflush($this->file);}
    public function stream_close(){fclose($this->file);}
    public function stream_set_option($option,$a,$b){return false;}
}
