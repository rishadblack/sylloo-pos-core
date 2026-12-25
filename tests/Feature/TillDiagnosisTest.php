<?php

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Rishadblack\SyllooPosCore\Contracts\PrinterDiagnosis;
use Rishadblack\SyllooPosCore\Contracts\ReceiptPrinter;
use Rishadblack\SyllooPosCore\Defaults\WindowsPrinterDiagnosis;
use Rishadblack\SyllooPosCore\Jobs\RunDiagnosis;
use Rishadblack\SyllooPosCore\Models\Setting;
use Rishadblack\SyllooPosCore\Services\DeviceTestRunner;
use Rishadblack\SyllooPosCore\Services\DiagnosisRun;
use Rishadblack\SyllooPosCore\Services\ErpCommands;
use Rishadblack\SyllooPosCore\Services\NetworkProbe;
use Rishadblack\SyllooPosCore\Services\StepRecorder;
use Rishadblack\SyllooPosCore\Services\TillDiagnosis;

/*
 * The report Sylloo support asks for (ERP Settings › Devices › Diagnose): what is in it, what is never in it, and that
 * paper comes out only when the ERP asked for test slips.
 */

beforeEach(function () {
    $this->logs = storage_path('logs/till-diagnosis-test.log');
    File::ensureDirectoryExists(dirname($this->logs));

    $this->printer = new class implements PrinterDiagnosis, ReceiptPrinter
    {
        /** @var list<string|null> */
        public array $pages = [];

        /** @var list<string|null> */
        public array $texts = [];

        public ?string $refuses = null;

        public string $facts = "Name : EPSON\nPort : USB002";

        public function print(string $html, ?string $printer, array $settings): void
        {
            $this->pages[] = $printer;

            if ($this->refuses !== null) {
                throw new RuntimeException($this->refuses);
            }
        }

        public function printers(): array
        {
            return ['EPSON' => 'EPSON'];
        }

        public function read(): array
        {
            return ['printers' => $this->facts];
        }

        public function printText(string $text, ?string $printer): ?bool
        {
            $this->texts[] = $printer;

            return true;
        }
    };
    app()->instance(ReceiptPrinter::class, $this->printer);
    app()->instance(PrinterDiagnosis::class, $this->printer);
    app()->instance(NetworkProbe::class, new class extends NetworkProbe
    {
        protected function connect(string $host, int $port): array
        {
            return [12, ''];
        }
    });
    StepRecorder::forget();
    Setting::put('receipt_printer', 'EPSON');
});

afterEach(function () {
    File::delete($this->logs);
});

function reportText(array $diagnosis, string $key): string
{
    return (string) (collect($diagnosis['report']['sections'])->firstWhere('key', $key)['text'] ?? '');
}

it('reports the print settings and the printers, and prints nothing', function () {
    $diagnosis = app(TillDiagnosis::class)->make();

    expect($diagnosis['checks'])->toBe([['key' => 'printer', 'ok' => true]])
        ->and(reportText($diagnosis, 'print_settings'))->toContain('Receipt printer: EPSON')
        ->and(reportText($diagnosis, 'printers'))->toContain('USB002')
        ->and($this->printer->pages)->toBe([])
        ->and($this->printer->texts)->toBe([]);
});

it('says when the chosen printer is gone', function () {
    Setting::put('receipt_printer', 'RONGTA');

    expect(app(TillDiagnosis::class)->make()['checks'][0])->toBe(['key' => 'printer', 'ok' => false, 'detail' => 'Receipt printer RONGTA is not connected']);
});

it('prints one slip with and one without the driver on each printer when asked, and says why one was refused', function () {
    kitchenStation('Grill', true, printer: 'KITCHEN');
    kitchenStation('Bar', printer: 'EPSON');
    $this->printer->refuses = 'The printer did not take the print job: Invalid printer settings.';

    $checks = collect(app(TillDiagnosis::class)->make(printTest: true)['checks'])->keyBy('key');

    expect($this->printer->pages)->toBe(['EPSON', 'KITCHEN'])
        ->and($this->printer->texts)->toBe(['EPSON', 'KITCHEN'])
        ->and($checks['print_page']['ok'])->toBeFalse()
        ->and($checks['print_page']['detail'])->toContain('Invalid printer settings')
        ->and($checks['print_text']['ok'])->toBeTrue();
});

it('lists each different warning or error once with its count, newest first, without the stack traces', function () {
    File::put($this->logs, implode("\n", [
        '[2036-12-23 10:00:00] production.ERROR: Receipt print failed: refused {"order_id":"01J"}',
        '#0 C:\\vendor\\secret-trace.php(12)',
        '[2036-12-23 10:01:00] production.WARNING: Offline: timed out after 2008 milliseconds',
        '[2036-12-23 10:02:00] production.INFO: Nothing to see',
        '[2036-12-23 10:03:00] production.WARNING: Offline: timed out after 2015 milliseconds',
    ]));

    $log = reportText(app(TillDiagnosis::class)->make(), 'log');

    expect($log)->toStartWith("2036-12-23 10:03:00 (2 times) WARNING: Offline: timed out after 2015 milliseconds\n2036-12-23 10:00:00 ERROR: Receipt print failed: refused")
        ->not->toContain('secret-trace')
        ->not->toContain('Nothing to see');
});

it('takes private data out', function (string $text, string $private) {
    $clean = TillDiagnosis::scrub($text);

    expect($clean)->not->toContain($private)->toStartWith('Failed');
})->with([
    'a bearer token' => ['Failed Authorization: Bearer 12|abcDEF', '12|abcDEF'],
    'a key in JSON' => ['Failed {"device_key":"kq9s-secret","x":1}', 'kq9s-secret'],
    'a password' => ['Failed password=hunter2 now', 'hunter2'],
    'a long key' => ['Failed with 9fK2'.str_repeat('aB3x', 12), str_repeat('aB3x', 12)],
    'an activation code' => ['Failed code 1234-5678-9012-3456', '5678-9012'],
    'an e-mail address' => ['Failed for rahim@example.com', 'rahim@example.com'],
    'a phone number' => ['Failed for 01712345678', '01712345678'],
    'an international phone number' => ['Failed for +880 1712-345678', '1712-345678'],
    'the question of a web address' => ['Failed https://sylloo.app/x?signature=abc&u=5', 'u=5'],
    'the Windows user' => ['Failed C:\\Users\\Rahim Khan\\AppData\\x.log', 'Rahim'],
]);

it('leaves what support needs as it is', function () {
    $text = '2026-12-25 19:07:34 RONGTA 80mm Series Printer USBPRINT\80SERIES2\7&2A4F4643&0&USB002 port 192.168.1.50 HTTP 500';

    expect(TillDiagnosis::scrub($text))->toBe($text);
});

it('never sends more than the ERP takes', function () {
    $this->printer->facts = str_repeat('Printer line ', 5000);
    File::put($this->logs, collect(range(1, 400))->map(fn (int $i) => '[2036-12-23 10:00:00] production.ERROR: '.str_repeat(chr(97 + $i % 26), 20 + $i))->implode("\n"));

    $sections = app(TillDiagnosis::class)->make()['report']['sections'];

    expect(collect($sections)->max(fn (array $section) => mb_strlen($section['text'])))->toBeLessThanOrEqual(TillDiagnosis::SECTION_CHARS)
        ->and(collect($sections)->sum(fn (array $section) => mb_strlen($section['text'])))->toBeLessThanOrEqual(TillDiagnosis::REPORT_CHARS)
        ->and(substr_count(reportText(['report' => ['sections' => $sections]], 'log'), "\n"))->toBeLessThan(TillDiagnosis::LOG_LINES);
});

it('still reports when the device can not be read', function () {
    app()->instance(PrinterDiagnosis::class, Mockery::mock(PrinterDiagnosis::class, fn ($mock) => $mock->shouldReceive('read')->andThrow(new RuntimeException('Too slow'))));

    expect(reportText(app(TillDiagnosis::class)->make(), 'printers'))->toBe('Could not read: Too slow');
});

it('diagnoses only when the ERP says so, and prints only when it says that too', function (array $flags, array $expected) {
    $runner = Mockery::mock(DeviceTestRunner::class);
    $runner->shouldReceive('run')->once()->with(...$expected)->andReturn(['checks' => [], 'sent' => true]);
    app()->instance(DeviceTestRunner::class, $runner);

    app(ErpCommands::class)->run(['action' => 'device_test', 'data' => ['test_id' => '01JTESTDEVICE', ...$flags]]);
})->with([
    'a plain test' => [[], ['01JTESTDEVICE']],
    'print_test alone' => [['print_test' => true], ['01JTESTDEVICE']],
    'a diagnosis' => [['diagnose' => true], ['01JTESTDEVICE', true, false]],
    'not in as many words' => [['diagnose' => true, 'print_test' => 'false'], ['01JTESTDEVICE', true, false]],
    'with test slips' => [['diagnose' => true, 'print_test' => true], ['01JTESTDEVICE', true, true]],
]);

describe('Windows', function () {
    it('is asked in one call, and names neither documents nor people', function () {
        Process::fake(['*' => Process::result("=== printers\r\nName : EPSON  \r\n\r\n=== print_jobs\r\n\r\n=== windows_errors\r\n2026-12-25 19:00 [372]\r\nThe document Invoice Rahim, owned by JR, failed to print on printer EPSON.\r\n")]);

        expect((new WindowsPrinterDiagnosis)->read())->toBe([
            'printers' => 'Name : EPSON',
            'print_jobs' => 'None.',
            'windows_errors' => "2026-12-25 19:00 [372]\nThe document failed to print on printer EPSON.",
        ]);
        Process::assertRanTimes(fn (PendingProcess $process) => $process->command[0] === 'powershell', 1);
    });

    it('throws when it says nothing', function () {
        Process::fake(['*' => Process::result('', 'Access denied', 1)]);

        (new WindowsPrinterDiagnosis)->read();
    })->throws(RuntimeException::class, 'Access denied');

    it('sends the plain slip as a raw job of printable characters', function () {
        Process::fake();

        expect((new WindowsPrinterDiagnosis)->printText("Tést\n", 'EPSON'))->toBeTrue();
        Process::assertRan(fn (PendingProcess $process) => $process->environment['SYLLOO_DRAWER_PRINTER'] === 'EPSON'
            && str_starts_with($process->environment['SYLLOO_DRAWER_BYTES'], '27,64,84,63,'));
    });
});

it('reports the whole till by section', function () {
    StepRecorder::record(StepRecorder::SCREEN, 'terminal');
    StepRecorder::record(StepRecorder::PRINT, 'receipt', 'refused');

    $diagnosis = app(TillDiagnosis::class)->make();

    expect(array_column($diagnosis['report']['sections'], 'key'))->toBe([
        'app', 'till', 'database', 'sync', 'sync_errors', 'network', 'settings', 'last_prints', 'print_settings', 'kitchen_tickets', 'printers', 'steps', 'log',
    ]);

    foreach (collect($diagnosis['report']['sections'])->where('key', '!=', 'log') as $section) {
        expect($section['text'])->not->toContain('Could not read');
    }

    expect(reportText($diagnosis, 'database'))->toContain('Quick check: ok')->toContain('Updates not run: none')
        ->and(reportText($diagnosis, 'network'))->toContain('answers in 12 ms')
        ->and(reportText($diagnosis, 'steps'))->toContain('screen terminal')->toContain('print receipt refused')
        ->and(reportText($diagnosis, 'last_prints'))->toContain('print receipt refused')->not->toContain('terminal');
});

it('keeps the other sections when one can not be read', function () {
    app()->instance(NetworkProbe::class, new class extends NetworkProbe
    {
        public function read(): array
        {
            throw new RuntimeException('no network card');
        }
    });

    $diagnosis = app(TillDiagnosis::class)->make();

    expect(reportText($diagnosis, 'network'))->toBe('Could not read: no network card')
        ->and(reportText($diagnosis, 'settings'))->toContain('timezone');
});

it('sends only the settings it names', function () {
    Setting::put('some_new_secret', 'do-not-send-me');
    Setting::put('backup_folder', 'D:\\Karim');

    expect(json_encode(app(TillDiagnosis::class)->make()))->not->toContain('do-not-send-me')->not->toContain('Karim');
});

it('runs on the worker, and says how far it is', function () {
    Queue::fake();

    app(DiagnosisRun::class)->start();

    Queue::assertPushed(RunDiagnosis::class, fn (RunDiagnosis $job) => $job->testId === null && $job->printTest === false);
    expect(DiagnosisRun::state())->toBe('running');

    $this->travel(DiagnosisRun::STALE_SECONDS + 1)->seconds();
    expect(DiagnosisRun::state())->toBe('failed');
});

it('runs at once when the worker leaves its jobs waiting', function () {
    Queue::fake();
    DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => now()->subMinutes(5)->getTimestamp(), 'created_at' => now()->subMinutes(5)->getTimestamp()]);
    app()->instance(DeviceTestRunner::class, Mockery::mock(DeviceTestRunner::class, fn ($mock) => $mock->shouldReceive('sendDiagnosis')->once()->andReturn(['checks' => [], 'sent' => true])));

    app(DiagnosisRun::class)->start();

    Queue::assertNothingPushed();
    expect(DiagnosisRun::state())->toBe('sent');
});
