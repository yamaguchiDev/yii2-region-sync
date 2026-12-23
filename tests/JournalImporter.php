<?php
// Isolated SQLite smoke test, using only the consumer's Yii dependencies.
require $argv[1].'/autoload.php';
require $argv[1].'/yiisoft/yii2/Yii.php';
require dirname(__DIR__).'/src/services/JournalImporter.php';
$db = new yii\db\Connection(['dsn'=>'sqlite::memory:']);
$db->getMasterPdo()->exec('CREATE TABLE news(id INTEGER PRIMARY KEY,title TEXT,teaser TEXT,body TEXT,sticky INTEGER,created TEXT,updated TEXT,type INTEGER,status INTEGER);
CREATE TABLE new_url(alias TEXT COLLATE NOCASE,route TEXT,param INTEGER,type INTEGER,status INTEGER,title TEXT,keywords TEXT,description TEXT,isAdaptive INTEGER);
CREATE TABLE new_image(nodeType TEXT,nodeId INTEGER,fileName TEXT,alt TEXT,title TEXT,action INTEGER,position INTEGER,is_png INTEGER,type_image INTEGER);
CREATE TABLE news_category(type,id_news,id_category); CREATE TABLE category_for_news(id INTEGER PRIMARY KEY,name,sort,active);');
$dir = sys_get_temp_dir().'/journal-'.bin2hex(random_bytes(6));
mkdir($dir);
$s = new yamaguchi\regionsync\services\JournalImporter(['imageRoot'=>$dir]);
$png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aVu8AAAAASUVORK5CYII=';
$p = ['format'=>'journal-article/1','url'=>['alias'=>'journal/articles/test','title'=>'Test','description'=>'','keywords'=>'','isAdaptive'=>1],
    'article'=>['id'=>99,'title'=>'Test','teaser'=>'','body'=>'Text','sticky'=>0,'created'=>'2026-01-01','updated'=>'2026-01-01'],
    'images'=>[['fileName'=>'a.png','alt'=>'','title'=>'','action'=>0,'position'=>0,'is_png'=>0,'type_image'=>0]],
    'files'=>['news/a.png'=>['data'=>$png,'sha256'=>hash('sha256',base64_decode($png))]],'categories'=>[['name'=>'Sport','sort'=>1,'active'=>1]]];
$check = static function($ok) { if (!$ok) throw new LogicException('Journal check failed'); };
try {
    $check($s->run($db,$p,false)['action']==='create' && !file_exists("$dir/news/a.png") && !$db->createCommand('SELECT COUNT(*) FROM news')->queryScalar());
    $r = $s->run($db,$p,true);
    $check((int)$r['id']===1 && is_file("$dir/news/a.png") && (int)$db->createCommand('SELECT COUNT(*) FROM news_category')->queryScalar()===1);
    $p['article']['title'] = 'Changed';
    $check($s->run($db,$p,true)['action']==='exists' && $db->createCommand('SELECT title FROM news')->queryScalar()==='Test');
    unlink("$dir/news/a.png");
    $check($s->run($db,$p,true,true)['newFiles']===1 && is_file("$dir/news/a.png"));
    $p['url']['alias'] = 'journal/articles/TEST';
    try { $s->run($db,$p,true); throw new LogicException('Expected alias conflict'); } catch (RuntimeException $e) { $check(strpos($e->getMessage(),'Конфликт адреса')!==false); }
    $p['url']['alias'] = 'journal/articles/another';
    $p['categories'][] = $p['categories'][0];
    try { $s->run($db,$p,true); throw new LogicException('Expected rollback'); } catch (RuntimeException $e) { $check((int)$db->createCommand('SELECT COUNT(*) FROM news')->queryScalar()===1); }
    echo "OK: preview, create, local ID, repeat, photos, conflicting alias, rollback\n";
} finally { yii\helpers\FileHelper::removeDirectory($dir); }
