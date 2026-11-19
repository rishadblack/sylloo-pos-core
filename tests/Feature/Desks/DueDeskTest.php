<?php

use Illuminate\Support\Facades\Queue;
use Rishadblack\SyllooPosCore\Desks\DueDesk;
use Rishadblack\SyllooPosCore\Desks\DueRefused;
use Rishadblack\SyllooPosCore\Desks\PrintingDesk;
use Rishadblack\SyllooPosCore\Desks\SaleDesk;
use Rishadblack\SyllooPosCore\Desks\ShiftDesk;
use Rishadblack\SyllooPosCore\Jobs\PushErpJob;
use Rishadblack\SyllooPosCore\Models\AuditLog;
use Rishadblack\SyllooPosCore\Models\Contact;
use Rishadblack\SyllooPosCore\Models\ContactGroup;
use Rishadblack\SyllooPosCore\Models\Order;
use Rishadblack\SyllooPosCore\Models\User;
use Rishadblack\SyllooPosCore\Services\CashDrawer;
use Rishadblack\SyllooPosCore\Services\DueCollections;

/*
 * The Due desk (Take payment, every till): a customer's dues, the methods, and a payment of old dues the PC's way
 * (DueCollections) in the cashier's open shift, with the cashier named, not taken from a session.
 */

beforeEach(function () {
    Queue::fake();
    readyTill();
    $this->travelTo('2026-11-19 10:00');
    $this->cashier = User::factory()->create(['name' => 'Rahim']);
    $this->shift = app(ShiftDesk::class)->open((string) $this->cashier->id, '1000');
    $this->desk = app(DueDesk::class);
    $this->salma = Contact::query()->create([
        'type' => 1, 'name' => 'Salma Begum', 'mobile' => '01711000321', 'status' => 1,
        'contact_group_id' => ContactGroup::query()->value('id'),
        'balance' => 2000, 'overdue' => 800, 'credit_limit' => 5000, 'balance_at' => '2026-11-18 09:00:00',
    ]);
});

it('shows a customer\'s dues: owes, overdue, limit, what the amount starts at and the sales left owing', function () {
    $sale = SaleDesk::forContact((string) $this->salma->id);
    $sale->add((string) tillProduct('Rice', 700.0)->id);
    $sale->completeOnBaki(tillCash(), 200.0, '2026-11-25', (string) $this->cashier->id);

    $dues = $this->desk->dues((string) $this->salma->id);

    expect($dues)->toMatchArray(['name' => 'Salma Begum', 'owed' => 2500.0, 'overdue' => 800.0, 'limit' => 5000.0, 'suggested' => 2500.0])
        ->and($dues['open_sales'])->toHaveCount(1)
        ->and($dues['open_sales'][0])->toMatchArray(['total' => 700.0, 'due' => 500.0, 'due_date' => '25 Nov 2026', 'overdue' => false])
        ->and($this->desk->dues(null))->toBeNull()
        ->and($this->desk->dues((string) Contact::query()->where('is_walk_in', 1)->value('id')))->toBeNull();
});

it('lists the active methods with the till\'s cash first', function () {
    $card = tillCard();
    $card->forceFill(['is_default' => 1])->save();

    expect(collect($this->desk->methods())->pluck('name')->all())->toBe(['Cash', 'Card'])
        ->and($this->desk->methods()[0]['cash'])->toBeTrue()
        ->and($this->desk->defaultMethodId())->toBe((string) tillCash()->id);
});

it('takes a payment in the open shift, names the cashier and counts in the shift\'s cash', function () {
    $order = $this->desk->take((string) $this->cashier->id, (string) $this->salma->id, [
        ['payment_method_id' => (string) tillCash()->id, 'amount' => '৫০০'],
    ], ' Paid at the shop ');

    expect(DueCollections::is($order))->toBeTrue()
        ->and((float) $order->net_amount)->toBe(500.0)
        ->and((string) $order->shift_id)->toBe((string) $this->shift->id)
        ->and((string) $order->created_by)->toBe((string) $this->cashier->id)
        ->and($order->note)->toBe('Paid at the shop')
        ->and($this->desk->dues((string) $this->salma->id)['owed'])->toBe(1500.0)
        ->and(app(ShiftDesk::class)->summary($this->shift->refresh()))->toMatchArray(['due_collections_count' => 1, 'due_collected' => 500.0, 'expected_cash' => 1500.0])
        ->and(AuditLog::query()->where('action', 'due_collected')->value('user_id'))->toBe((string) $this->cashier->id)
        ->and($this->desk->summary($order))->toBe(__('till.due_paid_still_owes', ['name' => 'Salma Begum', 'amount' => numberFormat(500, true), 'owed' => numberFormat(1500, true)]));

    Queue::assertPushed(PushErpJob::class);
});

it('keeps what is paid over the dues as the customer\'s credit', function () {
    $order = $this->desk->take((string) $this->cashier->id, (string) $this->salma->id, [
        ['payment_method_id' => (string) tillCash()->id, 'amount' => '2500'],
    ]);

    expect($this->desk->summary($order))->toBe(__('till.due_paid_credit', ['name' => 'Salma Begum', 'amount' => numberFormat(2500, true), 'credit' => numberFormat(500, true)]));
});

it('refuses a payment the PC would refuse', function (array $payment, string $sentence) {
    $payment = [...['payment_method_id' => (string) tillCash()->id, 'amount' => '100'], ...$payment];

    expect(fn () => $this->desk->take((string) $this->cashier->id, (string) $this->salma->id, [$payment]))
        ->toThrow(DueRefused::class, __($sentence));
    expect(Order::query()->where('type', DueCollections::TYPE)->count())->toBe(0);
})->with([
    'no amount' => [['amount' => ''], 'till.due_enter_amount'],
    'zero' => [['amount' => '0'], 'till.due_more_than_zero'],
    'too large' => [['amount' => '99999999999'], 'till.due_too_large'],
    'no method' => [['payment_method_id' => ''], 'till.due_choose_method'],
    'unknown method' => [['payment_method_id' => 'nope'], 'till.due_choose_method'],
    'bad card digits' => [['card_last4' => '12a4'], 'till.due_card_last4'],
    'long reference' => [['ref' => str_repeat('x', 101)], 'till.due_ref_too_long'],
]);

it('needs a customer and the cashier\'s open shift', function () {
    $walkIn = (string) Contact::query()->where('is_walk_in', 1)->value('id');
    $payment = [['payment_method_id' => (string) tillCash()->id, 'amount' => '100']];

    expect($this->desk->problem((string) $this->cashier->id, $walkIn, $payment))->toBe(__('till.due_find_customer'))
        ->and($this->desk->problem((string) $this->cashier->id, null, $payment))->toBe(__('till.due_find_customer'))
        ->and($this->desk->problem(null, (string) $this->salma->id, $payment))->toBe(__('till.due_open_shift'))
        ->and($this->desk->problem((string) $this->cashier->id, (string) $this->salma->id, []))->toBe(__('till.due_enter_amount'));
});

it('prints the receipt and opens the drawer for cash, as the shop set its printer', function () {
    $printing = app(PrintingDesk::class);
    $cash = $this->desk->take((string) $this->cashier->id, (string) $this->salma->id, [['payment_method_id' => (string) tillCash()->id, 'amount' => '100']]);
    $card = $this->desk->take((string) $this->cashier->id, (string) $this->salma->id, [['payment_method_id' => (string) tillCard()->id, 'amount' => '100', 'card_last4' => '4242']]);

    expect($this->desk->afterTake($cash))->toBe(['print' => false, 'drawer' => false]);

    $printing->choosePrinter('bt:AA:BB:CC:DD:EE:FF');
    $printing->choose('drawer', 'every');

    expect($this->desk->afterTake($cash))->toBe(['print' => true, 'drawer' => true])
        ->and($this->desk->afterTake($card))->toBe(['print' => true, 'drawer' => false])
        ->and($card->transaction()->value('card_last4'))->toBe('4242')
        ->and(CashDrawer::mode())->toBe('every');

    $printing->choose('after_sale', 'never');

    expect($this->desk->afterTake($cash)['print'])->toBeFalse();
});
