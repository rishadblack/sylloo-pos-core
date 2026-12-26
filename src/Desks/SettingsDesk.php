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
use Rishadblack\SyllooPosCore\Services\ReceiptDesign;
use Rishadblack\SyllooPosCore\Services\ReceiptPrintService;
use Rishadblack\SyllooPosCore\Services\StaffDirectory;
use Rishadblack\SyllooPosCore\Services\SupportBundle;
use Rishadblack\SyllooPosCore\Support\IdleMinutes;
use Throwable;

/**
 * The till's own settings as plain values (android-pos-plan.md §6.4 Settings and Sync, §9; the PC till's Settings page
 * and its hourly schedule): the lock time and the days a synced sale is kept, the receipt as it prints (read-only: the
 * design is set in Sylloo ERP, ../sylloo-erp-docs/pos/receipt-design.md) with its preview, the database copies
 * ({@see LocalBackup}) and removing old synced sales ({@see OrderRetention}) once a day, and the unsent sales export and
 * support file of the Sync screen.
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

    /** Cache key of the once-a-day guard of {@see self::runDailyOnce()}, with the date. */
    public const DAILY_KEY = 'pos-daily-jobs';

    public function __construct(
        protected ReceiptPrintService $receipts,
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
     * The receipt as it prints now, read-only (the design is the ERP's): layout, font size, header and footer lines,
     * every switch by key, and whether the ERP sent a design (`from_erp`; the shipped defaults otherwise). Also the
     * title, the line under the address (`header_note`) and the printed words (`labels`, label key => word; a blank
     * one prints the till's own and is left out).
     *
     * @return array{layout: string, font_size: string, title: ?string, header_note: ?string, header_text: ?string, footer_text: ?string, labels: array<string, string>, switches: array<string, bool>, previous_due: string, from_erp: bool}
     */
    public function receipt(): array
    {
        $settings = $this->receipts->settings();

        return [
            'layout' => (string) $settings['layout'],
            'font_size' => (string) $settings['font_size'],
            'title' => $settings['title'] ?? null,
            'header_note' => $settings['header_note'] ?? null,
            'header_text' => $settings['header_text'],
            'footer_text' => $settings['footer_text'],
            'labels' => collect(ReceiptDesign::labelKeys())->mapWithKeys(fn (string $key) => [$key => $settings[$key] ?? null])->filter(fn ($word) => filled($word))->map(fn ($word) => (string) $word)->all(),
            'switches' => collect(ReceiptPrintService::switchKeys())->mapWithKeys(fn (string $key) => [$key => (bool) $settings[$key]])->all(),
            // Previous due and total due on a customer's sale: show / not_zero / hide (not an on/off switch).
            'previous_due' => (string) ($settings['show_previous_due'] ?? 'show'),
            'from_erp' => rescue(fn () => $this->receipts->design()->fromErp(), false, false),
        ];
    }

    /**
     * The words for what the design prints of the previous due (`receipt()['previous_due']`), in the till's language;
     * null when it is hidden.
     */
    public function previousDueLabel(string $choice): ?string
    {
        return match ($choice) {
            'hide' => null,
            'not_zero' => self::label('receipt_switch_show_previous_due_not_zero', 'Previous due and total due (when not 0)'),
            default => self::label('receipt_switch_show_previous_due', 'Previous due and total due'),
        };
    }

    /**
     * The receipt layouts, by key, in the till's language (to name the one the ERP chose).
     *
     * @return array<string, string>
     */
    public function layouts(): array
    {
        return collect(ReceiptPrintService::LAYOUTS)->map(fn (string $english, string $key) => self::label('receipt_layout_'.$key, $english))->all();
    }

    /**
     * The receipt's switches in their groups, in the till's language: group => [key => label] (to list what the ERP's
     * design shows).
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
     * The sample receipt with the ERP's design and this till's printer settings, as the printer gets it (one
     * self-contained HTML page).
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
        return self::textLines($this->previewHtml($cashierId));
    }

    /**
     * Any printout (a receipt, a kitchen ticket) as lines of text: the logo and barcode left out.
     *
     * @return list<string>
     */
    public static function textLines(string $html): array
    {
        $html = (string) preg_replace('#<(head|style|script|svg|title)\b.*?</\1>#is', '', $html);
        $html = (string) preg_replace('#<img\b[^>]*>#i', '', $html);
        $html = (string) preg_replace('#</t[dh]>#i', '  ', $html);
        $html = (string) preg_replace('#<br\s*/?>|</(p|div|tr|h[1-6]|li|table|thead|tbody|tfoot|header|footer|section)>#i', "\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $lines = array_map(fn (string $line) => trim((string) preg_replace('/[ \t\x{00A0}]+/u', ' ', $line)), explode("\n", $text));

        return array_values(array_filter($lines, fn (string $line) => $line !== ''));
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
            'last_at' => $latest !== null ? Carbon::createFromTimestamp(File::lastModified($latest), config('app.timezone')) : null,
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
