<?php

namespace Rishadblack\SyllooPosCore\Desks;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Rishadblack\SyllooPosCore\Actions\CompleteSale;
use Rishadblack\SyllooPosCore\Models\DiningTable;
use Rishadblack\SyllooPosCore\Models\Order;
use Rishadblack\SyllooPosCore\Services\AuditTrail;
use Rishadblack\SyllooPosCore\Services\TableBills;
use Rishadblack\SyllooPosCore\Support\RestaurantMode;

/**
 * A restaurant's tables as plain values (android-pos-plan.md §5.1, §6.4; the PC till's `WithTerminalRestaurant` and
 * `WithTerminalTables`): the table tiles by area with their state, opening a table's bill, leaving it, moving it to a
 * free table or joining it into another table's bill, and the business's service charge. It names no screen and no
 * platform.
 *
 * An open bill is kept the PC's way: a draft order with a table (Order::STATUS_DRAFT, `dining_table_id`), on this till
 * only until it is paid, never uploaded (TableBills). The cart is the bill while the cashier is on the table; leaving
 * it saves the bill ({@see self::leave()}); paying it saves the bill itself as the sale (Actions\CompleteSale). A face
 * keeps the table it is on as `table`: `bill_id`, `table_id`, `name`, `opened_by`, `opened_at`, `guest_count` and
 * `service_charge_edited` (the cashier typed their own charge, so the service charge leaves it alone).
 *
 * With the switch off no table opens; bills already open can still be worked and paid.
 */
class TablesDesk
{
    public const DINE_IN = 'dine-in';

    public const TAKEAWAY = 'takeaway';

    /** How the service charge is named on the bill and the receipt (WithTerminalTables::SERVICE_CHARGE_LABEL). */
    public const SERVICE_CHARGE_LABEL = 'Service charge';

    public function __construct(protected TableBills $bills, protected HeldOrdersDesk $held) {}

    /**
     * Whether this till works for a restaurant (RestaurantMode).
     */
    public function isOn(): bool
    {
        return RestaurantMode::isOn();
    }

    /**
     * Whether the tables show: restaurant mode is on, or bills are still open from before it was turned off.
     */
    public function visible(): bool
    {
        return $this->isOn() || Order::query()->tableBill()->exists();
    }

    /**
     * The table tiles by area (TableBills::tiles()): free, or busy with the bill's number, total, items and how many
     * minutes it has been open; red when a kitchen ticket of it did not print. A bill whose table was removed in the
     * office shows in the area without a name. With the switch off only tables with a bill show.
     *
     * @return list<array{area: string, tiles: list<array{id: string, name: string, seats: ?int, busy: bool, bill_id: ?string, code: ?string, total: float, items: int, minutes: ?int, opened_by: ?string, kitchen_failed: bool}>}>
     */
    public function areas(): array
    {
        return $this->bills->tiles($this->isOn())
            ->map(fn (array $tiles, string $area) => ['area' => $area, 'tiles' => array_map(fn (array $tile) => $this->tile($tile), $tiles)])
            ->values()
            ->all();
    }

    /**
     * Open tables: how many and what they come to.
     *
     * @return array{count: int, amount: float}
     */
    public function totals(): array
    {
        return $this->bills->totals();
    }

    /**
     * A tap on a table (WithTerminalTables::openTable()): a busy table's bill comes back as the cart; a free table
     * opens, taking what is in the cart with it, and is saved at once. The table being worked on is left first by the
     * face ({@see self::leave()}). Another customer's order in the cart can go to a free table, never into a bill.
     *
     * @param  array{lines?: list<array<string, mixed>>, customer_id?: ?string, order?: array<string, mixed>, payments?: list<array<string, mixed>>, exchange_return_id?: ?string, share?: ?array<string, mixed>}  $cart
     * @return array<string, mixed> the table's cart ({@see self::resume()})
     *
     * @throws SaleRefused
     */
    public function open(string $tableId, array $cart, ?string $cashierId): array
    {
        if (filled($cart['exchange_return_id'] ?? null)) {
            throw new SaleRefused(__('till.table_finish_exchange'));
        }

        if (! empty($cart['share'])) {
            throw new SaleRefused(__('till.table_finish_share'));
        }

        $bill = $this->bills->billOn($tableId);
        $table = DiningTable::query()->find($tableId);

        if (! $bill && (! $table || ! $this->isOn())) {
            throw new SaleRefused(__('till.table_cannot_open'));
        }

        if ($bill) {
            if (! empty($cart['lines'])) {
                throw new SaleRefused(__('till.table_finish_cart_first'));
            }

            return $this->resume((string) $bill->id);
        }

        $opened = $this->save(
            SaleDesk::forContact($cart['customer_id'] ?? null, array_values($cart['lines'] ?? []))->withOrder((array) ($cart['order'] ?? [])),
            [
                'bill_id' => null,
                'table_id' => (string) $table->id,
                'name' => (string) $table->name,
                'opened_by' => blank($cashierId) ? null : $cashierId,
                'opened_at' => now()->toDateTimeString(),
                'guest_count' => null,
                'service_charge_edited' => false,
            ],
            array_values($cart['payments'] ?? []),
            $cashierId,
        );

        // Fresh from the database, so every later save keeps the same bill.
        return $this->resume((string) $opened->id);
    }

    /**
     * A table's bill as the cart (WithTerminalDraft::resumeDraft() with WithTerminalTables::resumeTableFields()): its
     * lines with what the kitchen has and their add-ons, customer, order extras and part payments, dine-in, and the
     * table. A charge that is not the business's service charge was typed by the cashier.
     *
     * @return array{code: string, customer_id: ?string, lines: list<array<string, mixed>>, order: array<string, mixed>, payments: list<array<string, mixed>>, sale_mode: string, table: array<string, mixed>}
     *
     * @throws SaleRefused
     */
    public function resume(string $billId): array
    {
        $bill = Order::query()->tableBill()->find($billId);

        if ($bill === null) {
            throw new SaleRefused(__('till.table_bill_gone'));
        }

        $cart = $this->held->cartOf($bill);
        unset($cart['held_order_id']);

        return [
            ...$cart,
            'sale_mode' => self::DINE_IN,
            'table' => [
                'bill_id' => (string) $bill->id,
                'table_id' => (string) $bill->dining_table_id,
                'name' => (string) $bill->table_name,
                'opened_by' => filled($bill->opened_by) ? (string) $bill->opened_by : null,
                'opened_at' => $bill->opened_at?->toDateTimeString(),
                'guest_count' => $bill->guest_count !== null ? (int) $bill->guest_count : null,
                'service_charge_edited' => (float) $bill->additional_charge > 0 && ! str_starts_with((string) $bill->additional_charge_details, self::SERVICE_CHARGE_LABEL),
            ],
        ];
    }

    /**
     * Save the bill as it stands (WithTerminalTables::saveTableBill()), with the service charge, the table taken if
     * it is still free. Quantities above 0 and one serial per unit of a serial line, as for any held order.
     *
     * @param  array<string, mixed>  $table
     * @param  list<array<string, mixed>>  $payments
     *
     * @throws SaleRefused
     */
    public function save(SaleDesk $sale, array $table, array $payments = [], ?string $cashierId = null): Order
    {
        if ($missing = $sale->serialsMissing()) {
            throw new SaleRefused($missing['message']);
        }

        foreach ($sale->lines() as $line) {
            if (! is_numeric($line['quantity']) || (float) $line['quantity'] <= 0) {
                throw new SaleRefused(__('till.quantity_more_than_zero'));
            }
        }

        if ($sale->contactId() === null) {
            throw new SaleRefused(__('till.hold_needs_customer'));
        }

        $bill = null;

        if (filled($table['bill_id'] ?? null)) {
            $bill = Order::query()->tableBill()->find($table['bill_id']);

            if ($bill === null) {
                throw new SaleRefused(__('till.table_bill_gone'));
            }
        }

        $sale->withOrder($this->serviceCharge($sale, $table))->withRestaurant(self::DINE_IN, $table);

        try {
            return app(CompleteSale::class)->hold($sale->heldSale($payments, $cashierId), $bill);
        } catch (UniqueConstraintViolationException) {
            // Only a table opened a moment ago gets here.
            throw new SaleRefused(__('till.table_taken'));
        }
    }

    /**
     * Back to the tables (WithTerminalTables::saveAndLeaveTable()): the bill is saved; a bill with nothing on it goes,
     * which frees its table.
     *
     * @param  array<string, mixed>  $table
     * @param  list<array<string, mixed>>  $payments
     *
     * @throws SaleRefused
     */
    public function leave(SaleDesk $sale, array $table, array $payments = [], ?string $cashierId = null): void
    {
        if ($sale->isEmpty() && $payments === []) {
            if (filled($table['bill_id'] ?? null)) {
                $this->discard((string) $table['bill_id']);
            }

            return;
        }

        $this->save($sale, $table, $payments, $cashierId);
    }

    /**
     * A bill with nothing on it goes, which frees its table (WithTerminalTables::discardTableBill()).
     */
    public function discard(string $billId): bool
    {
        $bill = Order::query()->tableBill()->find($billId);

        if ($bill === null) {
            return false;
        }

        DB::transaction(function () use ($bill) {
            $bill->orderItem()->delete();
            $bill->transaction()->delete();
            $bill->delete();
        });

        return true;
    }

    /**
     * The order extras with the business's service charge (owner decision 7a, WithTerminalTables::applyServiceCharge()):
     * a percent of the items after the discount, as the additional charge, so the ERP takes it like any charge. Not
     * when the cashier typed their own charge, and never on a counter sale.
     *
     * @param  array<string, mixed>|null  $table
     * @return array<string, mixed>
     */
    public function serviceCharge(SaleDesk $sale, ?array $table): array
    {
        $order = $sale->order();

        if ($table === null || ! empty($table['service_charge_edited'])) {
            return $order;
        }

        $percent = RestaurantMode::serviceChargePercent();

        if ($percent <= 0) {
            return $order;
        }

        $amounts = $sale->amounts();
        $charge = round(max(0, $amounts['subtotal'] - $amounts['discount_amount']) * $percent / 100, 2);

        return [
            ...$order,
            'additional_charge' => $charge > 0 ? $charge : null,
            'additional_charge_details' => $charge > 0 ? self::SERVICE_CHARGE_LABEL.' '.rtrim(rtrim(number_format($percent, 2, '.', ''), '0'), '.').'%' : null,
        ];
    }

    /**
     * Where the bill can go: every other table, free or busy (WithTerminalTables::move_targets()).
     *
     * @return list<array<string, mixed>>
     */
    public function moveTargets(?string $tableId): array
    {
        return collect($this->areas())
            ->flatMap(fn (array $area) => array_map(fn (array $tile) => [...$tile, 'area' => $area['area']], $area['tiles']))
            ->reject(fn (array $tile) => $tile['id'] === $tableId)
            ->values()
            ->all();
    }

    /**
     * The right a move or join needs (WithTerminalTables::moveTableTo()): moving a bill someone else opened, or joining
     * into theirs, needs `table_transfer` (or a manager's PIN); null when the cashier may do it alone.
     *
     * @param  array<string, mixed>  $table
     */
    public function moveRight(array $table, string $toTableId, ?string $cashierId): ?string
    {
        $target = $this->bills->billOn($toTableId);
        $me = (string) $cashierId;
        $someoneElses = (filled($table['opened_by'] ?? null) && (string) $table['opened_by'] !== $me)
            || (filled($target?->opened_by) && (string) $target->opened_by !== $me);

        return $someoneElses ? ApprovalDesk::TABLE_TRANSFER : null;
    }

    /**
     * Move the bill to a free table, or join it into a busy one (WithTerminalTables::doMoveTable()). The bill is saved
     * first; a join moves its lines and payments across and the joined bill is priced again; a bill with a discount is
     * not joined. Kept in the audit trail (`table_moved`, `tables_merged`) with who approved it. Answers the cart of
     * the bill the cashier is now on. Someone else's bill ({@see self::moveRight()}) needs the cashier's right or an
     * approver.
     *
     * @param  array<string, mixed>  $table
     * @param  list<array<string, mixed>>  $payments
     * @return array<string, mixed>
     *
     * @throws SaleRefused
     */
    public function moveTo(SaleDesk $sale, array $table, array $payments, string $toTableId, ?string $cashierId, ?string $approvedBy = null): array
    {
        if ($toTableId === ($table['table_id'] ?? null)) {
            return $this->resume((string) $table['bill_id']);
        }

        // Someone else's bill moves only with the right or a manager's yes, whichever face calls this.
        $right = $this->moveRight($table, $toTableId, $cashierId);

        if ($right !== null && blank($approvedBy) && ! app(ApprovalDesk::class)->cashierMay($cashierId, $right)) {
            throw new SaleRefused(__('till.table_move_needs_approval'));
        }

        $target = $this->bills->billOn($toTableId);
        $to = DiningTable::query()->find($toTableId);

        if (! $target && ! $to) {
            throw new SaleRefused(__('till.table_gone'));
        }

        if ($target && filled($sale->order()['discount'] ?? null)) {
            throw new SaleRefused(__('till.table_merge_discount'));
        }

        $bill = $this->save($sale, $table, $payments, $cashierId);
        $from = (string) ($table['name'] ?? '');

        if ($target) {
            $this->bills->merge($bill, $target);
            AuditTrail::record('tables_merged', ['from' => $from, 'to' => $target->table_name], orderCode: $target->code, approvedBy: $approvedBy, userId: $cashierId);

            // The joined bill is priced again, and that is what is kept.
            $joined = $this->resume((string) $target->id);
            $this->save(SaleDesk::forContact($joined['customer_id'], $joined['lines'])->withOrder($joined['order']), $joined['table'], $joined['payments'], $cashierId);

            return $this->resume((string) $target->id);
        }

        try {
            $this->bills->move($bill, $to);
        } catch (UniqueConstraintViolationException) {
            throw new SaleRefused(__('till.table_taken'));
        }

        AuditTrail::record('table_moved', ['from' => $from, 'to' => $to->name], orderCode: $bill->code, approvedBy: $approvedBy, userId: $cashierId);

        return $this->resume((string) $bill->id);
    }

    /**
     * A guest count for the bill: a whole number above 0 (at most 999), else none (WithTerminalTables::updatedGuestCount()).
     */
    public static function guestCount(mixed $typed): ?int
    {
        $typed = is_string($typed) ? trim(numberBnToEn($typed)) : $typed;

        return is_numeric($typed) && (int) $typed > 0 ? min((int) $typed, 999) : null;
    }

    /**
     * A kept cart that is dropped when the app opens again (WithTerminalTables::keptBillIsStale()): an unpaid share of a
     * split bill (the bill is as it was), a bill paid or joined since, or one someone else changed after it was kept.
     *
     * @param  array<string, mixed>  $kept
     */
    public function keptIsStale(array $kept, ?string $cashierId): bool
    {
        if (! empty($kept['share'])) {
            return true;
        }

        if (empty($kept['table'])) {
            return false;
        }

        $billId = $kept['table']['bill_id'] ?? null;
        $bill = filled($billId) ? Order::query()->tableBill()->find($billId) : null;

        if (! $bill) {
            return true;
        }

        return filled($kept['kept_at'] ?? null)
            && (string) $bill->updated_by !== (string) $cashierId
            && $bill->updated_at?->gt($kept['kept_at']);
    }

    /**
     * The tables screen opens: a table the cashier's kept cart was on is left, so its tile shows the bill as it is
     * (WithTerminalTables::leaveTable()). Answers why it could not be saved (the cart is kept then), or null.
     */
    public function leaveKept(?string $cashierId): ?string
    {
        $kept = $this->held->kept($cashierId);

        if ($kept === null || empty($kept['table'])) {
            return null;
        }

        if ($this->keptIsStale($kept, $cashierId)) {
            $this->held->forget($cashierId);

            return null;
        }

        try {
            $this->leave(SaleDesk::forContact($kept['customer_id'], $kept['lines'])->withOrder($kept['order']), $kept['table'], $kept['payments'], $cashierId);
        } catch (SaleRefused $refused) {
            return $refused->getMessage();
        }

        $this->held->forget($cashierId);

        return null;
    }

    /**
     * @param  array{id: string, name: string, seats: ?int, bill: ?Order, kitchen_failed?: bool}  $tile
     * @return array{id: string, name: string, seats: ?int, busy: bool, bill_id: ?string, code: ?string, total: float, items: int, minutes: ?int, opened_by: ?string, kitchen_failed: bool}
     */
    protected function tile(array $tile): array
    {
        $bill = $tile['bill'];
        $since = $bill?->opened_at ?? $bill?->created_at;

        return [
            'id' => $tile['id'],
            'name' => $tile['name'],
            'seats' => $tile['seats'] !== null ? (int) $tile['seats'] : null,
            'busy' => $bill !== null,
            'bill_id' => $bill ? (string) $bill->id : null,
            'code' => $bill ? (string) $bill->code : null,
            'total' => $bill ? round((float) $bill->net_amount, 2) : 0.0,
            'items' => $bill ? (int) $bill->order_item_count : 0,
            'minutes' => $since ? (int) $since->diffInMinutes(now()) : null,
            'opened_by' => filled($bill?->opened_by) ? (string) $bill->opened_by : null,
            'kitchen_failed' => (bool) ($tile['kitchen_failed'] ?? false),
        ];
    }
}
