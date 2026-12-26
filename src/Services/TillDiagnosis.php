<?php

namespace Rishadblack\SyllooPosCore\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Rishadblack\SyllooPosCore\Contracts\PrinterDiagnosis;
use Rishadblack\SyllooPosCore\Facades\Settings;
use Rishadblack\SyllooPosCore\Models\KitchenTicket;
use Rishadblack\SyllooPosCore\Models\Setting;
use Rishadblack\SyllooPosCore\Models\SyncError;
use Rishadblack\SyllooPosCore\Support\AppVersion;
use Rishadblack\SyllooPosCore\Support\DeviceState;
use Rishadblack\SyllooPosCore\Support\KitchenStations;
use Rishadblack\SyllooPosCore\Support\RestaurantMode;
use Throwable;

/**
 * The report Sylloo support reads when a till does not work as it should (ERP Settings › Devices › Diagnose, or the
 * till's own Send diagnosis; ../sylloo-erp-docs/erp/device-api.md "Connection test"): the app and the device, the till's
 * state, the sync, the network, the printing, the settings, the last steps ({@see StepRecorder}) and the latest warnings
 * and errors of the till's log. Each section is read on its own, so one that fails never loses the others. Plain text by section, with keys, tokens, addresses, phone numbers and names of people
 * taken out ({@see self::scrub()}), never a sale or a customer. Prints test slips only when asked.
 */
class TillDiagnosis
{
    public const LOG_LINES = 50;

    public const LOG_FILES = 3;

    public const LOG_BYTES = 512 * 1024;

    /** The most characters of one section, and of the whole report (the ERP takes no more). */
    public const SECTION_CHARS = 12000;

    public const REPORT_CHARS = 60000;

    /** The most printers a test slip goes to. */
    public const TEST_PRINTERS = 4;

    public function __construct(
        protected ReceiptPrintService $receipts,
        protected SyncStatusService $syncStatus,
        protected PrinterDiagnosis $printers,
        protected NetworkProbe $network,
    ) {}

    /**
     * @return array{checks: list<array{key: string, ok: bool, detail?: string}>, report: array{made_at: string, app_version: string, os: string, sections: list<array{key: string, text: string}>}}
     */
    public function make(bool $printTest = false): array
    {
        // Windows may need longer than one page request is given (0: no limit, the command line).
        if ((int) ini_get('max_execution_time') > 0) {
            set_time_limit(120);
        }

        // The slips first, so a slip that got stuck shows among the waiting jobs.
        $checks = $printTest ? $this->printSlips() : [];
        array_unshift($checks, $this->printerCheck());

        $texts = [
            'app' => $this->part(fn () => $this->app()),
            'till' => $this->part(fn () => $this->till()),
            'database' => $this->part(fn () => $this->database()),
            'sync' => $this->part(fn () => $this->sync()),
            'sync_errors' => $this->part(fn () => $this->syncErrors()),
            'network' => $this->part(fn () => $this->lines($this->network->read())),
            'settings' => $this->part(fn () => $this->settings()),
            'last_prints' => $this->part(fn () => $this->steps(StepRecorder::PRINT, 20)),
            'print_settings' => $this->part(fn () => $this->printSettings()),
            'kitchen_tickets' => $this->part(fn () => $this->failedTickets()),
        ];

        try {
            $texts = [...$texts, ...$this->printers->read()];
        } catch (Throwable $exception) {
            $texts['printers'] = 'Could not read: '.$exception->getMessage();
        }

        $texts['steps'] = $this->part(fn () => $this->steps());
        $texts['log'] = $this->part(fn () => $this->logLines());

        return ['checks' => $checks, 'report' => [
            'made_at' => now()->toIso8601String(),
            'app_version' => (string) AppVersion::current(),
            'os' => trim(PHP_OS_FAMILY.' '.php_uname('r')),
            'sections' => $this->sections($texts),
        ]];
    }

    /**
     * A text without what support must not see: keys, tokens, activation codes, e-mail addresses, phone numbers, the
     * questions of web addresses and the Windows user's name.
     */
    public static function scrub(string $text): string
    {
        return (string) preg_replace([
            '/\b(Bearer|Basic)\s+[^\s"\',]+/i',
            '/(["\']?[\w-]*(?:password|passwd|secret|token|api[_-]?key|device[_-]?key|activation[_-]?(?:key|code)|authorization|signature|cookie|pin)["\']?\s*(?:=>|[=:])\s*)("[^"]*"|\'[^\']*\'|[^\s,;}\]]+)/i',
            '#(https?://[^\s?"\')]+)\?[^\s"\')]*#i',
            '#(https?://)[^/\s@"\']+@#i',
            '/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/u',
            '/\b\d{4}([ -])\d{4}\1\d{4}\1\d{4}\b/',
            '/(?<![\w-])\+\d[\d -]{7,16}\d/',
            '/(?<![\w.-])\d{10,16}(?![\w])/',
            '/(?<![\w])(?=[\w|+\/-]*\d)(?=[\w|+\/-]*[A-Za-z])[A-Za-z0-9|+\/_-]{40,}={0,2}/',
            '#([A-Za-z]:\\\\+Users\\\\+)[^\\\\\r\n"\']+#i',
        ], ['$1 [hidden]', '$1[hidden]', '$1?[hidden]', '$1[hidden]@', '[email]', '[code]', '[phone]', '[number]', '[hidden]', '$1[user]'], $text);
    }

    /**
     * {@see self::scrub()} for a whole log file, line by line: one odd line can not empty the rest.
     */
    public static function scrubLog(string $log): string
    {
        return implode("\n", array_map(self::scrub(...), explode("\n", $log)));
    }

    /**
     * Whether the chosen printers are there.
     *
     * @return array{key: string, ok: bool, detail?: string}
     */
    protected function printerCheck(): array
    {
        Cache::forget('pos.printer_check');

        $problems = array_filter([
            $this->attempt(fn () => $this->receipts->printerProblem()),
            ...($this->attempt(fn () => app(KitchenTickets::class)->printerProblems()) ?? []),
            $this->receipts->printers() === [] ? 'No printers found.' : null,
        ]);

        return $problems === [] ? ['key' => 'printer', 'ok' => true] : ['key' => 'printer', 'ok' => false, 'detail' => self::scrub(implode(' ', $problems))];
    }

    /**
     * A page through the printer's driver and a few lines without it, on every printer this till uses. Whether each
     * was handed over; only the paper shows whether it printed.
     *
     * @return list<array{key: string, ok: bool, detail?: string}>
     */
    protected function printSlips(): array
    {
        $printers = collect([$this->receipts->settings()['printer'], ...array_column(KitchenStations::all(), 'printer')])
            ->map(fn ($printer) => (string) $printer)->unique()->take(self::TEST_PRINTERS);
        $at = now()->format('Y-m-d H:i');
        $page = ['ok' => true, 'said' => []];
        $text = ['ok' => true, 'said' => []];

        foreach ($printers as $printer) {
            $name = $printer === '' ? 'default printer' : $printer;

            try {
                $this->receipts->sendHtml($this->receipts->finishHtml('<!DOCTYPE html><html><head><meta charset="utf-8"></head><body style="font-family:sans-serif;font-size:13px;margin:0;padding:4px"><b>SYLLOO TEST 1</b><br>With the printer driver<br>'.e($name).'<br>'.$at.'<br><br>.</body></html>'), $printer ?: null);
                $page['said'][] = $name.': sent.';
            } catch (Throwable $exception) {
                $page = ['ok' => false, 'said' => [...$page['said'], $exception->getMessage()]];
            }

            $took = $this->attempt(fn () => ['answer' => $this->printers->printText("SYLLOO TEST 2\nWithout the printer driver\n{$name}\n{$at}\n", $printer ?: null)]) ?? ['answer' => false];

            if ($took['answer'] !== null) {
                $text['ok'] = $text['ok'] && $took['answer'];
                $text['said'][] = $name.($took['answer'] ? ': sent.' : ': not taken.');
            }
        }

        $checks = [];

        foreach (['print_page' => $page, 'print_text' => $text] as $key => $slip) {
            if ($slip['said'] !== []) {
                $checks[] = ['key' => $key, 'ok' => $slip['ok'], 'detail' => self::scrub(implode(' ', $slip['said']))];
            }
        }

        return $checks;
    }

    protected function app(): string
    {
        return $this->lines([
            'Version' => AppVersion::current(),
            'PHP' => PHP_VERSION,
            'System' => trim(PHP_OS_FAMILY.' '.php_uname('r').' '.php_uname('v')),
            'Device name' => $this->attempt(fn () => DeviceState::deviceName()),
            'Free disk space (GB)' => $this->attempt(fn () => round(disk_free_space(storage_path()) / 1024 ** 3, 1)),
            'Till time' => now()->format('Y-m-d H:i:s').' '.config('app.timezone'),
            'Clock difference with the ERP (seconds)' => $this->syncStatus->serverHealth()['clock_skew_seconds'] ?? null,
            'Newer version downloaded' => $this->attempt(fn () => $this->syncStatus->updateReadyVersion()),
            'Newest version' => $this->attempt(fn () => app(RemoteConfig::class)->latestVersion()),
        ]);
    }

    protected function till(): string
    {
        $health = $this->syncStatus->serverHealth() ?? [];
        $plan = DeviceState::plan() ?? [];

        return $this->lines([
            'Activated' => $this->yes(DeviceState::isActivated()),
            'Side' => DeviceState::isPractice() ? 'practice' : 'live',
            'Being released' => $this->yes(DeviceState::isReleasing()),
            'Blocked by screen' => DeviceState::screen(),
            'Plan ends on' => $plan['ends_on'] ?? null,
            'Plan in its grace days' => $this->yes($plan['in_grace'] ?? false),
            'Plan ended' => $this->yes(DeviceState::planEnded()),
            'Needs an update' => $this->yes(DeviceState::needsUpdate()),
            'Status at the ERP' => $health['terminal_status'] ?? null,
            'Outlet ready' => isset($health['outlet_ready']) ? $this->yes((bool) $health['outlet_ready']) : null,
            'Locked by the ERP' => $this->yes((int) $this->attempt(fn () => Settings::get('is_locked')) === 1),
            'Someone signed in' => $this->yes($this->syncStatus->signedInCashier() !== null),
            'Needs an online sign-in' => $this->yes($this->syncStatus->needsOnlineSignIn()),
            'Restaurant mode' => $this->yes(RestaurantMode::isOn()),
        ]);
    }

    protected function database(): string
    {
        $database = (string) DB::connection()->getDatabaseName();
        $migrator = app('migrator');
        $known = array_keys($migrator->getMigrationFiles(array_unique([database_path('migrations'), ...$migrator->paths()])));
        $backups = app(LocalBackup::class)->backups()->take(3)->map(fn (string $file) => date('Y-m-d H:i', File::lastModified($file)).' ('.round(File::size($file) / 1024 ** 2, 1).' MB)');

        return $this->lines([
            'Size (MB)' => is_file($database) ? round(filesize($database) / 1024 ** 2, 1) : null,
            'Quick check' => $this->attempt(fn () => implode(' ', array_map(fn ($row) => implode(' ', (array) $row), DB::select('PRAGMA quick_check(3)')))),
            'Updates not run' => implode(', ', array_diff($known, $migrator->getRepository()->getRan())) ?: 'none',
            'Last copies' => $backups->implode(', ') ?: 'none',
        ]);
    }

    protected function sync(): string
    {
        $health = $this->syncStatus->serverHealth() ?? [];
        $counts = $this->syncStatus->orderCounts();
        $oldest = $this->attempt(fn () => DB::table('jobs')->whereNull('reserved_at')->min('available_at'));
        $lines = $this->lines([
            'Connection' => $this->syncStatus->connectionStatus(),
            'Last heartbeat' => $health['checked_at'] ?? null,
            'Calls to the ERP paused until' => $this->attempt(fn () => ErpCircuitBreaker::openUntil()?->format('Y-m-d H:i:s')),
            'Sales waiting / uploading / refused' => $counts['pending'].' / '.$counts['uploading'].' / '.$counts['failed'],
            'Jobs waiting' => $this->syncStatus->queuedJobs()->map(fn (int $count, string $job) => "{$job} {$count}")->implode(', ') ?: 'none',
            'Oldest job waiting since' => is_numeric($oldest) ? date('Y-m-d H:i:s', (int) $oldest) : null,
            'Failed jobs' => (string) $this->syncStatus->failedJobsCount(),
        ]);

        foreach ($this->syncStatus->dataTypes() as $type) {
            $lines .= "\n{$type['name']}: {$type['records']} records, pulled ".($type['last_pulled_at']?->format('Y-m-d H:i') ?? 'never');
        }

        return $lines;
    }

    protected function syncErrors(): string
    {
        return SyncError::query()->latest('occurred_at')->limit(20)->get()
            ->map(fn (SyncError $error) => "{$error->getAttribute('occurred_at')?->format('Y-m-d H:i')} {$error->getAttribute('type')} ".($error->getAttribute('code') ?? '').' '.$error->getAttribute('message'))
            ->implode("\n") ?: 'None.';
    }

    /**
     * Only the settings named here; another one never goes along by itself.
     */
    protected function settings(): string
    {
        $names = ['timezone', 'idle_lock_minutes', 'order_retention_days', 'touch_mode', 'terminal_theme', 'terminal_text', 'cash_drawer'];
        $values = Setting::valuesOf([...$names, 'backup_folder']);

        return $this->lines([
            ...array_combine($names, array_map(fn (string $name) => $values[$name] ?? null, $names)),
            'own backup folder' => $this->yes(filled($values['backup_folder'] ?? null)),
            'language' => app()->getLocale(),
        ]);
    }

    /**
     * The last steps, newest last: `time kind name outcome`, one a line (the ERP draws them as a timeline).
     */
    protected function steps(?string $kind = null, int $limit = StepRecorder::STEPS): string
    {
        return collect(StepRecorder::steps())
            ->when($kind !== null, fn ($steps) => $steps->where('kind', $kind))
            ->take(-$limit)
            ->map(fn (array $step) => trim("{$step['at']} {$step['kind']} {$step['name']} ".($step['outcome'] ?? '')))
            ->implode("\n") ?: 'None recorded.';
    }

    protected function yes(bool $answer): string
    {
        return $answer ? 'yes' : 'no';
    }

    protected function printSettings(): string
    {
        $settings = $this->receipts->settings();
        $lines = $this->lines([
            'Receipt printer' => $settings['printer'] ?? '(system default)',
            'When printing' => $settings['print_mode'] ?? null,
            'After a sale' => $settings['auto_print'] ?? null,
            'Copies' => $settings['copies'] ?? null,
            'Paper width (mm)' => $settings['paper_width'] ?? null,
            'Margins' => $settings['margins'] ?? null,
            'Offset (mm) / scale (%)' => ($settings['offset_x'] ?? 0).' / '.($settings['scale'] ?? 100),
        ]);

        foreach (KitchenStations::all() as $station) {
            $lines .= "\nKitchen station {$station['name']}".($station['default'] ? ' (default)' : '').': '.($station['printer'] ?: '(receipt printer)');
        }

        return $lines."\nPrinters the till sees: ".(implode(', ', $this->receipts->printers()) ?: 'none');
    }

    protected function failedTickets(): string
    {
        return KitchenTicket::query()->failed()->latest('tried_at')->limit(10)->get()
            ->map(fn (KitchenTicket $ticket) => ($ticket->tried_at?->format('Y-m-d H:i') ?? '-')." {$ticket->getAttribute('station')}, printer ".($ticket->getAttribute('printer') ?: '(receipt printer)').", tried {$ticket->getAttribute('attempts')} times: {$ticket->getAttribute('last_error')}")
            ->implode("\n") ?: 'None failed.';
    }

    /**
     * The latest different warnings and errors, newest first, each with how often it came. Numbers do not make two
     * lines different ("timed out after 2008 milliseconds").
     */
    protected function logLines(): string
    {
        $files = collect(File::glob(storage_path('logs/*.log')) ?: [])
            ->sortByDesc(fn (string $file) => File::lastModified($file))
            ->take(self::LOG_FILES);
        /** @var array<string, array{at: string, line: string, count: int}> $found */
        $found = [];

        foreach ($files as $file) {
            preg_match_all('/^\[(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2})[^\]]*\] [\w-]+\.(WARNING|ERROR|CRITICAL|ALERT|EMERGENCY): (.*)$/m', $this->endOf($file), $matches, PREG_SET_ORDER);

            foreach ($matches as [, $day, $time, $level, $message]) {
                $message = mb_substr(self::scrub(trim(mb_substr($message, 0, 2000))), 0, 300);
                $key = $level.preg_replace('/\d+/', '#', $message);
                $at = "{$day} {$time}";
                $known = $found[$key] ?? ['at' => '', 'line' => '', 'count' => 0];
                $newer = $at >= $known['at'];
                $found[$key] = ['at' => $newer ? $at : $known['at'], 'line' => $newer ? "{$level}: {$message}" : $known['line'], 'count' => $known['count'] + 1];
            }
        }

        return collect($found)->sortByDesc('at')->take(self::LOG_LINES)
            ->map(fn (array $line) => $line['at'].($line['count'] > 1 ? " ({$line['count']} times)" : '').' '.$line['line'])
            ->implode("\n") ?: 'No warnings or errors.';
    }

    protected function endOf(string $file): string
    {
        $handle = fopen($file, 'rb');

        if ($handle === false) {
            return '';
        }

        fseek($handle, max(0, File::size($file) - self::LOG_BYTES));
        $text = (string) stream_get_contents($handle);
        fclose($handle);

        return mb_scrub($text);
    }

    /**
     * The sections without private data, cut to what the ERP takes. The log is last: it is the first to be cut.
     *
     * @param  array<string, string>  $texts
     * @return list<array{key: string, text: string}>
     */
    protected function sections(array $texts): array
    {
        $left = self::REPORT_CHARS;
        $sections = [];

        foreach ($texts as $key => $text) {
            $text = self::scrub(mb_scrub($text));
            $most = min(self::SECTION_CHARS, $left);

            if ($most < 100) {
                break;
            }

            $text = mb_strlen($text) > $most ? mb_substr($text, 0, $most - 1).'…' : $text;
            $left -= mb_strlen($text);
            $sections[] = ['key' => $key, 'text' => $text];
        }

        return $sections;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    protected function lines(array $values): string
    {
        return collect($values)->map(fn (mixed $value, string $name) => $name.': '.(filled($value) ? $value : '-'))->implode("\n");
    }

    protected function part(callable $read): string
    {
        try {
            return $read();
        } catch (Throwable $exception) {
            return 'Could not read: '.$exception->getMessage();
        }
    }

    protected function attempt(callable $work): mixed
    {
        try {
            return $work();
        } catch (Throwable) {
            return null;
        }
    }
}
