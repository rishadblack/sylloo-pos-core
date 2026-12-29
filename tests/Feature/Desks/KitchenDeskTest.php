<?php

use Illuminate\Support\Facades\Queue;
use Rishadblack\SyllooPosCore\Contracts\ReceiptPrinter;
use Rishadblack\SyllooPosCore\Desks\HeldOrdersDesk;
use Rishadblack\SyllooPosCore\Desks\KitchenDesk;
use Rishadblack\SyllooPosCore\Desks\SaleDesk;
use Rishadblack\SyllooPosCore\Desks\SaleRefused;
use Rishadblack\SyllooPosCore\Desks\TablesDesk;
use Rishadblack\SyllooPosCore\Models\AddonGroup;
use Rishadblack\SyllooPosCore\Models\AuditLog;
use Rishadblack\SyllooPosCore\Models\Category;
use Rishadblack\SyllooPosCore\Models\KitchenStation;
use Rishadblack\SyllooPosCore\Models\KitchenTicket;
use Rishadblack\SyllooPosCore\Models\Order;
use Rishadblack\SyllooPosCore\Models\Setting;
use Rishadblack\SyllooPosCore\Services\TerminalProfile;
use Rishadblack\SyllooPosCore\Support\KitchenStations;

/*
 * The Kitchen desk (T5.1, the PC's WithTerminalKitchen, WithTerminalAddons and WithKitchenSettings): send to kitchen
 * (only what is new, one ticket per station), printing on each station's printer with Retry and Reprint, taking off a
 * line the kitchen has with a reason (a CANCEL ticket), add-ons and notes on a dish, and the stations.
 */

/**
 * A kitchen printer that keeps what it printed and can be switched off.
 */
function kitchenPrinter(): object
{
    $printer = new class implements ReceiptPrinter
    {
        /** @var list<array{html: string, printer: ?string}> */
        public array $printed = [];

        public bool $off = false;

        public function print(string $html, ?string $printer, array $settings): void
        {
            if ($this->off) {
                throw new RuntimeException('The printer did not answer.');
            }

            $this->printed[] = ['html' => $html, 'printer' => $printer];
        }

        public function printers(): array
        {
            return [];
        }
    };

    app()->instance(ReceiptPrinter::class, $printer);

    return $printer;
}

beforeEach(function () {
    Queue::fake();
    readyTill();
    restaurantOn();
    $this->printer = kitchenPrinter();
    $this->desk = app(KitchenDesk::class);
    $this->tables = app(TablesDesk::class);
    $this->drinks = Category::query()->create(['name' => ['en' => 'Drinks'], 'status' => 1]);
    $this->rice = tillProduct('Fried rice', 200.0);
    $this->tea = tillProduct('Tea', 50.0, attributes: ['category_ids' => [(string) $this->drinks->id]]);
    $this->table = diningTable('T1');
    $this->kitchen = kitchenStation('Kitchen', default: true, printer: 'bt:AA:BB:CC:DD:EE:01');
    $this->bar = kitchenStation('Bar', sort: 1, categoryIds: [(string) $this->drinks->id], printer: 'net:192.168.1.60');
    KitchenStations::setFallbackToReceipt(false);
});

/**
 * The open bill of T1 with these products (one each).
 *
 * @return array<string, mixed>
 */
function kitchenBill(array $products): array
{
    $sale = SaleDesk::forWalkIn();

    foreach ($products as $product) {
        $sale->add((string) $product->id);
    }

    return app(TablesDesk::class)->open((string) test()->table->id, ['lines' => $sale->lines()], null);
}

it('sends what is new to each station, counts it as sent and prints on the station printer', function () {
    $bill = kitchenBill([$this->rice, $this->tea]);

    expect($this->desk->unsentCount($bill['lines']))->toBe(2);

    $sent = $this->desk->send(SaleDesk::forWalkIn($bill['lines']), $bill['table'], [], null);

    expect($sent['tickets'])->toBe(2)
        ->and($this->desk->unsentCount($sent['cart']['lines']))->toBe(0)
        ->and(collect($sent['cart']['lines'])->pluck('kitchen_sent')->all())->toBe([1.0, 1.0])
        ->and(fn () => $this->desk->send(SaleDesk::forWalkIn($sent['cart']['lines']), $sent['cart']['table'], [], null))->toThrow(SaleRefused::class, __('till.kitchen_nothing_new'));

    $printed = $this->desk->printWaiting();

    expect($printed['printed'])->toBe(2)
        ->and($printed['message'])->toBeNull()
        ->and(collect($this->printer->printed)->pluck('printer')->sort()->values()->all())->toBe(['bt:AA:BB:CC:DD:EE:01', 'net:192.168.1.60']);

    // One more rice: only that goes.
    $sale = SaleDesk::forWalkIn($sent['cart']['lines']);
    $sale->change($sale->lines()[0]['row_id'], 1);
    $this->desk->send($sale, $sent['cart']['table'], [], null);

    expect(KitchenTicket::query()->latest('number')->first()->lines[0])->toMatchArray(['name' => 'Fried rice', 'quantity' => 1.0]);
});

it('keeps a ticket the printer did not take, with Retry and Reprint from the kitchen list', function () {
    $bill = kitchenBill([$this->rice]);
    $this->desk->send(SaleDesk::forWalkIn($bill['lines']), $bill['table'], [], null);
    $this->printer->off = true;

    $result = $this->desk->printWaiting();
    $ticket = KitchenTicket::query()->first();

    expect($result['failed'])->toBe(['Kitchen'])
        ->and($result['message'])->toBe(__('till.kitchen_not_printed', ['stations' => 'Kitchen']))
        ->and($this->desk->problemCount())->toBe(1)
        ->and($this->desk->list()[0])->toMatchArray(['status' => 'failed', 'station' => 'Kitchen', 'table' => 'T1']);

    $this->printer->off = false;

    expect($this->desk->retry((string) $ticket->id))->toBeTrue()
        ->and($this->desk->problemCount())->toBe(0)
        ->and($this->desk->reprint((string) $ticket->id))->toBeTrue()
        ->and(KitchenTicket::query()->where('kind', KitchenTicket::KIND_REPRINT)->count())->toBe(1);
});

it('takes a line the kitchen has off only through the kitchen, with a reason and a CANCEL ticket', function () {
    $bill = kitchenBill([$this->rice, $this->tea]);
    $sent = $this->desk->send(SaleDesk::forWalkIn($bill['lines']), $bill['table'], [], null)['cart'];
    $riceRow = $sent['lines'][0]['row_id'];

    // The sale desk leaves it alone.
    $sale = SaleDesk::forWalkIn($sent['lines']);
    $sale->remove($riceRow);
    $sale->setQuantity($riceRow, 0.5);
    expect($sale->lines())->toHaveCount(2)
        ->and($sale->lines()[0]['quantity'])->toBe(1.0)
        ->and($sale->removeWithReason($riceRow, 'Other'))->toBe(__('till.kitchen_void_needed'))
        ->and(KitchenDesk::needsVoid($sent['lines'][0], 0))->toBeTrue()
        ->and(fn () => $this->desk->takeOff($sale, $sent['table'], [], $riceRow, 0, null, null, null))->toThrow(SaleRefused::class);

    $after = $this->desk->takeOff($sale, $sent['table'], [], $riceRow, 0, 'Customer changed their mind', 'mgr-1', null);

    expect(collect($after['lines'])->pluck('name')->all())->toBe(['Tea'])
        ->and(KitchenTicket::query()->where('kind', KitchenTicket::KIND_CANCEL)->first()->lines[0])->toMatchArray(['name' => 'Fried rice', 'quantity' => 1.0])
        ->and(AuditLog::query()->where('action', 'kitchen_cancelled')->first())->approved_by->toBe('mgr-1')
        ->and(AuditLog::query()->where('action', 'kitchen_cancelled')->first()->order_code)->toBe(Order::query()->find($sent['table']['bill_id'])->code);
});

it('sends nothing to the kitchen without a table', function () {
    $sale = SaleDesk::forWalkIn();
    $sale->add((string) $this->rice->id);

    expect(fn () => $this->desk->send($sale, ['table_id' => null, 'bill_id' => null], [], null))->toThrow(SaleRefused::class, __('till.kitchen_needs_table'))
        ->and(KitchenTicket::query()->count())->toBe(0);
});

it('cancels in the kitchen everything it has of a bill that is cleared', function () {
    $bill = kitchenBill([$this->rice, $this->tea]);
    $sent = $this->desk->send(SaleDesk::forWalkIn($bill['lines']), $bill['table'], [], null)['cart'];
    $code = Order::query()->find($sent['table']['bill_id'])->code;

    expect($this->desk->cancelBill((string) $sent['table']['bill_id']))->toBe(2)
        ->and(KitchenTicket::query()->where('kind', KitchenTicket::KIND_CANCEL)->count())->toBe(2)
        ->and(AuditLog::query()->where('action', 'kitchen_cancelled')->first())->order_code->toBe($code)
        ->and($this->desk->cancelBill('no-such-bill'))->toBe(0);
});

it('asks for the add-ons of a dish: its own line, priced add-ons under it, choices and a note for the cook', function () {
    $cheese = tillProduct('Extra cheese', 30.0);
    AddonGroup::query()->create(['name' => 'Toppings', 'min_choices' => 1, 'max_choices' => 1, 'status' => 1, 'product_ids' => [(string) $this->rice->id], 'items' => [
        ['id' => 'c1', 'product_id' => (string) $cheese->id],
        ['id' => 'c2', 'label' => 'No onion'],
    ]]);

    $sale = SaleDesk::forWalkIn();
    $sale->add((string) $this->rice->id);
    $sale->add((string) $this->rice->id);
    $rowId = $sale->askedForAddons();
    $groups = $this->desk->addonPicker($sale, $rowId);

    expect($sale->lines())->toHaveCount(2)
        ->and($groups[0]['choices'])->toHaveCount(2)
        ->and($groups[0]['choices'][0])->toMatchArray(['label' => 'Extra cheese', 'price' => 30.0]);

    $picks = $this->desk->toggleAddon($groups, [], $groups[0]['id'], 'c1');
    expect(fn () => $this->desk->toggleAddon($groups, $picks, $groups[0]['id'], 'c2'))->toThrow(SaleRefused::class, __('till.addon_at_most', ['group' => 'Toppings', 'max' => 1]))
        ->and(fn () => $this->desk->applyAddons($sale, $rowId, [], null))->toThrow(SaleRefused::class, __('till.addon_at_least', ['group' => 'Toppings', 'min' => 1]));

    $lines = $this->desk->applyAddons($sale, $rowId, $picks, 'Less spicy');
    $dish = SaleDesk::forWalkIn($lines);
    $dish->setQuantity($rowId, 2);

    expect($lines)->toHaveCount(3)
        ->and($lines[1]['kitchen_note'])->toBe('Less spicy')
        ->and($lines[2])->toMatchArray(['name' => 'Extra cheese', 'parent_row_id' => $rowId])
        ->and($dish->lines()[2]['quantity'])->toBe(2.0)
        ->and($this->desk->currentPicks($dish, $rowId, $groups))->toBe(['picks' => [$groups[0]['id'] => ['c1']], 'note' => 'Less spicy']);

    // Kept on the bill with the add-on under its dish.
    $bill = $this->tables->open((string) $this->table->id, ['lines' => $dish->lines()], null);
    $saved = Order::query()->find($bill['table']['bill_id'])->orderItem->keyBy('name');

    expect((string) $saved['Extra cheese']->parent_item_id)->toBe((string) $saved['Fried rice']->id)
        ->and(collect($bill['lines'])->firstWhere('name', 'Extra cheese')['parent_row_id'])->not->toBeNull();

    // The dish goes with its add-ons.
    $dish->remove($rowId);
    expect(collect($dish->lines())->pluck('name')->all())->toBe(['Fried rice']);
});

it('lists the ERP\'s stations with this till\'s printer of each, and test-prints one', function () {
    $barId = (string) $this->bar->id;

    expect($this->desk->stations()[1])->toBe(['id' => $barId, 'name' => 'Bar', 'printer' => 'net:192.168.1.60', 'categories' => [(string) $this->drinks->id], 'default' => false, 'sort' => 1])
        ->and($this->desk->stations()[0]['default'])->toBeTrue()
        ->and($this->desk->setStationPrinter($barId, ' usb:04b8:0202 '))->toBeTrue()
        ->and($this->desk->setStationPrinter('no-such-station', 'usb:1'))->toBeFalse()
        ->and($this->desk->stations()[1]['printer'])->toBe('usb:04b8:0202')
        ->and($this->desk->fallbackToReceipt())->toBeFalse()
        ->and($this->desk->testPrint($barId))->toBeTrue()
        ->and($this->desk->testPrint('no-such-station'))->toBeFalse()
        ->and($this->printer->printed[0]['printer'])->toBe('usb:04b8:0202');

    // No printer here: the station prints on the receipt printer, its tickets keep the station's name.
    $this->desk->setStationPrinter($barId, null);
    $this->desk->setFallbackToReceipt(true);

    expect(KitchenStations::stationFor($this->tea))->toBe(['name' => 'Bar', 'printer' => null])
        ->and(KitchenStations::printers())->toBe([(string) $this->kitchen->id => 'bt:AA:BB:CC:DD:EE:01'])
        ->and($this->desk->fallbackToReceipt())->toBeTrue();
});

it('prints every ticket on the receipt printer, headed Kitchen, while the ERP sent no station', function () {
    KitchenStation::query()->delete();
    $bill = kitchenBill([$this->rice]);
    $this->desk->send(SaleDesk::forWalkIn($bill['lines']), $bill['table'], [], null);
    $this->desk->printWaiting();

    expect(KitchenTicket::query()->first()->station)->toBe(KitchenStations::RECEIPT_STATION)
        ->and($this->printer->printed[0]['printer'])->toBeNull();
});

/**
 * A takeaway order with these products (one each), not held yet.
 */
function counterOrder(array $products): SaleDesk
{
    $sale = SaleDesk::forWalkIn();

    foreach ($products as $product) {
        $sale->add((string) $product->id);
    }

    return $sale->withRestaurant('takeaway');
}

it('holds a counter order and sends it to the kitchen before it is paid, then only what is new', function () {
    $sent = $this->desk->holdAndSend(counterOrder([$this->rice, $this->tea]));
    $id = (string) $sent['order']->id;
    $held = app(HeldOrdersDesk::class);

    expect($sent['tickets'])->toBe(2)
        ->and(Order::query()->heldOnly()->count())->toBe(1)
        ->and($held->list()[0]['in_kitchen'])->toBeTrue()
        ->and(KitchenTicket::query()->first()->order_id)->toBe($id);

    $cart = $held->resume($id);
    expect($cart['sale_mode'])->toBe('takeaway')
        ->and($this->desk->unsentCount($cart['lines']))->toBe(0)
        ->and(fn () => $this->desk->holdAndSend(SaleDesk::forWalkIn($cart['lines']), [], null, $id))->toThrow(SaleRefused::class, __('till.kitchen_nothing_new'));

    $sale = SaleDesk::forWalkIn($cart['lines']);
    $sale->change($cart['lines'][0]['row_id'], 1);
    $this->desk->holdAndSend($sale, [], null, $id);

    expect(Order::query()->heldOnly()->count())->toBe(1)
        ->and(KitchenTicket::query()->count())->toBe(3)
        ->and(KitchenTicket::query()->latest('number')->first()->lines[0])->toMatchArray(['name' => 'Fried rice', 'quantity' => 1.0]);
});

it('prints nothing for a plain hold, and holds nothing for the kitchen in a shop or on a table', function () {
    app(HeldOrdersDesk::class)->hold(counterOrder([$this->rice]));
    expect(KitchenTicket::query()->count())->toBe(0)
        ->and(app(HeldOrdersDesk::class)->list()[0]['in_kitchen'])->toBeFalse();

    $bill = kitchenBill([$this->tea]);
    expect(fn () => $this->desk->holdAndSend(SaleDesk::forWalkIn($bill['lines'])->withRestaurant('dine-in', $bill['table'])))->toThrow(SaleRefused::class);

    Setting::put(TerminalProfile::SETTING, json_encode(['features' => ['restaurant' => false]]));
    expect(fn () => $this->desk->holdAndSend(counterOrder([$this->rice])))->toThrow(SaleRefused::class)
        ->and(KitchenTicket::query()->count())->toBe(0);
});

it('takes a sent line off a held order with a CANCEL ticket, and drops the held order with its last line', function () {
    $sent = $this->desk->holdAndSend(counterOrder([$this->rice, $this->tea]));
    $id = (string) $sent['order']->id;
    $cart = app(HeldOrdersDesk::class)->resume($id);
    $sale = SaleDesk::forWalkIn($cart['lines'])->withRestaurant($cart['sale_mode']);

    expect(fn () => $this->desk->takeOffHeld($sale, $id, [], $cart['lines'][0]['row_id'], 0, null, null, null))->toThrow(SaleRefused::class);

    $after = $this->desk->takeOffHeld($sale, $id, [], $cart['lines'][0]['row_id'], 0, 'Customer changed their mind', 'mgr-1', null);
    $audit = AuditLog::query()->where('action', 'kitchen_cancelled')->first();

    expect(collect($after['lines'])->pluck('name')->all())->toBe(['Tea'])
        ->and($after['sale_mode'])->toBe('takeaway')
        ->and($audit->approved_by)->toBe('mgr-1')
        ->and($audit->order_code)->toBe($sent['order']->code)
        ->and(KitchenTicket::query()->where('kind', KitchenTicket::KIND_CANCEL)->count())->toBe(1);

    $last = $this->desk->takeOffHeld(SaleDesk::forWalkIn($after['lines']), $id, [], $after['lines'][0]['row_id'], 0, 'Customer changed their mind', null, null);

    expect($last)->toBeNull()
        ->and(Order::query()->heldOnly()->count())->toBe(0)
        ->and(KitchenTicket::query()->where('kind', KitchenTicket::KIND_CANCEL)->count())->toBe(2)
        ->and(KitchenTicket::query()->latest('number')->first()->order->code)->toBe($sent['order']->code);
});

it('cancels in the kitchen what it has of a held order that is discarded', function () {
    $id = (string) $this->desk->holdAndSend(counterOrder([$this->rice, $this->tea]))['order']->id;

    expect($this->desk->cancelBill($id))->toBe(2)
        ->and(app(HeldOrdersDesk::class)->discard($id))->toBeTrue()
        ->and(KitchenTicket::query()->where('kind', KitchenTicket::KIND_CANCEL)->count())->toBe(2);
});

it('makes the held order itself the sale when it is paid, with its number and what the kitchen has', function () {
    $held = $this->desk->holdAndSend(counterOrder([$this->rice]))['order'];
    $cart = app(HeldOrdersDesk::class)->resume((string) $held->id);

    $sale = SaleDesk::forWalkIn($cart['lines'])->withHeldOrder($cart['held_order_id'])->complete(tillCash(), 200.0, null);
    app(HeldOrdersDesk::class)->finish($cart['held_order_id']);

    expect((string) $sale->id)->toBe((string) $held->id)
        ->and($sale->code)->toBe($held->code)
        ->and($sale->fresh()->isDraft())->toBeFalse()
        ->and((float) $sale->orderItem()->sole()->kitchen_sent_quantity)->toBe(1.0)
        ->and(Order::query()->heldOnly()->count())->toBe(0);
});
