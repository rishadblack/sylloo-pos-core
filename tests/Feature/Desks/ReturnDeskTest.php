<?php

use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Rishadblack\SyllooPosCore\Desks\OrdersDesk;
use Rishadblack\SyllooPosCore\Desks\ReturnDesk;
use Rishadblack\SyllooPosCore\Desks\ReturnRefused;
use Rishadblack\SyllooPosCore\Desks\SaleDesk;
use Rishadblack\SyllooPosCore\Desks\SaleRefused;
use Rishadblack\SyllooPosCore\Desks\ShiftDesk;
use Rishadblack\SyllooPosCore\Models\AuditLog;
use Rishadblack\SyllooPosCore\Models\Contact;
use Rishadblack\SyllooPosCore\Models\ContactGroup;
use Rishadblack\SyllooPosCore\Models\Order;
use Rishadblack\SyllooPosCore\Models\PaymentMethod;
use Rishadblack\SyllooPosCore\Models\PosStaff;
use Rishadblack\SyllooPosCore\Models\Product;
use Rishadblack\SyllooPosCore\Models\Setting;
use Rishadblack\SyllooPosCore\Models\User;
use Rishadblack\SyllooPosCore\Services\CashDrawer;
use Rishadblack\SyllooPosCore\Services\SaleReturns;

/*
 * The Return desk (T4.5, plain values, every till): WithTerminalReturn's rules on SaleReturns. Against a receipt the
 * lines left, the serials, the refund methods and the plan; without a receipt a manager's `refund` right and the lines
 * the manager saw; the cashier's open shift, the reasons and the audit trail; and an exchange, whose credit pays the
 * next sale on the Sale desk.
 */

beforeEach(function () {
    Queue::fake();
    readyTill();
    Http::preventStrayRequests();
    $this->cashier = User::factory()->create(['name' => 'Rahim']);
    $this->cashierId = (string) $this->cashier->id;
    PosStaff::query()->create(['id' => $this->cashierId, 'name' => 'Rahim', 'permissions' => []]);
    PosStaff::query()->create(['id' => 'mgr-1', 'name' => 'Karim', 'permissions' => ['refund'], 'pin_hash' => Hash::make('4321')]);
    app(ShiftDesk::class)->open($this->cashierId, '0');
    $this->card = tillCard();
    $this->rice = tillProduct('Rice', 100.0, attributes: ['code' => 'RICE']);
    $this->oil = tillProduct('Oil', 250.0, attributes: ['code' => 'OIL']);
    $this->desk = app(ReturnDesk::class);
});

/**
 * A completed sale: [product, how many] pairs, paid in full with the method.
 *
 * @param  list<array{0: Product, 1: int}>  $items
 */
function returnSale(array $items, PaymentMethod $method, ?string $cashierId = null, ?string $contactId = null): Order
{
    $sale = SaleDesk::forContact($contactId);

    foreach ($items as [$product, $count]) {
        foreach (range(1, $count) as $ignored) {
            $sale->add((string) $product->id);
        }
    }

    return $sale->complete($method, $sale->totals([], (string) $method->id)['total_due'], $cashierId);
}

function returnLineOf(array $lines, string $name): array
{
    return collect($lines)->firstWhere('name', $name);
}

it('finds a sale by its receipt number, Bangla digits too, with its lines, and refuses an unknown one', function () {
    $sale = returnSale([[$this->rice, 2], [$this->oil, 1]], $this->card, $this->cashierId);

    $draft = $this->desk->find(' '.$sale->code.' ');

    expect($draft['sale_id'])->toBe((string) $sale->id)
        ->and($draft['office_unchecked'])->toBeFalse()
        ->and($draft['method_id'])->toBe((string) $this->card->id)
        ->and($this->desk->saleCard($draft))->toMatchArray(['code' => $sale->code, 'customer' => '', 'total' => 450.0])
        ->and(returnLineOf($this->desk->lines($draft), 'Rice'))->toMatchArray(['sold' => 2.0, 'left' => 2.0, 'unit_refund' => 100.0])
        ->and(array_column($this->desk->methods($draft), 'name'))->toBe(['Card', 'Cash'])
        ->and(fn () => $this->desk->find('NOPE-1'))->toThrow(ReturnRefused::class, __('till.return_no_sale'))
        ->and(fn () => $this->desk->find('  '))->toThrow(ReturnRefused::class, __('till.return_code_needed'));
});

it('refunds part of a card sale to the card in the cashier\'s shift, keeps it in the audit trail, and leaves the rest', function () {
    $sale = returnSale([[$this->rice, 2], [$this->oil, 1]], $this->card, $this->cashierId);
    $draft = $this->desk->find($sale->code);
    $riceId = returnLineOf($this->desk->lines($draft), 'Rice')['id'];

    $draft = $this->desk->setQuantity($draft, $riceId, 5);
    expect($draft['quantities'][$riceId])->toBe('2');

    $draft = $this->desk->setQuantity($draft, $riceId, 1);
    $draft = $this->desk->setReason($draft, 'Wrong item');

    expect($this->desk->total($draft))->toBe(100.0)
        ->and($this->desk->plan($draft))->toMatchArray(['refund' => 100.0, 'method' => 100.0, 'cash' => 0.0]);

    $return = $this->desk->save($draft, false, $this->cashierId);

    expect((int) $return->type)->toBe(SaleReturns::TYPE)
        ->and((string) $return->return_of_order_id)->toBe((string) $sale->id)
        ->and((string) $return->created_by)->toBe($this->cashierId)
        ->and((string) $return->shift_id)->toBe((string) app(ShiftDesk::class)->current($this->cashierId)->id)
        ->and($return->refund_reason)->toBe('Wrong item')
        ->and($this->desk->summary($return))->toBe(__('till.refund_part_method', ['amount' => numberFormat(100, true), 'method' => 'Card']).'.')
        ->and(returnLineOf($this->desk->lines($this->desk->find($sale->code)), 'Rice')['left'])->toBe(1.0);

    $entry = AuditLog::query()->where('action', 'refund')->sole();

    expect($entry->user_id)->toBe($this->cashierId)
        ->and($entry->reason)->toBe('Wrong item')
        ->and($entry->details)->toMatchArray(['sale' => $sale->code, 'amount' => 100.0, 'method' => 'Card', 'exchange' => false]);
});

it('says what is missing: a reason, the method, the open shift, the items', function () {
    $sale = returnSale([[$this->rice, 1]], tillCash(), $this->cashierId);
    $draft = $this->desk->find($sale->code);
    $riceId = $this->desk->lines($draft)[0]['id'];

    expect($this->desk->problem($draft, false, $this->cashierId))->toBe(__('till.return_reason_needed'));

    $draft = $this->desk->setReason($draft, 'Other');
    expect($this->desk->problem($draft, false, $this->cashierId))->toBe(__('till.return_choose_items'))
        ->and($this->desk->itemsProblem($draft))->toBe(__('till.return_choose_items'))
        ->and($this->desk->problem([...$draft, 'method_id' => ''], false, $this->cashierId))->toBe(__('till.return_method_needed'))
        ->and($this->desk->problem([...$draft, 'method_id' => ''], true, $this->cashierId))->toBe(__('till.return_choose_items'))
        ->and($this->desk->problem($draft, false, null))->toBe(__('till.return_shift_first'));

    $draft = $this->desk->setQuantity($draft, $riceId, 1);

    expect($this->desk->problem($draft, false, $this->cashierId))->toBeNull()
        ->and(fn () => $this->desk->save($this->desk->setReason($draft, 'Not a reason'), false, $this->cashierId))->toThrow(ReturnRefused::class, __('till.return_reason_needed'));
});

it('takes back serial-numbered units by their serials, the quantity following them', function () {
    $phone = tillProduct('Phone', 1000.0, attributes: ['code' => 'PHONE', 'is_serialize' => 1]);
    $sale = SaleDesk::forWalkIn();
    $sale->add((string) $phone->id);
    $sale->addSerials((string) $sale->askedForSerials(), "SN-1\nSN-2");
    $order = $sale->complete(tillCash(), 2000, $this->cashierId);

    $draft = $this->desk->find($order->code);
    $line = $this->desk->lines($draft)[0];

    expect($line['serials'])->toBe(['SN-1', 'SN-2'])
        ->and($line['serial_tracked'])->toBeTrue();

    $draft = $this->desk->toggleSerial($draft, $line['id'], 'SN-2');
    $draft = $this->desk->toggleSerial($draft, $line['id'], 'SN-9');

    expect($draft['quantities'][$line['id']])->toBe('1');

    $return = $this->desk->save($this->desk->setReason($draft, 'Damaged or faulty'), false, $this->cashierId);

    expect($return->orderItem->first()->serial_tracking)->toBe(['SN-2'])
        ->and($this->desk->lines($this->desk->find($order->code))[0]['serials'])->toBe(['SN-1']);
});

it('needs the refund right or a manager without a receipt, and refunds only what the manager saw', function () {
    $draft = $this->desk->withoutReceipt();

    expect($draft['no_receipt'])->toBeTrue()
        ->and($draft['method_id'])->toBe((string) tillCash()->id)
        ->and(fn () => $this->desk->addProduct($draft, 'NOPE'))->toThrow(ReturnRefused::class, __('till.no_product_with_code', ['code' => 'NOPE']));

    $draft = $this->desk->addProduct($draft, 'OIL');
    $draft = $this->desk->setFreeLine($draft, 0, 'quantity', '২');
    $draft = $this->desk->setReason($draft, 'Customer changed their mind');

    expect($this->desk->needsApproval($draft))->toBeTrue()
        ->and($this->desk->total($draft))->toBe(500.0)
        ->and($this->desk->approvalTitle($draft))->toBe(__('till.approve_refund_no_receipt', ['amount' => numberFormat(500, true)]))
        ->and(fn () => $this->desk->save($draft, false, $this->cashierId, $this->desk->approval($draft)))->toThrow(ReturnRefused::class, __('till.return_needs_approval'));

    $approved = $this->desk->approval($draft);
    $changed = $this->desk->setFreeLine($draft, 0, 'unit_refund', '300');

    expect(fn () => $this->desk->save($changed, false, $this->cashierId, $approved, 'mgr-1'))->toThrow(ReturnRefused::class, __('till.return_changed_after_approval'));

    $return = $this->desk->save($draft, false, $this->cashierId, $approved, 'mgr-1');

    expect((float) $return->paid_amount)->toBe(500.0)
        ->and($return->return_of_order_id)->toBeNull()
        ->and($return->refund_approved_by)->toBe('mgr-1')
        ->and(AuditLog::query()->where('action', 'refund')->sole()->approved_by)->toBe('mgr-1');
});

it('keeps a refund without a receipt as store credit only for a known customer', function () {
    Contact::query()->create(['type' => 1, 'name' => 'Salma Begum', 'mobile' => '01711000654', 'status' => 1, 'contact_group_id' => ContactGroup::query()->value('id')]);
    PosStaff::query()->whereKey($this->cashierId)->update(['permissions' => json_encode(['refund'])]);
    $draft = $this->desk->setReason($this->desk->addProduct($this->desk->withoutReceipt(), 'RICE'), 'Other');

    $unknown = $this->desk->setStoreCredit($draft, true, '01999999999');
    expect(fn () => $this->desk->save($unknown, false, $this->cashierId, $this->desk->approval($unknown)))->toThrow(ReturnRefused::class, __('till.return_store_credit_customer'));

    $known = $this->desk->setStoreCredit($draft, true, '01711000654');
    $return = $this->desk->save($known, false, $this->cashierId, $this->desk->approval($known));

    expect($return->transaction->sole()->store_credit)->toBeTrue()
        ->and($return->contact->name)->toBe('Salma Begum')
        ->and($this->desk->summary($return))->toBe(__('till.refund_part_credit', ['amount' => numberFormat(100, true)]).'.');
});

it('exchanges: the cash refund pays the next sale, stays on it and is used once', function () {
    $sale = returnSale([[$this->oil, 2]], $this->card, $this->cashierId);
    $draft = $this->desk->find($sale->code);
    $draft = $this->desk->setQuantity($draft, $this->desk->lines($draft)[0]['id'], 1);
    $return = $this->desk->save($this->desk->setReason($draft, 'Wrong item'), true, $this->cashierId);

    expect($return->transaction->sole()->paymentMethod->isCash())->toBeTrue()
        ->and($this->desk->afterRefund($return, true))->toBe(['print' => false, 'drawer' => false]);

    $exchange = $this->desk->exchangeFor((string) $return->id);

    expect($exchange)->toMatchArray(['code' => $return->code, 'credit' => 250.0, 'contact_id' => null])
        ->and($exchange['payment'])->toMatchArray(['payment_method_id' => (string) tillCash()->id, 'amount' => '250.00', 'exchange' => true]);

    $next = SaleDesk::forWalkIn()->withExchange($exchange['return_id']);
    $next->add((string) $this->rice->id);
    $payments = [$exchange['payment']];

    expect(SaleDesk::paymentList($payments)[0]['name'])->toBe(__('till.exchange_credit'))
        ->and(fn () => SaleDesk::withoutPayment($payments, 0))->toThrow(SaleRefused::class, __('till.exchange_credit_stays'));

    $order = $next->completePaid($this->cashierId, $payments);

    expect((string) $order->exchange_return_id)->toBe((string) $return->id)
        ->and((float) $order->pay_change_amount)->toBe(150.0)
        ->and(fn () => $this->desk->exchangeFor((string) $return->id))->toThrow(ReturnRefused::class, __('till.exchange_used', ['code' => $return->code]))
        ->and($this->desk->unfinishedExchange((string) $return->id))->toBe(__('till.exchange_not_finished', ['amount' => numberFormat(250, true), 'code' => $return->code]));
});

it('completes a sale the payments already cover only when nothing is left to pay', function () {
    $desk = SaleDesk::forWalkIn();
    $desk->add((string) $this->oil->id);

    expect(fn () => $desk->completePaid($this->cashierId, []))->toThrow(SaleRefused::class, __('till.amount_more_than_zero'));

    $payments = $desk->addPayment([], $this->card, 100);

    expect(fn () => $desk->completePaid($this->cashierId, $payments))->toThrow(SaleRefused::class, __('till.not_enough', ['amount' => numberFormat(150, true)]));
});

it('prints the refund receipt and opens the drawer for cash paid out, as the shop set its printer', function () {
    $cashSale = returnSale([[$this->rice, 1]], tillCash(), $this->cashierId);
    $cardSale = returnSale([[$this->rice, 1]], $this->card, $this->cashierId);
    $refund = fn (Order $sale) => $this->desk->save($this->desk->setReason($this->desk->setQuantity($this->desk->find($sale->code), $this->desk->lines($this->desk->find($sale->code))[0]['id'], 1), 'Other'), false, $this->cashierId);
    $cashReturn = $refund($cashSale);
    $cardReturn = $refund($cardSale);

    expect($this->desk->afterRefund($cashReturn))->toBe(['print' => false, 'drawer' => false]);

    Setting::put('receipt_printer', 'bt:00:11:22:33:44:55');
    Setting::put(CashDrawer::SETTING, 'cash');

    expect($this->desk->afterRefund($cashReturn))->toBe(['print' => true, 'drawer' => true])
        ->and($this->desk->afterRefund($cardReturn))->toBe(['print' => true, 'drawer' => false]);

    Setting::put('receipt_auto_print', 'never');

    expect($this->desk->afterRefund($cashReturn)['print'])->toBeFalse();
});

it('gives the reasons with the words the cashier sees', function () {
    expect(array_keys(ReturnDesk::reasons()))->toBe(SaleReturns::REASONS)
        ->and(ReturnDesk::reasons()['Wrong item'])->toBe(__('till.return_reason_wrong_item'));
});

it('refuses a refund without a receipt the office would refuse for ever, or with a line below 0', function (mixed $quantity, mixed $refund) {
    $line = fn (mixed $quantity, mixed $refund) => ['product_id' => $this->rice->id, 'quantity' => $quantity, 'unit_refund' => $refund];

    expect(fn () => app(SaleReturns::class)->create(null, [$line('1', '100'), $line($quantity, $refund)], $this->card, 'Other', shiftId: app(ShiftDesk::class)->current($this->cashierId)->id))
        ->toThrow(InvalidArgumentException::class)
        ->and(Order::query()->count())->toBe(0);
})->with([['1', '99999999999999'], ['99999999999', '1'], ['-1', '10'], ['1', '-10'], ['1', 'abc']]);

it('takes no payment that rounds to nothing', function () {
    $sale = SaleDesk::forContact(null);
    $sale->add((string) $this->rice->id);

    expect(fn () => $sale->addPayment([], $this->card, 0.001))->toThrow(SaleRefused::class, __('till.amount_more_than_zero'));
});

it('finds orders by words without matching every customer with a mobile number', function () {
    $customer = Contact::query()->create(['type' => 1, 'contact_group_id' => ContactGroup::query()->create(['name' => 'Retail', 'status' => 1])->id, 'desktop_pos_id' => 'till-1', 'name' => 'Karima', 'mobile' => '01755000111', 'status' => 1]);
    returnSale([[$this->rice, 1]], $this->card, $this->cashierId, (string) $customer->id);
    $orders = app(OrdersDesk::class);

    expect($orders->today(search: 'nobody'))->toBe([])
        ->and($orders->today(search: 'Karima'))->toHaveCount(1)
        ->and($orders->today(search: '01755-000'))->toHaveCount(1);
});
