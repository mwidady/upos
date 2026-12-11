<?php

use yii\db\Migration;

class m261210_000001_add_item_image_column extends Migration
{
    public function safeUp()
    {
        $table = $this->db->schema->getTableSchema('{{%items}}', true);
        if ($table !== null && !isset($table->columns['image'])) {
            $this->addColumn('{{%items}}', 'image', $this->string()->null());
        }
    }

    public function safeDown()
    {
        echo "The items.image column is retained to avoid losing saved image references.\n";

        return false;
    }
}
