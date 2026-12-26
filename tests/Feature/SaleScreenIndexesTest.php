<?php

use Illuminate\Support\Facades\DB;

/*
 * The sale screen's queries use the indexes made for them (speed-security-updates-plan.md 2.6).
 */

it('finds the rows through an index', function (string $query, string $index) {
    $plan = collect(DB::select('explain query plan '.$query))->pluck('detail')->implode(' | ');

    expect($plan)->toContain($index);
})->with([
    'the tiles by code' => ['select * from products where status = 1 and parent_id is null and deleted_at is null order by code limit 21', 'products_tiles_index'],
    'the variants of a product' => ["select * from products where parent_id = 'x' and deleted_at is null", 'products_tiles_index'],
    'the products of a brand' => ["select * from products where brand_id = 'x' and deleted_at is null order by code limit 51", 'products_brand_index'],
    'the payments of an order' => ["select * from transactions where order_id = 'x'", 'transactions_order_id_index'],
    'what a cashier did in a shift' => ["select action, count(*) from audit_logs where user_id = 'x' and occurred_at >= '2026-12-25' group by action", 'audit_logs_user_id_occurred_at_index'],
]);

it('can run again and be undone', function () {
    $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_25_230000_add_sale_screen_indexes.php';
    $count = fn () => DB::table('sqlite_master')->where('type', 'index')->count();
    $before = $count();

    $migration->up();
    expect($count())->toBe($before);

    $migration->down();
    expect($count())->toBe($before - 4);

    $migration->up();
    expect($count())->toBe($before);
});
