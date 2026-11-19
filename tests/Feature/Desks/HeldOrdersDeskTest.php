<?php

use Illuminate\Support\Facades\Queue;
use Rishadblack\SyllooPosCore\Desks\HeldOrdersDesk;
use Rishadblack\SyllooPosCore\Desks\SaleDesk;
use Rishadblack\SyllooPosCore\Desks\SaleRefused;
use Rishadblack\SyllooPosCore\Jobs\PushErpJob;
use Rishadblack\SyllooPosCore\Models\Contact;
use Rishadblack\SyllooPosCore\Models\ContactGroup;
use Rishadblack\SyllooPosCore\Models\Order;
use Rishadblack\SyllooPosCore\Models\User;

/*
 * Held orders (T4.6, the PC's WithTerminalDraft and DraftOrderList): Hold the cart with its order extras, customer,
 * part payments and serial numbers; the list with a search; Resume (priced again today, the approved discount kept);
 * Discard; and the cart kept per cashier (WithCartAutosave) so a sale in progress survives the app being closed.
 */

beforeEach(function () {
    Queue::fake();
    readyTill();
    $this->desk = app(HeldOrdersDesk::class);
    $this->cashier = User::factory()->create(['max_discount_percent' => 0]);
    $this->rice = tillProduct('Rice', 100.0, attributes: ['code' => 'RICE']);
    $this->phone = tillProduct('Phone', 10000.0, attributes: ['code' => 'PHONE', 'is_serialize' => 1]);
    $this->salma = Contact::query()->create([
        'type' => 1, 'name' => 'Salma Begum', 'mobile' => '01711000321', 'status' => 1,
        'contact_group_id' => ContactGroup::query()->value('id'),
    ]);
});

/**
 * Salma's cart: 3 Rice and a phone with its serial, 50 off approved by a manager, a charge and a note.
 */
function heldCart(): SaleDesk
{
    $sale = SaleDesk::forContact((string) test()->salma->id);
    $sale->add((string) test()->rice->id);
    $sale->setQuantity($sale->lines()[0]['row_id'], 3);
    $sale->add((string) test()->phone->id);
    $sale->addSerials($sale->askedForSerials(), 'SN-1');
    $sale->setDiscount('50', (string) test()->cashier->id, 'mgr-1');
    $sale->setCharge('20', 'Delivery');
    $sale->setNote('Call before delivery');

    return $sale;
}

it('holds the cart as a draft in no shift, never sent to the office', function () {
    $sale = heldCart();
    $payments = $sale->addPayment([], tillCash(), 1000.0);

    $held = $this->desk->hold($sale, $payments, (string) $this->cashier->id);

    expect($held->isDraft())->toBeTrue()
        ->and($held->shift_id)->toBeNull()
        ->and((string) $held->contact_id)->toBe((string) $this->salma->id)
        ->and((string) $held->created_by)->toBe((string) $this->cashier->id)
        ->and($held->discount)->toBe('50')
        ->and($held->discount_approved_by)->toBe('mgr-1')
        ->and($held->additional_charge_details)->toBe('Delivery')
        ->and($held->note)->toBe('Call before delivery')
        ->and((float) $held->net_amount)->toBe(10270.0)
        ->and((float) $held->paid_amount)->toBe(1000.0)
        ->and($held->orderItem)->toHaveCount(2)
        ->and($held->orderItem->firstWhere('product_id', $this->phone->id)->serial_tracking)->toBe(['SN-1'])
        ->and($held->transaction)->toHaveCount(1)
        ->and($this->desk->count())->toBe(1);

    Queue::assertNotPushed(PushErpJob::class);
});

it('holds a cart without a customer for the walk-in customer', function () {
    $sale = SaleDesk::forWalkIn();
    $sale->add((string) $this->rice->id);

    $held = $this->desk->hold($sale);

    expect((bool) $held->contact->is_walk_in)->toBeTrue();
});

it('refuses to hold an empty cart, a serial line without serials, and an exchange', function () {
    $empty = SaleDesk::forWalkIn();
    $serial = SaleDesk::forWalkIn();
    $serial->add((string) $this->phone->id);
    $exchange = SaleDesk::forWalkIn();
    $exchange->add((string) $this->rice->id);
    $exchange->withExchange('ret-1');

    expect(fn () => $this->desk->hold($empty))->toThrow(SaleRefused::class, __('till.hold_needs_items'))
        ->and(fn () => $this->desk->hold($serial))->toThrow(SaleRefused::class)
        ->and(fn () => $this->desk->hold($exchange))->toThrow(SaleRefused::class, __('till.hold_no_exchange'))
        ->and($this->desk->count())->toBe(0);
});

it('lists the held orders, the last first, found by number, name or mobile', function () {
    $first = $this->desk->hold(heldCart());
    $this->travel(1)->minutes();
    $walkIn = SaleDesk::forWalkIn();
    $walkIn->add((string) $this->rice->id);
    $second = $this->desk->hold($walkIn);

    expect(collect($this->desk->list())->pluck('id')->all())->toBe([(string) $second->id, (string) $first->id])
        ->and(collect($this->desk->list('salma'))->pluck('id')->all())->toBe([(string) $first->id])
        ->and(collect($this->desk->list('০৩২১'))->pluck('id')->all())->toBe([(string) $first->id])
        ->and(collect($this->desk->list($second->code))->pluck('id')->all())->toBe([(string) $second->id])
        ->and($this->desk->list('salma')[0])->toMatchArray(['customer' => 'Salma Begum', 'items' => 2, 'total' => 10270.0, 'walk_in' => false]);
});

it('resumes a held order with its lines, serials, customer, extras and payments, priced again today', function () {
    $sale = heldCart();
    $held = $this->desk->hold($sale, $sale->addPayment([], tillCash(), 1000.0), (string) $this->cashier->id);
    $this->rice->forceFill(['net_sale_price' => 120.0, 'sale_price' => 120.0])->save();

    $cart = $this->desk->resume((string) $held->id);
    $resumed = SaleDesk::forContact($cart['customer_id'], $cart['lines'])->withOrder($cart['order']);

    expect($cart['held_order_id'])->toBe((string) $held->id)
        ->and($cart['customer_id'])->toBe((string) $this->salma->id)
        ->and(collect($cart['lines'])->pluck('quantity')->all())->toEqual([3, 1])
        ->and($cart['lines'][1])->toMatchArray(['is_serial' => true, 'serials' => ['SN-1']])
        ->and($cart['order'])->toMatchArray(['discount' => '50', 'discount_approved_by' => 'mgr-1', 'additional_charge' => 20.0, 'note' => 'Call before delivery'])
        ->and($cart['payments'][0])->toMatchArray(['amount' => '1000.00', 'store_credit' => false])
        ->and($resumed->totals($cart['payments'], null, true)['total_with_vat_subtotal'])->toBe(10330.0)
        ->and($resumed->discountError('50', (string) $this->cashier->id))->toBeNull()
        // The held order stays held until its sale is saved.
        ->and($this->desk->count())->toBe(1);

    $order = $resumed->complete(tillCash(), 9330.0, (string) $this->cashier->id, payments: $cart['payments']);
    $this->desk->finish($cart['held_order_id']);

    expect($order->isDraft())->toBeFalse()
        ->and($this->desk->count())->toBe(0);
});

it('holds a resumed order again under its own number', function () {
    $held = $this->desk->hold(heldCart());
    $cart = $this->desk->resume((string) $held->id);
    $sale = SaleDesk::forContact($cart['customer_id'], $cart['lines'])->withOrder($cart['order']);
    $sale->remove($cart['lines'][0]['row_id']);

    $again = $this->desk->hold($sale, [], null, $cart['held_order_id']);

    expect((string) $again->id)->toBe((string) $held->id)
        ->and($again->code)->toBe($held->code)
        ->and($again->orderItem()->count())->toBe(1)
        ->and($this->desk->count())->toBe(1);
});

it('will not resume over an exchange credit, nor an order no longer held', function () {
    $held = $this->desk->hold(heldCart());

    expect(fn () => $this->desk->resume((string) $held->id, 'ret-1'))->toThrow(SaleRefused::class, __('till.resume_finish_exchange'))
        ->and(fn () => $this->desk->resume('gone'))->toThrow(SaleRefused::class, __('till.held_not_found'));
});

it('discards a held order with its lines and payments', function () {
    $sale = heldCart();
    $held = $this->desk->hold($sale, $sale->addPayment([], tillCash(), 1000.0));

    expect($this->desk->discard((string) $held->id))->toBeTrue()
        ->and($this->desk->discard((string) $held->id))->toBeFalse()
        ->and(Order::query()->find($held->id))->toBeNull()
        ->and($this->desk->count())->toBe(0);
});

it('keeps the cashier\'s cart and forgets it once empty', function () {
    $cart = ['lines' => heldCart()->lines(), 'customer_id' => (string) $this->salma->id, 'order' => ['note' => 'x'], 'payments' => [], 'exchange_return_id' => null, 'held_order_id' => null, 'other' => 'dropped'];

    $this->desk->keep('501', $cart);

    expect($this->desk->kept('501'))->toMatchArray(['customer_id' => (string) $this->salma->id, 'order' => ['note' => 'x']])
        ->and($this->desk->kept('501')['lines'])->toHaveCount(2)
        ->and($this->desk->kept('777'))->toBeNull()
        ->and($this->desk->kept(null))->toBeNull();

    $this->desk->keep('501', [...$cart, 'lines' => []]);
    expect($this->desk->kept('501'))->toBeNull();

    // An exchange credit alone is kept: its refund is already booked.
    $this->desk->keep('501', [...$cart, 'lines' => [], 'exchange_return_id' => 'ret-1']);
    expect($this->desk->kept('501')['exchange_return_id'])->toBe('ret-1');

    $this->travel(HeldOrdersDesk::KEEP_DAYS + 1)->days();
    expect($this->desk->kept('501'))->toBeNull();
});
