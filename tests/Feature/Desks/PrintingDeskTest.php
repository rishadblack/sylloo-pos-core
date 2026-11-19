<?php

use Rishadblack\SyllooPosCore\Desks\PrintingDesk;
use Rishadblack\SyllooPosCore\Desks\SaleDesk;
use Rishadblack\SyllooPosCore\Models\Setting;
use Rishadblack\SyllooPosCore\Services\CashDrawer;

/*
 * The Printing desk (plain values, every till): the receipt printer and its choices, and what a saved sale asks of the
 * printer and the cash drawer.
 */

beforeEach(function () {
    readyTill();
    $this->desk = app(PrintingDesk::class);
});

it('starts with no printer, the outlet paper, one copy, ask after a sale and no drawer', function () {
    expect($this->desk->choices())->toMatchArray([
        'printer' => null,
        'paper' => 'outlet',
        'copies' => 1,
        'after_sale' => 'ask',
        'drawer' => 'off',
    ]);
});

it('keeps the choices and ignores a value it does not know', function () {
    $this->desk->choosePrinter(' bt:AA:BB:CC:DD:EE:FF ');

    expect($this->desk->choose('paper', '58'))->toBeTrue()
        ->and($this->desk->choose('after_sale', 'always'))->toBeTrue()
        ->and($this->desk->choose('drawer', 'cash'))->toBeTrue()
        ->and($this->desk->choose('copies', 2))->toBeTrue()
        ->and($this->desk->choose('copies', 9))->toBeFalse()
        ->and($this->desk->choose('paper', '110'))->toBeFalse()
        ->and($this->desk->choose('layout', 'compact'))->toBeFalse();

    expect($this->desk->choices())->toMatchArray([
        'printer' => 'bt:AA:BB:CC:DD:EE:FF',
        'paper' => '58',
        'paper_width' => 58,
        'copies' => 2,
        'after_sale' => 'always',
        'drawer' => 'cash',
    ]);

    $this->desk->choosePrinter('');

    expect($this->desk->choices()['printer'])->toBeNull();
});

it('prints at once and opens the drawer after a cash sale only when the till has a printer', function () {
    $sale = SaleDesk::forWalkIn();
    $sale->add(tillProduct('Tea', 50.0)->id);
    $order = $sale->complete(tillCash(), 100.0, '601');

    Setting::put('receipt_auto_print', 'always');
    Setting::put(CashDrawer::SETTING, 'cash');

    expect($this->desk->afterSale($order))->toBe(['print' => false, 'ask' => false, 'drawer' => false]);

    $this->desk->choosePrinter('bt:AA:BB:CC:DD:EE:FF');

    expect($this->desk->afterSale($order))->toBe(['print' => true, 'ask' => false, 'drawer' => true]);

    Setting::put(CashDrawer::SETTING, 'off');
    Setting::put('receipt_auto_print', 'ask');

    expect($this->desk->afterSale($order))->toBe(['print' => false, 'ask' => true, 'drawer' => false]);
});
