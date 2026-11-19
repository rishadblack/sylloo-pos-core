<?php

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Rishadblack\SyllooPosCore\Desks\SaleDesk;
use Rishadblack\SyllooPosCore\Desks\SaleRefused;
use Rishadblack\SyllooPosCore\Models\AuditLog;
use Rishadblack\SyllooPosCore\Models\Contact;
use Rishadblack\SyllooPosCore\Models\ContactGroup;
use Rishadblack\SyllooPosCore\Models\PosStaff;
use Rishadblack\SyllooPosCore\Models\User;
use Rishadblack\SyllooPosCore\Services\SyncStatusService;

/*
 * Split and part payments on the sale desk (T4.4, WithTerminalPayment and WithCustomerCredit): more than one method
 * on one sale, only cash more than is due, the rest on Baki for a customer, store credit read from the office (no
 * cash rounding then), and a manager's approval over the customer's credit limit.
 */

beforeEach(function () {
    Queue::fake();
    readyTill();
    config(['erp.base_url' => 'https://erp.test']);
    Http::preventStrayRequests();
    $this->cashier = User::factory()->create();
    $this->card = tillCard();
});

function splitCustomer(array $attributes = []): Contact
{
    return Contact::query()->create([
        'type' => 1, 'name' => 'Salma Begum', 'mobile' => '01711000654', 'status' => 1,
        'contact_group_id' => ContactGroup::query()->value('id'), ...$attributes,
    ]);
}

function splitDesk(?Contact $customer = null, float $price = 1250.0): SaleDesk
{
    $desk = SaleDesk::forContact($customer?->id);
    $desk->add(tillProduct('Rice', $price)->id);

    return $desk;
}

function storeCreditAnswers(float $available): void
{
    Http::fake(['*/v1/customer-credit' => Http::response(['data' => ['available' => $available, 'balance' => 0, 'overdue' => 0, 'credit_limit' => 0]])]);
}

it('takes part in cash and the rest by card on one sale', function () {
    $desk = splitDesk();
    $payments = $desk->addPayment([], tillCash(), 300, cardLast4: '1234');

    expect($desk->totals($payments)['total_due'])->toBe(950.0)
        ->and(SaleDesk::paymentList($payments))->toBe([['name' => 'Cash', 'amount' => 300.0, 'store_credit' => false]]);

    $order = $desk->complete($this->card, 950, (string) $this->cashier->id, 'SLIP-9', '4321', $payments);

    expect((float) $order->paid_amount)->toBe(1250.0)
        ->and((float) $order->due_amount)->toBe(0.0)
        ->and($order->transaction()->orderBy('amount')->get()->map(fn ($row) => [(float) $row->amount, $row->card_last4])->all())->toBe([[300.0, null], [950.0, '4321']]);
});

it('takes a part payment only above zero, never more than is due by card, and not when nothing is due', function () {
    $desk = splitDesk();

    expect(fn () => $desk->addPayment([], tillCash(), 0))->toThrow(SaleRefused::class, __('till.amount_more_than_zero'))
        ->and(fn () => $desk->addPayment([], $this->card, 1300))->toThrow(SaleRefused::class, __('till.only_cash_more', ['method' => 'Card', 'amount' => numberFormat(1250, true)]));

    $paid = $desk->addPayment([], $this->card, 1250);

    expect(fn () => $desk->addPayment($paid, tillCash(), 10))->toThrow(SaleRefused::class, __('till.nothing_left_to_pay'));
});

it('hands back change only when cash was taken', function () {
    $desk = splitDesk();
    $payments = $desk->addPayment([], $this->card, 1000);

    $order = $desk->complete(tillCash(), 500, (string) $this->cashier->id, payments: $payments);

    expect((float) $order->pay_change_amount)->toBe(250.0);
});

it('leaves the rest of a part paid sale on Baki for a customer', function () {
    $customer = splitCustomer();
    $desk = splitDesk($customer);
    $payments = $desk->addPayment([], $this->card, 400);
    $date = now()->addDays(15)->toDateString();

    expect($desk->bakiFigures(100, null, $payments))->toMatchArray(['paid' => 500.0, 'due' => 750.0]);

    $order = $desk->completeOnBaki(tillCash(), 100, $date, (string) $this->cashier->id, $payments);

    expect((float) $order->paid_amount)->toBe(500.0)
        ->and((float) $order->due_amount)->toBe(750.0)
        ->and($order->due_date->toDateString())->toBe($date)
        ->and($order->transaction()->count())->toBe(2);
});

it('pays from the customer\'s store credit, asked of the office, and skips the cash rounding', function () {
    SyncStatusService::rememberServerHealth(['checked_at' => now()->toIso8601String(), 'server_time' => null, 'clock_skew_seconds' => null, 'outlet_ready' => true, 'terminal_status' => null, 'vat_after_discount' => true, 'cash_rounding_step' => 0.5]);
    storeCreditAnswers(500);
    $desk = splitDesk(splitCustomer(), 1250.2);

    expect($desk->totals([], (string) tillCash()->id)['total_rounding'])->toBe(-0.2);

    $payments = $desk->useStoreCredit([]);

    expect($payments)->toHaveCount(1)
        ->and($payments[0])->toMatchArray(['payment_method_id' => null, 'store_credit' => true, 'amount' => '500.00'])
        ->and(SaleDesk::paymentList($payments)[0]['name'])->toBe(__('till.store_credit'))
        ->and($desk->totals($payments, (string) tillCash()->id)['total_rounding'])->toBe(0.0)
        // What is left of it pays nothing more.
        ->and(fn () => $desk->useStoreCredit($payments))->toThrow(SaleRefused::class, __('till.store_credit_nothing_left'));

    $order = $desk->complete(tillCash(), 750.2, (string) $this->cashier->id, payments: $payments);

    expect((float) $order->rounding_amount)->toBe(0.0)
        ->and((float) $order->paid_amount)->toBe(1250.2)
        ->and((bool) $order->transaction()->where('store_credit', true)->sole()->store_credit)->toBeTrue();
});

it('pays no more than is due from store credit', function () {
    storeCreditAnswers(5000);

    $payments = splitDesk(splitCustomer())->useStoreCredit([]);

    expect((float) $payments[0]['amount'])->toBe(1250.0);
});

it('refuses store credit for the walk-in customer, offline, or when there is none', function () {
    expect(fn () => splitDesk()->useStoreCredit([]))->toThrow(SaleRefused::class, __('till.store_credit_needs_customer'));

    Http::fake(['*/v1/customer-credit' => Http::response([], 500)]);
    expect(fn () => splitDesk(splitCustomer())->useStoreCredit([]))->toThrow(SaleRefused::class, __('till.store_credit_offline'));
});

it('says when the customer has no store credit', function () {
    storeCreditAnswers(0);

    expect(fn () => splitDesk(splitCustomer())->useStoreCredit([]))->toThrow(SaleRefused::class, __('till.store_credit_none'));
});

it('lets a manager approve Baki over the credit limit, kept in the audit trail in their name', function () {
    $customer = splitCustomer(['balance' => 4500, 'credit_limit' => 5000]);
    $desk = splitDesk($customer);
    $date = now()->addDays(30)->toDateString();
    $cashierId = (string) $this->cashier->id;

    expect($desk->creditApprovalNeeded(1250, $cashierId))->toBeTrue()
        ->and($desk->creditApprovalTitle(1250))->toBe(__('till.approve_credit_limit', [
            'amount' => numberFormat(1250, true), 'name' => 'Salma Begum', 'owed' => numberFormat(4500, true), 'limit' => numberFormat(5000, true),
        ]))
        ->and($desk->creditApprovalNeeded(400, $cashierId))->toBeFalse();

    $order = $desk->completeOnBaki(tillCash(), 0, $date, $cashierId, creditApprovedBy: 'mgr-1');

    $audit = AuditLog::query()->sole();

    expect($audit->action)->toBe('credit_limit_over')
        ->and($audit->approved_by)->toBe('mgr-1')
        ->and((string) $audit->user_id)->toBe($cashierId)
        ->and($audit->order_code)->toBe($order->code);
});

it('needs no manager when the cashier has the credit limit right', function () {
    $desk = splitDesk(splitCustomer(['balance' => 4500, 'credit_limit' => 5000]));
    PosStaff::query()->create(['id' => $this->cashier->id, 'name' => 'Rahim', 'permissions' => ['credit_limit']]);

    expect($desk->creditApprovalNeeded(1250, (string) $this->cashier->id))->toBeFalse();
});
