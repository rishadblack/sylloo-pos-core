<?php

namespace Rishadblack\SyllooPosCore\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Rishadblack\SyllooPosCore\Facades\QueueWorker;
use Rishadblack\SyllooPosCore\Jobs\RunDiagnosis;
use Rishadblack\SyllooPosCore\Support\TillQueues;

/**
 * Starts a diagnosis on the till's worker and says how far it is, for the screen that asked. A worker that has stopped
 * is often what is wrong, so when jobs have been waiting for it the diagnosis runs at once instead.
 */
class DiagnosisRun
{
    public const CACHE_KEY = 'pos.diagnosis_run';

    public const RUNNING = 'running';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    /** A run without an answer after this long counts as failed. */
    public const STALE_SECONDS = 150;

    /** A job the worker has left waiting this long means it does not work. */
    public const WORKER_STUCK_SECONDS = 60;

    public function __construct(protected DeviceTestRunner $runner) {}

    /**
     * @param  string|null  $testId  the ERP's question, or null when the till started it itself (which never prints)
     */
    public function start(?string $testId = null, bool $printTest = false): void
    {
        self::remember(self::RUNNING);

        if ($this->workerStuck()) {
            $this->now($testId, $printTest);

            return;
        }

        rescue(fn () => QueueWorker::up(TillQueues::name(TillQueues::DEFAULT)), report: false);
        RunDiagnosis::dispatch($testId, $printTest);
    }

    public function now(?string $testId = null, bool $printTest = false): void
    {
        $result = $testId === null ? $this->runner->sendDiagnosis() : $this->runner->run($testId, true, $printTest);

        self::remember($result['sent'] ? self::SENT : self::FAILED);
    }

    /**
     * `running`, `sent` or `failed`, or null when none was started lately.
     */
    public static function state(): ?string
    {
        $run = Cache::get(self::CACHE_KEY);

        if (! is_array($run) || ! is_string($run['state'] ?? null)) {
            return null;
        }

        return $run['state'] === self::RUNNING && now()->getTimestamp() - (int) ($run['at'] ?? 0) > self::STALE_SECONDS ? self::FAILED : $run['state'];
    }

    public static function remember(string $state): void
    {
        Cache::put(self::CACHE_KEY, ['state' => $state, 'at' => now()->getTimestamp()], now()->addMinutes(10));
    }

    protected function workerStuck(): bool
    {
        return (bool) rescue(fn () => DB::table('jobs')
            ->where('queue', TillQueues::name(TillQueues::DEFAULT))
            ->whereNull('reserved_at')
            ->where('available_at', '<', now()->getTimestamp() - self::WORKER_STUCK_SECONDS)
            ->exists(), false, false);
    }
}
