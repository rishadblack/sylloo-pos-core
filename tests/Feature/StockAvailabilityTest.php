<?php

use Illuminate\Support\Str;
use Rishadblack\SyllooPosCore\Models\Order;
use Rishadblack\SyllooPosCore\Models\OrderItem;
use Rishadblack\SyllooPosCore\Models\Product;
use Rishadblack\SyllooPosCore\Models\StockLevel;
use Rishadblack\SyllooPosCore\Models\Unit;
use Rishadblack\SyllooPosCore\Services\StockAvailability;

/*
 * What is left of an item: the office's stock level less what this till sold that the office has not received.
 */

beforeEach(function () {
    $this->piece = Unit::query()->create(['name' => ['en' => 'Piece'], 'factor' => 1, 'status' => 1]);
    $this->box = Unit::query()->create(['name' => ['en' => 'Box'], 'base_unit_id' => $this->piece->id, 'factor' => 12, 'status' => 1]);
    $this->tea = Product::query()->create(['name' => ['en' => 'Tea'], 'code' => 'TEA', 'unit_id' => $this->piece->id, 'status' => 1]);
    StockLevel::query()->forceCreate(['id' => (string) Str::ulid(), 'product_id' => $this->tea->id, 'available' => 100]);
});

/**
 * @param  array<string, mixed>  $order
 * @param  array<string, mixed>  $line
 */
function waitingLine(Product $product, array $order, array $line): void
{
    $saved = Order::query()->create(['contact_id' => (string) Str::ulid(), 'desktop_pos_id' => (string) Str::ulid(), 'code' => Str::random(8), 'status' => 1, 'type' => 1, ...$order]);
    OrderItem::query()->create(['order_id' => $saved->id, 'contact_id' => $saved->contact_id, 'product_id' => $product->id, ...$line]);
}

it('takes off what waits for the office: sales in their unit, returns put back, table bills by what the kitchen has', function () {
    waitingLine($this->tea, [], ['unit_id' => $this->piece->id, 'quantity' => 2.5]);
    waitingLine($this->tea, [], ['unit_id' => null, 'quantity' => 1]);
    waitingLine($this->tea, ['type' => null], ['unit_id' => $this->box->id, 'quantity' => 2]);
    waitingLine($this->tea, ['type' => 3], ['unit_id' => $this->piece->id, 'quantity' => -4]);
    waitingLine($this->tea, ['status' => Order::STATUS_DRAFT, 'dining_table_id' => (string) Str::ulid()], ['unit_id' => $this->piece->id, 'quantity' => 9, 'kitchen_sent_quantity' => 3]);
    // None of these count: received by the office, held without a table, another kind of order
    waitingLine($this->tea, ['last_sync_at' => now()], ['unit_id' => $this->piece->id, 'quantity' => 50]);
    waitingLine($this->tea, ['status' => Order::STATUS_DRAFT], ['unit_id' => $this->piece->id, 'quantity' => 50]);
    waitingLine($this->tea, ['type' => 2], ['unit_id' => $this->piece->id, 'quantity' => 50]);

    // 100 - 2.5 - 1 - 24 + 4 - 3
    expect(app(StockAvailability::class)->forProduct($this->tea)['available'])->toBe(73.5);
});

it('reads one row per item and unit, however many sales wait', function () {
    foreach (range(1, 30) as $sale) {
        waitingLine($this->tea, [], ['unit_id' => $this->piece->id, 'quantity' => 1]);
    }

    $read = 0;
    OrderItem::retrieved(function () use (&$read) {
        $read++;
    });

    expect(app(StockAvailability::class)->forProduct($this->tea)['available'])->toBe(70.0)
        ->and($read)->toBe(1);
});
