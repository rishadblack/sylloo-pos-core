<?php

namespace Rishadblack\SyllooPosCore\Support;

use Rishadblack\SyllooPosCore\Models\KitchenStation;
use Rishadblack\SyllooPosCore\Models\Product;
use Rishadblack\SyllooPosCore\Models\Setting;
use Throwable;

/**
 * The kitchen stations of this till's outlet (erp: docs/restaurant.md, phase 5; ../sylloo-erp-docs/pos/receipt-design.md):
 * each has a name and the categories it cooks, one is the default for everything else. They are the ERP's, pulled
 * with the restaurant's tables ({@see KitchenStation}); only the printer of each station is this till's own (a printer
 * is hardware), kept as station id => printer in {@see self::PRINTERS}. A station without a printer here, and every
 * ticket of a till without stations (headed "Kitchen"), prints on the receipt printer.
 */
final class KitchenStations
{
    /** This till's printer of each station: JSON station id => printer. */
    public const PRINTERS = 'kitchen_station_printers';

    public const FALLBACK = 'kitchen_fallback_to_receipt';

    /** The most stations the ERP allows (and the till reads). */
    public const MAX_STATIONS = 10;

    /** The station of a till with none set up: the receipt printer. */
    public const RECEIPT_STATION = 'Kitchen';

    /**
     * The ERP's stations with this till's printer, in their order; exactly one default when there are any.
     *
     * @return list<array{id: string, name: string, printer: ?string, categories: list<string>, default: bool, sort: int}>
     */
    public static function all(): array
    {
        try {
            $stations = KitchenStation::query()->ordered()->limit(self::MAX_STATIONS)->get();
        } catch (Throwable) {
            return [];
        }

        $printers = self::printers();

        $all = $stations
            ->filter(fn (KitchenStation $station) => filled(trim((string) $station->name)))
            ->map(fn (KitchenStation $station) => [
                'id' => (string) $station->id,
                'name' => mb_substr(trim((string) $station->name), 0, 60),
                'printer' => $printers[(string) $station->id] ?? null,
                'categories' => array_values(array_unique(array_map('strval', array_filter((array) ($station->category_ids ?? []), 'filled')))),
                'default' => (bool) $station->default,
                'sort' => (int) $station->sort,
            ])
            ->values();

        if ($all->isEmpty()) {
            return [];
        }

        $default = $all->search(fn (array $station) => $station['default']);

        return $all->map(fn (array $station, int $index) => [...$station, 'default' => $index === ($default === false ? 0 : $default)])->all();
    }

    /**
     * This till's printer of each station, as station id => printer.
     *
     * @return array<string, string>
     */
    public static function printers(): array
    {
        try {
            $saved = json_decode((string) Setting::valueOf(self::PRINTERS), true);
        } catch (Throwable) {
            return [];
        }

        return collect(is_array($saved) ? $saved : [])
            ->filter(fn (mixed $printer, mixed $id) => is_string($printer) && trim($printer) !== '' && filled($id))
            ->mapWithKeys(fn (string $printer, mixed $id) => [(string) $id => mb_substr(trim($printer), 0, 255)])
            ->all();
    }

    /**
     * Keep this till's printer for a station (a Windows printer name, or a phone's `bt:`, `usb:`, `net:` target); null
     * or blank prints the station on the receipt printer. Whether the station is one of the ERP's.
     */
    public static function setPrinter(string $stationId, ?string $printer): bool
    {
        if (! KitchenStation::query()->whereKey($stationId)->exists()) {
            return false;
        }

        $printers = self::printers();
        $printer = filled($printer) ? mb_substr(trim((string) $printer), 0, 255) : null;

        if ($printer === null) {
            unset($printers[$stationId]);
        } else {
            $printers[$stationId] = $printer;
        }

        // A station the ERP removed leaves no printer behind.
        $known = KitchenStation::query()->pluck('id')->map(fn ($id) => (string) $id)->all();
        Setting::put(self::PRINTERS, json_encode(array_intersect_key($printers, array_flip($known)), JSON_UNESCAPED_UNICODE));

        return true;
    }

    /**
     * Whether a ticket that failed twice prints on the receipt printer instead (on by default).
     */
    public static function fallbackToReceipt(): bool
    {
        try {
            return (bool) Setting::valueOf(self::FALLBACK, '1');
        } catch (Throwable) {
            return true;
        }
    }

    public static function setFallbackToReceipt(bool $on): void
    {
        Setting::put(self::FALLBACK, $on);
    }

    /**
     * Where an item is cooked: the first station that has one of its categories, else the default station.
     *
     * @param  list<array{name: string, printer: ?string, categories: list<string>, default: bool}>|null  $stations
     * @return array{name: string, printer: ?string}
     */
    public static function stationFor(?Product $product, ?array $stations = null): array
    {
        $stations ??= self::all();

        if ($stations === []) {
            return ['name' => self::RECEIPT_STATION, 'printer' => null];
        }

        $categories = array_map('strval', (array) ($product?->category_ids ?? []));
        $station = collect($stations)->first(fn (array $station) => array_intersect($station['categories'], $categories) !== [])
            ?? collect($stations)->firstWhere('default', true)
            ?? $stations[0];

        return ['name' => $station['name'], 'printer' => $station['printer']];
    }

    /**
     * This till's printer of a station by its name (a ticket keeps the name); null is the receipt printer.
     */
    public static function printerOf(string $station): ?string
    {
        return collect(self::all())->firstWhere('name', $station)['printer'] ?? null;
    }
}
