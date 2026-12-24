<?php

namespace yamaguchi\regionsync\services;

use yii\db\Query;

/** Compares locally known SKU IDs with validated availability snapshots. */
final class AvailabilityItemAudit
{
    private $received = [
        'storage_place_product' => [],
        'storage_item' => [],
        'availability_flags' => [],
    ];

    public function addSnapshot(array $data): void
    {
        foreach (array_keys($this->received) as $section) {
            if ($section === 'availability_flags' && ($data['availabilitySchemaVersion'] ?? 1) < 2) {
                continue;
            }
            foreach ($data[$section] as $row) {
                $this->received[$section][(int)$row['item_id']] = true;
            }
        }
    }

    public function report(bool $publishedOnly = false): array
    {
        $catalog = [];
        $variants = (new Query())->select(['v.itemId', 'v.productId'])->distinct()
            ->from(['v' => '{{%new_product_variant}}'])->where(['>', 'v.itemId', 0]);
        if ($publishedOnly) {
            $variants->innerJoin(['g' => '{{%goods}}'], 'g.id = v.productId')->andWhere(['g.published' => 1]);
        }
        foreach ($variants->all() as $variant) {
            $catalog[(int)$variant['itemId']][] = (int)$variant['productId'];
        }
        $storage = (new Query())->select('item_id')->from('{{%new_storage_item}}')->where(['>', 'item_id', 0])
            ->union((new Query())->select('item_id')->from('{{%new_storage_place_product}}')->where(['>', 'item_id', 0]))
            ->column();
        $storage = array_fill_keys(array_map('intval', $storage), true);
        $local = $publishedOnly ? $catalog : $catalog + $storage;
        $missing = array_diff_key($local, $this->received['storage_place_product']);
        ksort($missing, SORT_NUMERIC);

        $items = [];
        $absent = 0;
        foreach (array_keys($missing) as $itemId) {
            $hasItem = isset($this->received['storage_item'][$itemId]);
            $hasFlags = isset($this->received['availability_flags'][$itemId]);
            $reason = $hasItem || $hasFlags ? 'no_stock_rows' : 'absent_from_snapshots';
            $absent += (int)($reason === 'absent_from_snapshots');
            $products = $catalog[$itemId] ?? [];
            sort($products, SORT_NUMERIC);
            $items[] = [
                'number' => count($items) + 1,
                'itemId' => $itemId,
                'reason' => $reason,
                'received_item' => $hasItem,
                'received_flags' => $hasFlags,
                'in_local_warehouse' => isset($storage[$itemId]),
                'product_ids' => $products,
            ];
        }

        return [
            'local_item_ids' => count($local),
            'with_stock_rows' => count($local) - count($missing),
            'without_stock_rows' => count($missing),
            'absent_from_snapshots' => $absent,
            'items' => $items,
        ];
    }
}
