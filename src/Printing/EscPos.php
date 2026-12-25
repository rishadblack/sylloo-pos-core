<?php

namespace Rishadblack\SyllooPosCore\Printing;

use GdImage;
use RuntimeException;

/**
 * A finished receipt as the bytes of an ESC/POS receipt printer: one 1-bit raster picture (`GS v 0`), so Bangla, the
 * logo and the layout print exactly as on the page, then a feed and the cut. The same bytes as the Android till's
 * (`EscPos` in rishadblack/sylloo-app-native, PrintBytes.kt).
 */
class EscPos
{
    /** Dots across the paper at 203 dpi, by paper width in mm. */
    public const DOTS = [58 => 384, 80 => 576];

    public const INIT = "\x1B\x40";

    /** Feed to the cutter and cut; a printer without one ignores it. */
    public const CUT = "\x1D\x56\x42\x00";

    /** Rows per raster command: small printers have a small buffer. */
    public const BAND_ROWS = 256;

    /** The longest picture taken (about 2 m of paper). */
    public const MAX_ROWS = 16000;

    public const MAX_COPIES = 5;

    public static function dots(int $paperWidth): int
    {
        return self::DOTS[$paperWidth <= 58 ? 58 : 80];
    }

    /**
     * One printer job of a PNG picture, made exactly `$dots` wide, `$copies` times.
     */
    public static function receipt(string $png, int $dots, int $copies = 1): string
    {
        $picture = self::raster(self::picture($png, $dots));

        return self::INIT.str_repeat($picture."\x1B\x64\x04".self::CUT, max(1, min(self::MAX_COPIES, $copies)));
    }

    /**
     * The picture as `GS v 0` commands in bands: each row `ceil(width / 8)` bytes, the leftmost dot in the highest bit,
     * 1 is black. Greys are dithered (Floyd–Steinberg); pure black and white stay as they are.
     */
    public static function raster(GdImage $image, int $bandRows = self::BAND_ROWS): string
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $rowBytes = intdiv($width + 7, 8);
        $errors = array_fill(0, $width + 2, 0.0);
        $rows = [];

        for ($y = 0; $y < $height; $y++) {
            $next = array_fill(0, $width + 2, 0.0);
            $right = 0.0;
            $row = '';
            $byte = 0;

            for ($x = 0; $x < $width; $x++) {
                $colour = imagecolorat($image, $x, $y);
                $light = ((($colour >> 16) & 0xFF) * 299 + (($colour >> 8) & 0xFF) * 587 + ($colour & 0xFF) * 114) / 1000 + $errors[$x + 1] + $right;
                $black = $light < 128;
                $error = $light - ($black ? 0 : 255);
                $right = $error * 7 / 16;
                $next[$x] += $error * 3 / 16;
                $next[$x + 1] += $error * 5 / 16;
                $next[$x + 2] += $error / 16;
                $byte = ($byte << 1) | ($black ? 1 : 0);

                if (($x & 7) === 7) {
                    $row .= chr($byte);
                    $byte = 0;
                }
            }

            if (($width & 7) !== 0) {
                $row .= chr(($byte << (8 - ($width & 7))) & 0xFF);
            }

            $rows[] = $row;
            $errors = $next;
        }

        return implode('', array_map(
            fn (array $band) => "\x1D\x76\x30\x00".pack('v', $rowBytes).pack('v', count($band)).implode('', $band),
            array_chunk($rows, max(1, $bandRows)),
        ));
    }

    /**
     * The PNG on white paper, true colour, `$dots` wide.
     */
    protected static function picture(string $png, int $dots): GdImage
    {
        $source = @imagecreatefromstring($png);

        if ($source === false) {
            throw new RuntimeException('The receipt could not be drawn as a picture.');
        }

        $width = imagesx($source);
        $height = max(1, (int) round(imagesy($source) * $dots / $width));

        if ($height > self::MAX_ROWS) {
            throw new RuntimeException('The receipt is too long to print as a picture.');
        }

        $page = imagecreatetruecolor($dots, $height);
        imagefill($page, 0, 0, 0xFFFFFF);

        // A dot or two of rounding is no reason to blur the text.
        if (abs($width - $dots) <= 2) {
            imagecopy($page, $source, 0, 0, 0, 0, min($width, $dots), min(imagesy($source), $height));
        } else {
            imagecopyresampled($page, $source, 0, 0, 0, 0, $dots, $height, $width, imagesy($source));
        }

        return $page;
    }
}
