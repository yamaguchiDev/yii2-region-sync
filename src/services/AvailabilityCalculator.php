<?php

namespace yamaguchi\regionsync\services;

use yamaguchi\regionsync\models\availability\AvailabilityResult;
use yamaguchi\regionsync\models\availability\StorageCity;
use yamaguchi\regionsync\models\availability\StoragePlace;
use yamaguchi\regionsync\models\availability\StoragePlaceProduct;
use Yii;

/**
 * Сервис расчёта наличия товара на региональном сайте.
 *
 * Логика портирована из StorageItemAvailability::calculateAvailability()
 * главного сайта (yamaguchi.ru), упрощена до расчёта по региону.
 *
 * Работает полностью автономно, опирается только на локальные таблицы:
 *   new_storage_place, new_storage_place_product, new_storage_item
 *
 * Использование:
 * ```php
 * $calculator = new AvailabilityCalculator();
 * $result = $calculator->calculate($itemId, $geoCityId);
 * echo $result->availability;  // 'main', 'check', 'no', 'preorder', 'discontinued'
 * ```
 */
class AvailabilityCalculator
{
    /** Regional policy: one item is in stock; exactly two require confirmation (unless excluded). */
    const QUANTITY_SHOW_MIN = 2;
    const QUANTITY_SHOW_MAX = 2;

    /** Длительность кэша, секунд */
    const CACHE_DURATION = 3600;

    /** @var bool Использовать кэш */
    public $useCache = true;

    /**
     * Подробная диагностика наличия товара для заданного региона.
     *
     * Метод не использует кэш и возвращает как итоговый статус,
     * так и промежуточные данные расчёта для отладки.
     *
     * @param int|int[] $itemId
     */
    public function inspect($itemId, int $geoCityId): array
    {
        $data = $this->calculateData($itemId, $geoCityId);
        $result = $data['result'];

        return [
            'itemId' => is_array($itemId) ? $itemId : (int)$itemId,
            'geoCityId' => $geoCityId,
            'isDiscontinued' => $data['isDiscontinued'],
            'isPreorder' => $data['isPreorder'],
            'sumInRegion' => $data['sumInRegion'],
            'sumOnShowroom' => $data['sumOnShowroom'],
            'availability' => $result->availability,
            'value' => $result->value,
            'hasTestDrive' => $result->hasTestDrive,
            'deliveryFrom' => $result->deliveryFrom,
            'title' => $result->getTitle(),
            'isAvailable' => $result->isAvailable(),
        ];
    }

    /**
     * Рассчитать наличие товара для заданного региона
     *
     * @param int|int[] $itemId  ID товара (или массив ID вариантов)
     * @param int       $geoCityId  geo_city_id региона из storage_city
     * @return AvailabilityResult
     */
    public function calculate($itemId, int $geoCityId, int $pointForSaleId = null): AvailabilityResult
    {
        $result = new AvailabilityResult();

        if (!$itemId) {
            return $result;
        }

        $cacheKey = $this->getCacheKey($itemId, $geoCityId, $pointForSaleId);

        if ($this->useCache) {
            $cached = $this->getFromCache($cacheKey);
            if ($cached !== null) {
                return $cached;
            }
        }

        $data = $this->calculateData($itemId, $geoCityId, $pointForSaleId);

        return $this->storeInCache($cacheKey, $data['result']);
    }

    /**
     * Собирает итоговый результат и промежуточные данные расчёта.
     *
     * @param int|int[] $itemId
     */
    private function calculateData($itemId, int $geoCityId, int $pointForSaleId = null): array
    {
        $result = new AvailabilityResult();

        $data = [
            'result' => $result,
            'isDiscontinued' => false,
            'isPreorder' => false,
            'sumInRegion' => 0,
            'sumOnShowroom' => 0,
        ];

        if (!$itemId) {
            return $data;
        }

        // 1. Prefer flags from the availability snapshot. Legacy receivers fall back to local goods.
        $flags = $this->getSourceFlags($itemId);
        $data['isDiscontinued'] = $flags !== null ? (bool)$flags['discontinued'] : $this->getIsDiscontinued($itemId);
        if ($data['isDiscontinued']) {
            $result->availability = AvailabilityResult::AVAILABILITY_DISCONTINUED;
            return $data;
        }

        $data['isPreorder'] = $flags !== null ? (bool)$flags['is_preorder'] : $this->getIsPreorder($itemId);
        if ($data['isPreorder']) {
            $result->availability = AvailabilityResult::AVAILABILITY_PREORDER;
            return $data;
        }

        // 2. Суммируем остатки по основным складам региона
        $sum = $this->getSumInRegion($itemId, $geoCityId, $pointForSaleId);
        $data['sumInRegion'] = $sum;
        $result->quantity = $sum;

        // 3. Суммируем остатки по шоу-рум складам региона
        $sumShowroom = $this->getSumOnShowroom($itemId, $geoCityId, $pointForSaleId);
        $data['sumOnShowroom'] = $sumShowroom;
        $result->showroomQuantity = $sumShowroom;

        // 4. Региональное правило: уточнение только при остатке ровно 2 шт.
        if ($sum >= self::QUANTITY_SHOW_MIN && $sum <= self::QUANTITY_SHOW_MAX) {
            $result->value = $sum;
        }

        // 5. Определяем статус наличия
        if ($sum > 0) {
            $result->availability = AvailabilityResult::AVAILABILITY_ON_MAIN;
        }

        // 6. Если мало товара — статус «уточняйте»
        if ($result->availability === AvailabilityResult::AVAILABILITY_ON_MAIN && $result->value !== null) {
            $result->availability = AvailabilityResult::AVAILABILITY_CHECK;
        }
        if ($sum > 0 && !is_array($itemId) && !empty($flags['low_stock_as_available'])) {
            $result->availability = AvailabilityResult::AVAILABILITY_ON_MAIN;
        }

        // 7. Есть ли шоу-рум / тест-драйв
        if ($sumShowroom > 0) {
            $result->hasTestDrive = true;
        }

        // 8. Проверяем откуда будет доставка (только для не-московских регионов)
        if ($geoCityId !== StorageCity::GEO_CITY_ID_MOSCOW) {
            $result->moscowQuantity = $this->getMoscowQuantity($itemId);
            $result->deliveryFrom = $result->moscowQuantity > 0 ? AvailabilityResult::DELIVERY_FROM_MOSCOW : null;
        }

        return $data;
    }

    private function getSourceFlags($itemId): ?array
    {
        $schema = Yii::$app->db->getTableSchema('{{%new_storage_item}}');
        if (!$schema || !isset($schema->columns['discontinued'], $schema->columns['is_preorder'], $schema->columns['low_stock_as_available'])) {
            return null;
        }
        $ids = array_values(array_unique(array_map('intval', (array)$itemId)));
        $rows = (new \yii\db\Query())->select(['discontinued', 'is_preorder', 'low_stock_as_available'])
            ->from('{{%new_storage_item}}')->where(['item_id' => $ids])->all();
        if (count($rows) !== count($ids)) {
            return null;
        }
        $flags = ['discontinued' => 0, 'is_preorder' => 0, 'low_stock_as_available' => 0];
        foreach ($rows as $row) {
            foreach ($flags as $key => $value) {
                if ($row[$key] === null) {
                    return null;
                }
                $flags[$key] = max($value, (int)$row[$key]);
            }
        }
        return $flags;
    }

    private function getStockCityId(int $geoCityId): int
    {
        $schema = Yii::$app->db->getTableSchema('{{%new_storage_city}}');
        if (!isset($schema->columns['loc_city_id'])) {
            return $geoCityId;
        }
        return (int)(new \yii\db\Query())->select('loc_city_id')->from('{{%new_storage_city}}')
            ->where(['geo_city_id' => $geoCityId])->scalar() ?: $geoCityId;
    }

    /**
     * Проверить что товар снят с производства
     * @param int|int[] $itemId
     */
    private function getIsDiscontinued($itemId): bool
    {
        $ids = array_values(array_filter(array_map('intval', (array)$itemId)));

        if (empty($ids)) {
            return false;
        }

        return (bool) (new \yii\db\Query())
            ->from(['g' => '{{%goods}}'])
            ->innerJoin(['npv' => '{{%new_product_variant}}'], 'npv.productId = g.id')
            ->where(['g.discontinued' => 1])
            ->andWhere(['npv.itemId' => $ids])
            ->exists();
    }

    /**
     * Проверить что товар доступен по предзаказу
     * @param int|int[] $itemId
     */
    private function getIsPreorder($itemId): bool
    {
        $ids = array_values(array_filter(array_map('intval', (array)$itemId)));

        if (empty($ids)) {
            return false;
        }

        return (bool) (new \yii\db\Query())
            ->from(['g' => '{{%goods}}'])
            ->innerJoin(['npv' => '{{%new_product_variant}}'], 'npv.productId = g.id')
            ->where(['g.isPreorder' => 1])
            ->andWhere(['npv.itemId' => $ids])
            ->exists();
    }

    /**
     * Суммирует остатки на основных складах города
     * Для Москвы — только московский главный склад (ID_MAIN = 5514)
     * Для регионов — sum quantity WHERE type_code = 'main' AND geo_city_id = $geoCityId
     *
     * @param int|int[] $itemId
     */
    private function getSumInRegion($itemId, int $geoCityId, int $pointForSaleId = null): int
    {
        $query = StoragePlaceProduct::find()
            ->alias('spp')
            ->select(new \yii\db\Expression('COALESCE(SUM(spp.quantity), 0) as total'))
            ->leftJoin(['sp' => 'new_storage_place'], 'sp.place_id = spp.place_id')
            ->where(['spp.item_id' => $itemId])
            ->andWhere(['sp.closed' => 0])
            ->andWhere(['>', 'spp.quantity', 0]);

        if ($geoCityId === StorageCity::GEO_CITY_ID_MOSCOW && $pointForSaleId === null) {
            // Московский регион: только по главному складу
            $query->andWhere(['sp.place_id' => StoragePlace::ID_MAIN]);
        } else {
            // Регион: основные склады этого города
            $query->andWhere([
                'sp.type_code'   => StoragePlace::TYPE_CODE_MAIN,
                'sp.geo_city_id' => $this->getStockCityId($geoCityId),
            ]);
        }

        if ($pointForSaleId !== null) {
            $query->andWhere(['sp.point_for_sales_id' => $pointForSaleId]);
        }

        $result = $query->asArray()->one();
        return (int)($result['total'] ?? 0);
    }

    /**
     * Суммирует остатки по шоу-рум складам города
     * @param int|int[] $itemId
     */
    private function getSumOnShowroom($itemId, int $geoCityId, int $pointForSaleId = null): int
    {
        $query = StoragePlaceProduct::find()
            ->alias('spp')
            ->select(new \yii\db\Expression('COALESCE(SUM(spp.quantity), 0) as total'))
            ->leftJoin(['sp' => 'new_storage_place'], 'sp.place_id = spp.place_id')
            ->where([
                'spp.item_id'    => $itemId,
                'sp.type_code'   => StoragePlace::TYPE_CODE_SHOWROOM,
                'sp.geo_city_id' => $this->getStockCityId($geoCityId),
                'sp.closed' => 0,
            ])
            ->andWhere(['>', 'spp.quantity', 0]);
        if ($pointForSaleId !== null) {
            $query->andWhere(['sp.point_for_sales_id' => $pointForSaleId]);
        }
        $result = $query->asArray()->one();

        return (int)($result['total'] ?? 0);
    }

    /**
     * Определяет, откуда будет доставка.
     * Если товар есть на московском главном складе — доставка из Москвы.
     * @param int|int[] $itemId
     */
    private function getMoscowQuantity($itemId): int
    {
        return (int)StoragePlaceProduct::find()
            ->alias('spp')
            ->innerJoin(['sp' => StoragePlace::tableName()], 'sp.place_id = spp.place_id')
            ->where([
                'spp.place_id' => StoragePlace::ID_MAIN,
                'spp.item_id'  => $itemId,
                'sp.closed' => 0,
            ])
            ->andWhere(['>', 'spp.quantity', 0])
            ->sum('spp.quantity');
    }

    // =========================================================================
    // Кэш-методы
    // =========================================================================

    private function getCacheKey($itemId, int $geoCityId, int $pointForSaleId = null): string
    {
        $ids = implode(',', (array)$itemId);
        return "availability:v4:{$ids}:{$geoCityId}:" . ($pointForSaleId === null ? 'city' : $pointForSaleId);
    }

    private function getFromCache(string $key): ?AvailabilityResult
    {
        $cache = Yii::$app->cache ?? null;
        if (!$cache) {
            return null;
        }
        $data = $cache->get($key);
        if (!$data || !is_array($data)) {
            return null;
        }

        $result = new AvailabilityResult();
        $result->availability  = $data['availability']  ?? AvailabilityResult::AVAILABILITY_NO;
        $result->value         = $data['value']         ?? null;
        $result->hasTestDrive  = $data['hasTestDrive']  ?? false;
        $result->deliveryFrom  = $data['deliveryFrom']  ?? null;
        $result->quantity = (int)($data['quantity'] ?? 0);
        $result->moscowQuantity = (int)($data['moscowQuantity'] ?? 0);
        $result->showroomQuantity = (int)($data['showroomQuantity'] ?? 0);
        return $result;
    }

    private function storeInCache(string $key, AvailabilityResult $result): AvailabilityResult
    {
        $cache = Yii::$app->cache ?? null;
        if ($cache && $this->useCache) {
            $cache->set($key, $result->toArray(), self::CACHE_DURATION);
        }
        return $result;
    }

    /**
     * Сбросить кэш наличия для конкретного товара
     * @param int|int[] $itemId
     */
    public function clearCache($itemId, int $geoCityId, int $pointForSaleId = null): void
    {
        $cache = Yii::$app->cache ?? null;
        if ($cache) {
            $cache->delete($this->getCacheKey($itemId, $geoCityId, $pointForSaleId));
        }
    }
}
