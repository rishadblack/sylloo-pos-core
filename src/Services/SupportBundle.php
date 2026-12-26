<?php

namespace Rishadblack\SyllooPosCore\Services;

use Illuminate\Support\Facades\File;
use Rishadblack\SyllooPosCore\Models\Setting;
use Rishadblack\SyllooPosCore\Models\SyncError;
use Rishadblack\SyllooPosCore\Support\AppVersion;
use RuntimeException;
use Throwable;

/**
 * The one file support asks for when something goes wrong (audit OP-6), for every till: the latest logs, the sync
 * errors (both through {@see TillDiagnosis::scrub()}), the till's settings (secrets left out), the app and PHP versions, the printers and the sync counts. The PC
 * till's own `App\Services\SupportBundle` packs the same into a zip; this one writes one JSON file, so a till without
 * PHP's `zip` (the phone) can make it too. The device's own facts (its id, name, plan; never its keys or tokens) are
 * the caller's. Saved in the backup folder ({@see LocalBackup}), so a fresh start removes it with the other files there.
 */
class SupportBundle
{
    /**
     * Log files added, newest first, and the most of each one kept (its end).
     */
    public const LOG_FILES = 3;

    public const LOG_BYTES = 2 * 1024 * 1024;

    /**
     * Settings that are never added (the licence key and sign-ins).
     *
     * @var list<string>
     */
    public const SECRET_SETTINGS = ['activation_key', 'activation_code', 'bearer_token', 'device_uid'];

    public function __construct(
        protected LocalBackup $backup,
        protected SyncStatusService $syncStatus,
        protected ReceiptPrintService $receipts,
    ) {}

    /**
     * Write the file and return its path.
     *
     * @param  array<string, mixed>  $device  the device's own facts (no secrets); the keys of {@see self::SECRET_SETTINGS} are dropped anyway
     */
    public function make(array $device = []): string
    {
        File::ensureDirectoryExists($this->backup->folder());
        $this->backup->rememberFolder();

        $path = $this->backup->folder().DIRECTORY_SEPARATOR.LocalBackup::FILE_PREFIX.'support-'.now()->format('Ymd-His').'.json';

        $written = File::put($path, $this->json([
            'status' => $this->status(),
            'settings' => [
                'till' => rescue(fn () => Setting::query()->pluck('value', 'parameter')->except(self::SECRET_SETTINGS)->all(), [], false),
                'device' => array_diff_key($device, array_flip(self::SECRET_SETTINGS)),
            ],
            'sync_errors' => rescue(fn () => SyncError::query()->latest('occurred_at')->limit(200)->get()
                ->map(fn (SyncError $error) => [...$error->toArray(), 'message' => TillDiagnosis::scrub((string) $error->getAttribute('message'))])->all(), [], false),
            'logs' => $this->logs(),
        ]));

        if ($written === false) {
            throw new RuntimeException("The support file could not be written at {$path}.");
        }

        return $path;
    }

    /**
     * The end of the latest log files, by file name.
     *
     * @return array<string, string>
     */
    protected function logs(): array
    {
        $logs = [];

        $files = collect(File::glob(storage_path('logs/*.log')) ?: [])
            ->sortByDesc(fn (string $file) => File::lastModified($file))
            ->take(self::LOG_FILES);

        foreach ($files as $log) {
            try {
                $size = File::size($log);
                $handle = fopen($log, 'rb');
                fseek($handle, max(0, $size - self::LOG_BYTES));
                $logs[basename($log)] = TillDiagnosis::scrubLog((string) stream_get_contents($handle));
                fclose($handle);
            } catch (Throwable) {
                $logs[basename($log)] = '';
            }
        }

        return $logs;
    }

    /**
     * @return array<string, mixed>
     */
    protected function status(): array
    {
        return [
            'made_at' => now()->toIso8601String(),
            'app_version' => (string) AppVersion::current(),
            'php_version' => PHP_VERSION,
            'os' => trim(PHP_OS_FAMILY.' '.php_uname('r')),
            'connection' => $this->syncStatus->connectionStatus(),
            'erp_unreachable_until' => ErpCircuitBreaker::openUntil()?->toIso8601String(),
            'orders' => rescue(fn () => $this->syncStatus->orderCounts(), [], false),
            'queued_jobs' => rescue(fn () => $this->syncStatus->queuedJobs()->all(), [], false),
            'failed_jobs' => rescue(fn () => $this->syncStatus->failedJobsCount(), null, false),
            'server_health' => $this->syncStatus->serverHealth(),
            'printer' => rescue(fn () => $this->receipts->settings()['printer'], null, false),
            'printers' => rescue(fn () => $this->receipts->printers(), [], false),
            'backups' => $this->backup->backups()->map(fn (string $file) => basename($file))->all(),
        ];
    }

    protected function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
