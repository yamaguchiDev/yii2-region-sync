<?php
namespace yamaguchi\regionsync\commands;

use Yii;
use yii\console\Controller;
use yamaguchi\regionsync\services\JournalImporter;
use yamaguchi\regionsync\services\JournalSource;

final class JournalCommand extends Controller
{
    /** Process one trusted local journal-article/1 package. */
    public function actionFile($file, $mode = 'preview', $scope = 'new'): int
    {
        return $this->execute($mode,$scope,function($importer,$apply,$photos) use ($file) {
            $path = realpath($file);
            if ($path === false) throw new \RuntimeException('Ожидается локальный файл');
            $this->report($importer->run(Yii::$app->db, JournalSource::decode($path,72<<20), $apply,$photos));
        });
    }

    /** Walk published articles in small pages. Resume using the last printed cursor. */
    public function actionWalk($mode = 'preview', $scope = 'new', $cursor = '0', $pass = 'first', $delay = '60', $limit = '3'): int
    {
        return $this->execute($mode,$scope,function($importer,$apply,$photos) use ($cursor,$pass,$delay,$limit) {
            foreach ([[$cursor,0,PHP_INT_MAX],[$delay,1,3600],[$limit,1,10]] as [$value,$min,$max]) {
                if (filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>$min,'max_range'=>$max]]) === false) throw new \InvalidArgumentException('cursor >= 0; delay: 1..3600; limit: 1..10');
            }
            if (!preg_match('~^[a-z0-9][a-z0-9-]{0,39}$~D',$pass)) throw new \InvalidArgumentException('Недопустимое имя прохода');
            $host = $this->module->apiHost;
            $dir = Yii::getAlias('@runtime/regionsync-journal/').hash('sha256',$host).'/'.$pass;
            $source = new JournalSource($host,$this->module->apiSecret,$dir);
            do {
                $this->stdout("cursor=$cursor\n");
                $page = $source->page((int)$cursor,(int)$limit);
                foreach ($page['ids'] as $id) {
                    $this->report(['sourceId'=>$id]+$importer->run(Yii::$app->db,$source->article($id),$apply,$photos));
                    $cursor = $id;
                }
                if ($page['hasMore']) sleep((int)$delay);
            } while ($page['hasMore']);
        });
    }

    private function execute($mode,$scope,callable $work): int
    {
        $lock = null;
        try {
            if (!in_array($mode,['preview','apply'],true) || !in_array($scope,['new','photos'],true)) throw new \InvalidArgumentException('Режим: preview|apply; операция: new|photos');
            if (!$this->module->journalImporter) throw new \RuntimeException('Настройте regionsync.journalImporter для этого проекта');
            $importer = Yii::createObject($this->module->journalImporter);
            if (!$importer instanceof JournalImporter) throw new \RuntimeException('Ожидается JournalImporter');
            $lock = fopen(Yii::getAlias('@runtime/regionsync-journal.lock'),'c');
            if (!$lock || !flock($lock,LOCK_EX|LOCK_NB)) throw new \RuntimeException('Другой импорт журнала уже выполняется');
            $work($importer,$mode==='apply',$scope==='photos');
            return 0;
        } catch (\Throwable $e) {
            $this->stderr($e->getMessage().PHP_EOL);
            return 1;
        } finally { if (is_resource($lock)) fclose($lock); }
    }

    private function report(array $row): void
    {
        $this->stdout(json_encode($row,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).PHP_EOL);
    }
}
