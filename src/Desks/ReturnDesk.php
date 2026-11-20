<?php

namespace Rishadblack\SyllooPosCore\Desks;

use Closure;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Rishadblack\SyllooPosCore\Models\Contact;
use Rishadblack\SyllooPosCore\Models\Order;
use Rishadblack\SyllooPosCore\Models\PaymentMethod;
use Rishadblack\SyllooPosCore\Models\Product;
use Rishadblack\SyllooPosCore\Models\Transaction;
use Rishadblack\SyllooPosCore\Models\User;
use Rishadblack\SyllooPosCore\Services\AuditTrail;
use Rishadblack\SyllooPosCore\Services\SaleReturns;
use Rishadblack\SyllooPosCore\Support\SerialNumbers;

/**
 * Returns, refunds and exchanges as plain values (android-pos-plan.md §5.1, §6.4): the rules of the PC till's
 * `WithTerminalReturn`, line by line, with the Livewire state turned into one plain array, the draft
 * ({@see self::START}), that a face keeps and hands back. The money rules are the core's {@see SaleReturns}.
 *
 * - Against a receipt (scanned or typed, offline too): {@see self::find()} finds the sale (a synced sale is asked from
 *   the office again, as other tills may have returned part of it; a sale of another till comes from the office
 *   online); the lines left to return with their serials ({@see self::lines()}); how many of each come back
 *   ({@see self::setQuantity()}, {@see self::toggleSerial()}, {@see self::setTypedSerials()}); refunded to a method the
 *   sale was paid with or in cash ({@see self::methods()}, {@see self::plan()}).
 * - Without a receipt ({@see self::withoutReceipt()}): products by code with the refund of one
 *   ({@see self::addProduct()}), approved by someone with the `refund` right (the Approval desk; the lines the manager
 *   saw are the lines refunded, {@see self::approval()}), refunded in cash or as store credit of a known customer.
 * - Saved with the PC's reasons ({@see self::reasons()}) in the cashier's open shift, kept in the audit trail
 *   (`refund`), {@see self::save()}.
 * - An exchange: the return is refunded in cash as an exchange credit that pays the next sale
 *   ({@see self::exchangeFor()}, then SaleDesk::withExchange()): a payment of that amount that can not be removed,
 *   printed on that sale's receipt.
 *
 * It names no screen and no platform.
 */
class ReturnDesk
{
    /**
     * A return just begun: no sale yet.
     *
     * `quantities` and `serials` (picked) and `typed_serials` (typed by hand for units sold without one) are by sold
     * line id; `free_lines` are the lines of a return without a receipt (`product_id`, `name`, `quantity`,
     * `unit_refund`, `serials`, as text).
     *
     * @var array{sale_id: ?string, office_unchecked: bool, no_receipt: bool, quantities: array<string, string>, serials: array<string, list<string>>, typed_serials: array<string, string>, free_lines: list<array{product_id: string, name: string, quantity: string, unit_refund: string, serials: string}>, reason: string, method_id: string, store_credit: bool, customer_mobile: string}
     */
    public const START = [
        'sale_id' => null,
        'office_unchecked' => false,
        'no_receipt' => false,
        'quantities' => [],
        'serials' => [],
        'typed_serials' => [],
        'free_lines' => [],
        'reason' => '',
        'method_id' => '',
        'store_credit' => false,
        'customer_mobile' => '',
    ];

    public function __construct(protected SaleReturns $returns, protected ShiftDesk $shifts, protected ApprovalDesk $approvals, protected PrintingDesk $printing) {}

    /**
     * Why the items come back (SaleReturns::REASONS), as kept on the return, with the words the cashier sees.
     *
     * @return array<string, string>
     */
    public static function reasons(): array
    {
        $words = ['return_reason_damaged', 'return_reason_wrong_item', 'return_reason_changed_mind', 'return_reason_not_as_described', 'return_reason_other'];

        return array_combine(SaleReturns::REASONS, array_map(fn (string $key) => __('till.'.$key), $words));
    }

    /**
     * Find the sale of a receipt (WithTerminalReturn::findReturnSale()): a sale of this till by its receipt number or
     * id, asked from the office again when synced; else a sale of another till of the outlet from the office (online).
     * Answers a new draft for it, its first refund method chosen.
     *
     * @return array<string, mixed>
     *
     * @throws ReturnRefused
     */
    public function find(string $code): array
    {
        $code = trim(numberBnToEn($code));

        if ($code === '') {
            throw new ReturnRefused(__('till.return_code_needed'));
        }

        $sale = $this->returns->findSale($code);

        if ($sale) {
            $unchecked = ! $this->returns->refreshFromOffice($sale);
        } else {
            $sale = $this->returns->saleFromOffice($code);
            $unchecked = false;
        }

        if (! $sale) {
            throw new ReturnRefused(__('till.return_no_sale'));
        }

        return [
            ...self::START,
            'sale_id' => (string) $sale->id,
            'office_unchecked' => $unchecked,
            'method_id' => (string) ($this->returns->refundMethods($sale)[0]->id ?? ''),
        ];
    }

    /**
     * A return without a receipt (WithTerminalReturn::returnWithoutReceipt()): refunded in cash unless the cashier
     * chooses store credit.
     *
     * @return array<string, mixed>
     */
    public function withoutReceipt(): array
    {
        $cash = collect($this->returns->refundMethods(null))->first(fn (PaymentMethod $method) => $method->isCash());

        return [...self::START, 'no_receipt' => true, 'method_id' => (string) ($cash?->id ?? '')];
    }

    /**
     * The sale of the draft as the screen shows it: its number, when it was made, its customer (not the walk-in one)
     * and its total; null without one. `date` is the moment (`Y-m-d H:i:s`); the screen writes it.
     *
     * @param  array<string, mixed>  $draft
     * @return array{id: string, code: string, date: string, customer: string, total: float}|null
     */
    public function saleCard(array $draft): ?array
    {
        $sale = $this->saleOf($draft);

        if ($sale === null) {
            return null;
        }

        $contact = $sale->contact;

        return [
            'id' => (string) $sale->id,
            'code' => (string) $sale->code,
            'date' => $sale->order_date ? $sale->order_date->format('Y-m-d H:i:s') : '',
            'customer' => $contact && ! $contact->getAttribute('is_walk_in') ? (string) $contact->name : '',
            'total' => round((float) $sale->net_amount, 2),
        ];
    }

    /**
     * The sale's lines (SaleReturns::returnableLines()): what is left to return of each, the refund of one, the serials
     * sold and not returned yet, and how many serials of units sold without one are typed by hand.
     *
     * @param  array<string, mixed>  $draft
     * @return list<array{id: string, name: string, sold: float, returned: float, left: float, unit_refund: float, serials: list<string>, serial_tracked: bool, typed_serials: int}>
     */
    public function lines(array $draft): array
    {
        $sale = $this->saleOf($draft);

        if ($sale === null) {
            return [];
        }

        $lines = $this->returns->returnableLines($sale);

        return array_values(array_map(fn (array $line, int|string $id) => [
            'id' => (string) $id,
            'name' => $line['name'],
            'sold' => $line['sold'],
            'returned' => $line['returned'],
            'left' => $line['left'],
            'unit_refund' => $line['unit_refund'],
            'serials' => $line['serials'],
            'serial_tracked' => $line['serial_tracked'],
            'typed_serials' => $line['typed_serials'],
        ], $lines, array_keys($lines)));
    }

    /**
     * Where the money may go back (SaleReturns::refundMethods()): the methods the sale was paid with, and cash; cash
     * only without a receipt.
     *
     * @param  array<string, mixed>  $draft
     * @return list<array{id: string, name: string, cash: bool}>
     */
    public function methods(array $draft): array
    {
        return array_map(fn (PaymentMethod $method) => [
            'id' => (string) $method->id,
            'name' => (string) $method->name,
            'cash' => $method->isCash(),
        ], $this->refundMethods($draft));
    }

    /**
     * How many of a sold line come back, at most what is left of it.
     *
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     */
    public function setQuantity(array $draft, string $lineId, float $quantity): array
    {
        $line = collect($this->lines($draft))->firstWhere('id', $lineId);

        if ($line === null) {
            return $draft;
        }

        $quantity = max(0.0, min($quantity, (float) $line['left']));
        $draft['quantities'][$lineId] = $quantity > 0 ? (string) round($quantity, 6) : '0';

        return $draft;
    }

    /**
     * Pick or unpick a serial sold on the line; a serial line's quantity follows its serials.
     *
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     */
    public function toggleSerial(array $draft, string $lineId, string $serial): array
    {
        $line = collect($this->lines($draft))->firstWhere('id', $lineId);

        if ($line === null || ! in_array($serial, $line['serials'], true)) {
            return $draft;
        }

        $picked = array_values((array) ($draft['serials'][$lineId] ?? []));
        $draft['serials'][$lineId] = in_array($serial, $picked, true)
            ? array_values(array_diff($picked, [$serial]))
            : [...$picked, $serial];

        return $this->serialQuantity($draft, $lineId);
    }

    /**
     * The serials typed by hand for units sold without one (one per line, or a pasted list).
     *
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     */
    public function setTypedSerials(array $draft, string $lineId, string $typed): array
    {
        $draft['typed_serials'][$lineId] = trim($typed);

        return $this->serialQuantity($draft, $lineId);
    }

    /**
     * Without a receipt, a product by its code comes back: one of it at its price (WithTerminalReturn::addReturnProduct()).
     *
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     *
     * @throws ReturnRefused
     */
    public function addProduct(array $draft, string $code): array
    {
        $product = Product::query()->where('code', trim($code))->first();

        if (! $product) {
            throw new ReturnRefused(__('till.no_product_with_code', ['code' => Str::limit(trim($code), 40)]));
        }

        $draft['free_lines'][] = [
            'product_id' => (string) $product->id,
            'name' => (string) $product->name,
            'quantity' => '1',
            'unit_refund' => (string) round((float) $product->net_sale_price, 2),
            'serials' => '',
        ];

        return $draft;
    }

    /**
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     */
    public function removeProduct(array $draft, int $index): array
    {
        unset($draft['free_lines'][$index]);
        $draft['free_lines'] = array_values($draft['free_lines']);

        return $draft;
    }

    /**
     * A field of a line without a receipt: `quantity`, `unit_refund` (the refund of one) or `serials`.
     *
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     */
    public function setFreeLine(array $draft, int $index, string $field, string $value): array
    {
        if (! isset($draft['free_lines'][$index]) || ! in_array($field, ['quantity', 'unit_refund', 'serials'], true)) {
            return $draft;
        }

        $value = trim(numberBnToEn($value));

        if ($field !== 'serials') {
            $number = (float) preg_replace('/[^0-9.]/', '', $value);
            $value = (string) ($field === 'quantity' ? max(0.0, round($number, 6)) : max(0.0, round($number, 2)));
        }

        $draft['free_lines'][$index][$field] = $value;

        return $draft;
    }

    /**
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     */
    public function setReason(array $draft, string $reason): array
    {
        $draft['reason'] = in_array($reason, SaleReturns::REASONS, true) ? $reason : '';

        return $draft;
    }

    /**
     * The refund method (one of {@see self::methods()}); choosing one turns store credit off.
     *
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     */
    public function setMethod(array $draft, string $methodId): array
    {
        if (in_array($methodId, array_column($this->methods($draft), 'id'), true)) {
            $draft['method_id'] = $methodId;
            $draft['store_credit'] = false;
        }

        return $draft;
    }

    /**
     * Without a receipt only: keep the refund as store credit of the customer with this mobile number.
     *
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     */
    public function setStoreCredit(array $draft, bool $on, string $mobile = ''): array
    {
        $draft['store_credit'] = $on && ! empty($draft['no_receipt']);
        $draft['customer_mobile'] = trim($mobile);

        return $draft;
    }

    /**
     * The sold lines chosen to come back, with their serials, picked and typed (WithTerminalReturn::chosenSaleLines()).
     *
     * @param  array<string, mixed>  $draft
     * @return array<string, array{quantity: mixed, serials: list<string>}>
     */
    public function chosen(array $draft, bool $clampToLeft = false): array
    {
        $left = collect($this->lines($draft))->pluck('left', 'id');

        return collect((array) $draft['quantities'])
            ->map(fn ($quantity, $id) => [
                'quantity' => $clampToLeft ? min((float) $quantity, (float) ($left[$id] ?? 0)) : $quantity,
                'serials' => [...array_values((array) ($draft['serials'][$id] ?? [])), ...SerialNumbers::split((string) ($draft['typed_serials'][$id] ?? ''))],
            ])
            ->filter(fn (array $line) => (float) $line['quantity'] > 0)
            ->all();
    }

    /**
     * What the customer gets back for what is chosen (WithTerminalReturn::returnTotal()).
     *
     * @param  array<string, mixed>  $draft
     */
    public function total(array $draft): float
    {
        if (! empty($draft['no_receipt'])) {
            return round(collect($draft['free_lines'])->sum(fn (array $line) => (float) $line['quantity'] * (float) $line['unit_refund']), 2);
        }

        return $this->plan($draft)['refund'] ?? 0.0;
    }

    /**
     * How the refund of what is chosen of the sale goes back (SaleReturns::quote()): null without a sale or lines.
     *
     * @param  array<string, mixed>  $draft
     * @return array{value: float, refund: float, store_credit: float, method: float, cash: float, rounding: float, off_due: float}|null
     */
    public function plan(array $draft): ?array
    {
        $sale = $this->saleOf($draft);
        $lines = $this->chosen($draft, clampToLeft: true);

        if (! $sale || $lines === []) {
            return null;
        }

        try {
            return $this->returns->quote($sale, $lines, $this->methodOf($draft, false));
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Why the items can not be chosen like this yet (the second step), or null.
     *
     * @param  array<string, mixed>  $draft
     */
    public function itemsProblem(array $draft): ?string
    {
        $chosen = ! empty($draft['no_receipt'])
            ? collect($draft['free_lines'])->contains(fn (array $line) => (float) $line['quantity'] > 0)
            : $this->chosen($draft) !== [];

        return $chosen ? null : __('till.return_choose_items');
    }

    /**
     * Why the return can not be saved now (WithTerminalReturn::submitReturn()'s checks), or null: a reason, the
     * refund method (not for an exchange), the cashier's open shift and something chosen.
     *
     * @param  array<string, mixed>  $draft
     */
    public function problem(array $draft, bool $exchange, ?string $cashierId): ?string
    {
        if (! in_array($draft['reason'] ?? '', SaleReturns::REASONS, true)) {
            return __('till.return_reason_needed');
        }

        if (! $exchange && blank($draft['method_id'] ?? null)) {
            return __('till.return_method_needed');
        }

        if ($this->shifts->current($cashierId) === null) {
            return __('till.return_shift_first');
        }

        if (empty($draft['no_receipt']) && $this->saleOf($draft) === null) {
            return __('till.return_no_sale');
        }

        return $this->itemsProblem($draft);
    }

    /**
     * Whether a manager approves it (the `refund` right): every return without a receipt.
     *
     * @param  array<string, mixed>  $draft
     */
    public function needsApproval(array $draft): bool
    {
        return ! empty($draft['no_receipt']);
    }

    /**
     * What the manager is asked to approve.
     *
     * @param  array<string, mixed>  $draft
     */
    public function approvalTitle(array $draft): string
    {
        return __('till.approve_refund_no_receipt', ['amount' => numberFormat($this->total($draft), true)]);
    }

    /**
     * What a manager approves for a return without a receipt (WithTerminalReturn::noReceiptApproval()): the lines,
     * the total, how the money goes back and to whom. {@see self::save()} refunds only when the return still matches it.
     *
     * @param  array<string, mixed>  $draft
     * @return array{lines: list<array{product_id: string, quantity: string, unit_refund: string, serials: string}>, total: string, method: string, store_credit: bool, customer: string}
     */
    public function approval(array $draft): array
    {
        return [
            'lines' => array_values(array_map(fn (array $line) => [
                'product_id' => (string) ($line['product_id'] ?? ''),
                'quantity' => (string) round((float) ($line['quantity'] ?? 0), 6),
                'unit_refund' => (string) round((float) ($line['unit_refund'] ?? 0), 6),
                'serials' => trim((string) ($line['serials'] ?? '')),
            ], (array) $draft['free_lines'])),
            'total' => numberFormat($this->total($draft)),
            'method' => (string) $draft['method_id'],
            'store_credit' => (bool) $draft['store_credit'],
            'customer' => trim((string) $draft['customer_mobile']),
        ];
    }

    /**
     * Refund what comes back (WithTerminalReturn::doReturn()): in the cashier's open shift, kept in the audit trail
     * (`refund`). Without a receipt it needs the cashier's `refund` right or `$approvedBy`, and `$approved` (what the
     * manager saw, {@see self::approval()}) must still match. A synced sale is asked from the office again right before
     * the money goes back. An exchange is refunded in cash, for the next sale ({@see self::exchangeFor()}).
     *
     * @param  array<string, mixed>  $draft
     * @param  array<string, mixed>|null  $approved
     *
     * @throws ReturnRefused
     */
    public function save(array $draft, bool $exchange, ?string $cashierId, ?array $approved = null, ?string $approvedBy = null): Order
    {
        if ($problem = $this->problem($draft, $exchange, $cashierId)) {
            throw new ReturnRefused($problem);
        }

        $noReceipt = ! empty($draft['no_receipt']);

        if ($noReceipt && blank($approvedBy) && ! $this->approvals->cashierMay($cashierId, ApprovalDesk::REFUND)) {
            throw new ReturnRefused(__('till.return_needs_approval'));
        }

        if ($noReceipt && $approved !== $this->approval($draft)) {
            throw new ReturnRefused(__('till.return_changed_after_approval'));
        }

        // What other tills returned of a synced sale, asked again right before the money goes back.
        if (! $noReceipt && ($sale = $this->saleOf($draft))) {
            $this->returns->refreshFromOffice($sale);
        }

        $sale = $noReceipt ? null : $this->saleOf($draft);
        $method = $this->methodOf($draft, $exchange);
        $storeCredit = ! $exchange && $noReceipt && (bool) $draft['store_credit'];
        $customer = $storeCredit ? $this->customerByMobile((string) $draft['customer_mobile']) : null;

        if (! $method) {
            throw new ReturnRefused($exchange ? __('till.exchange_needs_cash') : __('till.return_method_needed'));
        }

        if ($storeCredit && $customer === null) {
            throw new ReturnRefused(__('till.return_store_credit_customer'));
        }

        $lines = $noReceipt
            ? array_map(fn (array $line) => [...$line, 'serials' => preg_split('/[\s,]+/', (string) $line['serials'], -1, PREG_SPLIT_NO_EMPTY)], $this->approval($draft)['lines'])
            : $this->chosen($draft);
        $shiftId = (string) $this->shifts->current($cashierId)?->id;

        try {
            $return = $this->asCashier($cashierId, fn () => $this->returns->create($sale, $lines, $method, (string) $draft['reason'], $storeCredit, $approvedBy, $customer, $shiftId));
        } catch (InvalidArgumentException $exception) {
            throw new ReturnRefused($exception->getMessage());
        }

        AuditTrail::record('refund', [
            'return' => $return->code,
            'sale' => $sale?->code,
            'amount' => (float) $return->paid_amount,
            'method' => $method->name,
            'store_credit' => $storeCredit,
            'exchange' => $exchange,
        ], (string) $draft['reason'], (string) $return->code, $approvedBy, blank($cashierId) ? null : $cashierId);

        return $return;
    }

    /**
     * How the refund went back, e.g. "60.00 ৳ back by Card, 30.00 ৳ back by Cash, 20.00 ৳ kept as store credit."
     * (WithTerminalReturn::refundSummary()).
     */
    public function summary(Order $return): string
    {
        $parts = $return->transaction->map(fn (Transaction $transaction) => $transaction->store_credit
            ? __('till.refund_part_credit', ['amount' => numberFormat($transaction->amount, true)])
            : __('till.refund_part_method', ['amount' => numberFormat($transaction->amount, true), 'method' => $transaction->paymentMethod?->name ?? __('till.cash')]))->all();
        $offDue = round((float) $return->due_amount, 2);

        if ($offDue > 0) {
            $parts[] = __('till.refund_part_off_due', ['amount' => numberFormat($offDue, true)]);
        }

        return $parts === [] ? __('till.refund_nothing') : implode(', ', $parts).'.';
    }

    /**
     * What a saved refund asks of the printer, by the shop's printer choices: the refund receipt at once (a printer
     * chosen and receipts not set to "never"; the PC prints every refund receipt), and the drawer for money paid out
     * in cash (PrintingDesk::afterSale()). An exchange pays nothing out.
     *
     * @return array{print: bool, drawer: bool}
     */
    public function afterRefund(Order $return, bool $exchange = false): array
    {
        $choices = $this->printing->choices();
        $paidOutCash = $return->transaction->reject(fn (Transaction $transaction) => $transaction->store_credit)
            ->contains(fn (Transaction $transaction) => (bool) $transaction->paymentMethod?->isCash());

        return [
            'print' => ! $exchange && filled($choices['printer']) && $choices['after_sale'] !== 'never',
            'drawer' => ! $exchange && $paidOutCash && $this->printing->afterSale($return)['drawer'],
        ];
    }

    /**
     * The exchange credit of a return for the next sale (WithTerminalReturn::startExchange()): the money it paid out
     * (not to store credit) as a payment that stays on the sale, and the sale's customer (not the walk-in one).
     *
     * @return array{return_id: string, code: string, credit: float, contact_id: ?string, payment: array<string, mixed>}
     *
     * @throws ReturnRefused
     */
    public function exchangeFor(string $returnId): array
    {
        $return = Order::query()->where('type', SaleReturns::TYPE)->notDraft()->with(['transaction', 'returnOf.contact'])->find($returnId);

        if ($return === null) {
            throw new ReturnRefused(__('till.exchange_gone'));
        }

        if (Order::query()->where('exchange_return_id', $return->id)->exists()) {
            throw new ReturnRefused(__('till.exchange_used', ['code' => $return->code]));
        }

        $credit = SaleReturns::exchangeCredit($return);

        if ($credit <= 0) {
            throw new ReturnRefused(__('till.exchange_nothing_left', ['code' => $return->code]));
        }

        $contact = $return->returnOf?->contact;

        return [
            'return_id' => (string) $return->id,
            'code' => (string) $return->code,
            'credit' => $credit,
            'contact_id' => $contact && ! $contact->getAttribute('is_walk_in') ? (string) $contact->id : null,
            'payment' => [
                'payment_method_id' => (string) $return->transaction->first(fn (Transaction $transaction) => ! $transaction->store_credit)?->payment_method_id,
                'ref' => 'Exchange credit '.$return->code,
                'card_last4' => null,
                'amount' => numberFormat($credit),
                'charge' => null,
                'charge_amount' => 0,
                'net_amount' => numberFormat($credit),
                'store_credit' => false,
                'exchange' => true,
            ],
        ];
    }

    /**
     * An exchange left without a sale: the refund goes back in cash (WithTerminalReturn::warnUnfinishedExchange()).
     */
    public function unfinishedExchange(string $returnId): ?string
    {
        $return = Order::query()->where('type', SaleReturns::TYPE)->find($returnId);

        return $return ? __('till.exchange_not_finished', ['amount' => numberFormat(SaleReturns::exchangeCredit($return), true), 'code' => $return->code]) : null;
    }

    /**
     * @param  array<string, mixed>  $draft
     */
    protected function saleOf(array $draft): ?Order
    {
        return empty($draft['no_receipt']) && filled($draft['sale_id'] ?? null) ? $this->returns->findSale((string) $draft['sale_id']) : null;
    }

    /**
     * @param  array<string, mixed>  $draft
     * @return list<PaymentMethod>
     */
    protected function refundMethods(array $draft): array
    {
        return $this->returns->refundMethods($this->saleOf($draft));
    }

    /**
     * The chosen refund method, or cash for an exchange (WithTerminalReturn::returnMethod()).
     *
     * @param  array<string, mixed>  $draft
     */
    protected function methodOf(array $draft, bool $exchange): ?PaymentMethod
    {
        $methods = collect($this->refundMethods($draft));

        return $exchange
            ? $methods->first(fn (PaymentMethod $method) => $method->isCash())
            : $methods->first(fn (PaymentMethod $method) => (string) $method->id === (string) $draft['method_id']);
    }

    /**
     * A serial line's quantity follows the serials chosen for it, picked and typed.
     *
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     */
    protected function serialQuantity(array $draft, string $lineId): array
    {
        $line = collect($this->lines($draft))->firstWhere('id', $lineId);

        if ($line !== null && $line['serial_tracked']) {
            $count = count((array) ($draft['serials'][$lineId] ?? [])) + count(SerialNumbers::split((string) ($draft['typed_serials'][$lineId] ?? '')));
            $draft['quantities'][$lineId] = (string) $count;
        }

        return $draft;
    }

    protected function customerByMobile(string $mobile): ?Contact
    {
        $mobile = trim($mobile);

        if ($mobile === '') {
            return null;
        }

        return Contact::query()->where('mobile', $mobile)->first()
            ?? Contact::query()->where('mobile', CustomerDesk::mobile($mobile))->first();
    }

    /**
     * Save in the cashier's name: a till without a web session (the phone) names its cashier for the return's
     * `created_by`, as SaleReturns takes it from the signed-in user.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    protected function asCashier(?string $cashierId, Closure $work): mixed
    {
        $guard = Auth::guard();
        $cashier = blank($cashierId) || $guard->check() ? null : User::query()->find($cashierId);

        if ($cashier === null) {
            return $work();
        }

        $guard->setUser($cashier);

        try {
            return $work();
        } finally {
            $guard->forgetUser();
        }
    }
}
