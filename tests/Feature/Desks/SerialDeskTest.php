<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Rishadblack\SyllooPosCore\Desks\OrdersDesk;
use Rishadblack\SyllooPosCore\Desks\SaleDesk;
use Rishadblack\SyllooPosCore\Desks\SaleRefused;
use Rishadblack\SyllooPosCore\Desks\SerialDesk;
use Rishadblack\SyllooPosCore\Jobs\PushErpJob;
use Rishadblack\SyllooPosCore\Models\Order;
use Rishadblack\SyllooPosCore\Models\OrderItem;

/*
 * Serial numbers (T4.3), WithTerminalSerials' and OrderList's rules: a serial line's quantity follows its serials, a
 * serial already on the sale is refused, the office checks each new one when online (offline: "Not checked –
 * offline"), the sale keeps them, and a sale the office refused for missing serials is fixed and sent again.
 */

beforeEach(function () {
    Queue::fake();
    readyTill();
    config(['erp.base_url' => 'https://erp.test']);
    Http::preventStrayRequests();
    $this->phone = tillProduct('Phone', 10000.0, attributes: ['code' => 'PHONE', 'is_serialize' => 1]);
});

function goOnline(): void
{
    cache()->put('connection_status', 'online');
}

function serialLine(SaleDesk $desk): array
{
    return collect($desk->lines())->firstWhere('is_serial', true);
}

it('adds a serial-numbered product as a line without serials and asks for them', function () {
    $desk = SaleDesk::forWalkIn();

    expect($desk->add($this->phone->id))->toBeNull()
        ->and($desk->askedForSerials())->toBe(serialLine($desk)['row_id'])
        ->and(serialLine($desk))->toMatchArray(['quantity' => 0, 'serials' => [], 'serial_notes' => []]);

    // Another tap keeps the same line.
    $desk->add($this->phone->id);
    expect($desk->lines())->toHaveCount(1);
});

it('takes pasted serials offline, marks them not checked, and the quantity follows them', function () {
    $desk = SaleDesk::forWalkIn();
    $desk->add($this->phone->id);
    $rowId = $desk->askedForSerials();

    expect($desk->addSerials($rowId, "SN-1\nSN-2, SN-3;SN-4\tSN-5"))->toBe([])
        ->and(serialLine($desk)['quantity'])->toBe(5)
        ->and(serialLine($desk)['serial_notes'])->toBe(array_fill(0, 5, 'Not checked – offline'));

    Http::assertNothingSent();

    $desk->removeSerial($rowId, 1);
    expect(serialLine($desk)['serials'])->toBe(['SN-1', 'SN-3', 'SN-4', 'SN-5'])
        ->and(serialLine($desk)['quantity'])->toBe(4);

    // The quantity is never set by hand.
    $desk->setQuantity($rowId, 9);
    expect(serialLine($desk)['quantity'])->toBe(4);

    $desk->removeAllSerials($rowId);
    expect(serialLine($desk)['quantity'])->toBe(0);
});

it('refuses a serial already on the sale and one too long, with the PC sentences', function () {
    $tablet = tillProduct('Tablet', 20000.0, attributes: ['is_serialize' => 1]);
    $desk = SaleDesk::forWalkIn();
    $desk->add($this->phone->id);
    $phoneRow = $desk->askedForSerials();
    $desk->addSerials($phoneRow, 'SN-1');
    $desk->add($tablet->id);
    $tabletRow = $desk->askedForSerials();

    expect($desk->addSerials($phoneRow, 'sn-1'))->toBe(['Serial sn-1 is already on this sale.'])
        ->and($desk->addSerials($tabletRow, 'SN-1'))->toBe(['Serial SN-1 is already on this sale, for Phone.'])
        ->and($desk->addSerials($tabletRow, str_repeat('X', 101)))->toBe(['Serial XXXXXXXXXXXXXXXXXXXX... is too long (at most 100 characters).'])
        ->and(serialLine($desk)['serials'])->toBe(['SN-1']);
});

it('asks the office about each new serial when online and keeps its answer as a warning', function () {
    goOnline();
    Http::fake(['*/v1/serial-check' => fn (Request $request) => Http::response(['data' => match ($request['serial']) {
        'GOOD' => ['code' => 'in_stock', 'product_match' => true],
        'SOLD' => ['code' => 'sold', 'product_match' => true],
        'OTHER' => ['code' => 'in_stock', 'product_match' => false, 'product_name' => 'Charger'],
        default => ['code' => 'unknown'],
    }])]);

    $desk = SaleDesk::forWalkIn();
    $desk->add($this->phone->id);
    $desk->addSerials($desk->askedForSerials(), "GOOD\nSOLD\nOTHER\nWHO");

    expect(serialLine($desk)['serial_notes'])->toBe([null, 'Already sold', 'Belongs to Charger', 'Not known to the office']);
    Http::assertSent(fn (Request $request) => $request['serial'] === 'GOOD' && $request['product_id'] === (string) $this->phone->id);
});

it('takes the serial unchecked when the office does not answer', function () {
    goOnline();
    Http::fake(['*/v1/serial-check' => Http::response([], 500)]);

    $desk = SaleDesk::forWalkIn();
    $desk->add($this->phone->id);
    $desk->addSerials($desk->askedForSerials(), 'SN-1');

    expect(serialLine($desk)['serial_notes'])->toBe(['Not checked – offline']);
});

it('warns when another sale of this till has the serial', function () {
    $desk = SaleDesk::forWalkIn();
    $desk->add($this->phone->id);
    $desk->addSerials($desk->askedForSerials(), 'SN-1');
    $order = $desk->complete(tillCash(), 10000.0);

    $next = SaleDesk::forWalkIn();
    $next->add($this->phone->id);
    $next->addSerials($next->askedForSerials(), 'SN-1');

    expect(serialLine($next)['serial_notes'])->toBe(["Not checked – offline · Also on sale {$order->code} (not sent yet)"]);
});

it('adds the product of a scanned serial the office knows', function () {
    goOnline();
    Http::fake(['*/v1/serial-check' => Http::response(['data' => ['code' => 'in_stock', 'product_id' => (string) $this->phone->id]])]);

    $desk = SaleDesk::forWalkIn();

    expect($desk->addScanned('IMEI12345'))->toBeNull()
        ->and($desk->askedForSerials())->toBe(serialLine($desk)['row_id'])
        ->and(serialLine($desk))->toMatchArray(['serials' => ['IMEI12345'], 'serial_notes' => [null], 'quantity' => 1])
        ->and($desk->addScanned('IMEI12345'))->toBe('Serial IMEI12345 is already on this sale.');
});

it('says an unknown code plainly when offline or when the office knows no serial', function () {
    expect(SaleDesk::forWalkIn()->addScanned('IMEI12345'))->toBe('No product has the barcode IMEI12345. Check the item, or find it by its name.');

    goOnline();
    Http::fake(['*/v1/serial-check' => Http::response(['data' => ['code' => 'unknown']])]);
    expect(SaleDesk::forWalkIn()->addScanned('IMEI12345'))->toBe('No product has the barcode IMEI12345. Check the item, or find it by its name.');
});

it('stops the sale until every serial line has its serials, then saves them on the line', function () {
    $desk = SaleDesk::forWalkIn();
    $desk->add($this->phone->id);

    expect(fn () => $desk->complete(tillCash(), 10000.0))->toThrow(SaleRefused::class, 'Scan the serial numbers of Phone: one for each unit.');

    $desk->addSerials($desk->askedForSerials(), "SN-1\nSN-2");
    $order = $desk->complete(tillCash(), 20000.0);

    expect(OrderItem::query()->where('order_id', $order->id)->first())
        ->quantity->toEqual(2)
        ->serial_tracking->toBe(['SN-1', 'SN-2']);
});

describe('fixing a sale the office refused for missing serials', function () {
    beforeEach(function () {
        $desk = SaleDesk::forWalkIn();
        $desk->add($this->phone->id);
        $desk->addSerials($desk->askedForSerials(), "SN-1\nSN-2");
        $this->order = $desk->complete(tillCash(), 20000.0);
        $this->order->forceFill(['sync_code' => Order::SYNC_CODE_SERIAL_REQUIRED, 'last_sync_at' => null])->save();
        $this->item = OrderItem::query()->where('order_id', $this->order->id)->first();
        Queue::fake();
    });

    it('says so on the Orders list', function () {
        expect(app(OrdersDesk::class)->today()[0]['state_text'])->toBe('Fix serial numbers');
    });

    it('lists the serial lines with their serials', function () {
        expect(app(SerialDesk::class)->fixItems((string) $this->order->id))->toBe([[
            'id' => (string) $this->item->id, 'name' => 'Phone', 'quantity' => 2.0, 'serials' => ['SN-1', 'SN-2'],
        ]]);
    });

    it('refuses a wrong count, a serial twice and one too long', function () {
        $desk = app(SerialDesk::class);
        $id = (string) $this->item->id;

        expect($desk->saveFix((string) $this->order->id, [$id => 'SN-1']))->toBe([$id => 'Phone needs one serial number for each unit: quantity 2, serial numbers 1.'])
            ->and($desk->saveFix((string) $this->order->id, [$id => "SN-1\nsn-1"]))->toBe([$id => 'A serial number of Phone is there twice.'])
            ->and($desk->saveFix((string) $this->order->id, [$id => "SN-1\n".str_repeat('X', 101)]))->toBe([$id => 'A serial number of Phone is too long (at most 100 characters).']);

        Queue::assertNothingPushed();
    });

    it('saves the serials and sends the sale again', function () {
        expect(app(SerialDesk::class)->saveFix((string) $this->order->id, [(string) $this->item->id => "A-1\nA-2"]))->toBe([])
            ->and($this->item->refresh()->serial_tracking)->toBe(['A-1', 'A-2'])
            ->and($this->order->refresh()->sync_code)->toBeNull()
            ->and($this->order->needsSerialFix())->toBeFalse();

        Queue::assertPushed(PushErpJob::class);
    });

    it('does nothing for a sale that does not need the fix', function () {
        $this->order->forceFill(['sync_code' => null])->save();

        expect(app(SerialDesk::class)->fixItems((string) $this->order->id))->toBe([])
            ->and(app(SerialDesk::class)->saveFix((string) $this->order->id, []))->toBe([]);
    });
});
