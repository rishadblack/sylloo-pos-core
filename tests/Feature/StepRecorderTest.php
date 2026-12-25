<?php

use Illuminate\Support\Facades\File;
use Rishadblack\SyllooPosCore\Services\ErpCommands;
use Rishadblack\SyllooPosCore\Services\LocalDataReset;
use Rishadblack\SyllooPosCore\Services\StepRecorder;
use Rishadblack\SyllooPosCore\Services\SyncStatusService;

/*
 * The last steps of a till for Sylloo support: names and outcomes only, in one small file that a fresh start removes.
 */

// The step file is one per till: each test gets its own, as they run side by side.
beforeEach(function () {
    $this->storage = storage_path();
    app()->useStoragePath(sys_get_temp_dir().DIRECTORY_SEPARATOR.'sylloo-steps-'.bin2hex(random_bytes(6)));
    File::ensureDirectoryExists(storage_path('app'));
});
afterEach(function () {
    File::deleteDirectory(storage_path());
    app()->useStoragePath($this->storage);
});

it('keeps the last steps in order, with their time and outcome', function () {
    $this->travelTo('2026-12-25 18:00:05');

    StepRecorder::record(StepRecorder::SCREEN, 'terminal');
    StepRecorder::record(StepRecorder::PRINT, 'receipt', 'refused');

    expect(StepRecorder::steps())->toBe([
        ['at' => '2026-12-25 18:00:05', 'kind' => 'screen', 'name' => 'terminal'],
        ['at' => '2026-12-25 18:00:05', 'kind' => 'print', 'name' => 'receipt', 'outcome' => 'refused'],
    ]);
});

it('never writes a text, a number or a sentence', function (string $typed) {
    StepRecorder::record(StepRecorder::ACTION, $typed, $typed);

    expect(StepRecorder::steps()[0])->toMatchArray(['name' => '?', 'outcome' => '?']);
})->with(['1234', '01711 000000', 'Karim Uddin', 'karim@example.com', '1,250.00', 'করিম', "save\nx", '', str_repeat('a', 61)]);

it('takes a long number out of a name', function () {
    expect(StepRecorder::name('orders/POS-0000021243'))->toBe('orders/POS-#');
});

it('ignores a kind it does not know', function () {
    StepRecorder::record('typed', 'something');

    expect(StepRecorder::steps())->toBe([]);
});

it('stays small', function () {
    foreach (range(1, 1500) as $ignored) {
        StepRecorder::record(StepRecorder::ACTION, 'addProductToTheCart');
    }

    StepRecorder::record(StepRecorder::ACTION, 'last');

    expect(File::size(storage_path(StepRecorder::FILE)))->toBeLessThanOrEqual(StepRecorder::MAX_BYTES)
        ->and(StepRecorder::steps())->toHaveCount(StepRecorder::STEPS)
        ->and(StepRecorder::steps()[StepRecorder::STEPS - 1]['name'])->toBe('last');
});

it('skips a broken line and never throws when the file can not be written', function () {
    File::put(storage_path(StepRecorder::FILE), "not json\n{\"kind\":\"screen\"}\n");
    StepRecorder::record(StepRecorder::SCREEN, 'terminal');

    expect(StepRecorder::steps())->toHaveCount(1);

    StepRecorder::forget();
    File::makeDirectory(storage_path(StepRecorder::FILE));

    try {
        StepRecorder::record(StepRecorder::SCREEN, 'terminal');
        expect(StepRecorder::steps())->toBe([]);
    } finally {
        File::deleteDirectory(storage_path(StepRecorder::FILE));
    }
});

it('records a connection change once, and the commands of the ERP without their data', function () {
    cache()->forget('connection_status');
    SyncStatusService::rememberConnectionStatus('online');
    SyncStatusService::rememberConnectionStatus('online');
    app(ErpCommands::class)->run(['action' => 'notification', 'data' => ['title' => 'Hello Karim', 'message' => 'Pay 500']]);

    expect(array_map(fn (array $step) => $step['kind'].' '.$step['name'], StepRecorder::steps()))->toBe(['connection online', 'command notification'])
        ->and(File::get(storage_path(StepRecorder::FILE)))->not->toContain('Karim')->not->toContain('500');
});

it('is removed by a fresh start', function () {
    StepRecorder::record(StepRecorder::SCREEN, 'terminal');

    app(LocalDataReset::class)->handle();

    expect(File::exists(storage_path(StepRecorder::FILE)))->toBeFalse();
});
