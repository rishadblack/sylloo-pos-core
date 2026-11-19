<?php

use Illuminate\Support\Facades\Queue;
use Rishadblack\SyllooPosCore\Desks\SaleDesk;
use Rishadblack\SyllooPosCore\Desks\SaleRefused;
use Rishadblack\SyllooPosCore\Models\AuditLog;
use Rishadblack\SyllooPosCore\Models\User;
use Rishadblack\SyllooPosCore\Services\OrderCalculator;

/*
 * The order extras on the sale desk (T4.4, the PC's Terminal): the order discount (an amount or a percent, within the
 * cashier's own limit or approved by a manager for exactly that discount, kept in the audit trail), the additional
 * charge with what it is for, and the order note, all saved with the sale.
 */

beforeEach(function () {
    Queue::fake();
    readyTill();
    $this->cashier = User::factory()->create(['max_discount_percent' => 5]);
    $this->rice = tillProduct('Rice', 1000.0);
});

function extrasDesk(float $quantity = 1): SaleDesk
{
    $desk = SaleDesk::forWalkIn();
    $desk->add(test()->rice->id);
    $desk->setQuantity($desk->lines()[0]['row_id'], $quantity);

    return $desk;
}

it('takes an amount or a percent off the order, worked out like the PC till', function () {
    $desk = extrasDesk();
    $desk->setDiscount('50', (string) $this->cashier->id);

    expect($desk->totals()['total_discount'])->toBe(50.0)
        ->and($desk->totals()['total_with_vat_subtotal'])->toBe(950.0)
        ->and($desk->amounts())->toEqual(app(OrderCalculator::class)->calculate([['quantity' => 1.0, 'price' => 1000.0, 'vat_type' => null, 'vat_percentage' => 0.0]], '50', 0.0));

    // Bangla digits too.
    $desk->setDiscount('৫%', (string) $this->cashier->id);
    expect($desk->totals()['total_discount'])->toBe(50.0)
        ->and($desk->order()['discount'])->toBe('5%');

    $order = $desk->complete(tillCash(), 950, (string) $this->cashier->id);

    expect($order->discount)->toBe('5%')
        ->and((float) $order->discount_amount)->toBe(50.0)
        ->and((float) $order->net_amount)->toBe(950.0)
        ->and($order->discount_approved_by)->toBeNull()
        ->and(AuditLog::query()->count())->toBe(0);
});

it('refuses a discount that is no amount or percent, or out of range, with the PC sentences', function () {
    $desk = extrasDesk();

    expect($desk->discountProblem('abc'))->toBe(__('till.discount_format'))
        ->and($desk->discountProblem('120%'))->toBe(__('till.discount_percent_range'))
        ->and($desk->discountProblem('2000'))->toBe(__('till.discount_amount_range', ['subtotal' => numberFormat(1000, true)]))
        ->and($desk->discountProblem(''))->toBeNull()
        ->and(fn () => $desk->setDiscount('abc', (string) $this->cashier->id))->toThrow(SaleRefused::class, __('till.discount_format'));
});

it('asks a manager over the cashier\'s limit and keeps the approval for exactly that discount', function () {
    $desk = extrasDesk();
    $cashierId = (string) $this->cashier->id;

    expect($desk->discountNeedsApproval('10%', $cashierId))->toBe(10.0)
        ->and($desk->discountNeedsApproval('5%', $cashierId))->toBeNull()
        ->and(fn () => $desk->setDiscount('10%', $cashierId))->toThrow(SaleRefused::class, __('till.discount_over_limit', ['limit' => 5]));

    $desk->setDiscount('100', $cashierId, 'mgr-1');

    $audit = AuditLog::query()->sole();

    expect($audit->action)->toBe('order_discount')
        ->and($audit->approved_by)->toBe('mgr-1')
        ->and((string) $audit->user_id)->toBe($cashierId)
        ->and($desk->discountNeedsApproval('100', $cashierId))->toBeNull()
        ->and($desk->discountNeedsApproval('150', $cashierId))->toBe(15.0);

    // The order extras go with the face and come back.
    $order = SaleDesk::forWalkIn($desk->lines())->withOrder($desk->order())->complete(tillCash(), 900, $cashierId);

    expect($order->discount)->toBe('100')
        ->and($order->discount_approved_by)->toBe('mgr-1')
        ->and((float) $order->discount_amount)->toBe(100.0);
});

it('asks again when an approved amount grew to a larger share of a smaller cart', function () {
    $desk = extrasDesk(2);
    $cashierId = (string) $this->cashier->id;
    $desk->setDiscount('200', $cashierId, 'mgr-1');

    $desk->setQuantity($desk->lines()[0]['row_id'], 1);

    expect($desk->discountNeedsApproval('200', $cashierId))->toBe(20.0)
        ->and(fn () => $desk->complete(tillCash(), 800, $cashierId))->toThrow(SaleRefused::class, __('till.discount_over_limit', ['limit' => 5]));
});

it('says a cashier without a limit may give no discount, and takes the discount off with an empty one', function () {
    $this->cashier->forceFill(['max_discount_percent' => 0])->save();
    $desk = extrasDesk();

    expect($desk->discountError('1%', (string) $this->cashier->id))->toBe(__('till.discount_not_allowed'));

    $desk->setDiscount('100', (string) $this->cashier->id, 'mgr-1');
    $desk->setDiscount('', (string) $this->cashier->id);

    expect($desk->order()['discount'])->toBeNull()
        ->and($desk->order()['discount_approved_by'])->toBeNull()
        ->and($desk->totals()['total_discount'])->toBe(0.0);
});

it('adds the additional charge and the note to the sale', function () {
    $desk = extrasDesk();
    $desk->setCharge('60', 'Home delivery');
    $desk->setNote('  Ring the bell twice  ');

    expect($desk->totals()['total_additional_charge'])->toBe(60.0)
        ->and($desk->totals()['total_with_vat_subtotal'])->toBe(1060.0);

    $order = $desk->complete(tillCash(), 1100, (string) $this->cashier->id);

    expect((float) $order->additional_charge)->toBe(60.0)
        ->and($order->additional_charge_details)->toBe('Home delivery')
        ->and($order->note)->toBe('Ring the bell twice')
        ->and((float) $order->pay_change_amount)->toBe(40.0);
});

it('refuses a charge that is no amount or below zero, and takes it off when empty', function () {
    $desk = extrasDesk();

    expect(fn () => $desk->setCharge('ten'))->toThrow(SaleRefused::class, __('till.charge_number'))
        ->and(fn () => $desk->setCharge('-5'))->toThrow(SaleRefused::class, __('till.charge_not_negative'));

    $desk->setCharge('60', 'Delivery');
    $desk->setCharge('', '');

    expect($desk->order()['additional_charge'])->toBeNull()
        ->and($desk->order()['additional_charge_details'])->toBeNull();
});
