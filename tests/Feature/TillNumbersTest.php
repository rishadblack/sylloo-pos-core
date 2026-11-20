<?php

use Illuminate\Support\Facades\App;
use Rishadblack\SyllooPosCore\Support\TillNumbers;
use Rishadblack\SyllooPosCore\Support\TillTranslator;

/*
 * Owner 2026-11-20: lakh grouping for BDT or Bangla, western for other currencies; in Bangla every number on the
 * screen uses Bangla digits, like the dates.
 */

afterEach(function () {
    App::setLocale('en');
    config(['sylloo-pos-core.currency' => 'BDT']);
    TillNumbers::follow('en');
});

it('groups taka in lakh and crore, in English too', function () {
    App::setLocale('en');

    expect(config('app.number_system'))->toBe('bd')
        ->and(TillNumbers::format(123456, true))->toBe('1,23,456.00 ৳')
        ->and(TillNumbers::format(12345678.5, false, false, ','))->toBe('1,23,45,678.50');
});

it('groups another currency the western way, unless the till is in Bangla', function () {
    config(['sylloo-pos-core.currency' => 'EUR']);

    TillNumbers::follow('en');
    expect(numberFormat(123456, false, false, ','))->toBe('123,456.00');

    App::setLocale('bn');
    expect(config('app.number_system'))->toBe('bd')
        ->and(TillNumbers::format(123456, false, false, ','))->toBe('১,২৩,৪৫৬.০০');
});

it('writes amounts and counts in Bangla digits only in Bangla', function () {
    App::setLocale('bn');

    expect(TillNumbers::format(250, true))->toBe('২৫০.০০ ৳')
        ->and(TillNumbers::digits(7))->toBe('৭');

    App::setLocale('en');

    expect(TillNumbers::digits(7))->toBe('7');
});

it('puts Bangla digits into Bangla texts, but leaves codes and English alone', function () {
    expect(app('translator'))->toBeInstanceOf(TillTranslator::class);

    app('translator')->addLines(['test.shift' => 'Shift :number · :code', 'test.items' => '{1} :count item|[2,*] :count items'], 'en');
    app('translator')->addLines(['test.shift' => 'শিফট :number · :code', 'test.items' => ':count টি পণ্য'], 'bn');

    App::setLocale('bn');
    expect(__('test.shift', ['number' => 12, 'code' => 'POS1-AB12']))->toBe('শিফট ১২ · POS1-AB12')
        ->and(trans_choice('test.items', 3))->toBe('৩ টি পণ্য')
        // A barcode or a receipt number is a text of digits: it keeps its digits.
        ->and(__('test.shift', ['number' => '4006381333931', 'code' => '000024']))->toBe('শিফট 4006381333931 · 000024');

    App::setLocale('en');
    expect(__('test.shift', ['number' => 12, 'code' => 'POS1-AB12']))->toBe('Shift 12 · POS1-AB12')
        ->and(trans_choice('test.items', 3))->toBe('3 items');
});
