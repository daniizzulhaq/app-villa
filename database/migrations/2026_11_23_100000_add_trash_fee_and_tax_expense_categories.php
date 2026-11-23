<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $sortOrder = (int) DB::table('expense_categories')->max('sort_order');

        foreach (['Trash Fee' => 'bi-trash', 'Tax' => 'bi-receipt'] as $name => $icon) {
            if (! DB::table('expense_categories')->where('name', $name)->exists()) {
                DB::table('expense_categories')->insert([
                    'name' => $name, 'icon' => $icon, 'is_default' => true,
                    'is_active' => true, 'sort_order' => ++$sortOrder,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        // Keep shared categories that may already be referenced by expense history.
    }
};
