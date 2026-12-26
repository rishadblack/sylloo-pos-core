<?php

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Rishadblack\SyllooPosCore\Events\PullUpdateEvent;
use Rishadblack\SyllooPosCore\Jobs\PullErpJob;
use Rishadblack\SyllooPosCore\Jobs\PullStart;
use Rishadblack\SyllooPosCore\Models\User;
use Rishadblack\SyllooPosCore\Support\PullUpdates;

/*
 * The screens hear of a running pull every few seconds instead of on every page, and always of its end
 * (speed-security-updates-plan.md, phase 1).
 */

beforeEach(function () {
    Event::fake([PullUpdateEvent::class]);
    $this->freezeTime();
    config(['erp.base_url' => 'https://erp.test', 'queue.default' => 'sync']);
    $this->pages = 0;
});

it('tells the screens at most once every few seconds and keeps the rest for later', function () {
    foreach (range(1, 10) as $page) {
        PullUpdates::changed();
    }

    Event::assertDispatchedTimes(PullUpdateEvent::class, 1);

    PullUpdates::flush();
    PullUpdates::flush();
    Event::assertDispatchedTimes(PullUpdateEvent::class, 2);

    $this->travel(PullUpdates::SECONDS + 1)->seconds();
    PullUpdates::changed();
    PullUpdates::flush();
    Event::assertDispatchedTimes(PullUpdateEvent::class, 3);
});

it('tells the screens twice for a whole pull of many pages: at its start and at its end', function () {
    User::factory()->create(['api_token' => 'cashier-token', 'token_expires_at' => now()->addDay()]);
    Http::fake([
        '*get-update*' => Http::response(['data' => ['models' => ['Brand' => ['total_page' => 6, 'total' => 6], 'Vat' => ['total_page' => 4, 'total' => 4]]]]),
        '*' => function () {
            $this->pages++;

            return Http::response(['data' => ['models' => ['Brand' => []], 'update_date' => '2026-12-25 10:00:00']]);
        },
    ]);

    (new PullStart(models: 'Brand,Vat'))->handle();

    expect($this->pages)->toBeGreaterThan(5);
    Event::assertDispatchedTimes(PullUpdateEvent::class, 2);
});

it('holds nothing back when a page fails', function () {
    PullUpdates::changed();
    PullUpdates::changed();

    // No cashier, so nothing is pulled; then the job fails for good.
    (new PullErpJob('pull', 'Brand', null, 1, 1))->failed(new RuntimeException('stopped'));

    Event::assertDispatchedTimes(PullUpdateEvent::class, 2);
});
