<?php
// Run with the consuming site's Yii2 vendor directory. SQLite and temporary media only.
if (empty($argv[1])) exit("Usage: php tests/ProductPhotoSync.php PATH_TO_VENDOR\n");
require $argv[1].'/autoload.php';require $argv[1].'/yiisoft/yii2/Yii.php';
require_once dirname(__DIR__).'/src/services/ProductPhotoSync.php';
$db=new yii\db\Connection(['dsn'=>'sqlite::memory:']);
$db->getMasterPdo()->exec("CREATE TABLE goods(id INTEGER PRIMARY KEY, uri TEXT, deleted_at TEXT,published INTEGER);
CREATE TABLE new_product_variant(productId INTEGER,itemId INTEGER,price INTEGER);
CREATE TABLE new_image(id INTEGER PRIMARY KEY, nodeId INTEGER, nodeType TEXT, fileName TEXT,is_png INTEGER,type_image INTEGER,position INTEGER,action INTEGER,alt TEXT,title TEXT);
CREATE TABLE images(id INTEGER PRIMARY KEY,model TEXT,modelId INTEGER,name TEXT,folder TEXT,name_original TEXT,alt TEXT,title TEXT,isMain INTEGER,isFit INTEGER,publish INTEGER);
INSERT INTO goods VALUES(7,'local',NULL,0); INSERT INTO new_product_variant VALUES(7,284,12345)");
$dir=sys_get_temp_dir().'/photos-'.bin2hex(random_bytes(6));mkdir($dir);
$check=function($ok){if(!$ok)throw new RuntimeException('Photo sync check failed');};
$png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aVu8AAAAASUVORK5CYII=');
$meta=function($path)use($png){return ['exists'=>true,'path'=>$path,'sha256'=>hash('sha256',$png),'size'=>strlen($png)];};
$m=['schema'=>'region.product-photos/1','itemId'=>284,'itemIds'=>[284],'productId'=>99,'uri'=>'source','photos'=>[
    ['gallery'=>'legacy','name'=>'photo.png','png'=>1,'position'=>0,'action'=>0,'alt'=>'a','title'=>null,'files'=>['original'=>$meta('/images/product/source/png/photo.png')]],
    ['gallery'=>'modern','name'=>'a.png','original'=>null,'isMain'=>1,'isFit'=>0,'alt'=>'b','title'=>null,'files'=>['display'=>$meta('/images-new/products/99/webp/a.png')]],
]];
$sync=new yamaguchi\regionsync\services\ProductPhotoSync();$calls=0;$download=function($path,$size,$fp)use(&$calls,$png){$calls++;fwrite($fp,$png);};
$run=function($apply)use($sync,$db,$dir,&$m,$download){return $sync->run(284,$m,$db,$dir,['legacy','modern'],$apply,$download);};
try{
    $r=$run(false);$check($r['files']===2&&$r['insert']===2&&$calls===0);
    $r=$run(true);$check($calls===2&&is_file($dir.'/images/product/local/png/photo.png')&&is_file($dir.'/images-new/products/7/webp/a.png'));
    $r=$run(true);$check($calls===2&&$r['files']===0&&$r['update']===0&&$r['insert']===0);
    $m['photos'][0]['position']=2;$r=$run(true);$check($r['update']===1&&$r['files']===0&&$calls===2);
    unlink($dir.'/images/product/local/png/photo.png');$m['photos'][0]['files']['original']['sha256']=str_repeat('0',64);$m['photos'][0]['position']=8;
    try{$run(true);throw new LogicException('Expected invalid SHA');}catch(RuntimeException $e){$check($e->getMessage()==='Downloaded file failed validation');}
    $check(!is_file($dir.'/images/product/local/png/photo.png')&&(int)$db->createCommand('SELECT position FROM new_image')->queryScalar()===2);
    $check((int)$db->createCommand('SELECT published FROM goods')->queryScalar()===0&&(int)$db->createCommand('SELECT price FROM new_product_variant')->queryScalar()===12345);
    echo "OK: dry-run, both galleries, repeat, order-only, SHA rejection, local price/publication\n";
}finally{foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $f){$f->isDir()?rmdir($f):unlink($f);}rmdir($dir);}
