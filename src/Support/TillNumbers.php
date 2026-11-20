<?php

namespace Rishadblack\SyllooPosCore\Support;

/**
 * How the tills write numbers (owner 2026-11-20): lakh grouping (1,23,456.00) when the business currency is BDT or the
 * till is in Bangla, western grouping (123,456.00) for other currencies; in Bangla every number the screen shows uses
 * Bangla digits, like the dates. {@see self::follow()} sets `app.number_system`, which numberFormat() (larahelpers)
 * reads, so every amount both tills format groups the same way. {@see self::format()} is numberFormat() with the
 * digits of the language; {@see self::digits()} turns a count or a number already written into those digits.
 */
class TillNumbers
{
    /** The grouping for the business currency and the language: `bd` (lakh, crore) or `international`. */
    public static function system(?string $locale = null): string
    {
        $locale ??= app()->getLocale();
        $currency = strtoupper((string) config('sylloo-pos-core.currency', 'BDT'));

        return $currency === 'BDT' || self::isBangla($locale) ? 'bd' : 'international';
    }

    /** Group numbers for this language from now on (called at start and when the language changes). */
    public static function follow(?string $locale = null): void
    {
        config(['app.number_system' => self::system($locale)]);
    }

    /**
     * numberFormat() (same arguments) in the digits of the language: Bangla digits while the till is in Bangla.
     * For the screen only, never for an amount the till keeps or sends.
     */
    public static function format(mixed $value, bool|string $sign = false, int|bool $decimal = false, string $thousand = ''): string
    {
        return self::digits(numberFormat($value, $sign, $decimal, $thousand));
    }

    /** A number or a text with numbers, in Bangla digits while the till is in Bangla (else as it is). */
    public static function digits(int|float|string|null $value): string
    {
        $value = (string) $value;

        return self::isBangla(app()->getLocale()) ? strtr($value, ['0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪', '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯']) : $value;
    }

    protected static function isBangla(string $locale): bool
    {
        return str_starts_with(strtolower($locale), 'bn');
    }
}
