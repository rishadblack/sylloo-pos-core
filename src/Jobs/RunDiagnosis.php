<?php

namespace Rishadblack\SyllooPosCore\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Rishadblack\SyllooPosCore\Services\DiagnosisRun;
use Rishadblack\SyllooPosCore\Support\TillQueues;
use Throwable;

/**
 * Collects and sends the diagnosis on the till's worker, so the cashier's screen goes on ({@see DiagnosisRun}).
 */
class RunDiagnosis implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public ?string $testId = null, public bool $printTest = false)
    {
        $this->onQueue(TillQueues::name(TillQueues::DEFAULT));
    }

    public function handle(DiagnosisRun $run): void
    {
        $run->now($this->testId, $this->printTest);
    }

    public function failed(?Throwable $exception): void
    {
        DiagnosisRun::remember(DiagnosisRun::FAILED);
    }
}
