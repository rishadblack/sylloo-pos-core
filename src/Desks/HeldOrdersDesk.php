<?php

namespace Rishadblack\SyllooPosCore\Desks;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Rishadblack\SyllooPosCore\Actions\CompleteSale;
use Rishadblack\SyllooPosCore\Models\Contact;
use Rishadblack\SyllooPosCore\Models\Order;
use Rishadblack\SyllooPosCore\Models\OrderItem;
use Rishadblack\SyllooPosCore\Models\Transaction;

/**
 * Held orders and the kept cart, as plain values (android-pos-plan.md §4, §6.4): Hold the sale on the cart, the held
 * orders with a search, Resume and Discard (the PC till's `WithTerminalDraft` and `DraftOrderList`), and the cart kept
 * while the cashier works so a sale in progress survives the app being closed (`WithCartAutosave`). It names no
 * screen and no platform.
 *
 * A held order is a draft on this till (Order::STATUS_DRAFT, in no shift, never sent to the office until it is
 * completed) with its lines, its customer (the walk-in customer when the sale names none), its order extras and its
 * part payments. Resuming prices its lines again at today's prices, like the office does when the sale arrives; the
 * draft stays held until its sale is saved ({@see self::finish()}) or it is held again under its own number. Discard
 * deletes it (the PC keeps no audit entry for it).
 *
 * The kept cart: `lines`, `customer_id`, `order`, `payments`, `exchange_return_id`, `held_order_id`, per cashier, for
 * {@see self::KEEP_DAYS} days; an empty cart leaves nothing behind.
 */
class HeldOrdersDesk
{
    /** Held orders listed at most. */
    public const LISTED = 50;

    /** Days a kept cart waits for its cashier (WithCartAutosave::AUTOSAVE_DAYS). */
    public const KEEP_DAYS = 2;

    /**
     * What is kept of the cart; on a restaurant's till also the sale's mode, the open table and the share of a split
     * bill (WithCartAutosave keeps the same).
     */
    public const KEPT = ['lines', 'customer_id', 'order', 'payments', 'exchange_return_id', 'held_order_id', 'sale_mode', 'table', 'share'];

    /**
     * Hold the sale on the cart with its part payments (WithTerminalDraft::holdOrder()): it needs lines, one serial
     * per unit of a serial line, quantities above 0, and a customer (the walk-in customer at least). An exchange can
     * not be held: its credit belongs to this sale. `$heldOrderId` is the held order the cart was resumed from: it is
     * held again under its own number.
     *
     * @param  list<array<string, mixed>>  $payments
     *
     * @throws SaleRefused
     */
    public function hold(SaleDesk $sale, array $payments = [], ?string $cashierId = null, ?string $heldOrderId = null): Order
    {
        if ($sale->exchangeReturnId() !== null || collect($payments)->contains(fn (array $row) => ! empty($row['exchange']))) {
            throw new SaleRefused(__('till.hold_no_exchange'));
        }

        if ($sale->isEmpty()) {
            throw new SaleRefused(__('till.hold_needs_items'));
        }

        if ($missing = $sale->serialsMissing()) {
            throw new SaleRefused($missing['message']);
        }

        foreach ($sale->lines() as $line) {
            if (! is_numeric($line['quantity']) || (float) $line['quantity'] <= 0) {
                throw new SaleRefused(__('till.quantity_more_than_zero'));
            }
        }

        // Without a customer the order is held for the walk-in customer (WithTerminalDraft::resolveDraftContact()).
        if ($sale->contactId() === null) {
            throw new SaleRefused(__('till.hold_needs_customer'));
        }

        $draft = blank($heldOrderId) ? null : Order::query()->heldOnly()->find($heldOrderId);

        return app(CompleteSale::class)->hold($sale->heldSale($payments, $cashierId), $draft);
    }

    /**
     * How many orders are held (the badge of the Held orders button).
     */
    public function count(): int
    {
        return Order::query()->heldOnly()->count();
    }

    /**
     * The held orders, the last held first, found by the order's number or the customer's name or mobile
     * (DraftOrderList::render()). `held_at` is the moment (`Y-m-d H:i:s`); the screen writes it.
     *
     * @return list<array{id: string, code: string, customer: string, mobile: ?string, walk_in: bool, items: int, total: float, paid: float, in_kitchen: bool, held_at: string}>
     */
    public function list(string $search = '', int $limit = self::LISTED): array
    {
        $search = trim(numberBnToEn($search));

        return Order::query()->heldOnly()
            ->with(['contact:id,name,mobile,is_walk_in'])
            ->withCount('orderItem')
            ->withSum('orderItem', 'kitchen_sent_quantity')
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('orders.code', 'like', "%{$search}%")
                ->orWhereHas('contact', fn (Builder $query) => $query
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('mobile', 'like', "%{$search}%"))))
            ->latest('updated_at')
            ->limit($limit)
            ->get()
            ->map(fn (Order $order) => [
                'id' => (string) $order->getKey(),
                'code' => (string) $order->getAttribute('code'),
                'customer' => (string) ($order->contact?->getAttribute('name') ?? ''),
                'mobile' => filled($order->contact?->getAttribute('mobile')) ? (string) $order->contact->getAttribute('mobile') : null,
                'walk_in' => (bool) $order->contact?->getAttribute('is_walk_in'),
                'items' => (int) $order->getAttribute('order_item_count'),
                'total' => round((float) $order->getAttribute('net_amount'), 2),
                'paid' => round((float) $order->getAttribute('paid_amount'), 2),
                'in_kitchen' => (float) $order->getAttribute('order_item_sum_kitchen_sent_quantity') > 0,
                'held_at' => $order->getAttribute('updated_at')?->format('Y-m-d H:i:s') ?? '',
            ])->values()->all();
    }

    /**
     * Why a held order can not be resumed now, or null: the cart holds an exchange credit, the refund of a return
     * already booked, which resuming would drop.
     */
    public function resumeProblem(?string $exchangeReturnId): ?string
    {
        return blank($exchangeReturnId) ? null : __('till.resume_finish_exchange');
    }

    /**
     * The held order back as a cart (WithTerminalDraft::resumeDraft()): its lines (a serial line with its serial
     * numbers; a new price or line discount made before it was held, with who approved it), its customer, its order
     * extras (an approved discount stays approved) and its part payments. It replaces the cart on the screen.
     *
     * @return array{held_order_id: string, code: string, customer_id: ?string, lines: list<array<string, mixed>>, order: array<string, mixed>, payments: list<array<string, mixed>>, sale_mode: ?string}
     *
     * @throws SaleRefused
     */
    public function resume(string $orderId, ?string $exchangeReturnId = null): array
    {
        if ($problem = $this->resumeProblem($exchangeReturnId)) {
            throw new SaleRefused($problem);
        }

        $order = Order::query()->heldOnly()->with(['orderItem.product', 'transaction', 'contact'])->find($orderId);

        if ($order === null) {
            throw new SaleRefused(__('till.held_not_found'));
        }

        return $this->cartOf($order);
    }

    /**
     * A saved draft (a held order, or a table's bill) as a cart; its lines, customer, order extras and part payments.
     * A restaurant's line also comes back with what the kitchen has of it, its note and its add-ons under their dish
     * (WithTerminalDraft::resumeDraft(), WithTerminalAddons::resumeAddonLinks()).
     *
     * @return array{held_order_id: string, code: string, customer_id: ?string, lines: list<array<string, mixed>>, order: array<string, mixed>, payments: list<array<string, mixed>>, sale_mode: ?string}
     */
    public function cartOf(Order $order): array
    {
        $order->loadMissing(['orderItem.product', 'transaction', 'contact']);
        $rowIds = $order->orderItem->mapWithKeys(fn (OrderItem $item) => [(string) $item->getKey() => (string) Str::ulid()]);
        $quantities = $order->orderItem->mapWithKeys(fn (OrderItem $item) => [(string) $item->getKey() => (float) $item->getAttribute('quantity')]);

        $lines = $order->orderItem->map(function (OrderItem $item) use ($rowIds, $quantities): array {
            $product = $item->product;
            $line = [
                'row_id' => $rowIds[(string) $item->getKey()],
                'product_id' => (string) $item->getAttribute('product_id'),
                'quantity' => (float) $item->getAttribute('quantity'),
                'code' => $product?->getAttribute('code'),
                'name' => (string) $item->getAttribute('name'),
                // The unit the line was held in (the item's own unit for a line held before units were kept).
                'unit_id' => $item->getAttribute('unit_id') ?? $product?->getAttribute('unit_id'),
            ];

            if (is_array($item->getAttribute('price_change'))) {
                $line['price_change'] = $item->getAttribute('price_change');
            }

            if ($product?->isSerialTracked()) {
                $serials = array_values(array_map('strval', (array) $item->getAttribute('serial_tracking')));
                $line = [...$line, 'quantity' => count($serials), 'is_serial' => true, 'serials' => $serials, 'serial_notes' => array_fill(0, count($serials), null)];
            }

            if ((float) $item->getAttribute('kitchen_sent_quantity') > 0) {
                $line['kitchen_sent'] = (float) $item->getAttribute('kitchen_sent_quantity');
            }

            if (filled($item->getAttribute('kitchen_note'))) {
                $line['kitchen_note'] = (string) $item->getAttribute('kitchen_note');
            }

            $parent = $item->getAttribute('parent_item_id');

            if (filled($parent) && isset($rowIds[(string) $parent])) {
                $line['parent_row_id'] = $rowIds[(string) $parent];
                $line['addon_per'] = round((float) $item->getAttribute('quantity') / max(0.000001, (float) ($quantities[(string) $parent] ?? 1)), 6);
            }

            return $line;
        })->values()->all();

        $contact = $order->contact;
        $customerId = $contact instanceof Contact && ! $contact->getAttribute('is_walk_in') ? (string) $contact->getKey() : null;
        $discount = filled($order->getAttribute('discount')) ? trim((string) $order->getAttribute('discount')) : null;
        $extras = [
            ...SaleDesk::NO_EXTRAS,
            'discount' => $discount,
            'additional_charge' => (float) $order->getAttribute('additional_charge') > 0 ? (float) $order->getAttribute('additional_charge') : null,
            'additional_charge_details' => $order->getAttribute('additional_charge_details'),
            'note' => $order->getAttribute('note'),
            'affiliate_code' => $order->getAttribute('affiliate_code'),
            'coupon_code' => $order->getAttribute('coupon_code'),
        ];

        // The order discount a manager approved before the order was held.
        if ($discount !== null && filled($order->getAttribute('discount_approved_by'))) {
            $extras['discount_approved_for'] = $discount;
            $extras['discount_approved_by'] = (string) $order->getAttribute('discount_approved_by');
            $extras['discount_approved_percent'] = SaleDesk::forContact($customerId, $lines)->withOrder($extras)->discountPercent($discount);
        }

        $payments = $order->transaction->map(fn (Transaction $transaction) => [
            'payment_method_id' => $transaction->getAttribute('payment_method_id') !== null ? (string) $transaction->getAttribute('payment_method_id') : null,
            'ref' => $transaction->getAttribute('ref'),
            'card_last4' => $transaction->getAttribute('card_last4'),
            'amount' => (float) $transaction->getAttribute('amount') > 0 ? numberFormat($transaction->getAttribute('amount')) : 0,
            'charge' => $transaction->getAttribute('charge'),
            'charge_amount' => (float) $transaction->getAttribute('charge_amount') > 0 ? numberFormat($transaction->getAttribute('charge_amount')) : 0,
            'net_amount' => (float) $transaction->getAttribute('net_amount') > 0 ? numberFormat($transaction->getAttribute('net_amount')) : 0,
            'store_credit' => (bool) $transaction->getAttribute('store_credit'),
        ])->values()->all();

        return [
            'held_order_id' => (string) $order->getKey(),
            'code' => (string) $order->getAttribute('code'),
            'customer_id' => $customerId,
            'lines' => $lines,
            'order' => $extras,
            'payments' => $payments,
            'sale_mode' => filled($order->getAttribute('sale_mode')) ? (string) $order->getAttribute('sale_mode') : null,
        ];
    }

    /**
     * Discard a held order: it is deleted with its lines and payments (DraftOrderList::discard()). False when it is
     * no held order (any more).
     */
    public function discard(string $orderId): bool
    {
        $order = Order::query()->heldOnly()->find($orderId);

        if ($order === null) {
            return false;
        }

        DB::transaction(function () use ($order) {
            $order->orderItem()->delete();
            $order->transaction()->delete();
            $order->delete();
        });

        return true;
    }

    /**
     * The cart of a resumed held order went on elsewhere (a sale, a table's bill): the held order leaves the list. One
     * that became the sale itself ({@see SaleDesk::withHeldOrder()}) is no held order any more and stays.
     */
    public function finish(?string $heldOrderId): void
    {
        if (! blank($heldOrderId)) {
            $this->discard($heldOrderId);
        }
    }

    /**
     * Keep the cashier's cart (WithCartAutosave::dehydrateWithCartAutosave()); an empty cart (no lines and no
     * exchange credit) leaves nothing behind.
     *
     * @param  array<string, mixed>  $cart
     */
    public function keep(?string $cashierId, array $cart): void
    {
        if (blank($cashierId)) {
            return;
        }

        // A table's bill stays the cart while the cashier is on it, even with nothing on it yet.
        if (empty($cart['lines']) && empty($cart['exchange_return_id']) && empty($cart['table'])) {
            $this->forget($cashierId);

            return;
        }

        Cache::put(self::keptKey($cashierId), [
            ...array_intersect_key($cart, array_flip(self::KEPT)),
            'kept_at' => now()->toDateTimeString(),
        ], now()->addDays(self::KEEP_DAYS));
    }

    /**
     * The cashier's kept cart, or null (WithCartAutosave::restoreAutosavedCart()). A cart that holds only an exchange
     * credit comes back too: the refund of its return is already booked.
     *
     * @return array{lines: list<array<string, mixed>>, customer_id: ?string, order: array<string, mixed>, payments: list<array<string, mixed>>, exchange_return_id: ?string, held_order_id: ?string, sale_mode: ?string, table: ?array<string, mixed>, share: ?array<string, mixed>, kept_at: ?string}|null
     */
    public function kept(?string $cashierId): ?array
    {
        $kept = blank($cashierId) ? null : Cache::get(self::keptKey($cashierId));

        if (! is_array($kept) || (empty($kept['lines']) && empty($kept['exchange_return_id']) && empty($kept['table']))) {
            return null;
        }

        return [
            'lines' => array_values((array) ($kept['lines'] ?? [])),
            'customer_id' => filled($kept['customer_id'] ?? null) ? (string) $kept['customer_id'] : null,
            'order' => (array) ($kept['order'] ?? []),
            'payments' => array_values((array) ($kept['payments'] ?? [])),
            'exchange_return_id' => filled($kept['exchange_return_id'] ?? null) ? (string) $kept['exchange_return_id'] : null,
            'held_order_id' => filled($kept['held_order_id'] ?? null) ? (string) $kept['held_order_id'] : null,
            'sale_mode' => filled($kept['sale_mode'] ?? null) ? (string) $kept['sale_mode'] : null,
            'table' => is_array($kept['table'] ?? null) ? $kept['table'] : null,
            'share' => is_array($kept['share'] ?? null) ? $kept['share'] : null,
            'kept_at' => filled($kept['kept_at'] ?? null) ? (string) $kept['kept_at'] : null,
        ];
    }

    public function forget(?string $cashierId): void
    {
        if (! blank($cashierId)) {
            Cache::forget(self::keptKey($cashierId));
        }
    }

    /**
     * The PC's key (WithCartAutosave::autosaveKey()).
     */
    public static function keptKey(string $cashierId): string
    {
        return 'terminal.cart.'.$cashierId;
    }
}
