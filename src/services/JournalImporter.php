<?php
namespace yamaguchi\regionsync\services;

use RuntimeException;
use Yii;
use yii\base\BaseObject;
use yii\db\Connection;
use yii\db\Query;
use yii\helpers\FileHelper;

/** Legacy news/new_url schema. Configure or subclass in the consuming application. */
class JournalImporter extends BaseObject
{
    public $imageRoot = '@app/web/images';
    public $route = 'news/site/view';
    public $type = 2;
    public $nodeType = 'news';
    public $publish = false;

    public function run(Connection $db, array $p, bool $apply, bool $photosOnly = false): array
    {
        $alias = $p['url']['alias'] ?? null;
        if (($p['format'] ?? null) !== 'journal-article/1' || !is_string($alias) || !preg_match('~^journal/(?:articles/)?[\w-]+$~Du', $alias)) {
            throw new RuntimeException('Неверный пакет или alias статьи');
        }
        $tx = $apply ? $db->beginTransaction() : null;
        $created = [];
        try {
            $urls = (new Query())->from('{{%new_url}}')->where(['alias'=>$alias])->limit(2)->all($db);
            $id = null;
            if ($urls) {
                $id = $urls[0]['param'];
                if (count($urls) !== 1 || $urls[0]['alias'] !== $alias || $urls[0]['route'] !== $this->route ||
                    !preg_match('/^[1-9][0-9]*$/D', (string)$id) ||
                    !(new Query())->from('{{%news}}')->where(['id'=>$id, 'type'=>$this->type])->exists($db)) {
                    throw new RuntimeException("Конфликт адреса: $alias");
                }
            }
            if (($id !== null && !$photosOnly) || ($id === null && $photosOnly)) {
                if ($tx) $tx->commit();
                return ['alias'=>$alias, 'action'=>$id !== null ? 'exists' : 'missing', 'id'=>$id];
            }
            $links = [];
            $slots = [];
            if ($id !== null) {
                foreach ((new Query())->from('{{%new_image}}')->where(['nodeId'=>$id, 'nodeType'=>$this->nodeType])->all($db) as $row) {
                    $slots[$row['position'].':'.$row['is_png']][] = $row['fileName'];
                }
            }
            if (!is_array($p['files'] ?? null) || !is_array($p['images'] ?? null)) throw new RuntimeException('Нет изображений пакета');
            $seen = [];
            foreach ($p['images'] as $image) {
                $image = $this->fields($image, 'fileName alt title action position is_png type_image');
                $name = $image['fileName'];
                $slot = $image['position'].':'.$image['is_png'];
                if (!$name || strpos($name, '/') !== false || !isset($p['files']['news/'.$name]) || isset($seen[$slot])) throw new RuntimeException("Неверная привязка фото: $slot");
                $seen[$slot] = true;
                if (isset($slots[$slot])) {
                    if ($slots[$slot] !== [$name]) throw new RuntimeException("Конфликт обложки: $slot");
                } else $links[] = $image;
            }
            if (!isset($seen['0:0'])) throw new RuntimeException('Нет основной обложки');
            $files = $this->media($p['files']);
            if (!$photosOnly) {
                $article = $this->fields($p['article'], 'title teaser body sticky created updated');
                $url = $this->fields($p['url'], 'alias title keywords description isAdaptive');
                if (trim((string)$article['title']) === '') throw new RuntimeException('Пустой заголовок');
                if ($apply) {
                    $db->createCommand()->insert('{{%news}}', $article + ['type'=>$this->type,'status'=>(int)$this->publish])->execute();
                    $id = $db->getLastInsertID();
                    $db->createCommand()->insert('{{%new_url}}', $url + ['param'=>$id,'route'=>$this->route,'status'=>(int)$this->publish])->execute();
                }
                $this->categories($db, $p['categories'], $id, $apply);
            }
            if ($apply) {
                foreach ($links as $row) $db->createCommand()->insert('{{%new_image}}', $row + ['nodeType'=>$this->nodeType,'nodeId'=>$id])->execute();
                foreach ($files as $rel=>$dest) {
                    FileHelper::createDirectory(dirname($dest));
                    $fp = fopen($dest, 'xb');
                    if (!$fp) throw new RuntimeException("Ошибка создания $rel");
                    $created[] = $dest;
                    try {
                        $bytes = base64_decode($p['files'][$rel]['data'], true);
                        if (fwrite($fp, $bytes) !== strlen($bytes) || !fflush($fp)) throw new RuntimeException("Ошибка записи $rel");
                    } finally { fclose($fp); }
                }
                $tx->commit();
            }
            return ['alias'=>$alias,'id'=>$id,'action'=>$photosOnly ? 'photos' : 'create','newFiles'=>count($files),'newImageLinks'=>count($links)];
        } catch (\Throwable $e) {
            if ($tx && $tx->isActive) $tx->rollBack();
            foreach ($created as $dest) unlink($dest);
            throw $e;
        }
    }

    protected function categories(Connection $db, array $rows, $id, bool $apply): void
    {
        $seen = [];
        foreach ($rows as $row) {
            $row = $this->fields($row, 'name sort active');
            $name = $row['name'];
            $ids = (new Query())->select('id')->from('{{%category_for_news}}')->where(['name'=>$name])->limit(2)->column($db);
            if (trim((string)$name) === '' || count($ids) > 1 || isset($seen[$name])) throw new RuntimeException("Неоднозначная рубрика: $name");
            $seen[$name] = true;
            if (!$apply) continue;
            if (!$ids) {
                $db->createCommand()->insert('{{%category_for_news}}', $row)->execute();
                $ids[] = $db->getLastInsertID();
            }
            $db->createCommand()->insert('{{%news_category}}', ['type'=>1,'id_news'=>$id,'id_category'=>$ids[0]])->execute();
        }
    }

    private function fields(array $row, string $names): array
    {
        $out = [];
        foreach (explode(' ', $names) as $k) {
            if (!array_key_exists($k,$row) || ($row[$k] !== null && !is_scalar($row[$k]))) throw new RuntimeException("Неверное поле $k");
            $out[$k] = $row[$k];
        }
        return $out;
    }

    private function media(array $files): array
    {
        $root = realpath(Yii::getAlias($this->imageRoot));
        if (!$root || !is_dir($root)) throw new RuntimeException('Проверьте настройку imageRoot');
        $mime = ['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','gif'=>'image/gif','webp'=>'image/webp'];
        $pending = [];
        foreach ($files as $rel=>$f) {
            if (!preg_match('~^(?:news|stories|articles|landing|product|five-rules)/(?:[\pL\pN _()-]+/)*[\pL\pN _(),@-]+\.(png|jpe?g|gif|webp)$~iuD',$rel,$m)) throw new RuntimeException("Недопустимый путь: $rel");
            $dest = $root;
            foreach (explode('/',$rel) as $part) {
                $dest .= DIRECTORY_SEPARATOR.$part;
                if (is_link($dest) || preg_match('~^(?:con|prn|aux|nul|com\d|lpt\d)(?:\.|$)| $~i',$part)) throw new RuntimeException("Недопустимый путь: $rel");
            }
            $bytes = base64_decode($f['data'],true);
            if ($bytes === false || hash('sha256',$bytes) !== $f['sha256'] || (@getimagesizefromstring($bytes)['mime'] ?? '') !== $mime[strtolower($m[1])]) throw new RuntimeException("Неверное изображение: $rel");
            if (!file_exists($dest)) $pending[$rel] = $dest;
            elseif (!is_file($dest) || hash_file('sha256',$dest) !== $f['sha256']) throw new RuntimeException("Конфликт файла: $rel");
        }
        return $pending;
    }
}
