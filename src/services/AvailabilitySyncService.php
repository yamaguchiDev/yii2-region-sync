<?php

namespace yamaguchi\regionsync\services;

use Yii;
use yii\db\Query;
use yii\httpclient\Client;
use yamaguchi\regionsync\models\availability\StorageCity;
use yamaguchi\regionsync\traits\SignedRequestTrait;

/**
 * Сервис синхронизации данных наличия с главного сайта.
 *
 * Запрашивает у главного сайта (yamaguchi.ru) пакет данных:
 *   - new_storage_place  (склады региона + московский главный)
 *   - new_storage_item   (справочник товаров)
 *   - new_storage_place_product (остатки)
 *   - new_storage_city   (мета-данные текущего региона)
 *
 * и сохраняет их в локальные таблицы регионального сайта.
 *
 * Вызывается из AvailabilityCommand::actionSync()
 *
 * На главном сайте должен быть реализован эндпоинт:
 *   GET /regions/export-data/get-availability?geoCityId={id}
 *   (подписанный через SignedRequestTrait)
 */
class AvailabilitySyncService
{
    use SignedRequestTrait;

    /** Путь к эндпоинту на главном сайте */
    const ENDPOINT_PATH = 'regions/export-data/get-availability';

    /** @var string Хост главного сайта */
    private $apiHost;

    /** @var int geo_city_id текущего регионального сайта */
    private $geoCityId;

    /** @var Client */
    private $httpClient;

    public function __construct(string $apiHost, int $geoCityId)
    {
        $this->apiHost   = rtrim($apiHost, '/');
        $this->geoCityId = $geoCityId;
        $this->httpClient = new Client([
            'transport'     => 'yii\httpclient\CurlTransport',
            'requestConfig' => [
                'options' => [
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_SSL_VERIFYPEER => false,
                    CURLOPT_SSL_VERIFYHOST => false,
                ],
            ],
        ]);
    }

    /**
     * Выполнить полную синхронизацию данных наличия
     *
     * @return array{success: bool, message: string, counts: array}
     */
    public function sync(): array
    {
        $snapshot = $this->loadSnapshot();
        if (!$snapshot['success']) {
            return ['success' => false, 'message' => $snapshot['message'], 'counts' => []];
        }
        $data = $snapshot['data'];
        $stockCityId = (int)($data['storage_city']['loc_city_id'] ?? 0) ?: $this->geoCityId;
        $schemaVersion = (int)($data['availabilitySchemaVersion'] ?? 1);
        $importPublication = Yii::$app->getModule('regionsync')->importAvailabilityPublication ?? false;

        $counts = [];
        $transaction = Yii::$app->db->beginTransaction();
        try {
            $counts['new_storage_place'] = $this->upsertStoragePlaces($data['storage_place']);
            $counts['new_storage_item'] = $this->upsertStorageItems($data['storage_item']);
            if ($schemaVersion >= 2) {
                $counts['availability_flags'] = $this->upsertAvailabilityFlags($data['availability_flags']);
            }
            // API exports only positive quantities. Missing rows mean zero, including Moscow delivery stock.
            $scope = (new \yii\db\Query())->select('place_id')->from('{{%new_storage_place}}')
                ->where(['or', ['geo_city_id' => [$this->geoCityId, $stockCityId]], ['place_id' => 5514]])->column();
            Yii::$app->db->createCommand()->update('{{%new_storage_place_product}}', ['quantity' => 0],
                ['place_id' => $scope])->execute();
            $counts['new_storage_place_product'] = $this->upsertStoragePlaceProducts($data['storage_place_product']);
            if ($importPublication) {
                if ($schemaVersion >= 3) {
                    $counts += $this->updateStockedPublication($data['storage_place_product'], $data['availability_flags']);
                } else {
                    $counts['publication_not_in_snapshot'] = 1;
                }
            }
            $this->upsertStorageCity($data['storage_city']);

            Yii::$app->db->createCommand(
                'UPDATE {{%new_storage_city}} SET products_updated_at = NOW(), places_updated_at = NOW() WHERE geo_city_id = :id',
                [':id' => $this->geoCityId]
            )->execute();

            $transaction->commit();
        } catch (\Exception $e) {
            $transaction->rollBack();
            Yii::error('AvailabilitySyncService error: ' . $e->getMessage(), __CLASS__);
            return ['success' => false, 'message' => $e->getMessage(), 'counts' => []];
        }

        try {
            $cache = Yii::$app->cache ?? null;
            if ($cache) {
                $cache->flush();
            }
        } catch (\Exception $e) {
            Yii::warning('Cache flush failed: ' . $e->getMessage(), __CLASS__);
        }

        return ['success' => true, 'message' => 'OK', 'counts' => $counts];
    }

    /** Fetch and validate the same snapshot used by sync(), without importing it. */
    public function loadSnapshot(): array
    {
        $data = $this->fetchData();
        if ($data === null) {
            return ['success' => false, 'message' => 'Не удалось получить данные с главного сайта'];
        }
        // Only a complete snapshot for the requested city may replace its previous stock.
        if (!isset($data['storage_city']['geo_city_id'])
            || (int)$data['storage_city']['geo_city_id'] !== $this->geoCityId
            || !isset($data['storage_place'], $data['storage_item'], $data['storage_place_product'])
            || !is_array($data['storage_place']) || !is_array($data['storage_item']) || !is_array($data['storage_place_product'])) {
            return ['success' => false, 'message' => 'Некорректный snapshot наличия для города'];
        }
        $placeIds = [];
        $stockCityId = (int)($data['storage_city']['loc_city_id'] ?? 0) ?: $this->geoCityId;
        $schemaVersion = (int)($data['availabilitySchemaVersion'] ?? 1);
        if ($schemaVersion >= 2) {
            $schema = Yii::$app->db->getTableSchema('{{%new_storage_item}}');
            $citySchema = Yii::$app->db->getTableSchema('{{%new_storage_city}}');
            if (!isset($schema->columns['discontinued'], $schema->columns['is_preorder'], $schema->columns['low_stock_as_available'], $citySchema->columns['loc_city_id'])) {
                return ['success' => false, 'message' => 'Apply migration m261029_140000_availability_source_metadata'];
            }
            if (!isset($data['availability_flags']) || !is_array($data['availability_flags'])) {
                return ['success' => false, 'message' => 'Snapshot has no availability flags'];
            }
            foreach ($data['availability_flags'] as $flag) {
                if (!isset($flag['item_id'], $flag['discontinued'], $flag['is_preorder'], $flag['low_stock_as_available'])
                    || (int)$flag['item_id'] <= 0
                    || !in_array($flag['discontinued'], [0, 1, '0', '1'], true)
                    || !in_array($flag['is_preorder'], [0, 1, '0', '1'], true)
                    || !in_array($flag['low_stock_as_available'], [0, 1, '0', '1'], true)) {
                    return ['success' => false, 'message' => 'Invalid availability flags'];
                }
                if ($schemaVersion >= 3 && (!array_key_exists('published', $flag)
                    || !in_array($flag['published'], [0, 1, '0', '1', null], true))) {
                    return ['success' => false, 'message' => 'Invalid publication status in availability flags'];
                }
            }
        }
        foreach ($data['storage_place'] as $place) {
            if (empty($place['place_id']) || !isset($place['geo_city_id'])
                || ((int)$place['geo_city_id'] !== $stockCityId && (int)$place['place_id'] !== 5514)) {
                return ['success' => false, 'message' => 'Склад не относится к запрошенному городу'];
            }
            $placeIds[(int)$place['place_id']] = true;
        }
        foreach ($data['storage_item'] as $item) {
            if (!isset($item['item_id']) || !is_numeric($item['item_id']) || (int)$item['item_id'] <= 0) {
                return ['success' => false, 'message' => 'Некорректный itemId в справочнике наличия'];
            }
        }
        foreach ($data['storage_place_product'] as $row) {
            if (!isset($row['place_id'], $row['item_id'], $row['quantity'])
                || !isset($placeIds[(int)$row['place_id']]) || (int)$row['item_id'] <= 0 || !is_numeric($row['quantity'])) {
                return ['success' => false, 'message' => 'Некорректная строка остатков'];
            }
        }
        return ['success' => true, 'message' => 'OK', 'data' => $data];
    }

    /**
     * Запрашивает данные у главного сайта
     */
    private function fetchData(): ?array
    {
        $path     = self::ENDPOINT_PATH;
        $endpoint = $this->apiHost . '/' . $path . '?geoCityId=' . $this->geoCityId;

        try {
            $signedUrl = $this->signedRequest($endpoint, $path);

            $response = $this->httpClient->createRequest()
                ->setMethod('GET')
                ->setUrl($signedUrl)
                ->addHeaders([
                    'User-Agent' => 'YamaguchiAvailabilitySync/1.0',
                    'Accept'     => 'application/json',
                ])
                ->addOptions([
                    'timeout'        => 60.0,
                    'connectTimeout' => 10.0,
                ])
                ->send();

            if (!$response->isOk) {
                Yii::error(
                    "AvailabilitySync: HTTP {$response->statusCode} from $endpoint",
                    __CLASS__
                );
                return null;
            }

            $data = json_decode($response->content, true);
            if (!is_array($data)) {
                Yii::error("AvailabilitySync: Invalid JSON from $endpoint", __CLASS__);
                return null;
            }

            return $data;
        } catch (\Exception $e) {
            Yii::error("AvailabilitySync fetch error: " . $e->getMessage(), __CLASS__);
            return null;
        }
    }

    /**
     * Upsert new_storage_place
     * @param array[] $places
     */
    private function upsertStoragePlaces(array $places): int
    {
        if (empty($places)) return 0;

        $count = 0;
        foreach ($places as $place) {
            Yii::$app->db->createCommand('
                INSERT INTO {{%new_storage_place}}
                    (place_id, geo_location_id, geo_location_name, geo_city_id,
                     point_for_sales_name, town_city_id, point_for_sales_id,
                     place_name, type_code, closed)
                VALUES
                    (:place_id, :geo_location_id, :geo_location_name, :geo_city_id,
                     :point_for_sales_name, :town_city_id, :point_for_sales_id,
                     :place_name, :type_code, :closed)
                ON DUPLICATE KEY UPDATE
                    geo_location_id    = VALUES(geo_location_id),
                    geo_location_name  = VALUES(geo_location_name),
                    geo_city_id        = VALUES(geo_city_id),
                    point_for_sales_name = VALUES(point_for_sales_name),
                    town_city_id       = VALUES(town_city_id),
                    point_for_sales_id = VALUES(point_for_sales_id),
                    place_name         = VALUES(place_name),
                    type_code          = VALUES(type_code),
                    closed             = VALUES(closed)
            ', [
                ':place_id'            => (int)$place['place_id'],
                ':geo_location_id'     => $place['geo_location_id'] ?? null,
                ':geo_location_name'   => $place['geo_location_name'] ?? null,
                ':geo_city_id'         => $place['geo_city_id'] ?? null,
                ':point_for_sales_name'=> $place['point_for_sales_name'] ?? null,
                ':town_city_id'        => $place['town_city_id'] ?? null,
                ':point_for_sales_id'  => $place['point_for_sales_id'] ?? null,
                ':place_name'          => $place['place_name'] ?? null,
                ':type_code'           => $place['type_code'] ?? null,
                ':closed'              => (int)($place['closed'] ?? 0),
            ])->execute();
            $count++;
        }
        return $count;
    }

    /**
     * Upsert new_storage_item
     * @param array[] $items
     */
    private function upsertStorageItems(array $items): int
    {
        if (empty($items)) return 0;

        $count = 0;
        foreach ($items as $item) {
            Yii::$app->db->createCommand('
                INSERT INTO {{%new_storage_item}}
                    (item_id, item_title, price, soon, netto_weight_item, gross_weight_item, npresence_comment)
                VALUES
                    (:item_id, :item_title, :price, :soon, :netto, :gross, :comment)
                ON DUPLICATE KEY UPDATE
                    item_title          = VALUES(item_title),
                    price               = VALUES(price),
                    soon                = VALUES(soon),
                    netto_weight_item   = VALUES(netto_weight_item),
                    gross_weight_item   = VALUES(gross_weight_item),
                    npresence_comment   = VALUES(npresence_comment)
            ', [
                ':item_id'   => (int)$item['item_id'],
                ':item_title'=> $item['item_title'] ?? null,
                ':price'     => isset($item['price']) ? (int)$item['price'] : null,
                ':soon'      => $item['soon'] ?? null,
                ':netto'     => isset($item['netto_weight_item']) ? (float)$item['netto_weight_item'] : null,
                ':gross'     => isset($item['gross_weight_item']) ? (float)$item['gross_weight_item'] : null,
                ':comment'   => $item['npresence_comment'] ?? null,
            ])->execute();
            $count++;
        }
        return $count;
    }

    private function upsertAvailabilityFlags(array $flags): int
    {
        Yii::$app->db->createCommand()->update('{{%new_storage_item}}', [
            'discontinued' => null, 'is_preorder' => null, 'low_stock_as_available' => null,
        ])->execute();
        foreach ($flags as $flag) {
            Yii::$app->db->createCommand('INSERT INTO {{%new_storage_item}} (item_id, discontinued, is_preorder, low_stock_as_available)
                VALUES (:id,:discontinued,:preorder,:low)
                ON DUPLICATE KEY UPDATE discontinued=VALUES(discontinued), is_preorder=VALUES(is_preorder), low_stock_as_available=VALUES(low_stock_as_available)', [
                ':id' => (int)$flag['item_id'], ':discontinued' => (int)$flag['discontinued'],
                ':preorder' => (int)$flag['is_preorder'], ':low' => (int)$flag['low_stock_as_available'],
            ])->execute();
        }
        return count($flags);
    }

    private function updateStockedPublication(array $stockRows, array $flags): array
    {
        $stocked = [];
        foreach ($stockRows as $row) {
            if ((int)$row['quantity'] > 0) {
                $stocked[(int)$row['item_id']] = true;
            }
        }
        $publication = [];
        foreach ($flags as $flag) {
            $itemId = (int)$flag['item_id'];
            $value = $flag['published'] === null ? null : (int)$flag['published'];
            if (array_key_exists($itemId, $publication) && $publication[$itemId] !== $value) {
                $value = null;
            }
            $publication[$itemId] = $value;
        }

        $candidates = [];
        foreach (array_chunk(array_keys(array_intersect_key($stocked, $publication)), 500) as $itemIds) {
            $productIds = (new Query())->select('v.productId')->distinct()
                ->from(['v' => '{{%new_product_variant}}'])
                ->innerJoin(['g' => '{{%goods}}'], 'g.id = v.productId')
                ->where(['v.itemId' => $itemIds])->column();
            $candidates += array_fill_keys($productIds, true);
        }

        // Check all mapped variants of the selected products before changing publication.
        $products = [];
        foreach (array_chunk(array_keys($candidates), 500) as $productIds) {
            $variants = (new Query())->select(['productId', 'itemId'])->distinct()
                ->from('{{%new_product_variant}}')->where(['productId' => $productIds])->all();
            foreach ($variants as $variant) {
                $productId = (int)$variant['productId'];
                $itemId = (int)$variant['itemId'];
                if (!array_key_exists($itemId, $publication)) {
                    continue;
                }
                $value = $publication[$itemId];
                if (array_key_exists($productId, $products) && $products[$productId] !== $value) {
                    $value = null;
                }
                $products[$productId] = $value;
            }
        }

        $byStatus = [[], []];
        $conflicts = 0;
        foreach ($products as $productId => $value) {
            if ($value === null) {
                $conflicts++;
            } else {
                $byStatus[$value][] = $productId;
            }
        }
        $updated = 0;
        foreach ($byStatus as $value => $productIds) {
            foreach (array_chunk($productIds, 500) as $ids) {
                $updated += Yii::$app->db->createCommand()->update('{{%goods}}', ['published' => $value], [
                    'and', ['id' => $ids], ['or', ['published' => null], ['<>', 'published', $value]],
                ])->execute();
            }
        }
        return ['published_updated' => $updated, 'publication_conflicts' => $conflicts];
    }

    /**
     * Upsert new_storage_place_product
     * @param array[] $products
     */
    private function upsertStoragePlaceProducts(array $products): int
    {
        if (empty($products)) return 0;

        $count = 0;
        foreach ($products as $product) {
            Yii::$app->db->createCommand('
                INSERT INTO {{%new_storage_place_product}}
                    (place_id, item_id, quantity, _point_for_sales_id, _place_type_id, created)
                VALUES
                    (:place_id, :item_id, :quantity, 0, 0, NOW())
                ON DUPLICATE KEY UPDATE
                    quantity = VALUES(quantity),
                    created  = NOW()
            ', [
                ':place_id' => (int)$product['place_id'],
                ':item_id'  => (int)$product['item_id'],
                ':quantity' => (int)$product['quantity'],
            ])->execute();
            $count++;
        }
        return $count;
    }

    /**
     * Загружает список ВСЕХ городов с главного сайта и сохраняет их в new_storage_city.
     * Используется для инициализации системы на новом проекте.
     *
     * @return array{success: bool, message: string, count: int}
     */
    public function seedCities(): array
    {
        $path     = self::ENDPOINT_PATH;
        $endpoint = $this->apiHost . '/' . $path . '?geoCityId=0'; // 0 = все города

        try {
            $signedUrl = $this->signedRequest($endpoint, $path);
            $response = $this->httpClient->createRequest()
                ->setMethod('GET')
                ->setUrl($signedUrl)
                ->send();

            if (!$response->isOk) {
                return ['success' => false, 'message' => "HTTP {$response->statusCode}", 'count' => 0];
            }

            $data = json_decode($response->content, true);
            $cities = $data['storage_city'] ?? [];

            if (empty($cities)) {
                return ['success' => false, 'message' => 'Список городов пуст', 'count' => 0];
            }

            $count = 0;
            $transaction = Yii::$app->db->beginTransaction();
            try {
                foreach ($cities as $city) {
                    $this->upsertStorageCity($city);
                    $count++;
                }
                $transaction->commit();
            } catch (\Exception $e) {
                $transaction->rollBack();
                throw $e;
            }

            return ['success' => true, 'message' => 'OK', 'count' => $count];
        } catch (\Exception $e) {
            Yii::error("AvailabilitySync seedCities error: " . $e->getMessage(), __CLASS__);
            return ['success' => false, 'message' => $e->getMessage(), 'count' => 0];
        }
    }

    /**
     * Upsert new_storage_city
     * @param array $city
     */
    private function upsertStorageCity(array $city): void
    {
        if (empty($city) || empty($city['geo_city_id'])) {
            return;
        }

        Yii::$app->db->createCommand('
            INSERT INTO {{%new_storage_city}}
                (geo_city_id, geo_location_id, geo_location_name, system_name)
            VALUES
                (:geo_city_id, :geo_location_id, :geo_location_name, :system_name)
            ON DUPLICATE KEY UPDATE
                geo_location_id   = VALUES(geo_location_id),
                geo_location_name = VALUES(geo_location_name),
                system_name       = VALUES(system_name)
        ', [
            ':geo_city_id'       => (int)$city['geo_city_id'],
            ':geo_location_id'   => $city['geo_location_id'] ?? null,
            ':geo_location_name' => $city['geo_location_name'] ?? null,
            ':system_name'       => $city['system_name'] ?? null,
        ])->execute();
        $schema = Yii::$app->db->getTableSchema('{{%new_storage_city}}');
        if (isset($schema->columns['loc_city_id'])) {
            Yii::$app->db->createCommand()->update('{{%new_storage_city}}', [
                'loc_city_id' => (int)($city['loc_city_id'] ?? 0) ?: (int)$city['geo_city_id'],
            ], ['geo_city_id' => (int)$city['geo_city_id']])->execute();
        }
    }
}

