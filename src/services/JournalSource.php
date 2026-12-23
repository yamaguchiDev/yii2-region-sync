<?php
namespace yamaguchi\regionsync\services;

use RuntimeException;
use yii\helpers\FileHelper;

/** Local, private cache per donor/pass. Successful preview and apply consume the same bytes. */
final class JournalSource
{
    private $host;
    private $secret;
    private $dir;

    public function __construct(string $host, string $secret, string $dir)
    {
        $this->host = rtrim($host, '/');
        if (!$secret || !preg_match('~^https://[a-z0-9.-]+(?::\d+)?$|^http://(?:localhost|127\.0\.0\.1|[a-z0-9.-]+\.loc)(?::\d+)?$~iD',$this->host)) throw new RuntimeException('Настройте apiHost (HTTPS или локальный стенд) и apiSecret');
        $this->secret = $secret;
        $this->dir = $dir;
        FileHelper::createDirectory($dir,0700);
    }

    public function page(int $cursor, int $limit): array
    {
        $page = $this->get('get-journal-ids',['cursor'=>$cursor,'limit'=>$limit],"page-$cursor-$limit",8192);
        if (!is_bool($page['hasMore'] ?? null) || !is_array($page['ids'] ?? null) || count($page['ids']) > $limit || (!$page['ids'] && $page['hasMore'])) throw new RuntimeException('Неверный список статей');
        foreach ($page['ids'] as $id) {
            if (!is_int($id) || $id <= $cursor) throw new RuntimeException('Неверный курсор донора');
            $cursor = $id;
        }
        return $page;
    }

    public function article(int $id): array
    {
        return $this->get('get-journal-snapshot',['id'=>$id],"article-$id",72 << 20);
    }

    private function get(string $method, array $args, string $name, int $max): array
    {
        $file = "$this->dir/$name.json";
        if (is_file($file)) return $this->decode($file,$max);
        sleep(2);
        $route = 'regions/export-data/'.$method;
        $now = time();
        $args += ['timestamp'=>$now,'signature'=>hash_hmac('sha256',"$now/$route",$this->secret)];
        $tmp = tempnam($this->dir,'.pull-');
        if ($tmp === false) throw new RuntimeException('Не удалось создать временный пакет');
        try {
            $fp = fopen($tmp,'wb');
            $h = curl_init($this->host.'/'.$route.'?'.http_build_query($args));
            $size = 0;
            try {
                curl_setopt_array($h,[CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>90,CURLOPT_FOLLOWLOCATION=>false,
                    CURLOPT_HTTPHEADER=>['Accept: application/json'],CURLOPT_WRITEFUNCTION=>static function($h,$s) use ($fp,$max,&$size) {
                        $size += strlen($s);
                        return $size <= $max ? fwrite($fp,$s) : 0;
                    }]);
                $ok = curl_exec($h);
                $code = curl_getinfo($h,CURLINFO_RESPONSE_CODE);
                if (!$ok || $code !== 200) throw new RuntimeException("$name: HTTP $code (curl ".curl_errno($h).')');
            } finally { fclose($fp); curl_close($h); }
            $data = $this->decode($tmp,$max);
            if (!rename($tmp,$file)) throw new RuntimeException('Ошибка сохранения пакета');
            return $data;
        } finally { if (is_file($tmp)) unlink($tmp); }
    }

    public static function decode(string $file, int $max): array
    {
        if (!is_file($file) || filesize($file)>$max) throw new RuntimeException('Файл не найден или превышен лимит размера');
        $data = json_decode(file_get_contents($file),true,32);
        if (!is_array($data)) throw new RuntimeException('Неверный JSON');
        return $data;
    }
}
