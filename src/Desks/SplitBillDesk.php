<?php

namespace Rishadblack\SyllooPosCore\Desks;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Rishadblack\SyllooPosCore\Models\Contact;
use Rishadblack\SyllooPosCore\Models\Order;
use Rishadblack\SyllooPosCore\Models\OrderItem;

/**
 * Split a table's bill as plain values (android-pos-plan.md §5.1, §6.4; the PC till's `WithTerminalSplit`). It names
 * no screen and no platform.
 *
 * By items: the cashier picks dishes, or part of a quantity, for one share ({@see self::share()}); the cart becomes
 * that share and is paid as an ordinary sale with its own number, receipt and upload. Paying it takes its lines off
 * the bill in the same transaction (Actions\CompleteSale, TableBills::takeShare()), so a crash leaves either the old
 * bill or the new sale, never both; the rest stays open on the table ({@see self::afterShare()}). Add-ons go with
 * their dish. All shares of a bill carry one bill group id. An order discount in percent stays the same on each
 * share; an amount and the additional charge are shared by value; the last share is the bill itself.
 *
 * Into equal parts: as on the PC it is not a split of the stock but one sale paid by several people, with what each
 * pays ({@see self::eachPays()}) and the part payments of the Sale desk.
 */
class SplitBillDesk
{
    public function __construct(protected TablesDesk $tables) {}

    /**
     * Why the bill can not be split now (WithTerminalSplit::openSplit()), or null: only a table's bill, without a
     * payment taken, with more than one item.
     *
     * @param  array<string, mixed>|null  $table
     * @param  list<array<string, mixed>>  $lines
     * @param  list<array<string, mixed>>  $payments
     */
    public function problem(?array $table, array $lines, array $payments): ?string
    {
        if ($table === null || blank($table['bill_id'] ?? null)) {
            return __('till.split_needs_table');
        }

        if ($payments !== []) {
            return __('till.split_has_payment');
        }

        if (count($lines) < 2 && (float) ($lines[0]['quantity'] ?? 0) <= 1) {
            return __('till.split_nothing');
        }

        return null;
    }

    /**
     * The dishes of the bill, with their add-ons, to pick from (WithTerminalSplit::split_lines()).
     *
     * @return list<array{id: string, name: string, quantity: float, addons: list<string>}>
     */
    public function lines(string $billId): array
    {
        $bill = Order::query()->tableBill()->with('orderItem')->find($billId);

        if (! $bill) {
            return [];
        }

        $children = $bill->orderItem->filter(fn (OrderItem $item) => filled($item->parent_item_id))->groupBy('parent_item_id');

        return $bill->orderItem->filter(fn (OrderItem $item) => blank($item->parent_item_id))
            ->map(fn (OrderItem $item) => [
                'id' => (string) $item->id,
                'name' => (string) $item->name,
                'quantity' => (float) $item->quantity,
                'addons' => ($children[(string) $item->id] ?? collect())->map(fn (OrderItem $addon) => (string) $addon->name)->values()->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * The share picked (WithTerminalSplit::startShare()): what it takes of each dish, by bill line id (at most what is
     * on the bill; its add-ons go with it). Answers the share as a cart: its lines, the bill's customer, its part of
     * the order discount and charge (an approved discount stays approved), dine-in, and `share` for the sale. The bill
     * stays as it is until the share is paid.
     *
     * @param  array<string, mixed>  $quantities
     * @return array{code: string, customer_id: ?string, lines: list<array<string, mixed>>, order: array<string, mixed>, payments: list<array<string, mixed>>, sale_mode: string, table: null, share: array<string, mixed>}
     *
     * @throws SaleRefused
     */
    public function share(string $billId, array $quantities): array
    {
        $bill = Order::query()->tableBill()->with(['orderItem.product', 'contact'])->find($billId);

        if (! $bill) {
            throw new SaleRefused(__('till.table_bill_gone'));
        }

        $items = $bill->orderItem->keyBy(fn (OrderItem $item) => (string) $item->id);
        $taken = $this->takenFromBill($items, $quantities);

        if ($taken === []) {
            throw new SaleRefused(__('till.split_choose'));
        }

        if ($items->every(fn (OrderItem $item, string $id) => ($taken[$id] ?? 0) >= (float) $item->quantity - 0.000001)) {
            throw new SaleRefused(__('till.split_whole_bill'));
        }

        [$shareDiscount, $billDiscount, $shareCharge, $billCharge] = $this->shareMoney($bill, $items, $taken);
        $rowIds = $items->map(fn () => (string) Str::ulid());
        $lines = [];

        foreach ($taken as $id => $quantity) {
            $item = $items[$id];
            $line = [
                'row_id' => $rowIds[$id],
                'product_id' => (string) $item->product_id,
                'quantity' => $quantity,
                'code' => $item->product?->code,
                'name' => (string) $item->name,
                'unit_id' => $item->unit_id ?? $item->product?->unit_id,
            ];

            if (is_array($item->price_change)) {
                $line['price_change'] = $item->price_change;
            }

            if (filled($item->kitchen_note)) {
                $line['kitchen_note'] = (string) $item->kitchen_note;
            }

            if ((float) $item->kitchen_sent_quantity > 0) {
                $line['kitchen_sent'] = min($quantity, (float) $item->kitchen_sent_quantity);
            }

            if (filled($item->parent_item_id)) {
                $line['parent_row_id'] = $rowIds[(string) $item->parent_item_id] ?? null;
                $line['addon_per'] = round((float) $item->quantity / max(0.000001, (float) ($items[(string) $item->parent_item_id]->quantity ?? 1)), 6);
            }

            $lines[] = $line;
        }

        $contact = $bill->contact;
        $customerId = $contact instanceof Contact && ! $contact->is_walk_in ? (string) $contact->id : null;
        $order = [
            ...SaleDesk::NO_EXTRAS,
            'discount' => $shareDiscount,
            'additional_charge' => $shareCharge > 0 ? $shareCharge : null,
            'additional_charge_details' => $shareCharge > 0 ? $bill->additional_charge_details : null,
        ];

        // The bill's discount was approved for the whole bill; each share keeps its share of it.
        if (filled($bill->discount_approved_by) && filled($shareDiscount)) {
            $order['discount_approved_for'] = trim((string) $shareDiscount);
            $order['discount_approved_by'] = (string) $bill->discount_approved_by;
            $order['discount_approved_percent'] = (float) SaleDesk::forContact($customerId, $lines)->withOrder($order)->discountPercent($shareDiscount) + 0.01;
        }

        return [
            'code' => (string) $bill->code,
            'customer_id' => $customerId,
            'lines' => $lines,
            'order' => $order,
            'payments' => [],
            'sale_mode' => TablesDesk::DINE_IN,
            'table' => null,
            'share' => [
                'source_id' => (string) $bill->id,
                'taken' => $taken,
                'bill_discount' => $billDiscount,
                'bill_charge' => $billCharge,
                'group_id' => $bill->bill_group_id ?: Str::lower((string) Str::ulid()),
                'table_name' => (string) $bill->table_name,
            ],
        ];
    }

    /**
     * After a share is paid (WithTerminalSplit::resumeSplitBill()): back on the bill, priced again. Null when the bill
     * is no longer open.
     *
     * @return array<string, mixed>|null
     */
    public function afterShare(string $billId, ?string $cashierId): ?array
    {
        try {
            $bill = $this->tables->resume($billId);
            $this->tables->save(SaleDesk::forContact($bill['customer_id'], $bill['lines'])->withOrder($bill['order']), $bill['table'], $bill['payments'], $cashierId);

            return $this->tables->resume($billId);
        } catch (SaleRefused) {
            return null;
        }
    }

    /**
     * Back to the bill without paying the share (WithTerminalSplit::cancelShare()): nothing on it changed. Null when
     * the bill is no longer open.
     *
     * @return array<string, mixed>|null
     */
    public function cancelShare(string $billId): ?array
    {
        try {
            return $this->tables->resume($billId);
        } catch (SaleRefused) {
            return null;
        }
    }

    /**
     * Split evenly (WithTerminalSplit::each_pays()): what each of the people pays of one sale, rounded up to the cent;
     * null for fewer than two.
     */
    public static function eachPays(float $due, mixed $people): ?float
    {
        $people = is_string($people) ? trim(numberBnToEn($people)) : $people;
        $people = is_numeric($people) ? (int) $people : 0;

        if ($people < 2) {
            return null;
        }

        return round(ceil($due / $people * 100) / 100, 2);
    }

    /**
     * What the share takes of every bill line (WithTerminalSplit::takenFromBill()): the typed quantity of each dish
     * (at most what is on the bill) and the same share of its add-ons.
     *
     * @param  Collection<string, OrderItem>  $items
     * @param  array<string, mixed>  $quantities
     * @return array<string, float>
     */
    protected function takenFromBill(Collection $items, array $quantities): array
    {
        $taken = [];

        foreach ($items as $id => $item) {
            if (filled($item->parent_item_id)) {
                continue;
            }

            $typed = $quantities[$id] ?? null;
            $typed = is_string($typed) ? trim(numberBnToEn($typed)) : $typed;
            $quantity = is_numeric($typed) ? round(min(max(0.0, (float) $typed), (float) $item->quantity), 6) : 0.0;

            if ($quantity <= 0) {
                continue;
            }

            $taken[$id] = $quantity;

            foreach ($items as $childId => $child) {
                if ((string) ($child->parent_item_id ?? '') === (string) $id) {
                    $taken[$childId] = round((float) $child->quantity * $quantity / max(0.000001, (float) $item->quantity), 6);
                }
            }
        }

        return $taken;
    }

    /**
     * The share's order discount and additional charge, and what the bill keeps (WithTerminalSplit::shareMoney()): a
     * percent stays, an amount and the charge go by the share's value.
     *
     * @param  Collection<string, OrderItem>  $items
     * @param  array<string, float>  $taken
     * @return array{0: ?string, 1: ?string, 2: float, 3: ?float}
     */
    protected function shareMoney(Order $bill, Collection $items, array $taken): array
    {
        $billValue = (float) $items->sum(fn (OrderItem $item) => (float) $item->subtotal);
        $shareValue = (float) collect($taken)->sum(fn (float $quantity, string $id) => (float) $items[$id]->subtotal * $quantity / max(0.000001, (float) $items[$id]->quantity));
        $ratio = $billValue > 0 ? min(1.0, $shareValue / $billValue) : 0.0;

        $discount = trim((string) $bill->discount);
        $shareDiscount = $billDiscount = $discount === '' ? null : $discount;

        if ($discount !== '' && ! str_ends_with($discount, '%') && is_numeric($discount)) {
            $shareAmount = round((float) $discount * $ratio, 2);
            $shareDiscount = $shareAmount > 0 ? (string) $shareAmount : null;
            $left = round((float) $discount - $shareAmount, 2);
            $billDiscount = $left > 0 ? (string) $left : null;
        }

        $charge = (float) $bill->additional_charge;
        $shareCharge = round($charge * $ratio, 2);

        return [$shareDiscount, $billDiscount, $shareCharge, $charge > 0 ? round($charge - $shareCharge, 2) : null];
    }
}
