<?php

use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Rishadblack\SyllooPosCore\Database\Seeders\SettingSeeder;
use Rishadblack\SyllooPosCore\Models\Setting;

/*
 * The till settings are read once per request or job (speed-security-updates-plan.md 1.3) and never stale.
 */

function settingReads(Closure $work): int
{
    DB::enableQueryLog();
    DB::flushQueryLog();
    $work();

    return collect(DB::getQueryLog())->filter(fn (array $query) => str_starts_with($query['query'], 'select') && str_contains($query['query'], '"settings"'))->count();
}

it('reads every setting once, whichever is asked and however often', function () {
    Setting::put('touch_mode', 'on');

    $reads = settingReads(function () {
        foreach (range(1, 5) as $time) {
            expect(Setting::valueOf('touch_mode'))->toBe('on')
                ->and(Setting::valueOf('no_such_setting', 'none'))->toBe('none')
                ->and(Setting::valuesOf(['touch_mode', 'timezone']))->toBe(['timezone' => 'Asia/Dhaka', 'touch_mode' => 'on']);
        }
    });

    expect($reads)->toBe(1);
});

it('gives a saved empty value, not the default', function () {
    Setting::put('timezone', null);

    expect(Setting::valueOf('timezone', 'UTC'))->toBeNull();
});

it('reads again after any write', function (Closure $write, ?string $expected) {
    Setting::put('cash_drawer', 'every');
    expect(Setting::valueOf('cash_drawer'))->toBe('every');

    $write();

    expect(Setting::valueOf('cash_drawer'))->toBe($expected);
})->with([
    'put' => [fn () => Setting::put('cash_drawer', 'cash'), 'cash'],
    'a model' => [fn () => Setting::query()->where('parameter', 'cash_drawer')->sole()->update(['value' => 'cash']), 'cash'],
    'a model, events off' => [fn () => Setting::withoutEvents(fn () => Setting::query()->where('parameter', 'cash_drawer')->sole()->delete()), 'off'],
    'a query' => [fn () => Setting::query()->where('parameter', 'cash_drawer')->update(['value' => 'cash']), 'cash'],
    'the table itself (a reset)' => [fn () => DB::table('settings')->delete(), 'off'],
    'the table emptied and seeded' => [function () {
        DB::table('settings')->delete();
        (new SettingSeeder)->run();
    }, 'off'],
    'put while events are faked' => [function () {
        Event::fake();
        Setting::put('cash_drawer', 'cash');
    }, 'cash'],
]);

it('forgets a value that was rolled back', function () {
    Setting::put('cash_drawer', 'every');

    rescue(fn () => DB::transaction(function () {
        Setting::put('cash_drawer', 'cash');
        expect(Setting::valueOf('cash_drawer'))->toBe('cash');

        throw new RuntimeException('undo');
    }), report: false);

    expect(Setting::valueOf('cash_drawer'))->toBe('every');
});

it('reads again at the start of every queue job', function () {
    Setting::valueOf('timezone');

    $reads = settingReads(function () {
        event(new JobProcessing('database', Mockery::mock(Job::class, ['payload' => []])));
        Setting::valueOf('timezone');
    });

    expect($reads)->toBe(1);
});

it('sees what another process saved, in a process that lives long', function () {
    $file = tempnam(sys_get_temp_dir(), 'sylloo-settings');
    $connection = ['driver' => 'sqlite', 'database' => $file, 'prefix' => ''];
    config(['database.connections.till' => $connection, 'database.connections.other' => $connection]);
    $default = config('database.default');

    try {
        DB::connection('other')->statement('create table "settings" ("id" text, "parameter" text, "value" text, "created_at" text, "updated_at" text)');
        DB::setDefaultConnection('till');
        Setting::put('touch_mode', 'on');
        expect(Setting::valueOf('touch_mode'))->toBe('on');

        // Another process: no event reaches this one.
        DB::connection('other')->getPdo()->exec('update "settings" set "value" = \'off\'');

        expect(Setting::valueOf('touch_mode'))->toBe('off');
    } finally {
        DB::setDefaultConnection($default);
        DB::purge('till');
        DB::purge('other');
        @unlink($file);
    }
});
