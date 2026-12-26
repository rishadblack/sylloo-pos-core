<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for what the sale screen reads on every click (../sylloo-erp-docs/pos/speed-security-updates-plan.md 2.6),
 * measured with 10,000 products and 9,000 sales:
 *
 * - `products`: the tiles (no variants, on sale, by code; a category or the featured ones among them), a brand's
 *   products by code and how many each brand has;
 * - `transactions`: the payments of an order, also behind the shift's figures (ShiftRegister::summary());
 * - `audit_logs`: what a cashier did during the shift.
 */
return new class extends Migration
{
    /** @var array<string, array<string, list<string>>> */
    private const INDEXES = [
        'products' => [
            'products_tiles_index' => ['parent_id', 'status', 'code', 'is_featured'],
            'products_brand_index' => ['brand_id', 'deleted_at', 'code'],
        ],
        'transactions' => ['transactions_order_id_index' => ['order_id']],
        'audit_logs' => ['audit_logs_user_id_occurred_at_index' => ['user_id', 'occurred_at']],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            foreach ($indexes as $name => $columns) {
                if (! Schema::hasIndex($table, $name)) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns, $name));
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            foreach (array_keys($indexes) as $name) {
                if (Schema::hasIndex($table, $name)) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($name));
                }
            }
        }
    }
};
