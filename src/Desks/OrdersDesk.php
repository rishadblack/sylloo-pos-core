<?php

namespace Rishadblack\SyllooPosCore\Desks;

use Illuminate\Database\Eloquent\Builder;
use Rishadblack\SyllooPosCore\Models\Order;
use Rishadblack\SyllooPosCore\Models\Transaction;
use Rishadblack\SyllooPosCore\Services\DueCollections;
use Rishadblack\SyllooPosCore\Services\SaleReturns;

/**
 * This till's orders of one day as plain rows (android-till-ux.md §3.9, the Orders list): newest first, with the
 * filters `all`, `not_sent`, `baki` and `held` (the held orders, a chip of Orders by the owner's decision of
 * 2026-11-18), a search by receipt number, customer name or mobile, and each order's sync state as a word. It names no
 * screen and no platform.
 *
 * A row: `id`, `code`, `time` (`Y-m-d H:i:s`, the screen writes it), `customer`, `total`, `paid`, `due`, `kind` (`sale`, `return`, `collection`),
 * `held`, `state` (`synced`, `uploading`, `failed`, `pending`, `held`), `state_text`.
 */
class OrdersDesk
{
    /** Orders shown at most for one day. */
    public const MAX = 200;

    public const FILTERS = ['all', 'not_sent', 'baki', 'held'];

    /**
     * @return list<array{id: string, code: string, time: string, customer: string, total: float, paid: float, due: float, kind: string, held: bool, state: string, state_text: string}>
     */
    public function today(string $filter = 'all', string $search = '', ?string $date = null): array
    {
        $day = $date ?? now()->toDateString();
        $query = Order::query()->with('contact:id,name,mobile')->whereDate('orders.order_date', $day);

        match ($filter) {
            'held' => $query->heldOnly(),
            'not_sent' => $query->notDraft()->whereNull('orders.last_sync_at')->where('orders.from_office', false),
            'baki' => $query->notDraft()->where('orders.type', 1)->where('orders.due_amount', '>', 0),
            default => $query->notDraft(),
        };

        $term = trim(numberBnToEn($search));

        // Only a search with digits looks at the mobile numbers: without any, `%%` matched every customer.
        $digits = preg_replace('/\D/', '', $term);

        if ($term !== '') {
            $query->where(fn (Builder $query) => $query->where('orders.code', 'like', '%'.$term.'%')
                ->orWhereHas('contact', fn (Builder $contact) => $contact->where('contacts.name', 'like', '%'.$term.'%')
                    ->when($digits !== '', fn (Builder $contact) => $contact->orWhereRaw(CustomerDesk::PLAIN_MOBILE.' like ?', ['%'.$digits.'%']))));
        }

        return $query->orderByDesc('orders.order_date')->orderByDesc('orders.created_at')->limit(self::MAX)->get()
            ->map(fn (Order $order) => $this->row($order))->all();
    }

    /**
     * How many orders each filter holds today (the chips' counts).
     *
     * @return array<string, int>
     */
    public function counts(?string $date = null): array
    {
        $day = $date ?? now()->toDateString();
        $base = fn () => Order::query()->whereDate('orders.order_date', $day);

        return [
            'all' => $base()->notDraft()->count(),
            'not_sent' => $base()->notDraft()->whereNull('orders.last_sync_at')->where('orders.from_office', false)->count(),
            'baki' => $base()->notDraft()->where('orders.type', 1)->where('orders.due_amount', '>', 0)->count(),
            'held' => Order::query()->heldOnly()->count(),
        ];
    }

    /**
     * What paid an order, one row per payment in the order it was taken: the method's name ("Store credit" for store
     * credit) and the amount. A sale paid in parts lists each part (cash and card), for the order sheet and Sale saved.
     *
     * @return list<array{name: string, amount: float}>
     */
    public function payments(Order $order): array
    {
        $taken = $order->transaction()->where('transactions.status', 1)->orderBy('transactions.created_at')->orderBy('transactions.id')->get()
            ->map(fn (Transaction $payment) => [
                'payment_method_id' => $payment->getAttribute('payment_method_id'),
                'amount' => (float) $payment->getAttribute('amount'),
                'store_credit' => (bool) $payment->getAttribute('store_credit'),
            ])->all();

        return array_map(fn (array $row) => ['name' => $row['name'], 'amount' => $row['amount']], SaleDesk::paymentList($taken));
    }

    /**
     * @return array{id: string, code: string, time: string, customer: string, total: float, paid: float, due: float, kind: string, held: bool, state: string, state_text: string}
     */
    protected function row(Order $order): array
    {
        $held = $order->isDraft();
        $state = $held ? 'held' : ($order->getAttribute('from_office') ? 'synced' : $order->syncState());

        return [
            'id' => (string) $order->getKey(),
            'code' => (string) $order->getAttribute('code'),
            'time' => $order->getAttribute('order_date') ? $order->getAttribute('order_date')->format('Y-m-d H:i:s') : '',
            'customer' => (string) ($order->contact?->getAttribute('name') ?? ''),
            'total' => round((float) $order->getAttribute('net_amount'), 2),
            'paid' => round((float) $order->getAttribute('paid_amount'), 2),
            'due' => round((float) $order->getAttribute('due_amount'), 2),
            'kind' => match ((int) $order->getAttribute('type')) {
                SaleReturns::TYPE => 'return',
                DueCollections::TYPE => 'collection',
                default => 'sale',
            },
            'held' => $held,
            'state' => $state,
            'state_text' => match (true) {
                $state === 'synced' && $order->needsChecking() => __('till.order_needs_checking'),
                // The office refused it for missing serial numbers (SerialDesk::saveFix()).
                $order->needsSerialFix() => __('till.order_fix_serials'),
                default => __('till.order_'.$state),
            },
        ];
    }
}
