<?php

namespace Rishadblack\SyllooPosCore\Desks;

use Illuminate\Support\Str;
use InvalidArgumentException;
use Rishadblack\SyllooPosCore\Models\Contact;
use Rishadblack\SyllooPosCore\Models\Order;
use Rishadblack\SyllooPosCore\Models\PaymentMethod;
use Rishadblack\SyllooPosCore\Models\Transaction;
use Rishadblack\SyllooPosCore\Services\CustomerCredit;
use Rishadblack\SyllooPosCore\Services\DueCollections;

/**
 * Old dues a customer pays without a sale, as plain values (android-pos-plan.md §5.1, §6.4: Take payment): the
 * customer's dues (what they owe, what is overdue, their limit, their sales left owing on this till), the payment
 * methods, and the payment itself, the PC till's way (`WithDueCollection`): saved by {@see DueCollections} in the
 * cashier's open shift, so it counts in the shift's figures, goes to the office with the push job (offline too) and
 * prints the due-collection receipt (ReceiptPrintService picks it). The Livewire validation is turned into the
 * cashier's sentences ({@see DueRefused}). It names no screen and no platform.
 *
 * A payment: `payment_method_id`, `amount` (as typed: "500", "৫০০", "1,250"), `ref` and `card_last4` when it has them.
 */
class DueDesk
{
    /** The largest amount one payment may be (the PC's validation). */
    public const MAX_AMOUNT = 9999999999;

    /** Sales left owing shown on the customer's dues. */
    public const OPEN_SALES = 20;

    public function __construct(protected CustomerCredit $credit, protected CustomerDesk $customers, protected ShiftDesk $shifts, protected DueCollections $collections) {}

    /**
     * A customer's dues, or null when the id is no customer of this till (or the walk-in customer): the card
     * ({@see CustomerDesk::card()}), what the amount starts at (what they owe, nothing when they owe nothing) and their
     * sales left owing ({@see self::openSales()}).
     *
     * @return array{id: string, name: string, mobile: ?string, owed: float, overdue: float, limit: float, over_limit: bool, suggested: ?float, open_sales: list<array{id: string, code: string, date: string, total: float, due: float, due_date: ?string, overdue: bool}>}|null
     */
    public function dues(?string $contactId): ?array
    {
        $card = $this->customers->card($contactId);

        if ($card === null) {
            return null;
        }

        return [
            ...$card,
            // The PC's panel starts with what the customer owes (WithDueCollection::openDueCollection()).
            'suggested' => $card['owed'] > 0 ? $card['owed'] : null,
            'open_sales' => $this->openSales($card['id']),
        ];
    }

    /**
     * The customer's sales on this till still showing an amount owed, newest first: number, date, total, owed, due
     * date and whether it is past. The office settles the oldest of them with a payment.
     *
     * @return list<array{id: string, code: string, date: string, total: float, due: float, due_date: ?string, overdue: bool}>
     */
    public function openSales(string $contactId, int $limit = self::OPEN_SALES): array
    {
        return Order::query()->notDraft()->where('orders.type', 1)->where('orders.contact_id', $contactId)
            ->where('orders.due_amount', '>', 0)->orderByDesc('orders.order_date')->limit($limit)->get()
            ->map(fn (Order $order) => [
                'id' => (string) $order->getKey(),
                'code' => (string) $order->getAttribute('code'),
                'date' => $order->getAttribute('order_date')?->format('d M Y') ?? '',
                'total' => round((float) $order->getAttribute('net_amount'), 2),
                'due' => round((float) $order->getAttribute('due_amount'), 2),
                'due_date' => $order->getAttribute('due_date')?->format('d M Y'),
                'overdue' => $order->getAttribute('due_date') !== null && $order->getAttribute('due_date')->lt(today()),
            ])->values()->all();
    }

    /**
     * Ask the office for the customer's figures now (one quick try; WithDueCollection::refreshDueCustomerFigures()).
     */
    public function refresh(string $contactId): bool
    {
        $contact = $this->contact($contactId);

        return $contact !== null && $this->credit->refresh($contact);
    }

    /**
     * The payment methods a payment may be taken with, the till's cash first (the active cash method, the office's
     * default before the others, then by serial; WithDueCollection::duePaymentRow()).
     *
     * @return list<array{id: string, name: string, cash: bool, card: bool}>
     */
    public function methods(): array
    {
        $methods = PaymentMethod::active()->orderByDesc('is_default')->orderBy('serial')->orderBy('name')->get();
        $cash = $methods->first(fn (PaymentMethod $method) => $method->isCash());

        return $methods->sortBy(fn (PaymentMethod $method) => $cash !== null && (string) $method->id === (string) $cash->id ? 0 : 1)
            ->map(fn (PaymentMethod $method) => [
                'id' => (string) $method->id,
                'name' => (string) $method->getAttribute('name'),
                'cash' => $method->isCash(),
                'card' => $method->isCard(),
            ])->values()->all();
    }

    /**
     * The method a payment starts with: the till's cash, or null when it has none.
     */
    public function defaultMethodId(): ?string
    {
        $first = $this->methods()[0] ?? null;

        return $first !== null && $first['cash'] ? $first['id'] : null;
    }

    /**
     * Why the payment can not be taken, or null (WithDueCollection::collectDue()'s checks): a customer who is not the
     * walk-in one, the cashier's open shift, one to ten payments, each with a method and an amount above 0, a
     * reference of at most 100 characters, the card's last four digits, and a note of at most 500.
     *
     * @param  list<array<string, mixed>>  $payments
     */
    public function problem(?string $cashierId, ?string $contactId, array $payments, ?string $note = null): ?string
    {
        if ($this->contact($contactId) === null) {
            return __('till.due_find_customer');
        }

        if ($this->shifts->current($cashierId) === null) {
            return __('till.due_open_shift');
        }

        if ($payments === []) {
            return __('till.due_enter_amount');
        }

        if (count($payments) > DueCollections::MAX_PAYMENTS) {
            return __('till.due_too_many', ['count' => DueCollections::MAX_PAYMENTS]);
        }

        foreach ($payments as $payment) {
            $methodId = (string) ($payment['payment_method_id'] ?? '');

            if ($methodId === '' || ! PaymentMethod::query()->whereKey($methodId)->exists()) {
                return __('till.due_choose_method');
            }

            $amount = ShiftDesk::amount($payment['amount'] ?? null);

            if ($amount === null) {
                return __('till.due_enter_amount');
            }

            if ($amount <= 0) {
                return __('till.due_more_than_zero');
            }

            if ($amount > self::MAX_AMOUNT) {
                return __('till.due_too_large');
            }

            if (mb_strlen(trim((string) ($payment['ref'] ?? ''))) > 100) {
                return __('till.due_ref_too_long');
            }

            $last4 = trim(numberBnToEn((string) ($payment['card_last4'] ?? '')));

            if ($last4 !== '' && preg_match('/^\d{4}$/', $last4) !== 1) {
                return __('till.due_card_last4');
            }
        }

        if (mb_strlen(trim((string) $note)) > 500) {
            return __('till.due_note_too_long');
        }

        return null;
    }

    /**
     * Take the payment: saved in the cashier's open shift as a due collection, queued for the office.
     *
     * @param  list<array<string, mixed>>  $payments
     *
     * @throws DueRefused
     */
    public function take(?string $cashierId, ?string $contactId, array $payments, ?string $note = null): Order
    {
        $payments = array_values($payments);

        if ($problem = $this->problem($cashierId, $contactId, $payments, $note)) {
            throw new DueRefused($problem);
        }

        $rows = array_map(fn (array $payment) => [
            'payment_method_id' => (string) $payment['payment_method_id'],
            'amount' => ShiftDesk::amount($payment['amount']),
            'ref' => filled($payment['ref'] ?? null) ? trim((string) $payment['ref']) : null,
            'card_last4' => filled($payment['card_last4'] ?? null) ? trim(numberBnToEn((string) $payment['card_last4'])) : null,
        ], $payments);

        try {
            return $this->collections->collect($this->contact($contactId), $rows, $this->shifts->current($cashierId), filled($note) ? trim((string) $note) : null, $cashierId);
        } catch (InvalidArgumentException) {
            throw new DueRefused(__('till.due_not_taken'));
        }
    }

    /**
     * What a saved payment asks of the printer, by the shop's printer choices (as a refund: ReturnDesk::afterRefund()):
     * the receipt at once (a printer chosen and receipts not set to "never"), and the drawer when cash was taken
     * (WithDueCollection: only a cash payment opens it, then as the shop set its drawer).
     *
     * @return array{print: bool, drawer: bool}
     */
    public function afterTake(Order $collection): array
    {
        $printing = app(PrintingDesk::class);
        $choices = $printing->choices();
        $tookCash = $collection->transaction()->with('paymentMethod')->get()
            ->contains(fn (Transaction $transaction) => (bool) $transaction->paymentMethod?->isCash());

        return [
            'print' => filled($choices['printer']) && $choices['after_sale'] !== 'never',
            'drawer' => $tookCash && $printing->afterSale($collection)['drawer'],
        ];
    }

    /**
     * One line about a saved payment (WithDueCollection::dueSummary()), e.g. "Rahim Uddin paid 500.00 ৳ and still
     * owes 200.00 ৳."
     */
    public function summary(Order $collection): string
    {
        $contact = Contact::query()->find($collection->getAttribute('contact_id'));
        $owed = $contact ? $this->credit->owed($contact) : 0.0;
        $values = ['name' => Str::limit((string) $contact?->getAttribute('name'), 40), 'amount' => numberFormat($collection->getAttribute('net_amount'), true)];

        return match (true) {
            $owed > 0 => __('till.due_paid_still_owes', [...$values, 'owed' => numberFormat($owed, true)]),
            $owed < 0 => __('till.due_paid_credit', [...$values, 'credit' => numberFormat(abs($owed), true)]),
            default => __('till.due_paid_nothing_owed', $values),
        };
    }

    /**
     * An active customer of this till who may pay old dues (not the walk-in customer).
     */
    protected function contact(?string $contactId): ?Contact
    {
        if ($this->customers->card($contactId) === null) {
            return null;
        }

        return Contact::query()->find($contactId);
    }
}
