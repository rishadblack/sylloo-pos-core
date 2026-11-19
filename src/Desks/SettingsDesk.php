<?php

namespace Rishadblack\SyllooPosCore\Desks;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Rishadblack\SyllooPosCore\Models\Order;
use Rishadblack\SyllooPosCore\Models\PosStaff;
use Rishadblack\SyllooPosCore\Models\Setting;
use Rishadblack\SyllooPosCore\Models\User;
use Rishadblack\SyllooPosCore\Services\LocalBackup;
use Rishadblack\SyllooPosCore\Services\OrderRetention;
use Rishadblack\SyllooPosCore\Services\ReceiptPrintService;
use Rishadblack\SyllooPosCore\Services\SettingsTransfer;
use Rishadblack\SyllooPosCore\Services\StaffDirectory;
use Rishadblack\SyllooPosCore\Services\SupportBundle;
use Rishadblack\SyllooPosCore\Support\IdleMinutes;
use Throwable;

/**
 * The till's own settings as plain values (android-pos-plan.md §6.4 Settings and Sync, §9; the PC till's Settings page
 * and its hourly schedule): the lock time and the days a synced sale is kept, the receipt (layout, font size, header
 * and footer lines, what it shows) with its preview, copying the settings out to a file and in from one
 * ({@see SettingsTransfer}), the database copies ({@see LocalBackup}) and removing old synced sales
 * ({@see OrderRetention}) once a day, and the unsent sales export and support file of the Sync screen.
 *
 * Changing settings needs the {@see self::RIGHT} right, or a manager's approval ({@see ApprovalDesk}); a till the ERP
 * sent no staff list at all (an older ERP) may change them, as no PIN could ever approve (the PC's rule). The printer,
 * paper, copies, after-sale and drawer choices are the {@see PrintingDesk}'s. Every refusal is a
 * {@see SettingsRefused} with the cashier's sentence. It names no screen and no platform: the folders are the caller's.
 */
class SettingsDesk
{
    /** The ERP staff right that may change the till's settings (the PC's Settings::PERMISSION). */
    public const RIGHT = ApprovalDesk::SETTINGS;

    public const MAX_LOCK_MINUTES = 240;

    public const MAX_KEPT_DAYS = 3650;

    public const MAX_HEADER = 100;

    public const MAX_FOOTER = 500;

    /** The biggest settings file read (the PC's upload limit, 200 KB). */
    public const MAX_FILE_BYTES = 200 * 1024;

    /** @var list<string> */
    public const FONT_SIZES = ['normal', 'large'];

    /** Cache key of the once-a-day guard of {@see self::runDailyOnce()}, with the date. */
    public const DAILY_KEY = 'pos-daily-jobs';

    public function __construct(
        protected ReceiptPrintService $receipts,
        protected SettingsTransfer $transfer,
        protected LocalBackup $backup,
        protected OrderRetention $retention,
        protected StaffDirectory $staff,
    ) {}

    /**
     * Whether the cashier may change the settings alone: the right, or no staff list on this till at all.
     */
    public function cashierMayChange(?string $cashierId): bool
    {
        if (PosStaff::query()->doesntExist()) {
            return true;
        }

        $cashier = blank($cashierId) ? null : User::query()->find($cashierId);

        return $cashier !== null && $this->staff->cashierMay(self::RIGHT, null, $cashier);
    }

    /**
     * @return array{lock_minutes: int, kept_days: int}
     */
    public function general(): array
    {
        return ['lock_minutes' => IdleMinutes::minutes(), 'kept_days' => $this->retention->days()];
    }

    /**
     * Idle minutes before the till locks; 0 never locks.
     *
     * @throws SettingsRefused
     */
    public function setLockMinutes(int $minutes): void
    {
        if ($minutes < 0 || $minutes > self::MAX_LOCK_MINUTES) {
            throw new SettingsRefused(__('till.settings_lock_range', ['max' => self::MAX_LOCK_MINUTES]));
        }

        Setting::put('idle_lock_minutes', $minutes);
    }

    /**
     * Days a sale the ERP already has stays on this till; 0 keeps every sale.
     *
     * @throws SettingsRefused
     */
    public function setKeptDays(int $days): void
    {
        if ($days < 0 || $days > self::MAX_KEPT_DAYS) {
            throw new SettingsRefused(__('till.settings_kept_range', ['max' => self::MAX_KEPT_DAYS]));
        }

        Setting::put('order_retention_days', $days);
    }

    /**
     * The receipt as it prints now: layout, font size, header and footer lines, and every switch by key.
     *
     * @return array{layout: string, font_size: string, header_text: ?string, footer_text: ?string, switches: array<string, bool>}
     */
    public function receipt(): array
    {
        $settings = $this->receipts->settings();

        return [
            'layout' => (string) $settings['layout'],
            'font_size' => (string) $settings['font_size'],
            'header_text' => $settings['header_text'],
            'footer_text' => $settings['footer_text'],
            'switches' => collect(ReceiptPrintService::switchKeys())->mapWithKeys(fn (string $key) => [$key => (bool) $settings[$key]])->all(),
        ];
    }

    /**
     * The receipt layouts, by key, in the till's language.
     *
     * @return array<string, string>
     */
    public function layouts(): array
    {
        return collect(ReceiptPrintService::LAYOUTS)->map(fn (string $english, string $key) => self::label('receipt_layout_'.$key, $english))->all();
    }

    /**
     * The receipt's switches in their groups, in the till's language: group => [key => label].
     *
     * @return array<string, array<string, string>>
     */
    public function switchGroups(): array
    {
        $groups = [];

        foreach (ReceiptPrintService::SWITCHES as $group => $switches) {
            $groups[self::label('receipt_group_'.Str::slug($group, '_'), $group)] = collect($switches)
                ->map(fn (string $english, string $key) => self::label('receipt_switch_'.$key, $english))
                ->all();
        }

        return $groups;
    }

    /**
     * Keep the receipt's layout or font size.
     *
     * @throws SettingsRefused
     */
    public function chooseReceipt(string $choice, string $value): void
    {
        $allowed = match ($choice) {
            'layout' => array_keys(ReceiptPrintService::LAYOUTS),
            'font_size' => self::FONT_SIZES,
            default => [],
        };

        if (! in_array($value, $allowed, true)) {
            throw new SettingsRefused(__('till.settings_unknown_choice'));
        }

        $this->receipts->saveSettings([$choice => $value]);
    }

    /**
     * Show or hide one part of the receipt.
     *
     * @throws SettingsRefused
     */
    public function switchReceipt(string $key, bool $on): void
    {
        if (! in_array($key, ReceiptPrintService::switchKeys(), true)) {
            throw new SettingsRefused(__('till.settings_unknown_choice'));
        }

        $this->receipts->saveSettings([$key => $on]);
    }

    /**
     * The receipt's own header line and footer; blank removes them.
     *
     * @throws SettingsRefused
     */
    public function setReceiptTexts(?string $header, ?string $footer): void
    {
        $header = filled($header) ? trim((string) $header) : null;
        $footer = filled($footer) ? trim((string) $footer) : null;

        if (mb_strlen((string) $header) > self::MAX_HEADER) {
            throw new SettingsRefused(__('till.settings_header_long', ['max' => self::MAX_HEADER]));
        }

        if (mb_strlen((string) $footer) > self::MAX_FOOTER) {
            throw new SettingsRefused(__('till.settings_footer_long', ['max' => self::MAX_FOOTER]));
        }

        $this->receipts->saveSettings(['header_text' => $header, 'footer_text' => $footer]);
    }

    /**
     * The sample receipt with the saved settings, as the printer gets it (one self-contained HTML page).
     */
    public function previewHtml(?string $cashierId = null): string
    {
        return $this->receipts->render($this->sampleOrder($cashierId));
    }

    /**
     * The sample receipt as lines of text, for a screen that can not show a page: the logo and barcode left out.
     *
     * @return list<string>
     */
    public function previewLines(?string $cashierId = null): array
    {
        $html = $this->previewHtml($cashierId);
        $html = (string) preg_replace('#<(head|style|script|svg|title)\b.*?</\1>#is', '', $html);
        $html = (string) preg_replace('#<img\b[^>]*>#i', '', $html);
        $html = (string) preg_replace('#</t[dh]>#i', '  ', $html);
        $html = (string) preg_replace('#<br\s*/?>|</(p|div|tr|h[1-6]|li|table|thead|tbody|tfoot|header|footer|section)>#i', "\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $lines = array_map(fn (string $line) => trim((string) preg_replace('/[ \t\x{00A0}]+/u', ' ', $line)), explode("\n", $text));

        return array_values(array_filter($lines, fn (string $line) => $line !== ''));
    }

    /**
     * Write this till's settings to a file in the folder given and return its path.
     *
     * @throws SettingsRefused
     */
    public function exportSettings(string $folder): string
    {
        $path = rtrim($folder, '\\/').DIRECTORY_SEPARATOR.'sylloo-pos-settings-'.now()->format('Y-m-d').'.json';

        try {
            File::ensureDirectoryExists(dirname($path));

            if (File::put($path, $this->transfer->exportJson()) === false) {
                throw new SettingsRefused(__('till.settings_not_exported'));
            }
        } catch (SettingsRefused $refused) {
            throw $refused;
        } catch (Throwable $exception) {
            report($exception);

            throw new SettingsRefused(__('till.settings_not_exported'));
        }

        return $path;
    }

    /**
     * The settings files this till can read in the folders given, newest first.
     *
     * @param  list<string>  $folders
     * @return list<array{path: string, name: string, at: Carbon}>
     */
    public function settingsFiles(array $folders): array
    {
        return collect($folders)
            ->filter(fn (string $folder) => File::isDirectory($folder))
            ->flatMap(fn (string $folder) => File::glob(rtrim($folder, '\\/').DIRECTORY_SEPARATOR.'sylloo-pos-settings-*.json') ?: [])
            ->filter(fn (string $file) => is_readable($file))
            ->unique()
            ->map(fn (string $file) => ['path' => $file, 'name' => basename($file), 'at' => Carbon::createFromTimestamp(File::lastModified($file))])
            ->sortByDesc(fn (array $file) => $file['at']->getTimestamp())
            ->values()
            ->all();
    }

    /**
     * What a settings file (its text) would change, without changing anything: the changes and notes for the
     * cashier. A printer that is not one of $printers is kept as it is (the PC's rule).
     *
     * @param  list<string>  $printers
     * @return array{changes: list<array{path: string, from: mixed, to: mixed}>, notes: list<string>}
     *
     * @throws SettingsRefused
     */
    public function readImport(string $json, array $printers = []): array
    {
        $data = strlen($json) <= self::MAX_FILE_BYTES ? json_decode($json, true) : null;

        if (! is_array($data) || ($data['format'] ?? null) !== SettingsTransfer::FORMAT) {
            throw new SettingsRefused(__('till.settings_file_wrong'));
        }

        if (! is_int($data['format_version'] ?? null) || $data['format_version'] > SettingsTransfer::FORMAT_VERSION) {
            throw new SettingsRefused(__('till.settings_file_newer'));
        }

        $preview = $this->transfer->preview($json, $printers);

        if ($preview['errors'] !== []) {
            $names = collect($preview['errors'])->map(fn (string $error) => Str::before($error, ':'))->implode(', ');

            throw new SettingsRefused(__('till.settings_file_bad', ['names' => $names]));
        }

        $rules = SettingsTransfer::rules();
        $unknown = [];

        foreach (['receipt', 'printing', 'terminal', 'kitchen'] as $group) {
            foreach (array_keys((array) ($data[$group] ?? [])) as $key) {
                if (! array_key_exists("{$group}.{$key}", $rules)) {
                    $unknown[] = "{$group}.{$key}";
                }
            }
        }

        $notes = [];

        if ($unknown !== []) {
            $notes[] = __('till.settings_file_unknown', ['names' => implode(', ', $unknown)]);
        }

        $printer = $data['printing']['printer'] ?? null;

        if (is_string($printer) && filled($printer) && ! in_array($printer, $printers, true)) {
            $notes[] = __('till.settings_file_printer_kept');
        }

        $changes = [];

        foreach ($preview['changes'] as $path => $change) {
            $changes[] = ['path' => $path, 'from' => $change['from'], 'to' => $change['to']];
        }

        return ['changes' => $changes, 'notes' => $notes];
    }

    /**
     * Save what a settings file changes, in one go. Returns how many settings changed.
     *
     * @param  list<string>  $printers
     *
     * @throws SettingsRefused
     */
    public function importSettings(string $json, array $printers = []): int
    {
        $changes = $this->readImport($json, $printers)['changes'];

        $this->transfer->apply(collect($changes)->mapWithKeys(fn (array $change) => [$change['path'] => ['from' => $change['from'], 'to' => $change['to']]])->all());

        return count($changes);
    }

    /**
     * The database copies: the folder, whether it is the app's own, the last copy and how many there are.
     *
     * @return array{folder: string, own_folder: bool, last_at: ?Carbon, copies: int}
     */
    public function backups(): array
    {
        $copies = $this->backup->backups();
        $latest = $copies->first();

        return [
            'folder' => $this->backup->folder(),
            'own_folder' => $this->backup->folder() === LocalBackup::defaultFolder(),
            'last_at' => $latest !== null ? Carbon::createFromTimestamp(File::lastModified($latest)) : null,
            'copies' => $copies->count(),
        ];
    }

    /**
     * Copy the database now; the copy's path.
     *
     * @throws SettingsRefused
     */
    public function backupNow(): string
    {
        return $this->backup->run() ?? throw new SettingsRefused(__('till.backup_failed'));
    }

    /**
     * Keep the database copies in this folder (a full path to a folder that exists and can be written to); null or
     * blank uses the app's own folder again.
     *
     * @throws SettingsRefused
     */
    public function chooseBackupFolder(?string $folder): void
    {
        $folder = filled($folder) ? trim((string) $folder) : null;

        if ($folder !== null && ! LocalBackup::isAbsolutePath($folder)) {
            throw new SettingsRefused(__('till.backup_folder_not_full'));
        }

        if ($folder !== null && ! (File::isDirectory($folder) && File::isWritable($folder))) {
            throw new SettingsRefused(__('till.backup_folder_not_writable'));
        }

        Setting::put('backup_folder', $folder);

        if ($folder !== null) {
            $this->backup->rememberFolder($folder);
        }
    }

    /**
     * The daily work of the PC's schedule: a database copy when the last is old enough, and the synced sales older
     * than the kept days removed.
     *
     * @return array{backup: ?string, removed: int}
     */
    public function runDaily(): array
    {
        return ['backup' => $this->backup->runIfDue(), 'removed' => $this->retention->prune()];
    }

    /**
     * {@see self::runDaily()} at most once a calendar day, for a till that has no hourly schedule (the phone's
     * background runner). Null when it already ran today.
     *
     * @return array{backup: ?string, removed: int}|null
     */
    public function runDailyOnce(): ?array
    {
        if (! Cache::add(self::DAILY_KEY.':'.now()->toDateString(), true, now()->endOfDay())) {
            return null;
        }

        return $this->runDaily();
    }

    /**
     * Write the sales that have not reached the ERP to the backup folder (the PC's "Export unsent sales"): the JSON
     * and CSV files and how many sales they hold.
     *
     * @return array{json: string, csv: string, count: int}
     *
     * @throws SettingsRefused
     */
    public function exportUnsent(): array
    {
        try {
            $files = $this->backup->exportUnsynced();
        } catch (Throwable $exception) {
            report($exception);

            throw new SettingsRefused(__('till.unsent_not_exported'));
        }

        return [...$files, 'count' => Order::query()->notDraft()->whereNull('orders.last_sync_at')->count()];
    }

    /**
     * Make the support file in the backup folder ({@see SupportBundle}) with the device's own facts; its path.
     *
     * @param  array<string, mixed>  $device
     *
     * @throws SettingsRefused
     */
    public function supportFile(array $device = []): string
    {
        try {
            return app(SupportBundle::class)->make($device);
        } catch (Throwable $exception) {
            report($exception);

            throw new SettingsRefused(__('till.support_not_made'));
        }
    }

    protected function sampleOrder(?string $cashierId): Order
    {
        return $this->receipts->sampleOrder(blank($cashierId) ? null : User::query()->find($cashierId));
    }

    /**
     * The till's word for it, else the English the core names it with.
     */
    protected static function label(string $key, string $english): string
    {
        return Lang::has('till.'.$key) ? (string) __('till.'.$key) : $english;
    }
}
