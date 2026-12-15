<?php

use yii\db\Migration;
use yii\db\Query;

class m261215_120000_add_station_data_reset_permissions extends Migration
{
    public function safeUp()
    {
        $permissions = ['Reset Station Data', '/data-reset/*'];
        foreach ($permissions as $name) {
            if (!(new Query())->from('auth_item')->where(['name' => $name])->exists($this->db)) {
                $this->insert('auth_item', [
                    'name' => $name,
                    'type' => 2,
                    'description' => $name,
                    'created_at' => time(),
                    'updated_at' => time(),
                ]);
            }
            $roles = (new Query())->select('name')->from('auth_item')
                ->where(['type' => 1, 'name' => ['admin', 'super-admin', 'superadmin']])->column($this->db);
            foreach ($roles as $role) {
                if (!(new Query())->from('auth_item_child')
                    ->where(['parent' => $role, 'child' => $name])->exists($this->db)) {
                    $this->insert('auth_item_child', ['parent' => $role, 'child' => $name]);
                }
            }
        }
    }

    public function safeDown()
    {
        echo "Remove reset permissions manually if needed; existing assignments are preserved.\n";
        return false;
    }
}
