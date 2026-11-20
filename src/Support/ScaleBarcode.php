<?php

namespace Rishadblack\SyllooPosCore\Support;

use Rishadblack\SyllooPosCore\Services\TerminalProfile;
use Throwable;

/**
 * Barcodes printed by a shop scale (audit §2.3, weighed / price-embedded barcodes): EAN-13 made of a prefix the shop
 * sets (e.g. 20–29), the item's code (5 digits by default), the weight or the price (the rest) and a check digit.
 * "2100123012504" with prefix 21, item 00123, weight 01250 in grams is 1.250 kg of item 123. The rules are the
 * ERP's (terminal profile `scale_barcode`, ../sylloo-erp-docs/pos/receipt-design.md); off while it sent none or no
 * prefix.
 */
class ScaleBarcode
{
    /** @var array<string, string> */
    public const KINDS = ['weight' => 'Weight (quantity)', 'price' => 'Price (amount)'];

    /**
     * The rules without the ERP's: off.
     *
     * @var array{prefixes: list<string>, kind: string, item_digits: int, decimals: int}
     */
    public const DEFAULTS = ['prefixes' => [], 'kind' => 'weight', 'item_digits' => 5, 'decimals' => 3];

    /**
     * The ERP's rules (`{prefixes: "20,21", kind, item_digits, decimals}`), checked: prefixes of 1 to 3 digits, item
     * digits 3 to 7, decimals 0 to 3.
     *
     * @return array{prefixes: list<string>, kind: string, item_digits: int, decimals: int}
     */
    public static function settings(): array
    {
        try {
            $rules = app(TerminalProfile::class)->scaleBarcode();
        } catch (Throwable) {
            $rules = null;
        }

        return self::fromRules($rules ?? []);
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array{prefixes: list<string>, kind: string, item_digits: int, decimals: int}
     */
    public static function fromRules(array $rules): array
    {
        $prefixes = $rules['prefixes'] ?? [];
        $prefixes = is_array($prefixes) ? $prefixes : explode(',', is_scalar($prefixes) ? (string) $prefixes : '');
        $prefixes = array_values(array_unique(array_filter(
            array_map(fn (mixed $prefix) => is_scalar($prefix) ? trim((string) $prefix) : '', $prefixes),
            fn (string $prefix) => preg_match('/^\d{1,3}$/', $prefix) === 1,
        )));
        $kind = is_string($rules['kind'] ?? null) ? $rules['kind'] : '';

        return [
            'prefixes' => $prefixes,
            'kind' => array_key_exists($kind, self::KINDS) ? $kind : self::DEFAULTS['kind'],
            'item_digits' => is_numeric($rules['item_digits'] ?? null) ? max(3, min(7, (int) $rules['item_digits'])) : self::DEFAULTS['item_digits'],
            'decimals' => is_numeric($rules['decimals'] ?? null) ? max(0, min(3, (int) $rules['decimals'])) : self::DEFAULTS['decimals'],
        ];
    }

    /**
     * The item code and its weight (`quantity`) or price (`price`), or null when the code is not a scale barcode.
     *
     * @return array{item_code: string, quantity: ?float, price: ?float}|null
     */
    public static function parse(string $code): ?array
    {
        $code = trim($code);
        $settings = self::settings();

        if ($settings['prefixes'] === [] || preg_match('/^\d{13}$/', $code) !== 1 || ! self::checkDigitIsRight($code)) {
            return null;
        }

        foreach ($settings['prefixes'] as $prefix) {
            if (! str_starts_with($code, $prefix)) {
                continue;
            }

            $item = substr($code, strlen($prefix), $settings['item_digits']);
            $digits = substr($code, strlen($prefix) + $settings['item_digits'], 12 - strlen($prefix) - $settings['item_digits']);

            if ($item === '' || $digits === '') {
                return null;
            }

            $value = (int) $digits / (10 ** $settings['decimals']);

            if ($value <= 0) {
                return null;
            }

            return [
                'item_code' => $item,
                'quantity' => $settings['kind'] === 'weight' ? round($value, 3) : null,
                'price' => $settings['kind'] === 'price' ? round($value, 2) : null,
            ];
        }

        return null;
    }

    /**
     * The codes the item may have on the till: as printed ("00123") and without its leading zeros ("123").
     *
     * @return list<string>
     */
    public static function itemCodes(string $item): array
    {
        return array_values(array_unique(array_filter([$item, ltrim($item, '0')], fn (string $code) => $code !== '')));
    }

    protected static function checkDigitIsRight(string $code): bool
    {
        $sum = 0;

        foreach (str_split(substr($code, 0, 12)) as $index => $digit) {
            $sum += (int) $digit * ($index % 2 === 0 ? 1 : 3);
        }

        return (10 - $sum % 10) % 10 === (int) $code[12];
    }
}
