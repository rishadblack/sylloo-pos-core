<?php

namespace Rishadblack\SyllooPosCore\Support;

/**
 * Colour sums for the client's brand colour on both tills (../sylloo-erp-docs/erp/client-branding.md): a colour is
 * always `#RRGGBB`, and text on it or of it must stay readable (WCAG AA, 4.5:1). Plain values in and out.
 */
final class BrandColors
{
    /**
     * The colour, shaded darker step by step until white text reads on it (and so it reads as text on white).
     */
    public static function readableUnderWhite(string $color): string
    {
        for ($share = 1.0; $share > 0.2; $share -= 0.05) {
            $shaded = self::darken($color, $share);

            if (self::contrast($shaded, '#FFFFFF') >= 4.5) {
                return $shaded;
            }
        }

        return self::darken($color, 0.2);
    }

    /**
     * The colour, lightened step by step until it reads on a dark surface (dark mode).
     */
    public static function readableOnDark(string $color, string $surface = '#121212'): string
    {
        for ($share = 0.0; $share < 0.9; $share += 0.05) {
            $lighter = self::lighten($color, $share);

            if (self::contrast($lighter, $surface) >= 4.5) {
                return $lighter;
            }
        }

        return self::lighten($color, 0.9);
    }

    /**
     * Black or white text on the colour: white when it reads well enough, as most brand colours expect.
     */
    public static function textOn(string $color): string
    {
        $onWhite = self::contrast($color, '#FFFFFF');

        return $onWhite >= 4.5 || $onWhite >= self::contrast($color, '#000000') ? '#FFFFFF' : '#000000';
    }

    /**
     * The colour with only this share of it left, the rest black.
     */
    public static function darken(string $color, float $share): string
    {
        return self::hex(array_map(fn (int $channel) => $channel * $share, self::channels($color)));
    }

    /**
     * The colour with this share of white mixed in.
     */
    public static function lighten(string $color, float $white): string
    {
        return self::hex(array_map(fn (int $channel) => $channel + (255 - $channel) * $white, self::channels($color)));
    }

    public static function contrast(string $first, string $second): float
    {
        [$light, $dark] = [max(self::luminance($first), self::luminance($second)), min(self::luminance($first), self::luminance($second))];

        return ($light + 0.05) / ($dark + 0.05);
    }

    public static function luminance(string $color): float
    {
        $channels = array_map(function (int $channel): float {
            $channel /= 255;

            return $channel <= 0.03928 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
        }, self::channels($color));

        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private static function channels(string $color): array
    {
        return array_map('hexdec', str_split(substr($color, 1, 6), 2));
    }

    /**
     * @param  array<int, float|int>  $channels
     */
    private static function hex(array $channels): string
    {
        return sprintf('#%02X%02X%02X', ...array_map(fn (float|int $channel) => (int) max(0, min(255, round($channel))), $channels));
    }
}
