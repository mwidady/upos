<?php

use yii\db\Migration;

class m261220_100000_add_item_barcode extends Migration
{
    public function safeUp()
    {
        $table = $this->db->schema->getTableSchema('{{%items}}', true);
        if (!isset($table->columns['barcode'])) {
            $this->addColumn('{{%items}}', 'barcode', $this->string(40)->null());
        }
        foreach ($this->db->schema->getTableIndexes('{{%items}}', true) as $index) {
            if ($index->name === 'ux-items-barcode') {
                return;
            }
        }
        $this->createIndex('ux-items-barcode', '{{%items}}', 'barcode', true);
    }

    public function safeDown()
    {
        echo "Barcode data is retained; remove the column manually if required.\n";
        return false;
    }
}
