<?php
namespace yamaguchi\regionsync\services;

use Yii;
use yii\db\Query;
use yii\helpers\FileHelper;

/** Non-destructive gallery sync: match local owners, keep local IDs and unrelated rows. */
final class ProductPhotoSync
{
    public function sync(int $itemId, bool $apply = false): array
    {
        $module = Yii::$app->getModule('regionsync');
        $manifest = (new ProductSnapshotClient())->fetchPhotoManifest($itemId);
        return $this->run($itemId, $manifest, Yii::$app->db, Yii::getAlias($module->photoWebroot),
            $module->photoGalleries, $apply, function ($path, $size, $target) use ($module) {
                $origin = rtrim($module->apiHost, '/');
                if (!preg_match('~^https://[\w.-]+(?::\d+)?$|^http://(?:localhost|127\.0\.0\.1|[\w.-]+\.loc)(?::\d+)?$~D', $origin)) {
                    throw new \RuntimeException('Expected HTTPS donor origin or local development host');
                }
                $ch = curl_init($origin . $path);
                $written = 0;
                curl_setopt_array($ch, [CURLOPT_CONNECTTIMEOUT=>8, CURLOPT_TIMEOUT=>60, CURLOPT_FOLLOWLOCATION=>false,
                    CURLOPT_WRITEFUNCTION=>static function ($ch,$bytes) use ($size,$target,&$written) {
                        if ($written + strlen($bytes) > $size) return 0;
                        $n = fwrite($target,$bytes); $written += $n; return $n;
                    }]);
                try {
                    if (!curl_exec($ch) || curl_getinfo($ch,CURLINFO_RESPONSE_CODE)!==200) throw new \RuntimeException('Photo download failed: '.$path);
                } finally { curl_close($ch); }
            });
    }

    private function component($s): string
    {
        if (!is_string($s) || $s==='' || $s[0]==='.' || preg_match('~[/\\\\:\x00-\x1f]~',$s)) throw new \RuntimeException('Invalid path component');
        return $s;
    }

    public function run(int $itemId, array $m, $db, string $web, array $enabled, bool $apply, callable $download): array
    {
        if ($itemId<1 || ($m['schema']??'')!=='region.product-photos/1' || ($m['itemId']??0)!==$itemId ||
            ($m['productId']??0)<1 || !in_array($itemId,$m['itemIds']??[],true) || !is_array($m['photos']??null)) throw new \RuntimeException('Invalid photo manifest');
        if (!$enabled || array_diff($enabled,['legacy','modern'])) throw new \RuntimeException('Invalid photoGalleries');
        $web=realpath($web); if (!$web) throw new \RuntimeException('Missing photo webroot');
        $owners=(new Query())->select('productId')->distinct()->from('new_product_variant')->where(['itemId'=>$itemId])->column($db);
        if (count($owners)!==1) throw new \RuntimeException('Missing or ambiguous local itemId');
        $pid=(int)$owners[0];
        $foreign=(new Query())->from('new_product_variant')->where(['itemId'=>$m['itemIds']])->andWhere(['<>','productId',$pid])->exists($db);
        $items=(new Query())->select('itemId')->from('new_product_variant')->where(['productId'=>$pid])->andWhere(['>','itemId',0])->column($db);
        if ($foreign || array_diff($items,$m['itemIds'])) throw new \RuntimeException('Conflicting product/variant ownership');
        $uri=(new Query())->select('uri')->from('goods')->where(['id'=>$pid,'deleted_at'=>null])->scalar($db);
        $this->component($uri); $this->component($m['uri']);
        if ((new Query())->from('goods')->where(['uri'=>$uri])->andWhere(['<>','id',$pid])->exists($db)) throw new \RuntimeException('Shared local product directory');
        $report=['itemId'=>$itemId,'localId'=>$pid,'dryRun'=>!$apply,'files'=>0,'bytes'=>0,'insert'=>0,'update'=>0,'missing'=>[]];
        $files=$ops=$seen=$targets=[];
        foreach ($m['photos'] as $image) {
            $group=$image['gallery']; if (!in_array($group,$enabled,true)) continue;
            $name=$this->component($image['name']);
            $meta=['alt'=>$image['alt'],'title'=>$image['title']];
            if ($group==='legacy') {
                $png=$image['png']; if (!in_array($png,[0,1],true)) throw new \RuntimeException('Invalid PNG flag');
                $table='new_image'; $key=['nodeType'=>'product','nodeId'=>$pid,'is_png'=>$png,'fileName'=>$name];
                $meta+=['type_image'=>0,'position'=>$image['position'],'action'=>$image['action']];
                $src=['images','product',$m['uri']]; $dst=['images','product',$uri];
                if ($png) { $src[]='png'; $dst[]='png'; }
                $roles=['original'=>[$name]];
            } else {
                $table='images'; $key=['model'=>'app\\modules\\product\\models\\Product','modelId'=>$pid,'name'=>$name];
                $meta+=['folder'=>"/images-new/products/$pid/",'publish'=>1,'isMain'=>$image['isMain'],'isFit'=>$image['isFit']];
                $src=['images-new','products',(string)$m['productId']]; $dst=['images-new','products',(string)$pid];
                $roles=['display'=>['webp',$name]];
                if (!empty($image['original'])) {$roles['original']=[$this->component($image['original'])];$meta['name_original']=$image['original'];}
            }
            $identity=strtolower(json_encode($key));if(isset($seen[$identity]))throw new \RuntimeException('Duplicate donor row: '.$name);$seen[$identity]=true;
            $pending=[];$complete=true;
            foreach ($roles as $role=>$tail) {
                $info=$image['files'][$role]??[];
                if (empty($info['exists'])) {$report['missing'][]=$name.':'.$role;$complete=false;continue;}
                $url='/'.implode('/',array_map('rawurlencode',array_merge($src,$tail)));
                $ext=strtolower(pathinfo(end($tail),PATHINFO_EXTENSION));
                if (!in_array($ext,['jpg','jpeg','png','gif','webp','avif'],true) || preg_match('~\.(php\d*|phar|phtml|cgi|shtml)\.~i',end($tail)) ||
                    $info['path']!==$url || !preg_match('/^[a-f0-9]{64}$/D',$info['sha256']) || !is_int($info['size']) || $info['size']<=0 || $info['size']>32*1024*1024) throw new \RuntimeException('Invalid file metadata: '.$name);
                $path=$web;foreach(array_merge($dst,$tail) as $s){$path.=DIRECTORY_SEPARATOR.$s;if(is_link($path))throw new \RuntimeException('Symlink in product path');}
                $targetKey=strtolower($path);if(isset($targets[$targetKey]) && $targets[$targetKey]!==[$path,$info['sha256']])throw new \RuntimeException('Conflicting photo targets');
                $targets[$targetKey]=[$path,$info['sha256']];
                if(!is_file($path)||filesize($path)!==$info['size']||hash_file('sha256',$path)!==$info['sha256'])$pending[$path]=$info;
            }
            if(!$complete)continue;
            $files+=$pending;
            $rows=(new Query())->from($table)->where($key)->limit(2)->all($db);
            if(count($rows)>1||($rows && (($rows[0]['fileName']??$rows[0]['name'])!==$name || ($group==='legacy' && (int)$rows[0]['type_image']!==0))))throw new \RuntimeException('Ambiguous local photo: '.$name);
            if(!$rows){$ops[]=[$table,null,$key+$meta];$report['insert']++;}
            else{$diff=array_filter($meta,function($v,$k)use($rows){return ($v===null)!==($rows[0][$k]===null)||(string)$rows[0][$k] !== (string)$v;},ARRAY_FILTER_USE_BOTH);
                if($diff){$ops[]=[$table,(int)$rows[0]['id'],$diff];$report['update']++;}}
        }
        $report['files']=count($files);$report['bytes']=array_sum(array_column($files,'size'));
        if(!$apply||(!$files&&!$ops))return $report;
        $temp=$undo=[];$tx=null;
        try {
            foreach($files as $path=>$info){
                FileHelper::createDirectory(dirname($path));$tmp=tempnam(dirname($path),'.photo-');if(!$tmp)throw new \RuntimeException('Cannot stage image');$temp[$path]=$tmp;
                $fp=fopen($tmp,'wb');try{$download($info['path'],$info['size'],$fp);}finally{fclose($fp);}
                $type=['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','gif'=>'image/gif','webp'=>'image/webp','avif'=>'image/avif'][strtolower(pathinfo($path,PATHINFO_EXTENSION))];
                clearstatcache(true,$tmp);
                if(filesize($tmp)!==$info['size']||hash_file('sha256',$tmp)!==$info['sha256']||(@getimagesize($tmp)['mime']??null)!==$type||!chmod($tmp,0644))throw new \RuntimeException('Downloaded file failed validation');
            }
            $tx=$db->beginTransaction();
            foreach($ops as list($table,$id,$values)){
                $cmd=$db->createCommand(); ($id===null?$cmd->insert($table,$values):$cmd->update($table,$values,['id'=>$id]))->execute();
            }
            foreach($temp as $path=>$tmp){$bak=null;if(is_file($path)){$bak=tempnam(dirname($path),'.old-');if(!$bak||!rename($path,$bak))throw new \RuntimeException('Cannot back up image');}
                $undo[$path]=$bak;if(!rename($tmp,$path))throw new \RuntimeException('Cannot publish image');}
            $tx->commit();
        } catch(\Throwable $e){if($tx && $tx->isActive)$tx->rollBack();foreach(array_reverse($undo,true) as $p=>$bak){if(is_file($p))unlink($p);if($bak!==null)rename($bak,$p);}throw $e;}
        finally{foreach($temp as $tmp)if(is_file($tmp))unlink($tmp);}
        foreach($undo as $bak)if($bak!==null)unlink($bak);
        return $report;
    }
}
