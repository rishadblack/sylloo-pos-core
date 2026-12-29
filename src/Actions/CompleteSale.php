<?php

namespace Rishadblack\SyllooPosCore\Actions;

use Illuminate\Support\Facades\DB;
use Rishadblack\SyllooPosCore\Jobs\PushErpJob;
use Rishadblack\SyllooPosCore\Models\Order;
use Rishadblack\SyllooPosCore\Models\Shift;
use Rishadblack\SyllooPosCore\Services\AffiliateCode;
use Rishadblack\SyllooPosCore\Services\AuditTrail;
use Rishadblack\SyllooPosCore\Services\CouponCode;
use Rishadblack\SyllooPosCore\Services\SaleChain;
use Rishadblack\SyllooPosCore\Services\TableBills;
use Rishadblack\SyllooPosCore\Support\RestaurantMode;
use RuntimeException;

/**
 * Saves a completed shop sale the desk has priced and checked (Desks\SaleDesk::complete()), as the PC till's
 * `Terminal::salesStore()` does: in one transaction the order, its lines, its payments, its place in the till's sale
 * chain and its upload to the ERP (PushErpJob). A failed save rolls everything back and the exception goes up, so
 * nothing is charged and the desk keeps its cart.
 *
 * The sale, as plain values:
 * - `desktop_pos_id`, `contact_id`, `cashier_id` (the signed-in cashier; null only on a till that has none yet);
 * - `totals`: the desk's order totals (SaleDesk::totals());
 * - `lines`: `product_id`, `name`, `quantity`, `unit_id`, `amount` (one unit with VAT, as shown), `vat` (the rate as
 *   text, e.g. "7.5%", or null), `vat_amount`, `subtotal` (without VAT), `serials` (a serial-numbered line's
 *   serial numbers, else null);
 * - `due_date` (`Y-m-d`), only for a sale left owing (Baki);
 * - `discount` (the order discount as given: "50" or "10%", or null) and `discount_approved_by` (the manager who
 *   approved it over the cashier's limit), `additional_charge_details` (what the charge is for) and `note`;
 * - `payments`: `payment_method_id`, `amount`, `charge`, `charge_amount`, `net_amount`, `ref`, `card_last4`,
 *   `store_credit`;
 * - `exchange_return_id`: the return whose refund pays it (an exchange), or null;
 * - `affiliate_code`: the affiliate code the cashier typed (optional, kept normalised by AffiliateCode::normalize());
 * - `coupon_code` and `coupon_discount`: the coupon the cashier typed and the discount the till took for it (CouponCode);
 * - a restaurant's sale (SaleDesk::withRestaurant()): `sale_mode` (dine-in or takeaway; none given is takeaway on a
 *   restaurant's till, nothing on a shop's), `table` (an open table's bill: `bill_id`, `table_id`, `name`,
 *   `opened_by`, `opened_at`, `guest_count`) and `share` (a paid share of a split bill: `source_id`, `taken`,
 *   `bill_discount`, `bill_charge`, `group_id`, `table_name`); a line's `row_id`, `parent_row_id`,
 *   `kitchen_sent_quantity` and `kitchen_note`.
 *
 * The sale belongs to the cashier's open shift on this till, if one is open. A table's bill becomes the sale itself,
 * keeping its number, as on the PC (Terminal::persistOrder() on the open draft); a share leaves its bill in the same
 * transaction (WithTerminalSplit::takeShareFromBill()), so a crash leaves either the old bill or the new sale.
 */
class CompleteSale
{
    /**
     * @param  array{desktop_pos_id: string, contact_id: string, cashier_id: ?string, totals: array<string, float|int>, lines: list<array<string, mixed>>, payments: list<array<string, mixed>>, due_date?: ?string, discount?: ?string, discount_approved_by?: ?string, additional_charge_details?: ?string, note?: ?string, affiliate_code?: ?string, coupon_code?: ?string, coupon_discount?: float|int|null, exchange_return_id?: ?string, sale_mode?: ?string, table?: ?array<string, mixed>, share?: ?array<string, mixed>, held_order_id?: ?string}  $sale
     */
    public function handle(array $sale): Order
    {
        return DB::transaction(function () use ($sale): Order {
            $order = $this->storeOrder($sale);
            $this->storeLines($order, $sale['lines']);
            $this->storePayments($order, $sale['payments'], $sale['cashier_id']);
            $this->takeShareFromBill($order, $sale['share'] ?? null, $sale['cashier_id']);
            // Its number and hash in this till's chain of sales, so the ERP notices it if it is lost or changed.
            SaleChain::seal($order);
            PushErpJob::dispatch((string) $order->getKey());

            return $order->refresh();
        });
    }

    /**
     * Hold an order the desk checked (Desks\HeldOrdersDesk::hold(); WithTerminalDraft::holdOrder(), persistOrder() with
     * Order::STATUS_DRAFT): the order, its lines and its part payments as a draft on this till, in no shift, never sealed
     * and never sent to the ERP until it is completed. `$draft` is the held order the cart came from: it is held again
     * under its own number, its old lines and payments replaced. A table's bill (Desks\TablesDesk::save()) is held the
     * same way, with its table (`table`), what the kitchen has of each line and the add-ons under their dishes.
     *
     * @param  array{desktop_pos_id: string, contact_id: string, cashier_id: ?string, totals: array<string, float|int>, lines: list<array<string, mixed>>, payments: list<array<string, mixed>>, discount?: ?string, discount_approved_by?: ?string, additional_charge_details?: ?string, note?: ?string, sale_mode?: ?string, table?: ?array<string, mixed>}  $sale
     */
    public function hold(array $sale, ?Order $draft = null): Order
    {
        return DB::transaction(function () use ($sale, $draft): Order {
            $totals = $sale['totals'];
            $positive = fn (string $key): float|int => $totals[$key] > 0 ? $totals[$key] : 0;
            $order = $draft !== null && $draft->isDraft() ? $draft : new Order;

            if ($order->exists) {
                $order->orderItem()->delete();
                $order->transaction()->delete();
            } else {
                $order->forceFill([
                    'created_by' => $sale['cashier_id'],
                    'created_at' => now(),
                    'desktop_pos_id' => $sale['desktop_pos_id'],
                    'type' => 1,
                    'code' => $order->generateCode(),
                ]);
            }

            $order->forceFill([
                'updated_by' => $sale['cashier_id'],
                'order_date' => now(),
                'contact_id' => $sale['contact_id'],
                'additional_charge' => $totals['total_additional_charge'],
                'additional_charge_details' => $sale['additional_charge_details'] ?? null,
                'note' => $sale['note'] ?? null,
                'affiliate_code' => AffiliateCode::normalize($sale['affiliate_code'] ?? null),
                'coupon_code' => CouponCode::normalize($sale['coupon_code'] ?? null),
                'coupon_discount' => CouponCode::normalize($sale['coupon_code'] ?? null) !== null ? round(max(0.0, (float) ($sale['coupon_discount'] ?? 0)), 2) : null,
                'due_date' => null,
                'subtotal' => $positive('total_subtotal'),
                'discount' => $sale['discount'] ?? null,
                'discount_approved_by' => $sale['discount_approved_by'] ?? null,
                'discount_amount' => $positive('total_discount'),
                'vat_amount' => $positive('total_vat_amount'),
                'net_amount' => $positive('total_with_vat_subtotal'),
                'rounding_amount' => $totals['total_rounding'],
                'paid_amount' => $positive('total_paid'),
                'due_amount' => $positive('total_due'),
                'pay_change_amount' => $positive('total_pay_change'),
                'is_partial_payment' => 1,
                // A held order belongs to the shift it is completed in.
                'shift_id' => null,
                'exchange_return_id' => null,
                'sale_mode' => self::saleMode($sale),
                ...self::tableFields($sale['table'] ?? null),
                'status' => Order::STATUS_DRAFT,
            ])->save();

            $this->storeLines($order, $sale['lines']);
            $this->storePayments($order, $sale['payments'], $sale['cashier_id']);

            return $order->refresh();
        });
    }

    /**
     * The cashier's open shift on this till, or null (none open, or no cashier).
     */
    public static function openShiftId(?string $cashierId): ?string
    {
        if (blank($cashierId)) {
            return null;
        }

        $id = Shift::query()->open()->where('user_id', $cashierId)->latest('opened_at')->value('id');

        return $id === null ? null : (string) $id;
    }

    /**
     * The sale's mode (WithTerminalRestaurant::saleModeToSave()): a table's bill is dine-in, else the mode tapped; a
     * restaurant's counter sale is takeaway, a shop's sale has none.
     *
     * @param  array<string, mixed>  $sale
     */
    protected static function saleMode(array $sale): ?string
    {
        if (is_array($sale['table'] ?? null)) {
            return 'dine-in';
        }

        return $sale['sale_mode'] ?? (RestaurantMode::isOn() ? 'takeaway' : null);
    }

    /**
     * What a table adds to a saved order (WithTerminalTables::applyTableFields()); an order without one keeps them as
     * they are.
     *
     * @param  array<string, mixed>|null  $table
     * @return array<string, mixed>
     */
    protected static function tableFields(?array $table): array
    {
        if ($table === null || blank($table['table_id'] ?? null)) {
            return [];
        }

        return [
            'dining_table_id' => (string) $table['table_id'],
            'table_name' => $table['name'] ?? null,
            'guest_count' => is_numeric($table['guest_count'] ?? null) && (int) $table['guest_count'] > 0 ? min((int) $table['guest_count'], 999) : null,
            'opened_at' => $table['opened_at'] ?? null,
            'opened_by' => $table['opened_by'] ?? null,
        ];
    }

    /**
     * Terminal::persistOrder() for a completed sale.
     *
     * @param  array<string, mixed>  $sale
     */
    protected function storeOrder(array $sale): Order
    {
        $totals = $sale['totals'];
        $positive = fn (string $key): float|int => $totals[$key] > 0 ? $totals[$key] : 0;
        $netAmount = $positive('total_with_vat_subtotal');
        $paidAmount = $positive('total_paid');

        $paymentStatus = match (true) {
            $paidAmount > 0 && $paidAmount >= $netAmount => 1,
            $paidAmount > 0 => 3,
            default => 2,
        };

        // A table's bill, or a resumed held order, becomes the sale with its number (the PC saves the draft as the sale).
        $billId = $sale['table']['bill_id'] ?? null;
        $heldId = empty($sale['table']) && empty($sale['share']) ? ($sale['held_order_id'] ?? null) : null;
        $order = match (true) {
            filled($billId) => Order::query()->tableBill()->find($billId),
            filled($heldId) => Order::query()->heldOnly()->find($heldId),
            default => null,
        };

        if ($order !== null) {
            $order->orderItem()->delete();
            $order->transaction()->delete();
            $order->forceFill(['order_date' => now(), 'updated_by' => $sale['cashier_id']]);
        } else {
            $order = new Order;
            $order->forceFill([
                'created_by' => $sale['cashier_id'],
                'created_at' => now(),
                'desktop_pos_id' => $sale['desktop_pos_id'],
                'order_date' => now(),
                'type' => 1,
                'updated_by' => $sale['cashier_id'],
            ]);
            $order->forceFill(['code' => $order->generateCode()]);
        }

        $order->forceFill([
            'contact_id' => $sale['contact_id'],
            'additional_charge' => $totals['total_additional_charge'],
            'additional_charge_details' => $sale['additional_charge_details'] ?? null,
            'note' => $sale['note'] ?? null,
            // The affiliate code the cashier typed (AffiliateCode): sent with the sale, never a reason to stop it.
            'affiliate_code' => AffiliateCode::normalize($sale['affiliate_code'] ?? null),
            // The coupon and the discount the till took for it (CouponCode): sent with the sale, never a reason to stop it.
            'coupon_code' => CouponCode::normalize($sale['coupon_code'] ?? null),
            'coupon_discount' => CouponCode::normalize($sale['coupon_code'] ?? null) !== null ? round(max(0.0, (float) ($sale['coupon_discount'] ?? 0)), 2) : null,
            // An exchange: the sale paid with the refund of its return (printed on one receipt).
            'exchange_return_id' => $sale['exchange_return_id'] ?? null,
            // A Baki sale's due date (SaleDesk::completeOnBaki()); none when nothing is owed.
            'due_date' => $positive('total_due') > 0 ? ($sale['due_date'] ?? null) : null,
            'subtotal' => $positive('total_subtotal'),
            'discount' => $sale['discount'] ?? null,
            // A manager who approved the order discount (their PIN); the ERP checks the discount against their limit.
            'discount_approved_by' => $sale['discount_approved_by'] ?? null,
            'discount_amount' => $positive('total_discount'),
            'vat_amount' => $positive('total_vat_amount'),
            'net_amount' => $netAmount,
            'rounding_amount' => $totals['total_rounding'],
            'paid_amount' => $paidAmount,
            'due_amount' => $positive('total_due'),
            'pay_change_amount' => $positive('total_pay_change'),
            'is_partial_payment' => 1,
            'shift_id' => self::openShiftId($sale['cashier_id']),
            'sale_mode' => self::saleMode($sale),
            ...self::tableFields($sale['table'] ?? null),
            // A share of a split bill: the table's name and the bill's group (WithTerminalSplit::applySplitFields()).
            ...(is_array($sale['share'] ?? null) ? ['table_name' => $sale['share']['table_name'] ?? null, 'bill_group_id' => $sale['share']['group_id'] ?? null] : []),
            'payment_status' => $paymentStatus,
            'delivery_status' => 1,
            // Paid and delivered: complete; nothing paid: due; else partly paid.
            'status' => match ($paymentStatus) {
                1 => 1,
                2 => 2,
                default => 3,
            },
        ]);

        $order->save();

        return $order;
    }

    /**
     * WithTerminalItems::itemStore(), with what the kitchen has of each line, the cook's note and each add-on under
     * its dish's saved line (WithTerminalAddons::storeAddonLinks()).
     *
     * @param  list<array<string, mixed>>  $lines
     */
    protected function storeLines(Order $order, array $lines): void
    {
        $by = $order->getAttribute('created_by');
        $saved = [];

        foreach ($lines as $line) {
            $parent = filled($line['parent_row_id'] ?? null) ? ($saved[(string) $line['parent_row_id']] ?? null) : null;
            $item = $order->orderItem()->make()->forceFill([
                'contact_id' => $order->getAttribute('contact_id'),
                'created_by' => $by,
                'updated_by' => $by,
                'product_id' => $line['product_id'],
                'name' => $line['name'],
                'quantity' => $line['quantity'],
                'unit_id' => $line['unit_id'] ?? null,
                // The serial numbers sold on the line, one per unit (WithTerminalItems::itemStore()).
                'serial_tracking' => $line['serials'] ?? null,
                // The unit price with VAT the till showed: the ERP compares it with its own price.
                'amount' => $line['amount'],
                'vat' => $line['vat'] ?? null,
                'vat_amount' => $line['vat_amount'] ?? 0,
                // A new price made on the till, with who approved it (SaleDesk::applyPriceChange()).
                'price_change' => $line['price_change'] ?? null,
                'subtotal' => $line['subtotal'] ?? 0,
                // What the kitchen already has of the line and the cook's note (a restaurant's bill; 0 and empty in a shop).
                'kitchen_sent_quantity' => (float) ($line['kitchen_sent_quantity'] ?? 0),
                'kitchen_note' => filled($line['kitchen_note'] ?? null) ? mb_substr(trim((string) $line['kitchen_note']), 0, 191) : null,
                'parent_item_id' => $parent,
            ]);
            $item->save();

            if (filled($line['row_id'] ?? null)) {
                $saved[(string) $line['row_id']] = (string) $item->getKey();
            }
        }
    }

    /**
     * WithTerminalPayment::paymentStore().
     *
     * @param  list<array<string, mixed>>  $payments
     */
    protected function storePayments(Order $order, array $payments, ?string $cashierId): void
    {
        foreach ($payments as $payment) {
            $order->transaction()->make()->forceFill([
                'created_by' => $cashierId,
                'updated_by' => $cashierId,
                'flow' => in_array((int) $order->getAttribute('type'), [1, 4], true) ? 1 : 2,
                'employee_id' => $order->getAttribute('employee_id'),
                'contact_id' => $order->getAttribute('contact_id'),
                'desktop_pos_id' => $order->getAttribute('desktop_pos_id'),
                'order_id' => $order->getKey(),
                'transaction_date' => $order->getAttribute('order_date'),
                'amount' => (float) ($payment['amount'] ?? 0),
                'charge' => $payment['charge'] ?? null,
                'charge_amount' => $payment['charge_amount'] ?? 0,
                'net_amount' => $payment['net_amount'],
                'status' => 1,
                'ref' => $payment['ref'] ?? null,
                'card_last4' => $payment['card_last4'] ?? null,
                'store_credit' => ! empty($payment['store_credit']),
                'payment_method_id' => $payment['payment_method_id'],
            ])->save();
        }
    }

    /**
     * A paid share of a split bill leaves the bill in the sale's transaction: a bill changed since throws, so neither
     * is saved and the cashier splits again (WithTerminalSplit::takeShareFromBill()).
     *
     * @param  array<string, mixed>|null  $share
     */
    protected function takeShareFromBill(Order $sale, ?array $share, ?string $cashierId): void
    {
        if ($share === null || blank($share['source_id'] ?? null)) {
            return;
        }

        $bill = Order::query()->tableBill()->find($share['source_id']);

        if (! $bill) {
            throw new RuntimeException('The bill of this share is no longer open.');
        }

        $taken = array_map('floatval', (array) ($share['taken'] ?? []));
        app(TableBills::class)->takeShare($bill, $taken, (string) $share['group_id'], $share['bill_discount'] ?? null, isset($share['bill_charge']) ? (float) $share['bill_charge'] : null);

        AuditTrail::record('bill_split', ['table' => $bill->table_name, 'share' => $sale->code, 'lines' => count($taken), 'amount' => (float) $sale->net_amount], orderCode: $bill->code, userId: $cashierId);
    }
}
