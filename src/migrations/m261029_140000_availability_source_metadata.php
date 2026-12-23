<?php

use yii\db\Migration;

class m261029_140000_availability_source_metadata extends Migration
{
    public function safeUp()
    {
        $item = $this->db->getTableSchema('{{%new_storage_item}}', true);
        foreach (['discontinued', 'is_preorder', 'low_stock_as_available'] as $column) {
            if (!isset($item->columns[$column])) {
                $this->addColumn('{{%new_storage_item}}', $column, $this->smallInteger()->null()->defaultValue(null));
            }
        }
        $city = $this->db->getTableSchema('{{%new_storage_city}}', true);
        if (!isset($city->columns['loc_city_id'])) {
            $this->addColumn('{{%new_storage_city}}', 'loc_city_id', $this->integer()->null()->defaultValue(null));
        }
    }

    public function safeDown()
    {
        foreach (['discontinued', 'is_preorder', 'low_stock_as_available'] as $column) {
            $this->dropColumn('{{%new_storage_item}}', $column);
        }
        $this->dropColumn('{{%new_storage_city}}', 'loc_city_id');
    }
}
