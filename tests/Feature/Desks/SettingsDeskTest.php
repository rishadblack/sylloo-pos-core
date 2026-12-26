<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Rishadblack\SyllooPosCore\Desks\SaleDesk;
use Rishadblack\SyllooPosCore\Desks\SettingsDesk;
use Rishadblack\SyllooPosCore\Desks\SettingsRefused;
use Rishadblack\SyllooPosCore\Models\Order;
use Rishadblack\SyllooPosCore\Models\PosStaff;
use Rishadblack\SyllooPosCore\Models\Setting;
use Rishadblack\SyllooPosCore\Models\User;
use Rishadblack\SyllooPosCore\Services\LocalBackup;
use Rishadblack\SyllooPosCore\Services\OrderRetention;
use Rishadblack\SyllooPosCore\Services\ReceiptPrintService;

/*
 * The Settings desk (plain values, every till): who may change the settings, the lock time and kept days, the ERP's
 * receipt (read-only) and its preview, the database copies and the daily work, and the unsent sales export and support
 * file.
 */

beforeEach(function () {
    readyTill();
    $this->folder = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pos-settings-desk-'.uniqid();
    File::ensureDirectoryExists($this->folder);
    $this->desk = app(SettingsDesk::class);
});

afterEach(function () {
    File::deleteDirectory($this->folder);
});

/**
 * The database copies are made from a file database of their own: SQLite can not VACUUM inside the test's transaction.
 */
function backupFromFile(string $folder): void
{
    $database = $folder.DIRECTORY_SEPARATOR.'till.sqlite';
    touch($database);
    config(['database.connections.backup_source' => ['driver' => 'sqlite', 'database' => $database, 'prefix' => '', 'foreign_key_constraints' => false]]);
    app()->instance(LocalBackup::class, new LocalBackup('backup_source'));
}

it('lets a cashier with the settings right change settings, and anyone on a till without a staff list', function () {
    $cashier = User::factory()->create(['name' => 'Rahim']);

    expect($this->desk->cashierMayChange((string) $cashier->id))->toBeTrue();

    PosStaff::query()->create(['id' => $cashier->id, 'name' => 'Rahim', 'permissions' => [], 'pin_hash' => Hash::make('1111')]);

    expect($this->desk->cashierMayChange((string) $cashier->id))->toBeFalse()
        ->and($this->desk->cashierMayChange(null))->toBeFalse();

    PosStaff::query()->whereKey($cashier->id)->update(['permissions' => json_encode(['settings'])]);

    expect($this->desk->cashierMayChange((string) $cashier->id))->toBeTrue();
});

it('keeps the lock time and kept days within the PC\'s limits', function () {
    expect($this->desk->general())->toBe(['lock_minutes' => 10, 'kept_days' => OrderRetention::DEFAULT_DAYS]);

    $this->desk->setLockMinutes(0);
    $this->desk->setKeptDays(30);

    expect($this->desk->general())->toBe(['lock_minutes' => 0, 'kept_days' => 30]);

    expect(fn () => $this->desk->setLockMinutes(241))->toThrow(SettingsRefused::class, __('till.settings_lock_range', ['max' => 240]))
        ->and(fn () => $this->desk->setKeptDays(-1))->toThrow(SettingsRefused::class, __('till.settings_kept_range', ['max' => 3650]));
});

it('shows the ERP\'s receipt read-only, as a page and as lines of text', function () {
    expect($this->desk->receipt())->toMatchArray(['layout' => 'standard', 'font_size' => 'normal', 'header_text' => null, 'from_erp' => false]);

    tillProfile(['receipt' => ['version' => 'v1', 'options' => [
        'layout' => 'compact', 'font_size' => 'large', 'show_served_by' => 'hide', 'header_text' => '  Mushak 6.3  ', 'footer_note' => 'Come again',
    ]]]);

    expect($this->desk->receipt())->toMatchArray(['layout' => 'compact', 'font_size' => 'large', 'header_text' => 'Mushak 6.3', 'footer_text' => 'Come again', 'from_erp' => true])
        ->and($this->desk->receipt()['switches']['show_cashier'])->toBeFalse()
        ->and($this->desk->layouts())->toHaveKeys(['standard', 'compact', 'detailed'])
        ->and(array_merge(...array_values($this->desk->switchGroups())))->toHaveCount(count(ReceiptPrintService::switchKeys()))
        ->and(method_exists($this->desk, 'chooseReceipt'))->toBeFalse()
        ->and(method_exists($this->desk, 'importSettings'))->toBeFalse();

    $lines = $this->desk->previewLines();

    expect($this->desk->previewHtml())->toContain('Premium Green Tea')
        ->and(implode("\n", $lines))->toContain('Mushak 6.3')
        ->and(implode("\n", $lines))->toContain('Come again')
        ->and(implode("\n", $lines))->toContain('Premium Green Tea')
        ->and(implode("\n", $lines))->not->toContain('<');
});

it('copies the database now, into the folder chosen, and refuses a folder it can not use', function () {
    backupFromFile($this->folder);
    $desk = app(SettingsDesk::class);

    expect($desk->backups())->toMatchArray(['own_folder' => true, 'last_at' => null]);

    expect(fn () => $desk->chooseBackupFolder('relative/folder'))->toThrow(SettingsRefused::class, __('till.backup_folder_not_full'))
        ->and(fn () => $desk->chooseBackupFolder($this->folder.DIRECTORY_SEPARATOR.'missing'))->toThrow(SettingsRefused::class, __('till.backup_folder_not_writable'));

    // The time of the copy is the shop's own time, not the file's UTC (phone check 2026-12-26).
    config(['app.timezone' => 'Asia/Dhaka']);

    $desk->chooseBackupFolder($this->folder.DIRECTORY_SEPARATOR);
    $path = $desk->backupNow();

    expect(File::exists($path))->toBeTrue()
        ->and(dirname($path))->toBe($this->folder)
        ->and($desk->backups())->toMatchArray(['folder' => $this->folder, 'own_folder' => false, 'copies' => 1])
        ->and($desk->backups()['last_at']?->format('P'))->toBe('+06:00')
        ->and(LocalBackup::rememberedFolders())->toBe([$this->folder]);

    $desk->chooseBackupFolder(null);

    expect($desk->backups()['own_folder'])->toBeTrue();
});

it('does the daily work once a day: a copy when due and the old synced sales removed', function () {
    backupFromFile($this->folder);
    Setting::put('backup_folder', $this->folder);
    $desk = app(SettingsDesk::class);
    $desk->setKeptDays(30);

    foreach (['old' => now()->subDays(40), 'new' => now()] as $note => $at) {
        $sale = SaleDesk::forWalkIn();
        $sale->add(tillProduct('Tea', 50.0)->id);
        $order = $sale->complete(tillCash(), 50.0, $note === 'old' ? '601' : '602');
        $order->forceFill(['created_at' => $at, 'last_sync_at' => now()])->saveQuietly();
    }

    $first = $desk->runDailyOnce();

    expect($first['backup'])->not->toBeNull()
        ->and($first['removed'])->toBe(1)
        ->and(Order::query()->count())->toBe(1)
        ->and($desk->runDailyOnce())->toBeNull()
        ->and($desk->runDaily()['backup'])->toBeNull();
});

it('exports the unsent sales and makes the support file in the backup folder', function () {
    Setting::put('backup_folder', $this->folder);
    Setting::put('activation_key', 'SECRET-KEY');
    $sale = SaleDesk::forWalkIn();
    $sale->add(tillProduct('Tea', 50.0)->id);
    $sale->complete(tillCash(), 50.0, '601');

    $unsent = $this->desk->exportUnsent();

    expect($unsent['count'])->toBe(1)
        ->and(File::exists($unsent['json']))->toBeTrue()
        ->and(File::exists($unsent['csv']))->toBeTrue();

    $support = $this->desk->supportFile(['device_name' => 'Counter phone', 'bearer_token' => 'TOKEN']);
    $content = File::get($support);

    expect(basename($support))->toStartWith('sylloo-pos-support-')
        ->and(json_decode($content, true)['settings']['device'])->toBe(['device_name' => 'Counter phone'])
        ->and($content)->not->toContain('SECRET-KEY')
        ->and($content)->not->toContain('TOKEN');

    app(LocalBackup::class)->deleteAll();

    expect(File::glob($this->folder.DIRECTORY_SEPARATOR.'sylloo-pos-*'))->toBe([]);
});
