<?php

namespace Rishadblack\SyllooPosCore\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Rishadblack\SyllooPosCore\Jobs\RegisterSync;
use Rishadblack\SyllooPosCore\Models\AuditLog;
use Rishadblack\SyllooPosCore\Models\CashMovement;
use Rishadblack\SyllooPosCore\Models\Order;
use Rishadblack\SyllooPosCore\Models\PaymentMethod;
use Rishadblack\SyllooPosCore\Models\Shift;
use Rishadblack\SyllooPosCore\Models\Transaction;
use Rishadblack\SyllooPosCore\Models\User;
use Rishadblack\SyllooPosCore\Support\TillNumbers;

/**
 * Shifts (audit Phase 3): every cashier opens their own shift with a float before selling, may put cash in or take it
 * out, sees the X figures at any time and closes with a cash count, which prints the Z report. The cash the drawer
 * should hold is the float, plus cash taken, less change given, less cash refunded, plus cash of old dues collected,
 * plus cash put in, less cash taken out. One shift is
 * open on the terminal at a time (one drawer); it is a session of the ERP's cash register for this terminal, opened
 * and closed there when the till is online (RegisterSync).
 */
class ShiftRegister
{
    /**
     * The shift the cashier has open on this terminal, or null.
     */
    public function current(?User $user = null): ?Shift
    {
        $userId = $user?->id ?? Auth::id();

        return $userId ? Shift::query()->open()->where('user_id', $userId)->latest('opened_at')->first() : null;
    }

    /**
     * The shift open on this terminal, whoever's it is (one drawer, one shift).
     */
    public function openOnTerminal(): ?Shift
    {
        return Shift::query()->open()->latest('opened_at')->first();
    }

    public function open(User $user, float $float): Shift
    {
        if ($float < 0) {
            throw new InvalidArgumentException('The float can not be negative.');
        }

        return DB::transaction(function () use ($user, $float) {
            if ($shift = $this->current($user)) {
                return $shift;
            }

            if ($this->openOnTerminal()) {
                throw new InvalidArgumentException('Another shift is still open on this terminal.');
            }

            $shift = Shift::query()->create([
                'number' => (int) Shift::query()->max('number') + 1,
                'user_id' => $user->id,
                'opened_at' => now(),
                'opening_float' => round($float, 2),
                'register_status' => RegisterSync::TO_OPEN,
            ]);

            RegisterSync::dispatch();

            return $shift;
        });
    }

    public function move(Shift $shift, string $type, float $amount, ?string $reason, ?string $approvedBy = null, ?string $categoryId = null): CashMovement
    {
        if (! in_array($type, [CashMovement::IN, CashMovement::OUT], true) || $amount <= 0 || ! $shift->isOpen()) {
            throw new InvalidArgumentException('Not a cash movement this shift can take.');
        }

        $movement = $shift->cashMovements()->create([
            'type' => $type,
            'amount' => round($amount, 2),
            'reason' => $reason !== null ? mb_substr($reason, 0, 191) : null,
            'daily_category_id' => $categoryId,
            'user_id' => Auth::id() ?? $shift->user_id,
            'approved_by' => $approvedBy,
        ]);

        RegisterSync::dispatch();

        return $movement;
    }

    /**
     * The shift's figures: what the X report shows while it is open, frozen in `totals` once it is closed.
     *
     * @return array{sales_count: int, sales_total: float, discounts: float, vat: float, due: float, payments: list<array{method: string, cash: bool, amount: float}>, refunds_count: int, refunds_total: float, refunds: list<array{method: string, cash: bool, amount: float}>, cash_refunded: float, store_credit: float, due_collections_count: int, due_collected: float, collections: list<array{method: string, cash: bool, amount: float}>, cash_collected: float, cash_received: float, change_given: float, cash_in: float, cash_out: float, opening_float: float, expected_cash: float, voids: int, cleared_orders: int, price_changes: int, drawer_opens: int, waiting_count: int, waiting_amount: float}
     */
    public function summary(Shift $shift): array
    {
        if (! $shift->isOpen() && is_array($shift->totals)) {
            return $shift->totals;
        }

        // Everything rung up in the shift in one read: sales, returns and old dues customers paid without a sale
        // (DueCollections; their cash is drawer cash like a sale's).
        $rungUp = Order::query()->where('shift_id', $shift->id)->whereIn('type', [1, SaleReturns::TYPE, DueCollections::TYPE])->notDraft()
            ->get(['id', 'type', 'net_amount', 'discount_amount', 'vat_amount', 'due_amount', 'pay_change_amount', 'paid_amount', 'sync_status'])
            ->groupBy('type');
        $orders = $rungUp->get(1, new Collection);
        $returns = $rungUp->get(SaleReturns::TYPE, new Collection);
        $collections = $rungUp->get(DueCollections::TYPE, new Collection);

        $paid = $rungUp->isEmpty() ? new Collection : $this->paidByMethod($shift);
        [$creditRefunds, $moneyRefunds] = $paid->get(SaleReturns::TYPE, new Collection)->partition(fn (array $row) => $row['store_credit']);
        $payments = $this->byMethod($paid->get(1, new Collection));
        $refunds = $this->byMethod($moneyRefunds);
        $storeCredit = round((float) $creditRefunds->sum('total'), 2);
        $collected = $this->byMethod($paid->get(DueCollections::TYPE, new Collection));
        $cashCollected = round(collect($collected)->where('cash', true)->sum('amount'), 2);
        $cashRefunded = round(collect($refunds)->where('cash', true)->sum('amount'), 2);

        $movements = $shift->cashMovements()->get(['type', 'amount']);
        $cashReceived = round(collect($payments)->where('cash', true)->sum('amount'), 2);
        $change = round((float) $orders->sum('pay_change_amount'), 2);
        $cashIn = round((float) $movements->where('type', CashMovement::IN)->sum('amount'), 2);
        $cashOut = round((float) $movements->where('type', CashMovement::OUT)->sum('amount'), 2);
        $audit = AuditLog::query()
            ->where('user_id', $shift->user_id)
            ->where('occurred_at', '>=', $shift->opened_at)
            ->when($shift->closed_at, fn ($query) => $query->where('occurred_at', '<=', $shift->closed_at))
            ->selectRaw('action, COUNT(*) as total')
            ->groupBy('action')
            ->pluck('total', 'action');

        $openTables = app(TableBills::class)->totals();
        // Sales and collections the office keeps for a manager to check (erp: §8q item 5): their money is in the drawer
        // and counts in the expected cash; the office books them once checked.
        $waiting = $orders->concat($collections)->where('sync_status', Order::SYNC_STATUS_WITH_ISSUES);

        return [
            'sales_count' => $orders->count(),
            'sales_total' => round((float) $orders->sum('net_amount'), 2),
            'discounts' => round((float) $orders->sum('discount_amount'), 2),
            'vat' => round((float) $orders->sum('vat_amount'), 2),
            'due' => round((float) $orders->sum('due_amount'), 2),
            'payments' => $payments,
            'refunds_count' => $returns->count(),
            'refunds_total' => round((float) $returns->sum('net_amount'), 2),
            'refunds' => $refunds,
            'cash_refunded' => $cashRefunded,
            'store_credit' => $storeCredit,
            'cash_received' => $cashReceived,
            'change_given' => $change,
            'cash_in' => $cashIn,
            'cash_out' => $cashOut,
            'opening_float' => round((float) $shift->opening_float, 2),
            'due_collections_count' => $collections->count(),
            'due_collected' => round((float) $collections->sum('net_amount'), 2),
            'collections' => $collected,
            'cash_collected' => $cashCollected,
            'expected_cash' => round((float) $shift->opening_float + $cashReceived - $change - $cashRefunded + $cashCollected + $cashIn - $cashOut, 2),
            'voids' => (int) ($audit['void_line'] ?? 0),
            'cleared_orders' => (int) ($audit['clear_order'] ?? 0),
            'price_changes' => (int) ($audit['line_discount'] ?? 0) + (int) ($audit['price_override'] ?? 0),
            'drawer_opens' => (int) ($audit['drawer_open'] ?? 0),
            'waiting_count' => $waiting->count(),
            'waiting_amount' => round((float) $waiting->sum('paid_amount'), 2),
            // Bills still open when the report was made: they carry over and count in the shift they are paid in.
            ...($openTables['count'] > 0 ? ['open_tables_count' => $openTables['count'], 'open_tables_amount' => $openTables['amount']] : []),
        ];
    }

    /**
     * What was handed over in the shift, by order type, then per payment method and store credit or not.
     *
     * @return Collection<int, Collection<int, array{type: int, method: string, cash: bool, store_credit: bool, total: float}>>
     */
    protected function paidByMethod(Shift $shift): Collection
    {
        $rows = Transaction::query()
            ->join('orders', 'orders.id', '=', 'transactions.order_id')
            ->where('orders.shift_id', $shift->id)
            ->whereIn('orders.type', [1, SaleReturns::TYPE, DueCollections::TYPE])
            ->where('orders.status', '!=', Order::STATUS_DRAFT)
            ->whereNull('orders.deleted_at')
            ->selectRaw('orders.type as order_type, transactions.payment_method_id as method_id, transactions.store_credit as store_credit, SUM(transactions.amount) as total')
            ->groupBy('orders.type', 'transactions.payment_method_id', 'transactions.store_credit')
            ->orderBy('orders.type')->orderBy('transactions.payment_method_id')->orderBy('transactions.store_credit')
            ->toBase()
            ->get();

        $methods = $rows->isEmpty() ? new Collection : PaymentMethod::withTrashed()->get()->keyBy('id');

        return $rows->map(function (object $row) use ($methods) {
            $method = $row->store_credit ? null : $methods->get($row->method_id);

            return [
                'type' => (int) $row->order_type,
                'method' => $row->store_credit ? 'Store credit' : (string) ($method?->name ?? 'Other'),
                'cash' => (bool) $method?->isCash(),
                'store_credit' => (bool) $row->store_credit,
                'total' => (float) $row->total,
            ];
        })->groupBy('type');
    }

    /**
     * Payments by method (largest first), store credit as a line of its own.
     *
     * @param  Collection<int, array{type: int, method: string, cash: bool, store_credit: bool, total: float}>  $rows
     * @return list<array{method: string, cash: bool, amount: float}>
     */
    protected function byMethod(Collection $rows): array
    {
        return $rows
            ->groupBy(fn (array $row) => $row['method'].'|'.(int) $row['cash'])
            ->map(fn (Collection $same) => [
                'method' => $same->first()['method'],
                'cash' => $same->first()['cash'],
                'amount' => round((float) $same->sum(fn (array $row) => round($row['total'], 2)), 2),
            ])
            ->values()
            ->sortByDesc('amount')
            ->values()
            ->all();
    }

    /**
     * Why the cash handed over to the main office at the close can not be taken, or null when it can: it is not
     * negative and not more than the counted cash (the till has no cash drop, so the rest is the closing float).
     * Plain values, so every till's Close shift screen checks the same before it closes.
     */
    public function handoverProblem(float $countedCash, float $handover): ?string
    {
        return match (true) {
            $handover < 0 => __('shift.handover_negative'),
            round($handover, 2) > round($countedCash, 2) => __('shift.handover_more_than_counted'),
            default => null,
        };
    }

    /**
     * The cash left in the drawer after the close: the counted cash less the handover (never below 0).
     */
    public function closingFloat(float $countedCash, float $handover = 0): float
    {
        return max(round($countedCash - max($handover, 0), 2), 0.0);
    }

    /**
     * Close the shift with the cash counted in the drawer, of which `$handover` goes to the main office (sent with
     * the register close, in transit there until the accountant accepts it); its figures are frozen and it goes to
     * the ERP.
     *
     * @throws InvalidArgumentException when the count or the handover can not be taken (handoverProblem)
     */
    public function close(Shift $shift, float $countedCash, ?string $note = null, float $handover = 0): Shift
    {
        if (! $shift->isOpen()) {
            return $shift;
        }

        if ($countedCash < 0) {
            throw new InvalidArgumentException('The counted cash can not be negative.');
        }

        if ($problem = $this->handoverProblem($countedCash, $handover)) {
            throw new InvalidArgumentException($problem);
        }

        $shift->closed_at = now();
        $totals = $this->summary($shift);

        $shift->forceFill([
            'totals' => $totals,
            'expected_cash' => $totals['expected_cash'],
            'counted_cash' => round($countedCash, 2),
            'handover_amount' => round($handover, 2),
            'difference' => round($countedCash - $totals['expected_cash'], 2),
            'close_note' => filled($note) ? mb_substr(trim((string) $note), 0, 191) : null,
            // What the office said at the opening is done with; what it says about the close is kept from here on.
            'register_message' => $shift->register_status === RegisterSync::OPEN ? null : $shift->register_message,
        ])->save();

        RegisterSync::dispatch();

        return $shift;
    }

    /**
     * What the office said about the last closed shift, for the Shift panel of the next shift: a handover the accountant
     * refused (with the reason), a refused close, a handover the office can not take yet, the handover it took or
     * accepted. Null when there is nothing to say.
     */
    public function previousShiftNotice(): ?string
    {
        $shift = Shift::query()->whereNotNull('closed_at')->latest('closed_at')->first();

        if (! $shift) {
            return null;
        }

        $amount = TillNumbers::format((float) $shift->handover_amount, true);
        $message = match (true) {
            $shift->handoverRefused() => $this->handoverRefusedSentence($shift),
            in_array($shift->register_status, [RegisterSync::OPEN, RegisterSync::REFUSED, RegisterSync::CLOSED], true) && filled($shift->register_message) => (string) $shift->register_message,
            ! $shift->hasHandover() => null,
            $shift->register_status === RegisterSync::CLOSED && (int) $shift->handover_status === Shift::HANDOVER_ACCEPTED => __('shift.handover_accepted', ['amount' => $amount]),
            $shift->register_status === RegisterSync::CLOSED => filled($shift->handover_account)
                ? __('shift.handover_sent', ['amount' => $amount, 'account' => $shift->handover_account])
                : __('shift.handover_sent_no_account', ['amount' => $amount]),
            $shift->register_status === RegisterSync::OPEN => __('shift.handover_waiting', ['amount' => $amount]),
            in_array($shift->register_status, [RegisterSync::NO_REGISTER, RegisterSync::REFUSED], true) => __('shift.handover_by_hand', ['amount' => $amount]),
            default => null,
        };

        return $message !== null ? __('shift.previous_shift', ['number' => $shift->number, 'message' => $message]) : null;
    }

    /**
     * The handover the accountant refused, with the reason (owner 2026-12-10): its cash came back to the counter. The
     * same words on the PC and the Android till.
     */
    public function handoverRefusedSentence(Shift $shift): string
    {
        $amount = TillNumbers::format((float) $shift->handover_amount, true);

        return filled($shift->handover_refuse_reason)
            ? __('shift.handover_refused', ['amount' => $amount, 'reason' => (string) $shift->handover_refuse_reason])
            : __('shift.handover_refused_no_reason', ['amount' => $amount]);
    }

    /**
     * What happens to the handover of a shift just closed: it goes with the register close, or, with no register open
     * in the office (none for this till, or the opening refused), the cashier takes it to the main office by hand.
     */
    public function handoverSentence(Shift $shift): string
    {
        $key = in_array($shift->register_status, [RegisterSync::NO_REGISTER, RegisterSync::REFUSED], true) ? 'shift.handover_by_hand' : 'shift.handover_waiting';

        return __($key, ['amount' => TillNumbers::format((float) $shift->handover_amount, true)]);
    }

    /**
     * The office register line of the Shift panel, in the till's language: open, opens when online, none for this
     * till, closed, or what the office said when it refused. The same on the PC and the Android till.
     */
    public function registerLine(Shift $shift): string
    {
        $message = filled($shift->register_message) ? (string) $shift->register_message : null;

        return match ($shift->register_status) {
            RegisterSync::OPEN => trim(__('shift.register_open').' '.$message),
            RegisterSync::TO_OPEN => $message ?? __('shift.register_to_open'),
            RegisterSync::NO_REGISTER => __('shift.register_none'),
            RegisterSync::CLOSED => $message ?? __('shift.register_closed'),
            default => $message ?? __('shift.register_not_open'),
        };
    }
}
