<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Rishadblack\SyllooPosCore\Models\AuditLog;
use Rishadblack\SyllooPosCore\Models\CashMovement;
use Rishadblack\SyllooPosCore\Models\Order;
use Rishadblack\SyllooPosCore\Models\PaymentMethod;
use Rishadblack\SyllooPosCore\Models\Shift;
use Rishadblack\SyllooPosCore\Models\Transaction;
use Rishadblack\SyllooPosCore\Models\User;
use Rishadblack\SyllooPosCore\Services\DueCollections;
use Rishadblack\SyllooPosCore\Services\SaleReturns;
use Rishadblack\SyllooPosCore\Services\ShiftRegister;

/*
 * The X/Z figures of a shift (ShiftRegister::summary()): the same money as before they were read in fewer queries.
 */

beforeEach(function () {
    Queue::fake();
    $this->cashier = User::factory()->create();
    $this->shift = app(ShiftRegister::class)->open($this->cashier, 500);
    $this->cash = tillCash();
    $this->card = tillCard();
    // Two methods of one name are one line; a method the office removed keeps its name.
    $this->secondCard = PaymentMethod::query()->create(['name' => 'Card', 'is_cash' => false, 'serial' => 3, 'status' => 1]);
    $this->removed = PaymentMethod::query()->create(['name' => 'Old wallet', 'is_cash' => false, 'serial' => 4, 'status' => 1]);
    $this->removed->delete();
});

/**
 * An order of the shift with its payments: `[method, amount, store credit]`.
 *
 * @param  array<string, mixed>  $attributes
 * @param  list<array{0: ?PaymentMethod, 1: float, 2?: bool}>  $payments
 */
function shiftOrder(int $type, float $net, array $payments, array $attributes = []): Order
{
    $order = Order::query()->create([
        'contact_id' => (string) Str::ulid(), 'desktop_pos_id' => (string) Str::ulid(), 'type' => $type, 'status' => 1,
        'code' => 'POS'.Str::random(8), 'net_amount' => $net, 'shift_id' => test()->shift->id,
        'paid_amount' => array_sum(array_column($payments, 1)), ...$attributes,
    ]);

    foreach ($payments as $payment) {
        Transaction::query()->create([
            'order_id' => $order->id, 'desktop_pos_id' => $order->desktop_pos_id, 'payment_method_id' => $payment[0]?->id,
            'flow' => $type === SaleReturns::TYPE ? 2 : 1, 'amount' => $payment[1], 'net_amount' => $payment[1], 'store_credit' => $payment[2] ?? false,
        ]);
    }

    return $order;
}

/**
 * The money figures worked out the long way, one order type after the other, as they were before.
 *
 * @return array<string, mixed>
 */
function summaryTheLongWay(Shift $shift): array
{
    $ofType = fn (int $type) => Order::query()->where('shift_id', $shift->id)->where('type', $type)->notDraft()->get();
    $byMethod = function (array $orderIds, ?bool $storeCredit = null): array {
        $methods = PaymentMethod::withTrashed()->get()->keyBy('id');

        return Transaction::query()->whereIn('order_id', $orderIds)
            ->when($storeCredit !== null, fn ($query) => $query->where('store_credit', $storeCredit))
            ->selectRaw('payment_method_id, store_credit, SUM(amount) as total')
            ->groupBy('payment_method_id', 'store_credit')->get()
            ->map(function ($row) use ($methods) {
                if ($row->store_credit) {
                    return ['method' => 'Store credit', 'cash' => false, 'amount' => round((float) $row->total, 2)];
                }

                $method = $methods->get($row->payment_method_id);

                return ['method' => (string) ($method?->name ?? 'Other'), 'cash' => (bool) $method?->isCash(), 'amount' => round((float) $row->total, 2)];
            })
            ->groupBy(fn (array $row) => $row['method'].'|'.(int) $row['cash'])
            ->map(fn ($rows) => [...$rows->first(), 'amount' => round((float) $rows->sum('amount'), 2)])
            ->values()->sortByDesc('amount')->values()->all();
    };
    $cashOf = fn (array $lines) => round(collect($lines)->where('cash', true)->sum('amount'), 2);

    [$sales, $returns, $collections] = [$ofType(1), $ofType(SaleReturns::TYPE), $ofType(DueCollections::TYPE)];
    $payments = $byMethod($sales->pluck('id')->all());
    $refunds = $byMethod($returns->pluck('id')->all(), false);
    $collected = $byMethod($collections->pluck('id')->all());
    $movements = $shift->cashMovements()->get();
    $change = round((float) $sales->sum('pay_change_amount'), 2);
    $in = round((float) $movements->where('type', CashMovement::IN)->sum('amount'), 2);
    $out = round((float) $movements->where('type', CashMovement::OUT)->sum('amount'), 2);
    $waiting = Order::query()->where('shift_id', $shift->id)->whereIn('type', [1, DueCollections::TYPE])->notDraft()->where('sync_status', Order::SYNC_STATUS_WITH_ISSUES)->get();

    return [
        'sales_count' => $sales->count(),
        'sales_total' => round((float) $sales->sum('net_amount'), 2),
        'discounts' => round((float) $sales->sum('discount_amount'), 2),
        'vat' => round((float) $sales->sum('vat_amount'), 2),
        'due' => round((float) $sales->sum('due_amount'), 2),
        'payments' => $payments,
        'refunds_count' => $returns->count(),
        'refunds_total' => round((float) $returns->sum('net_amount'), 2),
        'refunds' => $refunds,
        'cash_refunded' => $cashOf($refunds),
        'store_credit' => round((float) Transaction::query()->whereIn('order_id', $returns->pluck('id'))->where('store_credit', true)->sum('amount'), 2),
        'cash_received' => $cashOf($payments),
        'change_given' => $change,
        'cash_in' => $in,
        'cash_out' => $out,
        'opening_float' => round((float) $shift->opening_float, 2),
        'due_collections_count' => $collections->count(),
        'due_collected' => round((float) $collections->sum('net_amount'), 2),
        'collections' => $collected,
        'cash_collected' => $cashOf($collected),
        'expected_cash' => round((float) $shift->opening_float + $cashOf($payments) - $change - $cashOf($refunds) + $cashOf($collected) + $in - $out, 2),
        'waiting_count' => $waiting->count(),
        'waiting_amount' => round((float) $waiting->sum('paid_amount'), 2),
    ];
}

it('counts sales, change, refunds, an exchange, store credit, rounding and old dues', function () {
    shiftOrder(1, 95.50, [[$this->cash, 100]], ['pay_change_amount' => 4.5, 'discount_amount' => 5, 'vat_amount' => 12.46]);
    // Cash rounded: 100.03 to pay, 100 taken.
    shiftOrder(1, 100, [[$this->cash, 100]], ['rounding_amount' => -0.03]);
    shiftOrder(1, 300, [[$this->card, 150.25], [$this->secondCard, 49.75], [$this->cash, 60]], ['due_amount' => 40, 'sync_status' => Order::SYNC_STATUS_WITH_ISSUES]);
    // An exchange: what came back pays part of the new sale as store credit.
    $return = shiftOrder(SaleReturns::TYPE, 80, [[$this->cash, 30], [null, 50, true]]);
    shiftOrder(1, 70, [[null, 50, true], [$this->cash, 20]], ['exchange_return_id' => $return->id]);
    shiftOrder(DueCollections::TYPE, 25, [[$this->cash, 15], [$this->removed, 10]]);
    // Not in the figures: a held order, a deleted sale, another shift's sale.
    shiftOrder(1, 999, [[$this->cash, 999]], ['status' => Order::STATUS_DRAFT]);
    shiftOrder(1, 888, [[$this->cash, 888]])->delete();
    shiftOrder(1, 777, [[$this->cash, 777]], ['shift_id' => (string) Str::ulid()]);
    $this->shift->cashMovements()->create(['type' => CashMovement::IN, 'amount' => 10]);
    $this->shift->cashMovements()->create(['type' => CashMovement::OUT, 'amount' => 35.5]);

    $summary = app(ShiftRegister::class)->summary($this->shift);

    expect($summary)->toMatchArray([
        'sales_count' => 4,
        'sales_total' => 565.5,
        'payments' => [
            ['method' => 'Cash', 'cash' => true, 'amount' => 280.0],
            ['method' => 'Card', 'cash' => false, 'amount' => 200.0],
            ['method' => 'Store credit', 'cash' => false, 'amount' => 50.0],
        ],
        'refunds' => [['method' => 'Cash', 'cash' => true, 'amount' => 30.0]],
        'refunds_total' => 80.0,
        'store_credit' => 50.0,
        'collections' => [['method' => 'Cash', 'cash' => true, 'amount' => 15.0], ['method' => 'Old wallet', 'cash' => false, 'amount' => 10.0]],
        // 500 + 280 − 4.50 − 30 + 15 + 10 − 35.50
        'expected_cash' => 735.0,
        'waiting_count' => 1,
        'waiting_amount' => 260.0,
    ])->and(array_intersect_key($summary, $long = summaryTheLongWay($this->shift)))->toBe($long);
});

it('gives exactly the figures of the long way for any mix of sales', function (int $seed) {
    mt_srand($seed);
    $methods = [$this->cash, $this->card, $this->secondCard, $this->removed, null];

    foreach (range(1, 40) as $number) {
        $payments = [];

        foreach (range(1, mt_rand(1, 3)) as $payment) {
            $payments[] = mt_rand(1, 6) === 1 ? [null, mt_rand(1, 99999) / 100, true] : [$methods[mt_rand(0, 4)], mt_rand(1, 99999) / 100];
        }

        shiftOrder([1, 1, 1, SaleReturns::TYPE, DueCollections::TYPE][mt_rand(0, 4)], mt_rand(1, 999999) / 1000, $payments, [
            'status' => mt_rand(1, 10) === 1 ? Order::STATUS_DRAFT : 1,
            'pay_change_amount' => mt_rand(0, 500) / 100,
            'discount_amount' => mt_rand(0, 5000) / 1000,
            'vat_amount' => mt_rand(0, 5000) / 1000,
            'due_amount' => mt_rand(0, 500) / 100,
            'sync_status' => mt_rand(1, 4) === 1 ? Order::SYNC_STATUS_WITH_ISSUES : null,
        ]);
    }

    $summary = app(ShiftRegister::class)->summary($this->shift);

    expect(array_intersect_key($summary, $long = summaryTheLongWay($this->shift)))->toBe($long);
})->with([1, 2, 3, 4, 5]);

it('reads them in at most six queries', function () {
    shiftOrder(1, 100, [[$this->cash, 100]]);
    shiftOrder(SaleReturns::TYPE, 20, [[$this->cash, 20]]);
    shiftOrder(DueCollections::TYPE, 20, [[$this->card, 20]]);
    AuditLog::query()->create(['action' => 'drawer_open', 'user_id' => $this->cashier->id, 'occurred_at' => now()]);

    DB::enableQueryLog();
    $summary = app(ShiftRegister::class)->summary($this->shift);

    expect(DB::getQueryLog())->toHaveCount(6)
        ->and($summary['drawer_opens'])->toBe(1);
});
