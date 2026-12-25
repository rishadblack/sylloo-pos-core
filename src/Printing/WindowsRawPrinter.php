<?php

namespace Rishadblack\SyllooPosCore\Printing;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Rishadblack\SyllooPosCore\Defaults\WindowsRawDrawerKick;
use RuntimeException;

/**
 * Printer bytes to a Windows printer as a RAW job, past its driver, the way the cash drawer kick goes
 * ({@see WindowsRawDrawerKick}). A receipt is too large for the environment, so it goes through a file that is removed at
 * once. A printer that is only a program (PDF, XPS, Fax, OneNote, AnyDesk) is refused, also as the Windows default.
 */
class WindowsRawPrinter extends WindowsRawDrawerKick
{
    public const VIRTUAL = '(?i)\b(pdf|xps|fax|onenote|anydesk)\b';

    public const TIMEOUT_SECONDS = 20;

    public static function isVirtual(?string $printer): bool
    {
        return $printer !== null && preg_match('/'.self::VIRTUAL.'/', $printer) === 1;
    }

    /**
     * Throws with a clear reason when Windows did not take the job.
     */
    public function send(string $bytes, ?string $printer): void
    {
        $name = $printer ?? '(Windows default)';

        if (self::isVirtual($printer)) {
            throw $this->virtual($name);
        }

        $folder = storage_path('app/print-jobs');
        File::ensureDirectoryExists($folder);
        $file = $folder.DIRECTORY_SEPARATOR.bin2hex(random_bytes(16)).'.bin';

        try {
            if (File::put($file, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('The receipt could not be written for the printer.');
            }

            $result = Process::timeout(self::TIMEOUT_SECONDS)
                ->env(['SYLLOO_DRAWER_PRINTER' => (string) $printer, 'SYLLOO_RAW_FILE' => $file])
                ->run(['powershell', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-EncodedCommand', base64_encode(mb_convert_encoding(self::receiptScript(), 'UTF-16LE', 'UTF-8'))]);
        } finally {
            File::delete($file);
        }

        match ($result->exitCode()) {
            0 => null,
            2 => throw new RuntimeException('Windows has no default printer. Choose the receipt printer in Settings.'),
            3 => throw $this->virtual($name),
            default => throw new RuntimeException("Windows did not take the receipt for the printer {$name}."),
        };
    }

    /**
     * The drawer's script, with the bytes from the file and no virtual printer.
     */
    protected static function receiptScript(): string
    {
        return str_replace(
            ['if (-not $printer) { exit 2 }', '$bytes = [byte[]]($env:SYLLOO_DRAWER_BYTES -split \',\' | ForEach-Object { [byte]$_ })', '"Cash drawer"'],
            ["if (-not \$printer) { exit 2 }\nif (\$printer -match '".self::VIRTUAL."') { exit 3 }", '$bytes = [System.IO.File]::ReadAllBytes($env:SYLLOO_RAW_FILE)', '"Sylloo receipt"'],
            parent::script(),
        );
    }

    protected function virtual(string $name): RuntimeException
    {
        return new RuntimeException("{$name} is not a receipt printer. Direct printing needs an ESC/POS receipt printer.");
    }
}
