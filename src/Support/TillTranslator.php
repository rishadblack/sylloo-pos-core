<?php

namespace Rishadblack\SyllooPosCore\Support;

use Illuminate\Translation\Translator;

/**
 * Laravel's translator that writes the numbers put into a text in Bangla digits while the till is in Bangla
 * ("শিফট ১", "কার্ট, ১ টি পণ্য"), like the dates and the amounts (TillNumbers, owner 2026-11-20). Only a number
 * given as a number (an int or a float) is changed; a text stays as given, so a barcode or a receipt number of digits
 * keeps its digits (an amount is written with TillNumbers::format() before).
 */
class TillTranslator extends Translator
{
    /** The same translator (texts, language, fallback) with Bangla digits in the numbers it puts into texts. */
    public static function from(Translator $translator): static
    {
        $digits = new static($translator->getLoader(), $translator->getLocale());
        $digits->setFallback($translator->getFallback());

        return $digits;
    }

    /**
     * @param  string  $line
     * @param  array<string, mixed>  $replace
     * @return string
     */
    protected function makeReplacements($line, array $replace)
    {
        if (str_starts_with(strtolower($this->getLocale()), 'bn')) {
            foreach ($replace as $key => $value) {
                if (is_int($value) || is_float($value)) {
                    $replace[$key] = TillNumbers::digits($value);
                }
            }
        }

        return parent::makeReplacements($line, $replace);
    }
}
