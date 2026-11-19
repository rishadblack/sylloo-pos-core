<?php

namespace Rishadblack\SyllooPosCore\Desks;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Rishadblack\SyllooPosCore\Jobs\PushErpJob;
use Rishadblack\SyllooPosCore\Models\Order;
use Rishadblack\SyllooPosCore\Models\OrderItem;
use Rishadblack\SyllooPosCore\Models\Product;
use Rishadblack\SyllooPosCore\Services\ErpApiService;
use Rishadblack\SyllooPosCore\Services\SyncStatusService;
use Rishadblack\SyllooPosCore\Support\SerialNumbers;
use Throwable;

/**
 * Serial numbers (the ERP's "Serialize"), as the PC till's WithTerminalSerials and OrderList's "Fix serial numbers"
 * have them; it names no screen and no platform. The cart's serial lines live on the sale desk
 * ({@see SaleDesk::addSerials()}); this desk holds what they share: why a serial can not go on a line, the office's
 * check (online, one quick try; offline a serial is taken "Not checked – offline", the office checks every sale it
 * receives), the warning when another sale of this till has the serial, the lookup of an unknown scanned code as a
 * serial, and the fix of a saved sale the office refused for missing serials ({@see self::saveFix()}).
 *
 * A note is a warning the cashier may accept, never a refusal: only a serial already on this sale, or one too long,
 * is refused.
 */
class SerialDesk
{
    /**
     * Whether a scanned code is worth asking the office about as a serial number: at least 4 characters, not longer
     * than a serial can be and without spaces (WithTerminalSerials::couldBeSerial()).
     */
    public static function couldBeSerial(string $code): bool
    {
        return mb_strlen($code) >= 4 && mb_strlen($code) <= SerialNumbers::MAX_LENGTH && ! preg_match('/\s/u', $code);
    }

    /**
     * Why a serial can not go on the line of `$productId`: too long, or already on this sale (on any line: one unit is
     * one item). Null when it may.
     *
     * @param  list<array<string, mixed>>  $lines  the sale's lines
     */
    public function problem(array $lines, string $productId, string $serial): ?string
    {
        if (mb_strlen($serial) > SerialNumbers::MAX_LENGTH) {
            return __('till.serial_too_long', ['serial' => Str::limit($serial, 20), 'max' => SerialNumbers::MAX_LENGTH]);
        }

        $needle = mb_strtolower($serial);

        foreach ($lines as $line) {
            foreach ($line['serials'] ?? [] as $existing) {
                if (mb_strtolower((string) $existing) === $needle) {
                    return (string) ($line['product_id'] ?? '') === $productId
                        ? __('till.serial_on_sale', ['serial' => $serial])
                        : __('till.serial_on_sale_for', ['serial' => $serial, 'name' => Str::limit((string) ($line['name'] ?? __('till.serial_another_item')), 40)]);
                }
            }
        }

        return null;
    }

    /**
     * The warning a new serial of the product gets: the office's answer (offline: "Not checked – offline") and another
     * sale of this till that has it. Null when the office says it is in stock here and no other sale has it.
     */
    public function noteFor(string $productId, string $serial): ?string
    {
        $office = $this->isOnline() ? self::noteFromCheck($this->check($serial, $productId)) : __('till.serial_not_checked');

        return self::combineNotes($office, $this->otherSaleNote($productId, $serial));
    }

    /**
     * A code the till does not know as a product may be the serial number of a unit: when online, the office says
     * which product it belongs to. Answers that serial-numbered product on sale and the serial's warning, or null.
     *
     * @return array{product: Product, note: ?string}|null
     */
    public function lookup(string $code): ?array
    {
        $code = trim($code);

        if (! $this->isOnline() || ! self::couldBeSerial($code)) {
            return null;
        }

        // The cashier is waiting on a scan: a shorter wait than the check of a serial typed on the sheet.
        $result = $this->check($code, null, ErpApiService::SERIAL_LOOKUP_TIMEOUT_SECONDS);
        $productId = is_string($result['product_id'] ?? null) ? $result['product_id'] : null;
        $product = $productId ? Product::active()->find($productId) : null;

        if (! $product || ! $product->isSerialTracked()) {
            return null;
        }

        return ['product' => $product, 'note' => self::combineNotes(self::noteFromCheck($result, true), $this->otherSaleNote((string) $product->id, $code))];
    }

    /**
     * The office's answer as a warning (WithTerminalSerials::noteFromCheck()); null when it is in stock here.
     *
     * @param  array<string, mixed>|null  $result  the office's answer, null when it could not be asked
     */
    public static function noteFromCheck(?array $result, bool $productKnown = false): ?string
    {
        if ($result === null) {
            return __('till.serial_not_checked');
        }

        if (! $productKnown && ($result['product_match'] ?? null) === false) {
            return filled($result['product_name'] ?? null)
                ? __('till.serial_belongs_to', ['name' => $result['product_name']])
                : __('till.serial_belongs_to_other');
        }

        return match ($result['code'] ?? null) {
            'in_stock' => null,
            'sold' => __('till.serial_sold'),
            'elsewhere' => __('till.serial_elsewhere'),
            'unavailable' => __('till.serial_unavailable'),
            'unknown' => __('till.serial_unknown'),
            default => __('till.serial_not_checked'),
        };
    }

    /**
     * The serial is also on another sale of this till: one not sent yet, or one the office already has (the office
     * check covers that too, but not offline). A warning only.
     */
    public function otherSaleNote(string $productId, string $serial): ?string
    {
        $needle = mb_strtolower($serial);

        $sale = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('order_items.product_id', $productId)
            ->where('order_items.serial_tracking', 'like', '%'.trim(json_encode($serial, JSON_UNESCAPED_UNICODE), '"').'%')
            ->whereNull('orders.deleted_at')
            ->whereNull('order_items.deleted_at')
            ->where('orders.status', '!=', Order::STATUS_DRAFT)
            ->latest('orders.created_at')
            ->get(['order_items.serial_tracking', 'orders.code', 'orders.last_sync_at'])
            ->first(fn ($row) => collect((array) $row->serial_tracking)->contains(fn ($existing) => mb_strtolower((string) $existing) === $needle));

        if (! $sale) {
            return null;
        }

        return $sale->last_sync_at
            ? __('till.serial_sold_here', ['code' => $sale->code])
            : __('till.serial_other_sale', ['code' => $sale->code]);
    }

    public static function combineNotes(?string ...$notes): ?string
    {
        $notes = array_values(array_filter($notes));

        return $notes === [] ? null : implode(' · ', $notes);
    }

    /**
     * The office's answer about one serial, or null when it could not be asked (offline, timeout, error).
     *
     * @return array<string, mixed>|null
     */
    public function check(string $serial, ?string $productId = null, int|float $timeoutSeconds = ErpApiService::SERIAL_CHECK_TIMEOUT_SECONDS): ?array
    {
        try {
            $response = (new ErpApiService)->serialCheck($serial, $productId, $timeoutSeconds);
        } catch (Throwable) {
            return null;
        }

        $data = $response->successful() ? $response->json('data') : null;

        return is_array($data) && is_string($data['code'] ?? null) ? $data : null;
    }

    public function isOnline(): bool
    {
        return app(SyncStatusService::class)->connectionStatus() === 'online';
    }

    /**
     * The lines of a saved sale whose serial numbers the cashier corrects (OrderList::serialFixItems()): the
     * serial-numbered ones, or every line when the office asks for serials on a product this till does not know as
     * serial-numbered yet. Empty when the sale does not need the fix.
     *
     * @return list<array{id: string, name: string, quantity: float, serials: list<string>}>
     */
    public function fixItems(string $orderId): array
    {
        $order = Order::query()->with('orderItem.product')->find($orderId);

        if (! $order?->needsSerialFix()) {
            return [];
        }

        return $this->fixLines($order)->map(fn (OrderItem $item) => [
            'id' => (string) $item->getKey(),
            'name' => self::itemName($item),
            'quantity' => (float) $item->getAttribute('quantity'),
            'serials' => array_values(array_map('strval', (array) $item->getAttribute('serial_tracking'))),
        ])->values()->all();
    }

    /**
     * Save the corrected serial numbers of a sale the office refused for missing serials, and send it again
     * (OrderList::saveSerialFix()). `$texts` is what was typed or pasted per line id (split the PC's way). Answers why
     * not per line id; empty when saved and sent.
     *
     * @param  array<string, string>  $texts
     * @return array<string, string>
     */
    public function saveFix(string $orderId, array $texts): array
    {
        $order = Order::query()->with('orderItem.product')->find($orderId);

        if (! $order?->needsSerialFix()) {
            return [];
        }

        $errors = [];
        $lines = [];

        foreach ($this->fixLines($order) as $item) {
            $id = (string) $item->getKey();
            $serials = SerialNumbers::split((string) ($texts[$id] ?? ''));
            $quantity = (float) $item->getAttribute('quantity');
            $name = self::itemName($item);
            $lowered = array_map('mb_strtolower', $serials);

            if (($serials !== [] || $item->product?->isSerialTracked()) && abs($quantity - count($serials)) > 0.000001) {
                $errors[$id] = __('till.serial_fix_count', ['name' => $name, 'quantity' => (float) $quantity, 'count' => count($serials)]);
            } elseif (count(array_unique($lowered)) !== count($lowered)) {
                $errors[$id] = __('till.serial_fix_twice', ['name' => $name]);
            } elseif (collect($serials)->contains(fn (string $serial) => mb_strlen($serial) > SerialNumbers::MAX_LENGTH)) {
                $errors[$id] = __('till.serial_fix_too_long', ['name' => $name, 'max' => SerialNumbers::MAX_LENGTH]);
            }

            $lines[$id] = $serials;
        }

        if ($errors !== []) {
            return $errors;
        }

        foreach ($lines as $itemId => $serials) {
            OrderItem::whereKey($itemId)->update(['serial_tracking' => $serials === [] ? null : json_encode($serials, JSON_UNESCAPED_UNICODE)]);
        }

        $order->update(['sync_response' => null, 'sync_code' => null, 'ready_for_sync_at' => null, 'sync_retry_at' => null]);

        PushErpJob::dispatch((string) $order->getKey());

        return [];
    }

    /**
     * @return Collection<int, OrderItem>
     */
    protected function fixLines(Order $order): Collection
    {
        $items = collect($order->orderItem);
        $serialItems = $items->filter(fn (OrderItem $item) => $item->product?->isSerialTracked() || ! empty($item->getAttribute('serial_tracking')));

        return ($serialItems->isNotEmpty() ? $serialItems : $items)->values();
    }

    protected static function itemName(OrderItem $item): string
    {
        return filled($item->getAttribute('name')) ? (string) $item->getAttribute('name') : (string) ($item->product?->name ?? __('till.serial_this_item'));
    }
}
