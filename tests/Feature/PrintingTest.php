<?php

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Rishadblack\SyllooPosCore\Defaults\WindowsRawDrawerKick;
use Rishadblack\SyllooPosCore\Printing\EscPos;
use Rishadblack\SyllooPosCore\Printing\NetworkPrinter;
use Rishadblack\SyllooPosCore\Printing\WindowsRawPrinter;
use Rishadblack\SyllooPosCore\Services\LocalDataReset;

/*
 * Printing past the driver: the ESC/POS bytes of a known picture, the RAW job (Windows is a fake) and the network
 * printer (a listener on this computer). Nothing goes to a printer.
 */

function pictureOf(array $rows): GdImage
{
    $image = imagecreatetruecolor(strlen($rows[0]), count($rows));

    foreach ($rows as $y => $row) {
        foreach (str_split($row) as $x => $dot) {
            imagesetpixel($image, $x, $y, $dot === '#' ? 0x000000 : 0xFFFFFF);
        }
    }

    return $image;
}

function pngOf(GdImage $image): string
{
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

it('writes a known picture as raster rows, the leftmost dot in the highest bit and the padding white', function () {
    expect(bin2hex(EscPos::raster(pictureOf(['#.#.....##', '.........#', '##########']))))
        ->toBe('1d763000'.'0200'.'0300'.'a0c0'.'0040'.'ffc0');
});

it('cuts a long picture into bands', function () {
    $bytes = EscPos::raster(pictureOf(array_fill(0, 5, '########')), 2);

    expect(bin2hex($bytes))->toBe('1d76300001000200ffff'.'1d76300001000200ffff'.'1d76300001000100ff');
});

it('keeps a grey as a mix of dots', function () {
    $image = imagecreatetruecolor(64, 64);
    imagefill($image, 0, 0, 0x808080);
    $black = array_sum(array_map(fn (string $byte) => substr_count(decbin(ord($byte)), '1'), str_split(substr(EscPos::raster($image), 8))));

    expect($black / 4096)->toBeGreaterThan(0.45)->toBeLessThan(0.55);
});

it('makes the job as wide as the paper, each copy fed and cut', function (int $paper, int $dots, string $rowBytes) {
    $bytes = EscPos::receipt(pngOf(pictureOf(array_fill(0, 4, str_repeat('#', 100)))), EscPos::dots($paper), 2);

    expect(EscPos::dots($paper))->toBe($dots)
        ->and(bin2hex(substr($bytes, 0, 8)))->toBe('1b401d763000'.$rowBytes)
        ->and(substr_count($bytes, "\x1B\x64\x04\x1D\x56\x42\x00"))->toBe(2);
})->with([[58, 384, '3000'], [80, 576, '4800']]);

it('refuses what is not a picture', fn () => EscPos::receipt('not a png', 576))->throws(RuntimeException::class);

it('takes only a printer on the shop\'s own network', function (string $typed, ?string $target) {
    expect(NetworkPrinter::parse($typed)?->target())->toBe($target);
})->with([
    ['192.168.1.50', 'net:192.168.1.50:9100'], ['net:10.0.0.7:9101', 'net:10.0.0.7:9101'], [' 172.31.9.9 ', 'net:172.31.9.9:9100'],
    ['172.32.0.1', null], ['8.8.8.8', null], ['127.0.0.1', null], ['0.0.0.0', null], ['169.254.169.254', null], ['192.168.1.300', null], ['localhost', null],
    ['192.168.1.50:80', null], ['192.168.1.50:70000', null], ['192.168.1.50/x', null], ["192.168.1.50\n", 'net:192.168.1.50:9100'], ['', null], ['net:', null],
]);

it('sends the bytes to a network printer', function () {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
    $bytes = random_bytes(20000);

    (new NetworkPrinter('127.0.0.1', $port))->send($bytes);

    $connection = stream_socket_accept($server, 2);
    expect(stream_get_contents($connection))->toBe($bytes);
    fclose($connection);
    fclose($server);
});

it('says when a network printer does not answer', function () {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
    fclose($server);

    (new NetworkPrinter('127.0.0.1', $port))->send('x');
})->throws(RuntimeException::class, 'does not answer');

it('gives Windows a RAW job from a file that is gone afterwards', function () {
    $file = null;
    $kept = null;
    Process::fake(function (PendingProcess $process) use (&$file, &$kept) {
        $file = $process->environment['SYLLOO_RAW_FILE'];
        $kept = File::get($file);

        return Process::result();
    });

    (new WindowsRawPrinter)->send("\x00\x1D\xFF", 'RONGTA');

    expect($kept)->toBe("\x00\x1D\xFF")->and(File::exists($file))->toBeFalse();
    Process::assertRan(function (PendingProcess $process) {
        $script = mb_convert_encoding(base64_decode((string) last($process->command)), 'UTF-8', 'UTF-16LE');

        return $process->environment['SYLLOO_DRAWER_PRINTER'] === 'RONGTA' && str_contains($script, 'ReadAllBytes($env:SYLLOO_RAW_FILE)')
            && str_contains($script, 'exit 3') && ! str_contains($script, 'RONGTA') && ! str_contains($script, 'SYLLOO_DRAWER_BYTES');
    });
});

it('refuses a printer that is only a program', function (string $printer) {
    Process::fake();

    expect(fn () => (new WindowsRawPrinter)->send('x', $printer))->toThrow(RuntimeException::class, 'is not a receipt printer');
    Process::assertNothingRan();
})->with(['Microsoft Print to PDF', 'Microsoft XPS Document Writer', 'Fax', 'OneNote for Windows 10', 'AnyDesk Printer']);

it('names the reason Windows gave', function (int $code, string $reason) {
    Process::fake(['*' => Process::result(exitCode: $code)]);

    expect(fn () => (new WindowsRawPrinter)->send('x', null))->toThrow(RuntimeException::class, $reason);
})->with([[1, 'did not take'], [2, 'no default printer'], [3, 'is not a receipt printer']]);

it('opens a drawer on a network printer, never through Windows, and not on an address outside', function () {
    Process::fake();

    expect((new WindowsRawDrawerKick)->kick([27, 112], 'net:8.8.8.8:9100'))->toBeFalse();
    Process::assertNothingRan();
});

it('takes the receipts made for a printer or the browser away with a fresh start', function () {
    foreach (['print-jobs/a.bin', 'print-pages/a.html'] as $file) {
        File::ensureDirectoryExists(dirname(storage_path('app/'.$file)));
        File::put(storage_path('app/'.$file), 'receipt');
    }

    app(LocalDataReset::class)->handle();

    expect(File::exists(storage_path('app/print-jobs')))->toBeFalse()->and(File::exists(storage_path('app/print-pages')))->toBeFalse();
});
