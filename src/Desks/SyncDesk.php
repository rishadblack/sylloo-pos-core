<?php

namespace Rishadblack\SyllooPosCore\Desks;

use Illuminate\Support\Carbon;
use Rishadblack\SyllooPosCore\Facades\QueueWorker;
use Rishadblack\SyllooPosCore\Facades\Settings;
use Rishadblack\SyllooPosCore\Jobs\PullErpJob;
use Rishadblack\SyllooPosCore\Jobs\PullStaff;
use Rishadblack\SyllooPosCore\Jobs\PullStart;
use Rishadblack\SyllooPosCore\Jobs\PushErpJob;
use Rishadblack\SyllooPosCore\Models\Order;
use Rishadblack\SyllooPosCore\Models\Product;
use Rishadblack\SyllooPosCore\Models\SyncError;
use Rishadblack\SyllooPosCore\Models\User;
use Rishadblack\SyllooPosCore\Services\ErpCircuitBreaker;
use Rishadblack\SyllooPosCore\Services\LocalBackup;
use Rishadblack\SyllooPosCore\Services\SyncStatusService;
use Rishadblack\SyllooPosCore\Support\TillQueues;

/**
 * What a till knows about its sync with the office, as plain values with the cashier's sentences (the Android Sync
 * screen, android-pos-plan.md §6.4; the PC shows the same in its tray): sales waiting, being sent and not sent, when
 * it last synced, the kinds of data it holds with their counts and last download, a warning when the office named a
 * problem, the first download of a new till, and the cashier's "Sync now". It names no screen and no platform.
 */
class SyncDesk
{
    /**
     * The kinds of data a cashier recognises, in the order shown (the others are pulled the same way).
     */
    public const KINDS = ['Product', 'Category', 'Brand', 'Contact', 'PaymentMethod', 'StockLevel', 'Vat', 'Unit'];

    public function __construct(protected SyncStatusService $status) {}

    /**
     * @return array{state: string, state_text: string, waiting: int, sending: int, failed: int, last_synced_at: ?Carbon, warning: ?string}
     */
    public function summary(): array
    {
        $counts = $this->status->orderCounts();
        $queued = $this->status->queuedJobs();
        $cashier = $this->status->signedInCashier() ?? (User::query()->withValidToken()->exists() ? ['id' => '', 'name' => ''] : null);
        $state = $this->status->status($cashier, $this->status->connectionStatus(), $counts, $queued);
        $lastPush = Order::max('last_sync_at');
        $lastPull = collect(Settings::get('last_synced_by_model', []) ?? [])->filter()->map(fn ($at) => Carbon::parse($at))->max();
        $answered = Settings::get(PullStart::ANSWERED_SETTING);
        $lastSynced = collect([$lastPush ? Carbon::parse($lastPush) : null, $lastPull, is_string($answered) ? Carbon::parse($answered) : null])->filter()->max();

        return [
            'state' => $state,
            'state_text' => __('till.sync_state_'.$state),
            'waiting' => $counts['pending'],
            'sending' => $counts['uploading'],
            'failed' => $counts['failed'],
            'last_synced_at' => $lastSynced,
            'warning' => $this->warning(),
        ];
    }

    /**
     * The kinds of data on this till: `name`, `label`, `records`, `last_pulled_at`.
     *
     * @return list<array{name: string, label: string, records: int, last_pulled_at: ?Carbon}>
     */
    public function kinds(): array
    {
        $lastByModel = Settings::get('last_synced_by_model', []) ?? [];

        return collect(self::KINDS)
            ->filter(fn (string $name) => isset(PullErpJob::MODEL_MAP[$name]))
            ->map(fn (string $name) => [
                'name' => $name,
                'label' => __('till.data_'.$name),
                'records' => PullErpJob::MODEL_MAP[$name]::count(),
                'last_pulled_at' => isset($lastByModel[$name]) ? Carbon::parse($lastByModel[$name]) : null,
            ])->values()->all();
    }

    /**
     * The sales the office has not taken (newest first) with the office's reason: `id`, `code`, `total`, `reason`.
     *
     * @return list<array{id: string, code: string, total: float, reason: string}>
     */
    public function notSent(int $limit = 20): array
    {
        return Order::syncFailed()->latest('orders.created_at')->limit($limit)->get()
            ->map(fn (Order $order) => [
                'id' => (string) $order->id,
                'code' => (string) $order->code,
                'total' => (float) $order->net_amount,
                'reason' => (string) (SyncError::query()->where('order_id', $order->id)->latest('occurred_at')->value('message') ?? __('till.sync_not_sent_reason')),
            ])->all();
    }

    /**
     * The first download of a new till (no product yet, none ever pulled): null once the catalogue is here.
     *
     * @return array{products: int, running: bool}|null
     */
    public function firstDownload(): ?array
    {
        $pulled = Settings::get('last_synced_by_model', []) ?? [];

        if (isset($pulled['Product']) && Product::query()->exists()) {
            return null;
        }

        if (isset($pulled['Product'])) {
            // Pulled once and the office has no product for this till: nothing to wait for.
            return null;
        }

        return ['products' => Product::query()->count(), 'running' => PullStart::isRunning('ERP pull: all')];
    }

    /**
     * The cashier's "Sync now": download what changed, send what waits, and the staff list. It dials at once, also
     * while the background calls wait after failed connections (the internet may just be back).
     */
    public function syncNow(): void
    {
        ErpCircuitBreaker::tryNow();
        QueueWorker::up(TillQueues::name(TillQueues::DEFAULT));
        PullStart::dispatch();
        PushErpJob::dispatch();

        if (User::latestWithValidToken()) {
            PullStaff::dispatch();
        }
    }

    /**
     * A problem the office or the till named, as the cashier's sentence.
     */
    protected function warning(): ?string
    {
        $health = $this->status->serverHealth() ?? [];

        return match (true) {
            in_array($health['terminal_status'] ?? null, ['inactive', 'released'], true) => __('till.sync_warning_terminal'),
            ($health['outlet_ready'] ?? true) === false => __('till.sync_warning_outlet'),
            $this->status->needsOnlineSignIn() => __('till.sync_warning_sign_in'),
            (LocalBackup::oldestWaitingHours() ?? 0) >= SyncStatusService::LONG_WAIT_HOURS => __('till.sync_warning_long_wait', ['hours' => SyncStatusService::LONG_WAIT_HOURS]),
            default => null,
        };
    }
}
