<?php

namespace Rishadblack\SyllooPosCore\Contracts;

/**
 * What the device itself knows about its printers, for the diagnosis Sylloo support asks for ({@see
 * \Rishadblack\SyllooPosCore\Services\TillDiagnosis}). The PC till asks Windows (the default); the Android till answers
 * with the printers its print job can reach.
 */
interface PrinterDiagnosis
{
    /**
     * Read-only facts as plain text, by section key (`[a-z_]{1,40}`). Changes nothing and prints nothing. May throw.
     *
     * @return array<string, string>
     */
    public function read(): array;

    /**
     * Print a few plain lines without the printer's driver, so a driver fault can be told from a printer fault. Whether
     * the printer took them; null when this device has no such way.
     */
    public function printText(string $text, ?string $printer): ?bool;
}
