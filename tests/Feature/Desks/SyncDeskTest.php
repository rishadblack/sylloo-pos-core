<?php

use Illuminate\Support\Facades\Queue;
use Rishadblack\SyllooPosCore\Desks\SyncDesk;
use Rishadblack\SyllooPosCore\Facades\Settings;
use Rishadblack\SyllooPosCore\Jobs\PullStart;
use Rishadblack\SyllooPosCore\Jobs\PushErpJob;
use Rishadblack\SyllooPosCore\Services\ErpCircuitBreaker;
use Rishadblack\SyllooPosCore\Services\SyncStatusService;

/*
 * The Sync desk (plain values, every till): the sync state in words, the kinds of data with their counts, the first
 * download of a new till and Sync now.
 */

beforeEach(function () {
    Queue::fake();
    $this->desk = app(SyncDesk::class);
});

it('says nobody is signed in on a new till, and names the kinds of data', function () {
    $summary = $this->desk->summary();

    expect($summary['state'])->toBe('signed_out')
        ->and($summary['state_text'])->toBe(__('till.sync_state_signed_out'))
        ->and($summary['waiting'])->toBe(0)
        ->and($summary['last_synced_at'])->toBeNull()
        ->and(collect($this->desk->kinds())->pluck('label')->first())->toBe('Products');
});

it('waits for the first download until products were pulled once', function () {
    expect($this->desk->firstDownload())->toBe(['products' => 0, 'running' => false]);

    tillProduct('Rice', 80);
    Settings::set('last_synced_by_model', ['Product' => now()->toDateTimeString()]);

    expect($this->desk->firstDownload())->toBeNull()
        ->and(collect($this->desk->kinds())->firstWhere('name', 'Product')['records'])->toBe(1);
});

it('names the office problem as the cashier sentence', function () {
    SyncStatusService::rememberServerHealth(['terminal_status' => 'inactive', 'outlet_ready' => true]);

    expect($this->desk->summary()['warning'])->toBe(__('till.sync_warning_terminal'));
});

it('pulls and pushes on Sync now', function () {
    $this->desk->syncNow();

    Queue::assertPushed(PullStart::class);
    Queue::assertPushed(PushErpJob::class);
});

it('dials at once on Sync now, also while the calls wait after failed connections', function () {
    foreach (range(1, ErpCircuitBreaker::FAILURES_TO_OPEN) as $ignored) {
        ErpCircuitBreaker::recordFailure();
    }

    expect(ErpCircuitBreaker::isOpen())->toBeTrue();

    $this->desk->syncNow();

    expect(ErpCircuitBreaker::isOpen())->toBeFalse();
});
