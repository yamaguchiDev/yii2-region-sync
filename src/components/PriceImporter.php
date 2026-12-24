<?php

namespace yamaguchi\regionsync\components;

use yamaguchi\regionsync\models\ProductVariant;
use Yii;
use yii\httpclient\Client;
use yii\helpers\FileHelper;
use yamaguchi\regionsync\traits\SignedRequestTrait;

class PriceImporter
{
    use SignedRequestTrait;

    public function importForSite(array $site)
    {
        $module = Yii::$app->getModule('regionsync');
        if (!$module->importDonorPrices) {
            return ['status'=>'ok','updated'=>0,'skipped'=>'local_price_source'];
        }
        $client = $this->getHttpClient();
        $url = $site['url'] ?? $site['host']; // Поддержка старого и нового формата
        $errors = [];
        $updated = 0;
        $publishedUpdated = 0;
        $skippedWithoutItemId = 0;

        // Получаем данные
        $dataFromYamaguchi = $this->fetchUrl($url);

        // Проверка формата данных
        if (!is_array($dataFromYamaguchi)) {
            $this->logPriceUpdateEvent('fetch_error', [
                'source_url' => $url,
                'message' => 'Некорректный формат данных от источника',
            ]);

            return [
                'status' => 'error',
                'message' => 'Некорректный формат данных от источника',
                'updated' => 0
            ];
        }

        $this->logIncomingItemIds($dataFromYamaguchi, $url);
        $this->logPriceUpdateEvent('start', [
            'site' => $site['id'] ?? 'unknown',
            'source_url' => $url,
            'total' => count($dataFromYamaguchi),
        ]);

        // Обработка каждого товара
        foreach ($dataFromYamaguchi as $item) {
            // Часть исторических записей приходит без itemId и не может быть сопоставлена локально.
            if (empty($item['itemId'])) {
                $skippedWithoutItemId++;
                continue;
            }

            if (!isset($item['price'])) {
                $errors[] = 'Отсутствует price для элемента: ' . json_encode($item);
                continue;
            }

            try {
                // Обновляем цену в БД (Оставляем привязку к локальным моделям сайта)
                $priceAffectedRows = ProductVariant::updateAll(
                    [
                        'price' => $item['price'],
                        'priceAction' => $item['priceAction'] ?? null,
                    ],
                    ['itemId' => $item['itemId']]
                );

                $publishedAffectedRows = 0;
                if ($module->importPricePublication && array_key_exists('published', $item)) {
                    $publishedAffectedRows = $this->updatePublishedByItemId($item['itemId'], $item['published']);
                    $publishedUpdated += $publishedAffectedRows;
                }

                if ($priceAffectedRows > 0 || $publishedAffectedRows > 0) {
                    $updated++;
                    $this->logPriceUpdateEvent('price_updated', [
                        'itemId' => $item['itemId'],
                        'price' => $item['price'],
                        'priceAction' => $item['priceAction'] ?? null,
                        'published' => $item['published'] ?? null,
                        'price_affected_rows' => $priceAffectedRows,
                        'published_affected_rows' => $publishedAffectedRows,
                    ]);
                }
            } catch (\Exception $e) {
                $errors[] = 'Ошибка обновления товара ' . $item['itemId'] . ': ' . $e->getMessage();
                $this->logPriceUpdateEvent('update_error', [
                    'itemId' => $item['itemId'],
                    'price' => $item['price'],
                    'priceAction' => $item['priceAction'] ?? null,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        // Отправляем статус (если не получилось - не критично)
        try {
            $path = 'regions/export-data/refrash-status-update';
            $endpoint = $site['host'] . '/regions/export-data/refrash-status-update';

            $statusUrl = $this->signedRequest($endpoint, $path);

            $client
                ->get($statusUrl, ['type' => $site['type'] ?? ''])
                ->addOptions([
                    CURLOPT_SSL_VERIFYPEER => false,
                    CURLOPT_SSL_VERIFYHOST => false,
                ])
                ->send();

        } catch (\Exception $e) {
            // Просто логируем, не прерываем выполнение
            Yii::warning('Не удалось отправить статус: ' . $e->getMessage(), __METHOD__);
        }

        // Очищаем кэш
        try {
            Yii::$app->cache->flush();
        } catch (\Exception $e) {
            Yii::warning('Не удалось очистить кэш: ' . $e->getMessage(), __METHOD__);
        }

        // Формируем результат
        $result = [
            'status' => 'ok',
            'site' => $site['id'] ?? 'unknown',
            'updated' => $updated,
            'published_updated' => $publishedUpdated,
            'skipped_without_item_id' => $skippedWithoutItemId,
        ];

        // Если были ошибки - добавляем их в ответ
        if (!empty($errors)) {
            $result['errors'] = $errors;
            $result['error_count'] = count($errors);
        }

        $this->logPriceUpdateEvent('finish', [
            'site' => $result['site'],
            'updated' => $updated,
            'published_updated' => $publishedUpdated,
            'skipped_without_item_id' => $skippedWithoutItemId,
            'error_count' => count($errors),
        ]);

        return $result;
    }

    private function updatePublishedByItemId($itemId, $published)
    {
        return Yii::$app->db->createCommand(
            'UPDATE {{%goods}} g '
            . 'INNER JOIN {{%new_product_variant}} pv ON pv.productId = g.id '
            . 'SET g.published = :published '
            . 'WHERE pv.itemId = :itemId',
            [
                ':published' => (int)$published ? 1 : 0,
                ':itemId' => (int)$itemId,
            ]
        )->execute();
    }

    private function logPriceUpdateEvent($event, array $context = [])
    {
        try {
            $logDir = Yii::getAlias('@runtime/logs');
            FileHelper::createDirectory($logDir);
            $logFile = $logDir . DIRECTORY_SEPARATOR . 'regionsync-price-updates.log';
            $row = array_merge([
                'date' => date('Y-m-d H:i:s'),
                'event' => $event,
            ], $context);

            file_put_contents(
                $logFile,
                json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL,
                FILE_APPEND | LOCK_EX
            );
        } catch (\Exception $e) {
            Yii::warning('Не удалось записать лог обновления цен: ' . $e->getMessage(), __METHOD__);
        }
    }

    private function logIncomingItemIds(array $items, $sourceUrl)
    {
        $itemIds = [];
        $skippedItems = [];
        $withoutItemId = 0;
        // The export may be a full API URL. Admin links belong to its origin, not the receiver.
        $source = parse_url($sourceUrl);
        $origin = '';
        if (is_array($source) && isset($source['scheme'], $source['host'])
            && in_array(strtolower($source['scheme']), ['http', 'https'], true)) {
            $origin = $source['scheme'] . '://' . $source['host']
                . (isset($source['port']) ? ':' . $source['port'] : '');
        }

        foreach ($items as $index => $item) {
            if (is_array($item) && !empty($item['itemId'])) {
                $itemIds[] = (string)$item['itemId'];
                continue;
            }

            $withoutItemId++;
            $reasonCode = 'item_id_missing';
            $reason = 'В записи донора отсутствует поле itemId; сопоставление с локальным вариантом невозможно.';
            if (!is_array($item)) {
                $reasonCode = 'invalid_record';
                $reason = 'Выгрузка содержит запись не в формате объекта товара.';
            } elseif (array_key_exists('itemId', $item)) {
                if ($item['itemId'] === null) {
                    $reasonCode = 'item_id_null';
                    $reason = 'У варианта донора itemId=null; не задан идентификатор SKU.';
                } elseif ($item['itemId'] === '') {
                    $reasonCode = 'item_id_empty';
                    $reason = 'У варианта донора itemId — пустая строка; не задан идентификатор SKU.';
                } elseif ($item['itemId'] === 0 || $item['itemId'] === '0' || $item['itemId'] === 0.0) {
                    $reasonCode = 'item_id_zero';
                    $reason = 'У варианта донора itemId=0; нулевой SKU нельзя сопоставить с локальным вариантом.';
                } else {
                    $reasonCode = 'item_id_empty_value';
                    $reason = 'Поле itemId содержит пустое значение (false или пустой массив).';
                }
            }
            $productId = is_array($item) ? ($item['productId'] ?? null) : null;
            $hasProductId = (is_int($productId) || is_string($productId))
                && preg_match('/^[1-9][0-9]*$/D', (string)$productId);
            $skipped = [
                'number' => $withoutItemId,
                'index' => $index,
                'reason_code' => $reasonCode,
                'reason' => $reason,
                'source_product_id' => $productId,
                'source_variant_id' => is_array($item) ? ($item['id'] ?? null) : null,
                'admin_url' => $origin !== '' && $hasProductId
                    ? $origin . '/product/admin/update/' . $productId : null,
                'item' => $item,
            ];
            if ($skipped['admin_url'] === null) {
                $skipped['admin_link_note'] = !$hasProductId
                    ? 'Ссылка недоступна: в выгрузке нет корректного productId товара донора.'
                    : 'Ссылка недоступна: не удалось определить адрес донора.';
            }
            $skippedItems[] = $skipped;
        }

        try {
            $logDir = Yii::getAlias('@runtime/logs');
            FileHelper::createDirectory($logDir);
            $logFile = $logDir . DIRECTORY_SEPARATOR . 'regionsync-price-item-ids.log';
            $date = date('Y-m-d H:i:s');

            $header = sprintf(
                '[%s] source=%s total=%d with_item_id=%d without_item_id=%d unique_item_id=%d',
                $date,
                $sourceUrl,
                count($items),
                count($itemIds),
                $withoutItemId,
                count(array_unique($itemIds))
            );

            file_put_contents($logFile, $header . PHP_EOL, FILE_APPEND | LOCK_EX);

            file_put_contents(
                $logFile,
                sprintf('[%s] itemIds: %s', $date, implode(',', $itemIds)) . PHP_EOL,
                FILE_APPEND | LOCK_EX
            );

            if (!empty($skippedItems)) {
                $skippedLogFile = $logDir . DIRECTORY_SEPARATOR . 'regionsync-price-skipped-without-item-id.log';
                $skippedLog = sprintf('[%s] source=%s skipped_without_item_id=%d', $date, $origin, count($skippedItems)) . PHP_EOL;
                foreach ($skippedItems as $skippedItem) {
                    $skippedLog .= json_encode($skippedItem, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
                }
                // Keep one run together so records remain ordered even with concurrent launches.
                file_put_contents($skippedLogFile, $skippedLog, FILE_APPEND | LOCK_EX);
            }
        } catch (\Exception $e) {
            Yii::warning('Не удалось записать лог itemId импорта цен: ' . $e->getMessage(), __METHOD__);
        }
    }


    private static $httpClient = null;

    private function getHttpClient()
    {
        if (self::$httpClient === null) {
            self::$httpClient = new Client([
                'transport' => 'yii\httpclient\CurlTransport',
                'requestConfig' => [
                    'options' => [
                        CURLOPT_FOLLOWLOCATION => true,
                        CURLOPT_SSL_VERIFYPEER => false,
                        CURLOPT_SSL_VERIFYHOST => false,
                    ],
                ],
            ]);
        }

        return self::$httpClient;
    }

    private function fetchUrl($url)
    {
        $client = $this->getHttpClient();
        $cacheKey = 'priceFromYamaguchi_' . md5($url);

        \Yii::$app->cache->delete($cacheKey);

        $path = 'regions/export-data/get-prices';
        $pathForUrl = '/' . ltrim($path, '/');
        $currentPath = parse_url($url, PHP_URL_PATH) ?: '';
        $endpoint = rtrim($url, '/');

        if (rtrim($currentPath, '/') !== $pathForUrl) {
            $endpoint .= $pathForUrl;
        }

        $url = $this->signedRequest($endpoint, $path);

        $data = \Yii::$app->cache->getOrSet(
            $cacheKey,
            function () use ($url, $client) {

                $response = $client->createRequest()
                    ->setMethod('GET')
                    ->setUrl($url)
                    ->addHeaders([
                        'User-Agent' => 'Yamaguchi Region Sync Module',
                    ])
                    ->send();

                if ($response->isOk) {
                    return json_decode($response->content, true);
                }

                return null;
            },
            3600
        );

        return $data;
    }
}
