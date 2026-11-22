<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Rishadblack\SyllooPosCore\Desks\SaleDesk;
use Rishadblack\SyllooPosCore\Jobs\PushErpJob;
use Rishadblack\SyllooPosCore\Models\Order;
use Rishadblack\SyllooPosCore\Services\AffiliateCode;
use Rishadblack\SyllooPosCore\Services\ErpCircuitBreaker;

/*
 * The affiliate code at the till (erp: ../sylloo-erp-docs/erp/affiliate.md AF5): optional, never stops a sale, sent
 * with the sale as Order.affiliate_code; the office's warning `affiliate_unknown` is shown in plain words.
 */

beforeEach(function () {
    Queue::fake();
    config(['erp.base_url' => 'https://sylloo.app']);
    readyTill();
});

it('normalises a code like the office: upper-case letters and digits, at most 40', function (mixed $typed, ?string $kept) {
    expect(AffiliateCode::normalize($typed))->toBe($kept);
})->with([
    'dash and lower case' => ['ava-2026', 'AVA2026'],
    'spaces' => ['  Ava 2026 ', 'AVA2026'],
    'nothing left' => ['--  ', null],
    'empty' => ['', null],
    'null' => [null, null],
    'not text' => [['AVA'], null],
    'too long' => [str_repeat('A', 45), str_repeat('A', 40)],
]);

it('reads the office\'s answer to a code check', function () {
    Http::fake([
        '*affiliate-check' => Http::sequence()
            ->push(['errors' => null, 'data' => ['code' => 'found', 'affiliate_code' => 'AVA2026', 'name' => 'Ava Stone'], 'status' => 'success'])
            ->push(['errors' => null, 'data' => ['code' => 'own_order', 'affiliate_code' => 'AVA2026', 'name' => null], 'status' => 'success'])
            ->push(['errors' => null, 'data' => ['code' => 'not_found', 'affiliate_code' => 'NOBODY99', 'name' => null], 'status' => 'success'])
            ->push(['code' => 'affiliate_off', 'message' => 'Off'], 403)
            ->push(['message' => 'Server Error'], 500),
    ]);

    $codes = new AffiliateCode;

    expect($codes->check('ava-2026'))->toBe(['code' => 'found', 'affiliate_code' => 'AVA2026', 'name' => 'Ava Stone'])
        ->and($codes->check('AVA2026', 'customer-1')['code'])->toBe(AffiliateCode::OWN_ORDER)
        ->and($codes->check('nobody99')['code'])->toBe(AffiliateCode::NOT_FOUND)
        ->and($codes->check('AVA2026')['code'])->toBe(AffiliateCode::OFF)
        ->and($codes->check('AVA2026'))->toBe(['code' => 'unchecked', 'affiliate_code' => 'AVA2026', 'name' => null]);

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/v1/affiliate-check') && $request['code'] === 'AVA2026' && ($request->data()['contact_id'] ?? null) === 'customer-1');
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/v1/affiliate-check') && $request['code'] === 'NOBODY99' && ! isset($request['contact_id']));
});

it('keeps the code unchecked when the office can not be reached, without asking', function () {
    Http::fake(['*' => fn () => throw new ConnectionException('offline')]);

    expect((new AffiliateCode)->check('ava-2026'))->toBe(['code' => 'unchecked', 'affiliate_code' => 'AVA2026', 'name' => null]);

    ErpCircuitBreaker::openFor(60);
    Http::fake();

    expect((new AffiliateCode)->check('AVA2026')['code'])->toBe(AffiliateCode::UNCHECKED);
    Http::assertNothingSent();
});

it('saves the code with the sale and sends it as Order.affiliate_code', function () {
    $desk = SaleDesk::forWalkIn();
    $desk->add(tillProduct('Gum', 10.0)->id);
    $desk->setAffiliateCode(' ava-2026 ');

    expect($desk->order()['affiliate_code'])->toBe('AVA2026');

    $order = $desk->complete(tillCash(), 10.0);

    expect($order->affiliate_code)->toBe('AVA2026')
        ->and(PushErpJob::paymentWithoutChange($order)['Order']['affiliate_code'])->toBe('AVA2026');
});

it('sends no affiliate code with a sale that has none, nor with a return', function () {
    $desk = SaleDesk::forWalkIn();
    $desk->add(tillProduct('Gum', 10.0)->id);
    $order = $desk->complete(tillCash(), 10.0);

    expect($order->affiliate_code)->toBeNull()
        ->and(PushErpJob::paymentWithoutChange($order)['Order'])->not->toHaveKey('affiliate_code');

    $order->forceFill(['type' => 3, 'affiliate_code' => 'AVA2026'])->save();

    expect(PushErpJob::paymentWithoutChange($order->refresh())['Order'])->not->toHaveKey('affiliate_code');
});

it('keeps the code on a held order', function () {
    $desk = SaleDesk::forWalkIn();
    $desk->add(tillProduct('Gum', 10.0)->id);
    $desk->setAffiliateCode('AVA2026');

    expect($desk->heldSale([], null)['affiliate_code'])->toBe('AVA2026');
});

it('says the office\'s affiliate warning in plain words', function () {
    $order = new Order;
    $order->sync_warnings = [
        ['code' => 'affiliate_unknown', 'affiliate_code' => 'NOBODY99', 'reason' => 'unknown'],
        ['code' => 'affiliate_unknown', 'affiliate_code' => 'AVA2026', 'reason' => 'own_order'],
    ];

    expect($order->syncWarningTexts())->toBe([
        'The affiliate code NOBODY99 was not used by the office; the sale was saved without an affiliate.',
        "The affiliate code AVA2026 is the customer's own, so the office saved the sale without an affiliate.",
    ]);
});

it('gives the sale screen a line for every answer', function (string $code, string $tone) {
    expect(AffiliateCode::message(['code' => $code, 'affiliate_code' => 'AVA2026', 'name' => 'Ava Stone'])['tone'])->toBe($tone);
})->with([
    ['found', 'success'],
    ['own_order', 'warning'],
    ['not_found', 'warning'],
    ['affiliate_off', 'warning'],
    ['unchecked', 'muted'],
]);

it('says the affiliate lines in the till\'s language', function () {
    app()->setLocale('bn');

    expect(AffiliateCode::message(['code' => 'found', 'affiliate_code' => 'AVA2026', 'name' => 'Ava Stone'])['text'])->toBe('অ্যাফিলিয়েট: Ava Stone')
        ->and(AffiliateCode::warningText(['affiliate_code' => 'AVA2026', 'reason' => 'own_order']))->toBe('অ্যাফিলিয়েট কোড AVA2026 ক্রেতার নিজের, তাই অফিস বিক্রিটি অ্যাফিলিয়েট ছাড়া সংরক্ষণ করেছে।');
});
