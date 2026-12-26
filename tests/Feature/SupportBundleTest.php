<?php

use Illuminate\Support\Facades\File;
use Rishadblack\SyllooPosCore\Models\SyncError;
use Rishadblack\SyllooPosCore\Services\SupportBundle;

it('takes private data out of the logs and the sync errors', function () {
    $log = storage_path('logs/support-bundle-test.log');
    File::ensureDirectoryExists(dirname($log));
    File::put($log, "Sale refused for ayesha@example.com\nnext line stays\n");
    SyncError::query()->create(['type' => 'push', 'message' => 'No customer karim@example.com', 'occurred_at' => now()]);

    $file = app(SupportBundle::class)->make();

    try {
        $written = File::get($file);

        expect($written)->toContain('next line stays')
            ->and($written)->toContain('[email]')
            ->and($written)->not->toContain('ayesha@example.com')
            ->and($written)->not->toContain('karim@example.com');
    } finally {
        File::delete([$log, $file]);
    }
});
