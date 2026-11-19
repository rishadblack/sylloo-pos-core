<?php

use Illuminate\Support\Facades\Queue;
use Rishadblack\SyllooPosCore\Desks\SaleDesk;
use Rishadblack\SyllooPosCore\Desks\SaleRefused;
use Rishadblack\SyllooPosCore\Desks\SplitBillDesk;
use Rishadblack\SyllooPosCore\Desks\TablesDesk;
use Rishadblack\SyllooPosCore\Models\AuditLog;
use Rishadblack\SyllooPosCore\Models\Order;

/*
 * The Split bill desk (T5.1, the PC's WithTerminalSplit): split a table's bill by items, each share paid as its own
 * sale that leaves the bill in the same transaction, the money of the bill shared by value, and "split evenly".
 */

beforeEach(function () {
    Queue::fake();
    readyTill();
    restaurantOn();
    $this->desk = app(SplitBillDesk::class);
    $this->rice = tillProduct('Fried rice', 200.0);
    $this->tea = tillProduct('Tea', 50.0);
    $this->table = diningTable('T1');

    $sale = SaleDesk::forWalkIn();
    $sale->add((string) $this->rice->id);
    $sale->setQuantity($sale->lines()[0]['row_id'], 2);
    $sale->add((string) $this->tea->id);
    $cart = app(TablesDesk::class)->open((string) $this->table->id, ['lines' => $sale->lines()], null);

    // 50 off (a manager approved it) and a charge of 30 on the bill (450 of items).
    $sale = SaleDesk::forWalkIn($cart['lines'])->withOrder(['discount' => '50', 'discount_approved_for' => '50', 'discount_approved_by' => 'mgr-1', 'discount_approved_percent' => 12.0]);
    $sale->setCharge('30', 'Music');
    app(TablesDesk::class)->save($sale, $cart['table']);
    $this->bill = app(TablesDesk::class)->resume($cart['table']['bill_id']);
    $this->billId = $this->bill['table']['bill_id'];
});

it('splits only a table bill with more than one item and no payment taken', function () {
    expect($this->desk->problem(null, $this->bill['lines'], []))->toBe(__('till.split_needs_table'))
        ->and($this->desk->problem($this->bill['table'], $this->bill['lines'], [['amount' => 10]]))->toBe(__('till.split_has_payment'))
        ->and($this->desk->problem($this->bill['table'], [['quantity' => 1]], []))->toBe(__('till.split_nothing'))
        ->and($this->desk->problem($this->bill['table'], $this->bill['lines'], []))->toBeNull();
});

it('makes a share of the items picked, with its part of the discount and the charge', function () {
    $rice = collect($this->desk->lines($this->billId))->firstWhere('name', 'Fried rice');

    $share = $this->desk->share($this->billId, [$rice['id'] => 1]);

    // One rice is 200 of 450.
    expect($share['lines'])->toHaveCount(1)
        ->and($share['lines'][0])->toMatchArray(['name' => 'Fried rice', 'quantity' => 1.0])
        ->and($share['order']['discount'])->toBe('22.22')
        ->and($share['order']['additional_charge'])->toBe(13.33)
        ->and($share['share'])->toMatchArray(['source_id' => $this->billId, 'bill_discount' => '27.78', 'bill_charge' => 16.67, 'table_name' => 'T1'])
        ->and($share['sale_mode'])->toBe('dine-in');
});

it('refuses a share of nothing, and a share of the whole bill', function () {
    $lines = collect($this->desk->lines($this->billId))->pluck('quantity', 'id')->all();

    expect(fn () => $this->desk->share($this->billId, []))->toThrow(SaleRefused::class, __('till.split_choose'))
        ->and(fn () => $this->desk->share($this->billId, $lines))->toThrow(SaleRefused::class, __('till.split_whole_bill'));
});

it('pays a share as its own sale that leaves the bill in the same transaction; the rest stays open', function () {
    $tea = collect($this->desk->lines($this->billId))->firstWhere('name', 'Tea');
    $share = $this->desk->share($this->billId, [$tea['id'] => 1]);

    $sale = SaleDesk::forContact($share['customer_id'], $share['lines'])->withOrder($share['order'])->withRestaurant('dine-in', null, $share['share']);
    $paid = $sale->complete(tillCash(), 500.0);

    expect((string) $paid->id)->not->toBe($this->billId)
        ->and($paid->table_name)->toBe('T1')
        ->and($paid->bill_group_id)->toBe($share['share']['group_id'])
        ->and($paid->sale_mode)->toBe('dine-in')
        ->and(AuditLog::query()->where('action', 'bill_split')->exists())->toBeTrue();

    $bill = $this->desk->afterShare($this->billId, null);
    $kept = Order::query()->find($this->billId);

    expect(collect($bill['lines'])->pluck('name')->all())->toBe(['Fried rice'])
        ->and($kept->bill_group_id)->toBe($share['share']['group_id'])
        ->and($kept->discount)->toBe($share['share']['bill_discount']);
});

it('says what each pays when split evenly, rounded up to the cent', function () {
    expect(SplitBillDesk::eachPays(100.0, 3))->toBe(33.34)
        ->and(SplitBillDesk::eachPays(100.0, '২'))->toBe(50.0)
        ->and(SplitBillDesk::eachPays(100.0, 1))->toBeNull();
});
