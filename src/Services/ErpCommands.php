<?php

namespace Rishadblack\SyllooPosCore\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Rishadblack\SyllooPosCore\Facades\QueueWorker;
use Rishadblack\SyllooPosCore\Facades\Settings;
use Rishadblack\SyllooPosCore\Jobs\PullStart;
use Rishadblack\SyllooPosCore\Jobs\PullTerminalProfile;
use Rishadblack\SyllooPosCore\Jobs\PushErpJob;
use Rishadblack\SyllooPosCore\Jobs\RefreshRemoteConfig;
use Rishadblack\SyllooPosCore\Support\TillQueues;

/**
 * The commands the ERP sends on a till's live channel (`private-pos.terminal.<id>`, event `update_event`; features.md
 * §10): which are run (a known action, not seen before, not expired) and the till's part of each (pulls, pushes, the
 * lock, a release, the connection test). What the screen must do afterwards (show a notice, go to the state screen, go
 * to sign-in, restart, close) is answered as an {@see ErpCommandOutcome}, so the PC (Electron) and the phone (native)
 * each do it their own way. Once the ERP told this till that it signs its commands, only signed ones are run
 * ({@see CommandTrust}). Moved from the PC till's `WithWindowTitle::handleUpdateEvent()` without a change of rules.
 */
class ErpCommands
{
    /**
     * The commands the ERP may send on the terminal's channel; anything else is ignored.
     */
    public const COMMANDS = [
        'sync', 'pull', 'push', 'force_push', 'force_pull', 'notification', 'check_update', 'queue_worker_up',
        'queue_worker_down', 'restart', 'close', 'release', 'lock', 'unlock', 'logout', 'refresh_config', 'refresh_profile', 'device_test',
    ];

    /**
     * The channel of a terminal, as signed by the ERP's broadcasting auth.
     */
    public const CHANNEL_PREFIX = 'private-pos.terminal.';

    /**
     * The event the ERP sends commands as (Echo listens for `.update_event`).
     */
    public const EVENT = 'update_event';

    /**
     * Prefix of the cache keys that remember the ERP commands already run (by `command_id`).
     */
    public const SEEN_CACHE_PREFIX = 'pos.erp_command.';

    /**
     * Seconds stock changes from the ERP are gathered before the till pulls its stock levels once for all of them.
     */
    public const STOCK_PULL_GATHER_SECONDS = 5;

    /**
     * This terminal's channel, or null before activation.
     */
    public static function channel(): ?string
    {
        $desktopPosId = Settings::get('desktop_pos_id');

        return filled($desktopPosId) ? self::CHANNEL_PREFIX.$desktopPosId : null;
    }

    /**
     * Whether an event name is the ERP's command event (`update_event` or Echo's `.update_event`, with or without the
     * Laravel event class prefix).
     */
    public static function isCommandEvent(string $event): bool
    {
        return ltrim($event, '.') === self::EVENT || str_ends_with($event, '\\'.self::EVENT);
    }

    /**
     * Whether an ERP command is run: a known action, not one already run (the same `command_id` can arrive twice,
     * e.g. after a reconnect) and not older than its `ttl` (seconds after `server_time`, on the server's clock as
     * last measured by the heartbeat). A till the ERP told that it signs refuses every command without the right
     * signature ({@see CommandTrust}); from an older ERP, commands without a signature, id or ttl are run as before.
     *
     * @param  array<string, mixed>  $data
     */
    public static function shouldRun(array $data): bool
    {
        if (! in_array($data['action'] ?? null, self::COMMANDS, true)) {
            return false;
        }

        // First of all: a forged command must not use up the id of a real one.
        if (! app(CommandTrust::class)->accepts($data)) {
            return false;
        }

        $ttl = $data['ttl'] ?? null;
        $serverTime = $data['server_time'] ?? null;

        if (is_numeric($ttl) && is_numeric($serverTime)) {
            if (self::serverNow() - (int) $serverTime > (int) $ttl) {
                logger()->info('ERP command dropped: it expired before it arrived', ['action' => $data['action'], 'command_id' => $data['command_id'] ?? null]);

                return false;
            }
        }

        $commandId = $data['command_id'] ?? null;

        if (is_string($commandId) && $commandId !== '' && ! Cache::add(self::SEEN_CACHE_PREFIX.$commandId, true, now()->addDay())) {
            logger()->info('ERP command dropped: it was already run', ['action' => $data['action'], 'command_id' => $commandId]);

            return false;
        }

        return true;
    }

    /**
     * The time on the server's clock: this till's, corrected by the difference the last heartbeat measured.
     */
    public static function serverNow(): int
    {
        return now()->getTimestamp() - (int) (app(SyncStatusService::class)->serverHealth()['clock_skew_seconds'] ?? 0);
    }

    /**
     * The ERP says stock moved at this till's outlet: `{action: pull, models: StockLevel, data: {reason: stock_changed}}`.
     *
     * @param  array<string, mixed>  $data
     */
    public static function isStockChangedEvent(array $data): bool
    {
        return ($data['models'] ?? null) === 'StockLevel'
            && is_array($data['data'] ?? null)
            && ($data['data']['reason'] ?? null) === 'stock_changed';
    }

    /**
     * Pull the stock levels changed since their last pull, once for a burst of changes: the first change queues one
     * pull a few seconds later, the changes until then are covered by it.
     */
    public static function pullStockLevelsSoon(): void
    {
        if (Cache::add('erp_stock_level_pull_queued', true, self::STOCK_PULL_GATHER_SECONDS)) {
            PullStart::dispatch(models: 'StockLevel')->delay(now()->addSeconds(self::STOCK_PULL_GATHER_SECONDS));
        }
    }

    /**
     * The `since` of a force_push as a date-time string, or null when there is none or it is not a date.
     */
    public static function commandTime(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateTimeString();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Run one command (already checked with {@see shouldRun()}) and say what the screen must do. The signature is looked
     * at again: this takes its data from the caller, and lock, sign-out, restart and close have no other proof.
     *
     * @param  array<string, mixed>  $data
     */
    public function run(array $data): ErpCommandOutcome
    {
        if (! app(CommandTrust::class)->isGenuine($data)) {
            return ErpCommandOutcome::nothing();
        }

        $action = $data['action'] ?? null;
        $default = TillQueues::name(TillQueues::DEFAULT);

        StepRecorder::record(StepRecorder::COMMAND, is_string($action) ? $action : '?');

        switch ($action) {
            case 'sync':
                QueueWorker::up($default);
                PullStart::dispatch();
                PushErpJob::dispatch();

                return ErpCommandOutcome::nothing();

            case 'pull':
                QueueWorker::up($default);

                if (self::isStockChangedEvent($data)) {
                    self::pullStockLevelsSoon();
                } else {
                    PullStart::dispatch(models: $data['models'] ?? null);
                }

                return ErpCommandOutcome::nothing();

            case 'push':
                QueueWorker::up($default);
                PushErpJob::dispatch();

                return ErpCommandOutcome::nothing();

            case 'force_push':
                QueueWorker::up($default);
                PushErpJob::dispatch(force: true, since: self::commandTime($data['data']['since'] ?? null));

                return ErpCommandOutcome::nothing();

            case 'force_pull':
                QueueWorker::up($default);
                // Also cancels a pull still running, so its old sync dates can not undo this one.
                PullStart::requestFullPull();

                return ErpCommandOutcome::nothing();

            case 'notification':
                $title = $data['data']['title'] ?? null;
                $message = $data['data']['message'] ?? null;

                return is_string($title) && is_string($message)
                    ? ErpCommandOutcome::notice($title, $message, 'info', (string) ($data['server_time'] ?? ''))
                    : ErpCommandOutcome::nothing();

            case 'device_test':
                return $this->deviceTest($data);

            case 'check_update':
                rescue(fn () => app(AppUpdateService::class)->checkForUpdates(), report: false);

                return ErpCommandOutcome::nothing();

            case 'refresh_config':
                RefreshRemoteConfig::dispatch();

                return ErpCommandOutcome::nothing();

            case 'refresh_profile':
                // The receipt design (or another terminal-profile setting) changed in the ERP (receipt-design.md).
                QueueWorker::up($default);
                PullTerminalProfile::dispatch();

                return ErpCommandOutcome::nothing();

            case 'queue_worker_up':
                QueueWorker::up($default);
                QueueWorker::up(TillQueues::name(TillQueues::IMAGES));

                return ErpCommandOutcome::nothing();

            case 'queue_worker_down':
                QueueWorker::down($default);
                QueueWorker::down(TillQueues::name(TillQueues::IMAGES));

                return ErpCommandOutcome::nothing();

            case 'restart':
                return new ErpCommandOutcome(ErpCommandOutcome::RESTART);

            case 'close':
                return new ErpCommandOutcome(ErpCommandOutcome::CLOSE);

            case 'release':
                return $this->release();

            case 'lock':
            case 'unlock':
                return $this->lock($action === 'lock' && ($data['data']['locked'] ?? true) !== false);

            case 'logout':
                return new ErpCommandOutcome(ErpCommandOutcome::SIGN_OUT);
        }

        return ErpCommandOutcome::nothing();
    }

    /**
     * Any caller can hand a release in, so it is applied only when the ERP confirms it (audit A11, `GET state` says
     * `device_released`). The terminal then stops selling, sends what waits and cleans itself on the Releasing screen
     * (DeviceRelease, device-api.md §3).
     */
    protected function release(): ErpCommandOutcome
    {
        $answer = app(ErpLicenceCheck::class)->askState();

        if (! ErpLicenceCheck::confirmsRelease($answer)) {
            logger()->warning('ERP release command ignored: the ERP did not confirm the release');

            return ErpCommandOutcome::nothing();
        }

        app(DeviceRelease::class)->start();

        return new ErpCommandOutcome(ErpCommandOutcome::STATE);
    }

    /**
     * An explicit state: a repeated command never flips the terminal back. Locking is the safe side and is applied at
     * once (signed, once the ERP signs); unlocking only when the ERP confirms the terminal is active (audit A11).
     */
    protected function lock(bool $locked): ErpCommandOutcome
    {
        if (! $locked && ! ErpLicenceCheck::confirmsUnlock(app(ErpLicenceCheck::class)->ask())) {
            logger()->warning('ERP unlock command ignored: the ERP did not confirm the terminal is active');

            return ErpCommandOutcome::nothing();
        }

        Settings::set('is_locked', $locked ? 1 : 2);

        return new ErpCommandOutcome($locked ? ErpCommandOutcome::STATE : ErpCommandOutcome::SIGN_IN);
    }

    /**
     * The ERP's connection test (Settings › Devices › Test, device-test-plan.md): the till checks itself, answers the
     * ERP, and says so on screen.
     *
     * @param  array<string, mixed>  $data
     */
    protected function deviceTest(array $data): ErpCommandOutcome
    {
        $testId = $data['data']['test_id'] ?? null;

        if (! is_string($testId) || preg_match('/\A[0-9A-Za-z]{10,40}\z/', $testId) !== 1) {
            return ErpCommandOutcome::nothing();
        }

        // Diagnose (ERP Settings › Devices) takes longer, so it runs on the worker; test slips only when the ERP says so
        // in as many words.
        if (($data['data']['diagnose'] ?? null) === true) {
            app(DiagnosisRun::class)->start($testId, ($data['data']['print_test'] ?? null) === true);

            return ErpCommandOutcome::notice(__('till.diagnosis_title'), __('till.diagnosis_running'), 'info');
        }

        $result = app(DeviceTestRunner::class)->run($testId);
        $problems = collect($result['checks'])->where('ok', false)->count();

        return ErpCommandOutcome::notice(
            __('till.erp_test_title'),
            match (true) {
                ! $result['sent'] => __('till.erp_test_not_sent'),
                $problems > 0 => trans_choice('till.erp_test_problems', $problems, ['count' => $problems]),
                default => __('till.erp_test_passed'),
            },
            ! $result['sent'] || $problems > 0 ? 'warning' : 'success',
        );
    }
}
