<?php

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Rishadblack\SyllooPosCore\Desks\SaleDesk;
use Rishadblack\SyllooPosCore\Jobs\PushErpJob;
use Rishadblack\SyllooPosCore\Models\Contact;
use Rishadblack\SyllooPosCore\Models\ContactGroup;
use Rishadblack\SyllooPosCore\Models\Order;
use Rishadblack\SyllooPosCore\Models\User;
use Rishadblack\SyllooPosCore\Receipts\ReceiptOrderData;
use Rishadblack\SyllooPosCore\Services\CustomerCredit;
use Rishadblack\SyllooPosCore\Services\ReceiptDesign;
use Rishadblack\SyllooPosCore\Services\ReceiptPrintService;

/*
 * Previous due and total due on the sale receipt (owner 2026-12-10, erp: order-design.md "Previous due on prints"):
 * what a named customer owed just before the sale, kept on it when it is completed (the office's last balance plus
 * this till's sales since, offline too), and that plus what the sale leaves open. Never for the walk-in customer.
 */

beforeEach(function () {
    Queue::fake();
    readyTill();
    config(['erp.base_url' => 'https://erp.test']);
    Http::preventStrayRequests();
    $this->travelTo('2026-12-10 10:00');
    $this->cashier = User::factory()->create(['name' => 'Rahim']);
});

function dueCustomer(array $attributes = []): Contact
{
    return Contact::query()->create([
        'type' => 1, 'name' => 'Salma Begum', 'mobile' => '01711000987', 'status' => 1,
        'contact_group_id' => ContactGroup::query()->value('id'),
        'balance' => 2000, 'overdue' => 0, 'credit_limit' => 0, 'balance_at' => '2026-12-09 18:00:00', ...$attributes,
    ]);
}

function dueSale(?Contact $customer, float $price = 1000.0): SaleDesk
{
    $desk = $customer ? SaleDesk::forContact((string) $customer->id) : SaleDesk::forWalkIn();
    $desk->add(tillProduct('Rice', $price)->id);

    return $desk;
}

it('keeps what the customer owed before the sale and prints it with the total due after Due', function () {
    $order = dueSale(dueCustomer())->completeOnBaki(tillCash(), 300.0, '2026-12-20', (string) $this->cashier->id);

    expect((float) $order->previous_due)->toBe(2000.0)
        ->and(CustomerCredit::totalDueOf($order))->toBe(2700.0);

    $html = app(ReceiptPrintService::class)->render($order->fresh());

    expect($html)->toContain('Previous due')->toContain(numberFormat(2000))
        ->toContain('Total due')->toContain(numberFormat(2700))
        // After the sale's own Due.
        ->and(strpos($html, 'Previous due'))->toBeGreaterThan(strpos($html, numberFormat(700)));
});

it('counts this till\'s earlier sales the office has not had yet, offline', function () {
    $customer = dueCustomer();
    dueSale($customer)->completeOnBaki(tillCash(), 0.0, '2026-12-20', (string) $this->cashier->id);

    $second = dueSale($customer, 500.0)->complete(tillCash(), 500.0, (string) $this->cashier->id);

    expect((float) $second->previous_due)->toBe(3000.0)
        ->and(CustomerCredit::totalDueOf($second))->toBe(3000.0);
});

it('reprints the same figures after the office balance changed', function () {
    $customer = dueCustomer();
    $order = dueSale($customer)->completeOnBaki(tillCash(), 0.0, '2026-12-20', (string) $this->cashier->id);

    // The office has the sale now and sends the new balance.
    $order->forceFill(['last_sync_at' => now()])->save();
    $customer->forceFill(['balance' => 3000, 'balance_at' => now()->addMinute()])->save();

    $data = ReceiptOrderData::make($order->fresh())->resolve();

    expect($data['previous_due_value'])->toBe(2000.0)
        ->and($data['total_due_value'])->toBe(3000.0);
});

it('prints no previous due for the walk-in customer', function () {
    $order = dueSale(null)->complete(tillCash(), 1000.0, (string) $this->cashier->id);

    expect($order->previous_due)->toBeNull()
        ->and(app(ReceiptPrintService::class)->render($order))->not->toContain('Previous due')->not->toContain('Total due');
});

it('follows the ERP option and wording: show, only when not 0, hide', function (string $choice, float $balance, bool $printed) {
    tillProfile(['receipt' => ['version' => 'v1', 'options' => [
        'show_previous_due' => $choice, 'label_previous_due' => 'Old dues', 'label_total_balance' => 'Grand due',
    ]]]);

    $order = dueSale(dueCustomer(['balance' => $balance]))->complete(tillCash(), 1000.0, (string) $this->cashier->id);
    $html = app(ReceiptPrintService::class)->render($order);

    expect(str_contains($html, 'Old dues'))->toBe($printed)
        ->and(str_contains($html, 'Grand due'))->toBe($printed);
})->with([
    'show, owing' => ['show', 2000, true],
    'show, nothing owed' => ['show', 0, true],
    'not_zero, owing' => ['not_zero', 2000, true],
    'not_zero, nothing owed' => ['not_zero', 0, false],
    'not_zero, an advance' => ['not_zero', -500, true],
    'hide' => ['hide', 2000, false],
]);

it('reads the option as the ERP sends it; anything else is the default', function () {
    expect(ReceiptDesign::fromOptions(['show_previous_due' => 'not_zero'])['show_previous_due'])->toBe('not_zero')
        ->and(ReceiptDesign::fromOptions(['show_previous_due' => 'hide'])['show_previous_due'])->toBe('hide')
        ->and(ReceiptDesign::fromOptions(['show_previous_due' => 'sometimes'])['show_previous_due'])->toBe('show')
        ->and(ReceiptDesign::fromOptions([])['show_previous_due'])->toBe('show')
        ->and(ReceiptDesign::fromOptions([])['label_total_balance'])->toBe('Total due');
});

it('takes a sale paid from the advance as the office does: the advance was in the previous due', function () {
    Http::fake(['*/v1/customer-credit' => Http::response(['data' => ['available' => 400, 'balance' => -400, 'overdue' => 0, 'credit_limit' => 0, 'balance_at' => '2026-12-10 09:59:00']])]);
    $customer = dueCustomer(['balance' => -400]);
    $desk = dueSale($customer);
    $payments = $desk->useStoreCredit([]);

    $order = $desk->complete(tillCash(), 600.0, (string) $this->cashier->id, payments: $payments);

    expect((float) $order->previous_due)->toBe(-400.0)
        // 1000 bought, 600 paid in cash, 400 from the advance: nothing owed and no advance left.
        ->and(CustomerCredit::totalDueOf($order))->toBe(0.0)
        ->and(app(CustomerCredit::class)->owed($customer->fresh()))->toBe(0.0);
});

it('keeps it when a held order becomes a sale, and never changes it after', function () {
    $customer = dueCustomer();
    $order = Order::query()->forceCreate([
        'type' => 1, 'status' => Order::STATUS_DRAFT, 'contact_id' => $customer->id, 'code' => 'H-1', 'desktop_pos_id' => '42',
        'net_amount' => 100, 'due_amount' => 100, 'order_date' => now(),
    ]);

    expect($order->previous_due)->toBeNull();

    $order->forceFill(['status' => 2])->save();
    expect((float) $order->previous_due)->toBe(2000.0);

    $customer->forceFill(['balance' => 9000])->save();
    $order->forceFill(['last_sync_at' => now()])->save();
    expect((float) $order->fresh()->previous_due)->toBe(2000.0);
});

it('keeps it on this till only: it never goes up with the sale', function () {
    $order = dueSale(dueCustomer())->complete(tillCash(), 1000.0, (string) $this->cashier->id);

    expect(PushErpJob::paymentWithoutChange($order->fresh())['Order'])->not->toHaveKey('previous_due');
});
