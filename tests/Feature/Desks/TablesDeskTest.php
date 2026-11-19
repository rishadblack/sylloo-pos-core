<?php

use Illuminate\Support\Facades\Queue;
use Rishadblack\SyllooPosCore\Desks\ApprovalDesk;
use Rishadblack\SyllooPosCore\Desks\HeldOrdersDesk;
use Rishadblack\SyllooPosCore\Desks\SaleDesk;
use Rishadblack\SyllooPosCore\Desks\SaleRefused;
use Rishadblack\SyllooPosCore\Desks\TablesDesk;
use Rishadblack\SyllooPosCore\Jobs\PushErpJob;
use Rishadblack\SyllooPosCore\Models\AuditLog;
use Rishadblack\SyllooPosCore\Models\Order;
use Rishadblack\SyllooPosCore\Models\Setting;
use Rishadblack\SyllooPosCore\Models\User;
use Rishadblack\SyllooPosCore\Services\TerminalProfile;

/*
 * The Tables desk (T5.1, the PC's WithTerminalRestaurant and WithTerminalTables): table tiles by area, a table's bill
 * kept as a draft with its table, opening and leaving a table, the service charge, move and join with the
 * `table_transfer` right, paying the bill as the sale itself, and the kept cart of a table.
 */

beforeEach(function () {
    Queue::fake();
    readyTill();
    restaurantOn();
    $this->desk = app(TablesDesk::class);
    $this->cashier = User::factory()->create();
    $this->rice = tillProduct('Fried rice', 200.0);
    $this->tea = tillProduct('Tea', 50.0);
    $this->t1 = diningTable('T1', 'Hall', 1);
    $this->t2 = diningTable('T2', 'Hall', 2);
    $this->roof = diningTable('R1', 'Roof', 3);
});

/**
 * Opens a table with the given products on its bill (one each).
 *
 * @return array<string, mixed>
 */
function tableWith(object $table, array $products, ?string $cashierId): array
{
    $sale = SaleDesk::forWalkIn();

    foreach ($products as $product) {
        $sale->add((string) $product->id);
    }

    return app(TablesDesk::class)->open((string) $table->id, ['lines' => $sale->lines()], $cashierId);
}

it('opens a free table with the cart as a draft bill on this till, dine-in, never uploaded', function () {
    $cart = tableWith($this->t1, [$this->rice, $this->tea], (string) $this->cashier->id);
    $bill = Order::query()->tableBill()->first();

    expect($cart['table'])->toMatchArray(['bill_id' => (string) $bill->id, 'table_id' => (string) $this->t1->id, 'name' => 'T1', 'opened_by' => (string) $this->cashier->id])
        ->and($cart['sale_mode'])->toBe('dine-in')
        ->and($cart['lines'])->toHaveCount(2)
        ->and($bill->isDraft())->toBeTrue()
        ->and($bill->sale_mode)->toBe('dine-in')
        ->and((float) $bill->net_amount)->toBe(250.0)
        ->and(app(HeldOrdersDesk::class)->count())->toBe(0);

    Queue::assertNotPushed(PushErpJob::class);
});

it('shows the tiles by area: free, or busy with the bill total; with the switch off only busy tables', function () {
    tableWith($this->t1, [$this->rice], (string) $this->cashier->id);

    $areas = collect($this->desk->areas())->keyBy('area');

    expect($areas->keys()->all())->toBe(['Hall', 'Roof'])
        ->and($areas['Hall']['tiles'][0])->toMatchArray(['name' => 'T1', 'busy' => true, 'total' => 200.0, 'items' => 1])
        ->and($areas['Hall']['tiles'][1])->toMatchArray(['name' => 'T2', 'busy' => false, 'bill_id' => null])
        ->and($this->desk->totals())->toBe(['count' => 1, 'amount' => 200.0]);

    Setting::put(TerminalProfile::SETTING, json_encode(['features' => ['restaurant' => false]]));

    expect($this->desk->visible())->toBeTrue()
        ->and(collect($this->desk->areas())->flatMap(fn ($area) => $area['tiles'])->pluck('name')->all())->toBe(['T1']);
});

it('brings a busy table back, but never puts another customer order into its bill', function () {
    tableWith($this->t1, [$this->rice], (string) $this->cashier->id);
    $counter = SaleDesk::forWalkIn();
    $counter->add((string) $this->tea->id);

    expect(fn () => $this->desk->open((string) $this->t1->id, ['lines' => $counter->lines()], null))->toThrow(SaleRefused::class, __('till.table_finish_cart_first'));

    $back = $this->desk->open((string) $this->t1->id, ['lines' => []], null);

    expect($back['lines'])->toHaveCount(1)->and($back['lines'][0]['name'])->toBe('Fried rice');
});

it('opens no table with the switch off', function () {
    Setting::put(TerminalProfile::SETTING, json_encode(['features' => ['restaurant' => false]]));

    expect(fn () => $this->desk->open((string) $this->t1->id, [], null))->toThrow(SaleRefused::class, __('till.table_cannot_open'));
});

it('adds the business service charge on a table, unless the cashier typed their own; never on a counter sale', function () {
    restaurantOn(10);
    $cart = tableWith($this->t1, [$this->rice, $this->tea], (string) $this->cashier->id);
    $bill = Order::query()->find($cart['table']['bill_id']);

    expect((float) $bill->additional_charge)->toBe(25.0)
        ->and($bill->additional_charge_details)->toBe('Service charge 10%')
        ->and((float) $bill->net_amount)->toBe(275.0);

    $sale = SaleDesk::forWalkIn($cart['lines'])->withOrder($cart['order']);
    $sale->setCharge('5', 'Music');
    $this->desk->save($sale, [...$cart['table'], 'service_charge_edited' => true]);

    expect((float) $bill->refresh()->additional_charge)->toBe(5.0)
        ->and($this->desk->resume((string) $bill->id)['table']['service_charge_edited'])->toBeTrue()
        ->and($this->desk->serviceCharge(SaleDesk::forWalkIn($cart['lines']), null)['additional_charge'])->toBeNull();
});

it('saves the bill when the table is left; an empty bill goes and frees its table', function () {
    $cart = tableWith($this->t1, [], null);
    expect(Order::query()->tableBill()->count())->toBe(1);

    $this->desk->leave(SaleDesk::forWalkIn(), $cart['table']);
    expect(Order::query()->tableBill()->count())->toBe(0);

    $cart = tableWith($this->t2, [], null);
    $sale = SaleDesk::forWalkIn();
    $sale->add((string) $this->tea->id);
    $this->desk->leave($sale, [...$cart['table'], 'guest_count' => 3]);

    $bill = Order::query()->tableBill()->first();
    expect($bill->orderItem)->toHaveCount(1)->and($bill->guest_count)->toBe(3);
});

it('moves a bill to a free table, with the right when someone else opened it', function () {
    $cart = tableWith($this->t1, [$this->rice], 'someone-else');

    expect($this->desk->moveRight($cart['table'], (string) $this->t2->id, (string) $this->cashier->id))->toBe(ApprovalDesk::TABLE_TRANSFER)
        ->and($this->desk->moveRight($cart['table'], (string) $this->t2->id, 'someone-else'))->toBeNull();

    // Without the right and without an approver the desk itself refuses, whatever the face does.
    expect(fn () => $this->desk->moveTo(SaleDesk::forWalkIn($cart['lines']), $cart['table'], [], (string) $this->t2->id, (string) $this->cashier->id))
        ->toThrow(SaleRefused::class, __('till.table_move_needs_approval'));

    $moved = $this->desk->moveTo(SaleDesk::forWalkIn($cart['lines']), $cart['table'], [], (string) $this->t2->id, (string) $this->cashier->id, 'mgr-1');

    expect($moved['table'])->toMatchArray(['table_id' => (string) $this->t2->id, 'name' => 'T2', 'bill_id' => $cart['table']['bill_id']])
        ->and(AuditLog::query()->where('action', 'table_moved')->first())->approved_by->toBe('mgr-1');
});

it('joins a bill into another table bill and prices it again; a bill with a discount is not joined', function () {
    $one = tableWith($this->t1, [$this->rice, $this->tea], null);
    $two = tableWith($this->t2, [$this->rice], null);

    $discounted = SaleDesk::forWalkIn($one['lines'])->withOrder(['discount' => '10']);
    expect(fn () => $this->desk->moveTo($discounted, $one['table'], [], (string) $this->t2->id, null))->toThrow(SaleRefused::class, __('till.table_merge_discount'));

    $joined = $this->desk->moveTo(SaleDesk::forWalkIn($one['lines']), $one['table'], [], (string) $this->t2->id, null);

    expect($joined['table']['bill_id'])->toBe($two['table']['bill_id'])
        ->and(collect($joined['lines'])->pluck('quantity', 'name')->all())->toBe(['Fried rice' => 2.0, 'Tea' => 1.0])
        ->and(Order::query()->tableBill()->count())->toBe(1)
        ->and((float) Order::query()->find($two['table']['bill_id'])->net_amount)->toBe(450.0)
        ->and(AuditLog::query()->where('action', 'tables_merged')->exists())->toBeTrue();
});

it('pays the bill as the sale itself: its number, dine-in and the table, and frees the table', function () {
    $cart = tableWith($this->t1, [$this->rice], (string) $this->cashier->id);
    $code = Order::query()->find($cart['table']['bill_id'])->code;

    $sale = SaleDesk::forWalkIn($cart['lines'])->withOrder($cart['order'])->withRestaurant('dine-in', $cart['table']);
    $order = $sale->complete(tillCash(), 200.0, (string) $this->cashier->id);

    expect((string) $order->id)->toBe($cart['table']['bill_id'])
        ->and($order->code)->toBe($code)
        ->and($order->isDraft())->toBeFalse()
        ->and($order->sale_mode)->toBe('dine-in')
        ->and($order->table_name)->toBe('T1')
        ->and((string) $order->dining_table_id)->toBe((string) $this->t1->id)
        ->and(Order::query()->tableBill()->count())->toBe(0);

    Queue::assertPushed(PushErpJob::class);
});

it('saves a counter sale as takeaway unless dine-in was tapped', function () {
    $sale = SaleDesk::forWalkIn();
    $sale->add((string) $this->tea->id);
    expect($sale->complete(tillCash(), 50.0)->sale_mode)->toBe('takeaway');

    $sale = SaleDesk::forWalkIn();
    $sale->add((string) $this->tea->id);
    expect($sale->withRestaurant('dine-in')->complete(tillCash(), 50.0)->sale_mode)->toBe('dine-in');
});

it('leaves the table a kept cart was on, and drops a kept cart whose bill went', function () {
    $held = app(HeldOrdersDesk::class);
    $cashier = (string) $this->cashier->id;
    $cart = tableWith($this->t1, [], $cashier);
    $sale = SaleDesk::forWalkIn();
    $sale->add((string) $this->tea->id);
    $held->keep($cashier, ['lines' => $sale->lines(), 'order' => [], 'payments' => [], 'table' => $cart['table'], 'sale_mode' => 'dine-in']);

    expect($this->desk->leaveKept($cashier))->toBeNull()
        ->and($held->kept($cashier))->toBeNull()
        ->and(Order::query()->find($cart['table']['bill_id'])->orderItem)->toHaveCount(1);

    $kept = ['lines' => [], 'table' => [...$cart['table'], 'bill_id' => 'gone'], 'kept_at' => now()->toDateTimeString()];
    expect($this->desk->keptIsStale($kept, $cashier))->toBeTrue()
        ->and($this->desk->keptIsStale(['lines' => [], 'share' => ['source_id' => 'x']], $cashier))->toBeTrue()
        ->and($this->desk->keptIsStale(['lines' => [], 'table' => null], $cashier))->toBeFalse();
});
