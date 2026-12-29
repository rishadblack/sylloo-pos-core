<?php

namespace Rishadblack\SyllooPosCore\Desks;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Rishadblack\SyllooPosCore\Models\AddonGroup;
use Rishadblack\SyllooPosCore\Models\Category;
use Rishadblack\SyllooPosCore\Models\KitchenTicket;
use Rishadblack\SyllooPosCore\Models\Order;
use Rishadblack\SyllooPosCore\Models\Product;
use Rishadblack\SyllooPosCore\Services\AuditTrail;
use Rishadblack\SyllooPosCore\Services\KitchenTickets;
use Rishadblack\SyllooPosCore\Services\ReceiptPrintService;
use Rishadblack\SyllooPosCore\Services\SalePricing;
use Rishadblack\SyllooPosCore\Support\KitchenStations;
use Rishadblack\SyllooPosCore\Support\RestaurantMode;
use Throwable;

/**
 * A restaurant's kitchen as plain values (android-pos-plan.md §5.1, §6.4, §7.3; the PC till's `WithTerminalKitchen`,
 * `WithTerminalAddons` and `WithKitchenSettings`). It names no screen and no platform.
 *
 * Add-ons and notes on a dish: the picker of its add-on groups, with their prices and limits; an add-on with a price
 * is a product on its own line under the dish (`parent_row_id`), a no-charge choice and a typed note go to the dish's
 * `kitchen_note`. Send to kitchen saves the bill and writes one ticket per station for what is new since the last
 * send, in one transaction, so a second press can not send twice ({@see KitchenTickets}); printing follows. A line the
 * kitchen already has comes off only with a reason and the `void` right (or a manager's PIN), and the kitchen gets a
 * CANCEL ticket. The kitchen list shows the tickets with Retry and Reprint. The kitchen stations and the categories
 * they cook are the ERP's ({@see KitchenStations}); this till picks a printer for each (a phone's `bt:`, `usb:` or
 * `net:` target, or none for the receipt printer); a ticket prints through the till's ReceiptPrinter with its
 * station's printer.
 */
class KitchenDesk
{
    public function __construct(protected KitchenTickets $tickets, protected TablesDesk $tables, protected HeldOrdersDesk $held) {}

    /**
     * Lines of the bill with something the kitchen does not have yet (WithTerminalKitchen::kitchen_unsent_count()).
     *
     * @param  list<array<string, mixed>>  $lines
     */
    public function unsentCount(array $lines): int
    {
        return collect($lines)
            ->filter(fn (array $line) => is_numeric($line['quantity'] ?? null) && (float) $line['quantity'] - SaleDesk::kitchenSentOf($line) > 0.000001)
            ->count();
    }

    /**
     * Send to kitchen (WithTerminalKitchen::sendToKitchen()): the bill is saved and what is new goes to its stations, in
     * one transaction. Answers the bill as the cart (with what the kitchen now has) and how many tickets were made;
     * print them next ({@see self::printWaiting()}).
     *
     * @param  array<string, mixed>  $table
     * @param  list<array<string, mixed>>  $payments
     * @return array{cart: array<string, mixed>, tickets: int}
     *
     * @throws SaleRefused
     */
    public function send(SaleDesk $sale, array $table, array $payments, ?string $cashierId): array
    {
        // Only a table's bill goes to the kitchen (WithTerminalKitchen: nothing without a table).
        if (blank($table['table_id'] ?? null)) {
            throw new SaleRefused(__('till.kitchen_needs_table'));
        }

        if ($this->unsentCount($sale->lines()) === 0) {
            throw new SaleRefused(__('till.kitchen_nothing_new'));
        }

        $bill = DB::transaction(function () use ($sale, $table, $payments, $cashierId) {
            $bill = $this->tables->save($sale, $table, $payments, $cashierId);

            return [$bill, $this->tickets->send($bill)->count()];
        });

        return ['cart' => $this->tables->resume((string) $bill[0]->id), 'tickets' => $bill[1]];
    }

    /**
     * Hold and send to kitchen: a counter order (takeaway, or dine-in without a table) is held like any held order and
     * what the kitchen does not have of it goes to its stations, in one transaction, before it is paid. Resumed, its
     * lines remember what was sent, so a later send or the payment takes only what is new. Answers the held order and
     * how many tickets were made; print them next ({@see self::printWaiting()}).
     *
     * @param  list<array<string, mixed>>  $payments
     * @return array{order: Order, tickets: int}
     *
     * @throws SaleRefused
     */
    public function holdAndSend(SaleDesk $sale, array $payments = [], ?string $cashierId = null, ?string $heldOrderId = null): array
    {
        if (! RestaurantMode::isOn() || $sale->restaurant()['table'] !== null || $sale->restaurant()['share'] !== null) {
            throw new SaleRefused(__('till.kitchen_needs_counter_order'));
        }

        if (! $sale->isEmpty() && $this->unsentCount($sale->lines()) === 0) {
            throw new SaleRefused(__('till.kitchen_nothing_new'));
        }

        return DB::transaction(function () use ($sale, $payments, $cashierId, $heldOrderId): array {
            $order = $this->held->hold($sale, $payments, $cashierId, $heldOrderId);

            return ['order' => $order, 'tickets' => $this->tickets->send($order)->count()];
        });
    }

    /**
     * What the cashier is told after a send: one station or how many.
     */
    public static function sentSentence(int $tickets): string
    {
        return $tickets === 1 ? __('till.kitchen_sent_one') : __('till.kitchen_sent_many', ['count' => $tickets]);
    }

    /**
     * Print the tickets that wait (new ones at once, failed ones once their retry time came, or all with $force).
     * Answers how many printed and the sentence when a station's printer did not take one.
     *
     * @return array{printed: int, failed: list<string>, message: ?string}
     */
    public function printWaiting(bool $force = false): array
    {
        $result = $this->tickets->printWaiting($force);

        return [...$result, 'message' => $result['failed'] === [] ? null : __('till.kitchen_not_printed', ['stations' => implode(', ', $result['failed'])])];
    }

    /**
     * Whether taking a line down to $to needs the kitchen's CANCEL ticket (and so the `void` right): the kitchen has
     * more of it than that.
     *
     * @param  array<string, mixed>  $line
     */
    public static function needsVoid(array $line, float $to): bool
    {
        $sent = SaleDesk::kitchenSentOf($line);

        return $sent > 0 && $to < $sent - 0.000001;
    }

    /**
     * Take a line the kitchen has down to a smaller quantity, 0 removes it (WithTerminalKitchen::doCancelKitchenLine()):
     * with one of SaleDesk::VOID_REASONS, after the `void` right or a manager's PIN. Its add-ons follow; the kitchen
     * gets a CANCEL ticket for what it had beyond the new quantity; the bill is saved in the same transaction and the
     * audit trail keeps it (`kitchen_cancelled`). Answers the bill as the cart; print the ticket next.
     *
     * @param  array<string, mixed>  $table
     * @param  list<array<string, mixed>>  $payments
     * @return array<string, mixed>
     *
     * @throws SaleRefused
     */
    public function takeOff(SaleDesk $sale, array $table, array $payments, string $rowId, float $to, ?string $reason, ?string $approvedBy, ?string $cashierId): array
    {
        $taken = $this->takenOff($sale->lines(), $rowId, $to, $reason);

        if ($taken === null) {
            return $this->tables->resume((string) $table['bill_id']);
        }

        $this->recordTakenOff($taken, $table['name'] ?? null, $reason, $this->billCode($table), $approvedBy, $cashierId);

        $bill = DB::transaction(function () use ($sale, $table, $payments, $cashierId, $taken) {
            $bill = $this->tables->save(SaleDesk::forContact($sale->contactId(), $taken['kept'])->withOrder($sale->order()), $table, $payments, $cashierId);
            $this->tickets->cancel($bill, $taken['cancel']);

            return $bill;
        });

        return $this->tables->resume((string) $bill->id);
    }

    /**
     * The same for a resumed held order the kitchen has ({@see self::holdAndSend()}): it stays held with what is left.
     * Its last line taken off, the held order goes: null is answered and the cart has no lines and no held order.
     *
     * @param  list<array<string, mixed>>  $payments
     * @return array<string, mixed>|null
     *
     * @throws SaleRefused
     */
    public function takeOffHeld(SaleDesk $sale, string $heldOrderId, array $payments, string $rowId, float $to, ?string $reason, ?string $approvedBy, ?string $cashierId): ?array
    {
        $order = Order::query()->heldOnly()->find($heldOrderId);

        if ($order === null) {
            throw new SaleRefused(__('till.held_not_found'));
        }

        $taken = $this->takenOff($sale->lines(), $rowId, $to, $reason);

        if ($taken === null) {
            return $this->held->resume($heldOrderId);
        }

        DB::transaction(function () use ($sale, $order, $payments, $taken, $reason, $approvedBy, $cashierId): void {
            $this->recordTakenOff($taken, null, $reason, (string) $order->getAttribute('code'), $approvedBy, $cashierId);

            if ($taken['kept'] !== []) {
                $order = $this->held->hold(
                    SaleDesk::forContact($sale->contactId(), $taken['kept'])->withOrder($sale->order())->withRestaurant($sale->restaurant()['sale_mode']),
                    $payments, $cashierId, (string) $order->id,
                );
            }

            $this->tickets->cancel($order, $taken['cancel']);

            if ($taken['kept'] === []) {
                $this->held->discard((string) $order->id);
            }
        });

        return $taken['kept'] === [] ? null : $this->held->resume($heldOrderId);
    }

    /**
     * The lines left and the CANCEL lines when a line the kitchen has comes down to $to (0 removes it); null when the
     * kitchen needs no ticket for it.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array{line: array<string, mixed>, cancelled: float, kept: list<array<string, mixed>>, cancel: list<array<string, mixed>>}|null
     *
     * @throws SaleRefused
     */
    protected function takenOff(array $lines, string $rowId, float $to, ?string $reason): ?array
    {
        if (! in_array($reason, SaleDesk::VOID_REASONS, true)) {
            throw new SaleRefused(__('till.void_reason_needed'));
        }

        $key = collect($lines)->search(fn (array $line) => (string) $line['row_id'] === $rowId);
        $to = max(0.0, round($to, 6));

        if ($key === false || ! self::needsVoid($lines[$key], $to)) {
            return null;
        }

        $line = $lines[$key];
        $cancelled = round(SaleDesk::kitchenSentOf($line) - $to, 6);
        $cancel = [$this->cancelLine($line, $cancelled)];
        $kept = [];

        foreach ($lines as $other) {
            if ((string) $other['row_id'] === $rowId) {
                if ($to > 0) {
                    $kept[] = [...$other, 'quantity' => $to, 'kitchen_sent' => $to];
                }

                continue;
            }

            // The dish's add-ons follow it, in the kitchen too (WithTerminalAddons::followDishInKitchen()).
            if (($other['parent_row_id'] ?? null) === $rowId) {
                $quantity = round($to * (float) ($other['addon_per'] ?? 1), 6);
                $sent = SaleDesk::kitchenSentOf($other);

                if ($sent > $quantity) {
                    $cancel[] = [...$this->cancelLine($other, round($sent - $quantity, 6)), 'parent_item_id' => null];
                }

                if ($to > 0) {
                    $kept[] = [...$other, 'quantity' => $quantity, 'kitchen_sent' => min($sent, $quantity)];
                }

                continue;
            }

            $kept[] = $other;
        }

        return ['line' => $line, 'cancelled' => $cancelled, 'kept' => $kept, 'cancel' => $cancel];
    }

    /**
     * @param  array{line: array<string, mixed>, cancelled: float, kept: list<array<string, mixed>>, cancel: list<array<string, mixed>>}  $taken
     */
    protected function recordTakenOff(array $taken, ?string $table, ?string $reason, ?string $code, ?string $approvedBy, ?string $cashierId): void
    {
        AuditTrail::record('kitchen_cancelled', [
            'product_id' => $taken['line']['product_id'] ?? null,
            'product' => $taken['line']['name'] ?? null,
            'quantity' => $taken['cancelled'],
            'table' => $table,
        ], $reason, $code, $approvedBy, $cashierId);
    }

    /**
     * The kitchen list: the latest tickets, those that did not print first, with their table, kind, state and error;
     * `time` is the moment (`Y-m-d H:i:s`), the screen writes it.
     *
     * @return list<array{id: string, number: int, station: string, kind: string, status: string, table: ?string, code: ?string, time: string, lines: int, attempts: int, error: ?string, on_receipt_printer: bool}>
     */
    public function list(int $limit = 50): array
    {
        return KitchenTicket::query()->with('order')
            ->orderByRaw("CASE WHEN kitchen_tickets.status = 'failed' THEN 0 WHEN kitchen_tickets.status = 'waiting' THEN 1 ELSE 2 END")
            ->latest('created_at')
            ->limit($limit)
            ->get()
            ->map(fn (KitchenTicket $ticket) => [
                'id' => (string) $ticket->id,
                'number' => (int) $ticket->number,
                'station' => (string) $ticket->station,
                'kind' => (string) $ticket->kind,
                'status' => (string) $ticket->status,
                'table' => filled($ticket->order?->table_name) ? (string) $ticket->order->table_name : null,
                'code' => filled($ticket->order?->code) ? (string) $ticket->order->code : null,
                'time' => $ticket->created_at?->format('Y-m-d H:i:s') ?? '',
                'lines' => count((array) $ticket->lines),
                'attempts' => (int) $ticket->attempts,
                'error' => filled($ticket->last_error) ? (string) $ticket->last_error : null,
                'on_receipt_printer' => (bool) $ticket->on_receipt_printer,
            ])->values()->all();
    }

    /**
     * Tickets that did not print (the warning, and the red mark of the kitchen's place in the menu).
     */
    public function problemCount(): int
    {
        return KitchenTicket::query()->failed()->count();
    }

    /**
     * Retry one ticket now. Whether it printed.
     */
    public function retry(string $ticketId): bool
    {
        $ticket = KitchenTicket::query()->unprinted()->find($ticketId);

        return $ticket !== null && $this->tickets->print($ticket);
    }

    /**
     * Print a ticket again as a new REPRINT ticket to the same station. Whether it printed (it waits otherwise).
     */
    public function reprint(string $ticketId): bool
    {
        $ticket = KitchenTicket::query()->find($ticketId);

        return $ticket !== null && $this->tickets->print($this->tickets->reprint($ticket));
    }

    /**
     * The add-on groups of a dish on the cart, with their choices, prices and limits (WithTerminalAddons::addon_picker()).
     * A product no longer on sale here is not offered.
     *
     * @return list<array{id: string, name: string, min: int, max: ?int, choices: list<array{id: string, product_id: ?string, label: string, price: ?float}>}>
     */
    public function addonPicker(SaleDesk $sale, string $rowId): array
    {
        $line = collect($sale->lines())->firstWhere('row_id', $rowId);
        $dish = $line !== null && blank($line['parent_row_id'] ?? null) ? Product::withTrashed()->find($line['product_id']) : null;

        if (! $dish) {
            return [];
        }

        $groups = AddonGroup::forProduct($dish);
        $productIds = $groups->flatMap(fn (AddonGroup $group) => array_filter(array_column($group->choices(), 'product_id')))->unique()->values()->all();
        $products = $productIds === [] ? collect() : Product::active()->whereIn('products.id', $productIds)->get()->keyBy(fn (Product $product) => (string) $product->id);
        $prices = $products->isEmpty() ? [] : app(SalePricing::class)->prices($products, $sale->contactGroupId());

        return $groups->map(fn (AddonGroup $group) => [
            'id' => (string) $group->id,
            'name' => (string) $group->name,
            'min' => (int) $group->min_choices,
            'max' => $group->max_choices !== null ? (int) $group->max_choices : null,
            'choices' => collect($group->choices())
                ->filter(fn (array $choice) => $choice['product_id'] === null || $products->has($choice['product_id']))
                ->map(fn (array $choice) => [
                    'id' => $choice['id'],
                    'product_id' => $choice['product_id'],
                    'label' => $choice['product_id'] ? (string) $products[$choice['product_id']]->name : (string) $choice['label'],
                    'price' => $choice['product_id'] ? round((float) ($prices[$choice['product_id']]['unit_with_vat'] ?? 0), 2) : null,
                ])->values()->all(),
        ])->filter(fn (array $group) => $group['choices'] !== [])->values()->all();
    }

    /**
     * What a dish already has, ticked on its picker, and the rest of its note (WithTerminalAddons::openAddonPicker()).
     *
     * @param  list<array<string, mixed>>  $groups
     * @return array{picks: array<string, list<string>>, note: string}
     */
    public function currentPicks(SaleDesk $sale, string $rowId, array $groups): array
    {
        $lines = collect($sale->lines());
        $dish = $lines->firstWhere('row_id', $rowId);
        $children = $lines->filter(fn (array $line) => ($line['parent_row_id'] ?? null) === $rowId)->pluck('product_id')->map(fn ($id) => (string) $id)->all();
        $notes = array_map('trim', explode(',', (string) ($dish['kitchen_note'] ?? '')));
        $picks = [];
        $known = [];

        foreach ($groups as $group) {
            foreach ($group['choices'] as $choice) {
                if (($choice['product_id'] && in_array($choice['product_id'], $children, true)) || (! $choice['product_id'] && in_array($choice['label'], $notes, true))) {
                    $picks[$group['id']][] = $choice['id'];
                    $known[] = $choice['label'];
                }
            }
        }

        return ['picks' => $picks, 'note' => implode(', ', array_values(array_filter(array_diff($notes, $known))))];
    }

    /**
     * A choice ticked or unticked (WithTerminalAddons::toggleAddon()): at most the group's maximum.
     *
     * @param  list<array<string, mixed>>  $groups
     * @param  array<string, list<string>>  $picks
     * @return array<string, list<string>>
     *
     * @throws SaleRefused
     */
    public function toggleAddon(array $groups, array $picks, string $groupId, string $choiceId): array
    {
        $group = collect($groups)->firstWhere('id', $groupId);

        if (! $group || ! collect($group['choices'])->contains('id', $choiceId)) {
            return $picks;
        }

        $picked = $picks[$groupId] ?? [];

        if (in_array($choiceId, $picked, true)) {
            $picks[$groupId] = array_values(array_diff($picked, [$choiceId]));

            return $picks;
        }

        if ($group['max'] !== null && count($picked) >= $group['max']) {
            throw new SaleRefused(__('till.addon_at_most', ['group' => $group['name'], 'max' => $group['max']]));
        }

        $picks[$groupId] = [...$picked, $choiceId];

        return $picks;
    }

    /**
     * Put the picked add-ons on the dish (WithTerminalAddons::confirmAddons()): each group's minimum; a line for each
     * product under the dish, at the dish's quantity; the no-charge choices and the note on the dish for the cook. Add-ons
     * the kitchen already has are not changed here. Answers the cart's lines.
     *
     * @param  array<string, list<string>>  $picks
     * @return list<array<string, mixed>>
     *
     * @throws SaleRefused
     */
    public function applyAddons(SaleDesk $sale, string $rowId, array $picks, ?string $note): array
    {
        $groups = collect($this->addonPicker($sale, $rowId));
        $lines = $sale->lines();
        $dishKey = collect($lines)->search(fn (array $line) => (string) $line['row_id'] === $rowId);

        if ($dishKey === false) {
            return $lines;
        }

        foreach ($groups as $group) {
            $count = count(array_intersect($picks[$group['id']] ?? [], array_column($group['choices'], 'id')));

            if ($count < $group['min']) {
                throw new SaleRefused(__('till.addon_at_least', ['group' => $group['name'], 'min' => $group['min']]));
            }
        }

        if (collect($lines)->contains(fn (array $line) => ($line['parent_row_id'] ?? null) === $rowId && SaleDesk::kitchenSentOf($line) > 0)) {
            throw new SaleRefused(__('till.addon_kitchen_has'));
        }

        $dish = $lines[$dishKey];
        $labels = [];
        $children = [];
        $products = Product::withTrashed()->whereIn('products.id', $groups->flatMap(fn (array $group) => array_column($group['choices'], 'product_id'))->filter()->unique()->values()->all())->get()->keyBy(fn (Product $product) => (string) $product->id);

        foreach ($groups as $group) {
            foreach ($group['choices'] as $choice) {
                if (! in_array($choice['id'], $picks[$group['id']] ?? [], true)) {
                    continue;
                }

                if ($choice['product_id'] === null) {
                    $labels[] = $choice['label'];

                    continue;
                }

                $product = $products->get($choice['product_id']);

                if ($product) {
                    $children[] = [
                        'row_id' => (string) Str::ulid(),
                        'product_id' => (string) $product->id,
                        'quantity' => is_numeric($dish['quantity'] ?? null) ? (float) $dish['quantity'] : 1,
                        'code' => $product->code,
                        'name' => (string) $product->name,
                        'unit_id' => $product->unit_id ? (string) $product->unit_id : null,
                        'parent_row_id' => $rowId,
                        'addon_per' => 1.0,
                    ];
                }
            }
        }

        if (filled(trim((string) $note))) {
            $labels[] = trim((string) $note);
        }

        $kept = [];

        foreach ($lines as $line) {
            if (($line['parent_row_id'] ?? null) === $rowId) {
                continue;
            }

            if ((string) $line['row_id'] === $rowId) {
                $line['kitchen_note'] = $labels === [] ? null : mb_substr(implode(', ', $labels), 0, 191);

                if ($line['kitchen_note'] === null) {
                    unset($line['kitchen_note']);
                }

                $kept[] = $line;
                array_push($kept, ...$children);

                continue;
            }

            $kept[] = $line;
        }

        return $kept;
    }

    /**
     * The kitchen stations from the ERP (read-only) with this till's printer of each: id, name, printer (null: the
     * receipt printer), the categories it cooks, default and order.
     *
     * @return list<array{id: string, name: string, printer: ?string, categories: list<string>, default: bool, sort: int}>
     */
    public function stations(): array
    {
        return KitchenStations::all();
    }

    /**
     * Whether a ticket that failed twice prints on the receipt printer instead.
     */
    public function fallbackToReceipt(): bool
    {
        return KitchenStations::fallbackToReceipt();
    }

    /**
     * The categories a station can cook, as id => name.
     *
     * @return array<string, string>
     */
    public function categories(): array
    {
        return Category::query()->get()->mapWithKeys(fn (Category $category) => [(string) $category->id => (string) $category->name])->sort()->all();
    }

    /**
     * This till's printer of a station (by its id): a Windows printer name or a phone target (`bt:`, `usb:`, `net:`);
     * null or blank prints it on the receipt printer. Whether the station is one of the ERP's. The station itself (name,
     * categories, default) is set in the ERP.
     */
    public function setStationPrinter(string $stationId, ?string $printer): bool
    {
        return KitchenStations::setPrinter($stationId, $printer);
    }

    public function setFallbackToReceipt(bool $on): void
    {
        KitchenStations::setFallbackToReceipt($on);
    }

    /**
     * A sample ticket to one station's printer, by the station's id (WithKitchenSettings::testKitchenPrint()). Whether
     * the printer took it.
     */
    public function testPrint(string $stationId): bool
    {
        $station = collect($this->stations())->firstWhere('id', $stationId);

        if ($station === null) {
            return false;
        }

        $ticket = new KitchenTicket([
            'number' => 1,
            'station' => $station['name'],
            'kind' => KitchenTicket::KIND_NEW,
            'lines' => [['item_id' => 'a', 'name' => 'Test dish', 'quantity' => 2, 'note' => 'This is a test ticket']],
        ]);
        $ticket->created_at = now();
        $ticket->setRelation('order', new Order(['code' => 'TEST', 'table_name' => 'Table 1', 'sale_mode' => 'dine-in', 'guest_count' => 2]));

        try {
            app(ReceiptPrintService::class)->sendHtml($this->tickets->render($ticket), $station['printer']);
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    /**
     * A table's bill cleared, or a held order discarded, while the kitchen has some of it
     * (WithTerminalKitchen::cancelKitchenOfBill(), DraftOrderList::discard()): a CANCEL
     * ticket for every line the kitchen has, kept in the audit trail (`kitchen_cancelled`). Call it before the bill
     * goes ({@see TablesDesk::discard()}, {@see HeldOrdersDesk::discard()}), then print. Answers how many lines were cancelled.
     */
    public function cancelBill(string $billId, ?string $cashierId = null): int
    {
        $bill = Order::query()->draft()->find($billId);

        if ($bill === null) {
            return 0;
        }

        $lines = $bill->orderItem()->where('order_items.kitchen_sent_quantity', '>', 0)->get()
            ->map(fn ($item) => ['item_id' => (string) $item->id, 'product_id' => (string) $item->product_id, 'name' => (string) $item->name, 'quantity' => (float) $item->kitchen_sent_quantity, 'note' => $item->kitchen_note])
            ->all();

        if ($lines === []) {
            return 0;
        }

        $this->tickets->cancel($bill, $lines);
        AuditTrail::record('kitchen_cancelled', ['lines' => count($lines), 'table' => $bill->table_name], orderCode: $bill->code, userId: $cashierId);

        return count($lines);
    }

    /**
     * The number of the table's bill, for the audit trail.
     *
     * @param  array<string, mixed>  $table
     */
    protected function billCode(array $table): ?string
    {
        $code = filled($table['bill_id'] ?? null) ? Order::query()->whereKey($table['bill_id'])->value('code') : null;

        return filled($code) ? (string) $code : null;
    }

    /**
     * A CANCEL ticket's line (WithTerminalKitchen::kitchenCancelLine()).
     *
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    protected function cancelLine(array $line, float $quantity): array
    {
        return [
            'item_id' => null,
            'product_id' => (string) $line['product_id'],
            'name' => (string) ($line['name'] ?? ''),
            'quantity' => $quantity,
            'note' => $line['kitchen_note'] ?? null,
        ];
    }
}
