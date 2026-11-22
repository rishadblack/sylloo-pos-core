<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Rishadblack\SyllooPosCore\Desks\SaleDesk;
use Rishadblack\SyllooPosCore\Jobs\PushErpJob;
use Rishadblack\SyllooPosCore\Models\Order;
use Rishadblack\SyllooPosCore\Services\CouponCode;
use Rishadblack\SyllooPosCore\Services\ErpCircuitBreaker;
use Rishadblack\SyllooPosCore\Support\TillNumbers;

/*
 * The coupon at the till (erp: ../sylloo-erp-docs/pos/features.md "Coupons"): checked with the office when online, its
 * discount taken off after the cashier's own, sent with the sale as Order.coupon_code and Order.coupon_discount; never
 * stops a sale. Offline the code is kept without a discount; the office's warning `coupon_refused` is shown in words.
 */

beforeEach(function () {
    Queue::fake();
    config(['erp.base_url' => 'https://sylloo.app']);
    readyTill();
});

/**
 * The office's answer for a usable coupon.
 *
 * @return array<string, mixed>
 */
function couponFound(float $discount = 20, float $minimum = 0, float $maximum = 0, ?string $affiliate = null): array
{
    return ['errors' => null, 'status' => 'success', 'data' => ['code' => 'found', 'coupon_code' => 'SAVE20', 'discount' => $discount, 'minimum_order_amount' => $minimum, 'maximum_order_amount' => $maximum, 'fits' => true, 'reason' => null, 'affiliate_name' => $affiliate]];
}

it('keeps a coupon code as typed, without the spaces around it', function (mixed $typed, ?string $kept) {
    expect(CouponCode::normalize($typed))->toBe($kept);
})->with([
    'spaces' => ['  SAVE20 ', 'SAVE20'],
    'case kept' => ['Eid50', 'Eid50'],
    'empty' => ['   ', null],
    'null' => [null, null],
    'not text' => [['SAVE20'], null],
    'too long' => [str_repeat('A', 120), str_repeat('A', 100)],
]);

it('reads the office\'s answer to a coupon check', function () {
    Http::fake([
        '*coupon-check' => Http::sequence()
            ->push(couponFound(20, 100, 0, 'Ava Stone'))
            ->push(['errors' => null, 'status' => 'success', 'data' => ['code' => 'refused', 'coupon_code' => 'SAVE20', 'reason' => 'This coupon has expired.']])
            ->push(['errors' => null, 'status' => 'success', 'data' => ['code' => 'not_found', 'coupon_code' => 'NOPE', 'reason' => 'Not valid.']])
            ->push(['code' => 'coupon_off', 'message' => 'Off'], 403)
            ->push(['message' => 'Server Error'], 500),
    ]);

    $coupons = new CouponCode;

    expect($coupons->check(' SAVE20 ', 'customer-1', 150.0))->toBe(['code' => 'found', 'coupon_code' => 'SAVE20', 'discount' => 20.0, 'minimum' => 100.0, 'maximum' => 0.0, 'reason' => null, 'affiliate_name' => 'Ava Stone'])
        ->and($coupons->check('SAVE20'))->toMatchArray(['code' => CouponCode::REFUSED, 'reason' => 'This coupon has expired.', 'discount' => 0.0])
        ->and($coupons->check('NOPE')['code'])->toBe(CouponCode::NOT_FOUND)
        ->and($coupons->check('SAVE20')['code'])->toBe(CouponCode::OFF)
        ->and($coupons->check('SAVE20')['code'])->toBe(CouponCode::UNCHECKED);

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/v1/coupon-check') && $request['code'] === 'SAVE20' && ($request->data()['contact_id'] ?? null) === 'customer-1' && (float) $request['order_value'] === 150.0);
});

it('keeps the coupon unchecked when the office can not be reached, without asking', function () {
    Http::fake(['*' => fn () => throw new ConnectionException('offline')]);

    expect((new CouponCode)->check('SAVE20')['code'])->toBe(CouponCode::UNCHECKED);

    ErpCircuitBreaker::openFor(60);
    Http::fake();

    expect((new CouponCode)->check('SAVE20')['code'])->toBe(CouponCode::UNCHECKED);
    Http::assertNothingSent();
});

it('takes the coupon off after the cashier\'s discount and sends what it took', function () {
    $desk = SaleDesk::forWalkIn();
    $desk->add(tillProduct('Gum', 100.0)->id);
    $desk->setDiscount('10', null, 'manager-1');
    Http::fake(['*coupon-check' => Http::response(couponFound(20))]);
    $desk->setCoupon('SAVE20', (new CouponCode)->check('SAVE20', null, $desk->amounts()['net_amount']));

    $amounts = $desk->amounts();

    expect($amounts['discount_amount'])->toBe(30.0)
        ->and($amounts['coupon_discount'])->toBe(20.0)
        ->and($amounts['net_amount'])->toBe(70.0)
        ->and($desk->couponMessage())->toBe(['tone' => 'success', 'text' => 'Coupon SAVE20: '.TillNumbers::format(20.0, true).' off.']);

    $order = $desk->complete(tillCash(), 70.0);
    $pushed = PushErpJob::paymentWithoutChange($order)['Order'];

    expect($order->coupon_code)->toBe('SAVE20')
        ->and((float) $order->coupon_discount)->toBe(20.0)
        ->and((float) $order->net_amount)->toBe(70.0)
        ->and($pushed['coupon_code'])->toBe('SAVE20')
        ->and($pushed['coupon_discount'])->toBe(20.0)
        ->and($pushed['discount'])->toBe('10');
});

it('gives no discount while the order is outside the coupon\'s limits', function () {
    $desk = SaleDesk::forWalkIn();
    $desk->add(tillProduct('Gum', 50.0)->id);
    $desk->setCoupon('SAVE20', ['code' => 'found', 'coupon_code' => 'SAVE20', 'discount' => 20.0, 'minimum' => 100.0, 'maximum' => 0.0, 'reason' => null, 'affiliate_name' => null]);

    expect($desk->amounts()['coupon_discount'])->toBe(0.0)
        ->and($desk->amounts()['net_amount'])->toBe(50.0)
        ->and($desk->couponMessage()['tone'])->toBe('warning');

    $desk->add(tillProduct('Tea', 60.0)->id);

    expect($desk->amounts()['coupon_discount'])->toBe(20.0)
        ->and($desk->amounts()['net_amount'])->toBe(90.0);
});

it('never takes more than is left to pay', function () {
    $desk = SaleDesk::forWalkIn();
    $desk->add(tillProduct('Gum', 15.0)->id);
    $desk->setCoupon('SAVE20', ['code' => 'found', 'coupon_code' => 'SAVE20', 'discount' => 20.0, 'minimum' => 0.0, 'maximum' => 0.0, 'reason' => null, 'affiliate_name' => null]);

    expect($desk->amounts()['coupon_discount'])->toBe(15.0)
        ->and($desk->amounts()['net_amount'])->toBe(0.0);
});

it('keeps an unchecked coupon without a discount and sends it with the sale', function () {
    $desk = SaleDesk::forWalkIn();
    $desk->add(tillProduct('Gum', 10.0)->id);
    $desk->setCoupon(' SAVE20 ');

    expect($desk->amounts()['coupon_discount'] ?? 0.0)->toBe(0.0)
        ->and($desk->couponMessage()['tone'])->toBe('muted');

    $order = $desk->complete(tillCash(), 10.0);
    $pushed = PushErpJob::paymentWithoutChange($order)['Order'];

    expect($pushed['coupon_code'])->toBe('SAVE20')
        ->and($pushed['coupon_discount'])->toBe(0.0);
});

it('forgets the office\'s answer when another code is typed', function () {
    $desk = SaleDesk::forWalkIn();
    $desk->add(tillProduct('Gum', 100.0)->id);
    $desk->setCoupon('OTHER', ['code' => 'found', 'coupon_code' => 'SAVE20', 'discount' => 20.0, 'minimum' => 0.0, 'maximum' => 0.0, 'reason' => null, 'affiliate_name' => null]);

    expect($desk->couponCheck())->toBeNull()
        ->and($desk->amounts()['coupon_discount'] ?? 0.0)->toBe(0.0);
});

it('sends no coupon with a sale that has none, nor with a return', function () {
    $desk = SaleDesk::forWalkIn();
    $desk->add(tillProduct('Gum', 10.0)->id);
    $order = $desk->complete(tillCash(), 10.0);

    expect(PushErpJob::paymentWithoutChange($order)['Order'])->not->toHaveKey('coupon_code')->not->toHaveKey('coupon_discount');

    $order->forceFill(['type' => 3, 'coupon_code' => 'SAVE20', 'coupon_discount' => 5])->save();

    expect(PushErpJob::paymentWithoutChange($order->refresh())['Order'])->not->toHaveKey('coupon_code');
});

it('keeps the coupon on a held order', function () {
    $desk = SaleDesk::forWalkIn();
    $desk->add(tillProduct('Gum', 10.0)->id);
    $desk->setCoupon('SAVE20');

    expect($desk->heldSale([], null)['coupon_code'])->toBe('SAVE20');
});

it('says the office\'s coupon warning and its line in the till\'s words', function () {
    $order = new Order;
    $order->sync_warnings = [['code' => 'coupon_refused', 'coupon_code' => 'SAVE20', 'reason' => 'This coupon has expired.']];

    expect($order->syncWarningTexts())->toBe(['The office did not use the coupon SAVE20 (This coupon has expired.). The sale kept the discount the till gave.']);

    app()->setLocale('bn');

    expect(CouponCode::message(['code' => CouponCode::NOT_FOUND, 'coupon_code' => 'X'], [])['text'])->toBe('অফিস এই কুপনটি চেনে না। কোনো ছাড় কাটা হয়নি।');
});

it('names the coupon\'s affiliate on the sale screen', function () {
    $message = CouponCode::message(['code' => 'found', 'coupon_code' => 'SAVE20', 'discount' => 20.0, 'minimum' => 0.0, 'maximum' => 0.0, 'affiliate_name' => 'Ava Stone'], ['coupon_discount' => 20.0, 'net_amount' => 80.0]);

    expect($message['tone'])->toBe('success')
        ->and($message['text'])->toContain('Affiliate: Ava Stone');
});
