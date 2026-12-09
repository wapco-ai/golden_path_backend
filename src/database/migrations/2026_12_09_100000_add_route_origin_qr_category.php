<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        $parent = DB::table('categories')->where('code', 'qrcode')->where('level', 1)->first();
        if (!$parent) {
            throw new RuntimeException('The qrcode parent category is required.');
        }
        $id = DB::table('categories')->insertGetId([
            'parent_id' => $parent->id,
            'level' => 2,
            'code' => 'qr-route-origin',
            'label_key' => 'qr-route-origin',
            'property_target' => 'subGroup',
            'is_active' => true,
        ]);
        DB::table('i18n_texts')->insert([
            'entity_table' => 'categories', 'entity_id' => $id,
            'lang' => 'fa', 'field' => 'name', 'txt' => 'شروع مسیریابی از این محل',
        ]);
    }

    public function down(): void
    {
        $id = DB::table('categories')->where('code', 'qr-route-origin')->value('id');
        if ($id === null) return;
        if (DB::table('poi_points')->where('category_leaf_id', $id)
            ->orWhereRaw("attrs #>> '{grouping,sub_group_id}' = ?", [(string) $id])->exists()) {
            throw new RuntimeException('Reassign the entrance points before removing their category.');
        }
        DB::table('i18n_texts')->where('entity_table', 'categories')->where('entity_id', $id)->delete();
        DB::table('categories')->where('id', $id)->delete();
    }
};
