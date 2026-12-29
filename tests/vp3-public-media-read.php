<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
require_once dirname(__DIR__).'/api/media-core.php';
class ReadProbeDatabase extends PDO {
    public int $writes=0;
    public function exec(string $statement):int|false {
        $this->writes++;
        return parent::exec($statement);
    }
}
function sf_db_config():array{return ['driver'=>'sqlite'];}
function sf_db():ReadProbeDatabase{return $GLOBALS['db'];}
$db=new ReadProbeDatabase('sqlite::memory:');
$empty=in_array('--empty',$argv,true);
if(!$empty){
    $db->exec('CREATE TABLE media_assets(id INTEGER PRIMARY KEY)');
    $db->exec('CREATE TABLE media_links(asset_id INTEGER)');
}
$db->writes=0;
sf_media_ensure_schema(true);
sf_media_ensure_schema();
if($empty?($db->writes!==4):($db->writes!==0))throw new RuntimeException('Unexpected DDL count '.$db->writes);
echo 'PASS '.($empty?'First use initializes both media tables and indexes':'No DDL for an existing media schema').PHP_EOL;
