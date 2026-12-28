<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(64);
define('SF_ROOT',dirname(__DIR__));
$dsn=getenv('MUSIC_TEST_MYSQL_DSN')?:'sqlite::memory:';
$fixture=new PDO($dsn,getenv('MUSIC_TEST_MYSQL_USER')?:'',getenv('MUSIC_TEST_MYSQL_PASSWORD')?:'',
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
if($dsn!=='sqlite::memory:'&&(!str_starts_with($dsn,'mysql:')||
    !preg_match('/^vp3_music_test[a-zA-Z0-9_]*$/D',$fixture->query('SELECT DATABASE()')->fetchColumn())||
    $fixture->query('SHOW TABLES')->fetchColumn()!==false))throw new RuntimeException('Use a disposable test database.');
function sf_db():PDO{global $fixture;return $fixture;}
function sf_db_config():array{return ['driver'=>sf_db()->getAttribute(PDO::ATTR_DRIVER_NAME)];}
function storage_check(bool $ok,string $label):void{
    if(!$ok)throw new RuntimeException($label);
    echo "PASS $label\n";
}
require SF_ROOT.'/api/partnerships.php';
require SF_ROOT.'/api/listener-likeness.php';
require_once SF_ROOT."/api/listening-playback-core.php";
require SF_ROOT.'/api/stoneward-vp3-core.php';
$defs=sf_migration_definitions();
storage_check(count($defs)===count(array_unique(array_column($defs,'id')))&&count($defs)>=64,'Unique registered migrations');
storage_check(sf_migration_optional_storage()['ok']&&!sf_migration_table_exists('video_partners')
    &&!sf_migration_table_exists('vp3_listener_grants'),'Preflight does not create optional tables');
$fixture->exec("CREATE TABLE users (id BIGINT UNSIGNED PRIMARY KEY)");
$fixture->exec('INSERT INTO users VALUES (42)');
$fixture->exec('CREATE TABLE listening_playbacks (play_id CHAR(32) PRIMARY KEY)');
sf_migration_registry_ensure();
$insert=$fixture->prepare('INSERT INTO schema_migrations (migration_id,app_version,description,checksum,execution_ms,applied_at) VALUES(?,?,?,?,0,?)');
foreach($defs as $d)$insert->execute([$d['id'],$d['app_version'],$d['description'],sf_migration_checksum($d),gmdate('c')]);
storage_check(sf_migration_status()['current'],'Current registry recognized');
foreach(['2026-10-10-019','2026-10-10-025','2026-10-11-030','2026-10-31-999'] as $id){
    $fixture->beginTransaction();
    if(str_ends_with($id,'999'))$insert->execute([$id,'test','other branch',str_repeat('a',64),gmdate('c')]);
    else $fixture->prepare("UPDATE schema_migrations SET checksum=? WHERE migration_id=?")->execute([str_repeat('b',64),$id]);
    $before=sf_migration_applied_map();
    try{sf_migration_run_all(1,'fixture');throw new LogicException('Unsafe upgrade');}
    catch(RuntimeException $e){storage_check(sf_migration_status()['drift']===1&&sf_migration_applied_map()===$before&&
        str_contains($e->getMessage(),'drift'),"Conflicting $id stops before writes");}
    $fixture->rollBack();
}
for($pass=1;$pass<=2;$pass++){
    sf_partner_schema();sf_likeness_ensure_schema();sf_vp3_listener_schema();
    $report=sf_migration_optional_storage();
    storage_check($report['ok']&&count(array_filter($report['checks'],fn($c)=>$c['detail']==='Columns verified'))===10,
        "Ten optional tables verified on pass $pass ".implode(', ',$report['errors']));
}
$fixture->exec('ALTER TABLE video_partners DROP COLUMN active');
storage_check(!sf_migration_optional_storage()['ok']&&$fixture->query('SELECT id FROM users')->fetchColumn()==42,
    'Damaged optional storage is distinguished from an unused feature');
