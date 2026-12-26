<?php

namespace Rishadblack\SyllooPosCore\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Rishadblack\SyllooPosCore\Database\Factories\SettingFactory;
use Rishadblack\SyllooPosCore\Services\ReceiptDesign;
use Rishadblack\SyllooPosCore\Support\SettingValues;

/**
 * A terminal setting: one row per parameter.
 * Values are stored as text; booleans as "1" / "0". They are read together, once per request or job ({@see SettingValues}).
 */
class Setting extends Model
{
    use HasFactory, HasUlids;

    /**
     * The core's factory (the model is not in the app's namespace).
     */
    protected static function newFactory(): SettingFactory
    {
        return SettingFactory::new();
    }

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = [];

    /**
     * General app settings, with their defaults.
     *
     * @var array<string, string|int|null>
     */
    public const GENERAL_DEFAULTS = [
        'timezone' => 'Asia/Dhaka',
        // Days a sale the ERP already has stays on the till (0 keeps every sale), see OrderRetention.
        'order_retention_days' => 90,
        // Folder of the daily database copies (empty: storage/app/backups), see LocalBackup.
        'backup_folder' => null,
        // Idle minutes before the terminal locks (0: never), see IdleLock.
        'idle_lock_minutes' => 10,
        // When the cash drawer on the receipt printer opens (off, cash, every), see CashDrawer.
        'cash_drawer' => 'off',
        // Touch mode (audit Q12): auto (bigger buttons on a touch screen), on, off.
        'touch_mode' => 'auto',
        // The terminal's look (audit L3): light, dark or contrast; normal or large text.
        'terminal_theme' => 'light',
        'terminal_text' => 'normal',
        // The shop's own quick keys: product ids shown on the Quick keys tab (JSON list).
        'quick_keys' => '[]',
    ];

    /**
     * Store details earlier versions let the shop type in (the receipt header), with the demo values they shipped with.
     * The details come from the ERP now (TerminalProfile); typed ones are only printed until its first copy arrives,
     * never the demo values.
     *
     * @var array<string, string|null>
     */
    public const LEGACY_STORE_DEMO = [
        'name' => 'Sylloo Store',
        'sologan' => 'Smart retail, simplified',
        'address' => 'House 12, Road 5, Dhanmondi, Dhaka 1205',
        'mobile' => '+880 1700-000000',
        'email' => 'info@sylloo.com',
        'website_address' => 'www.sylloo.com',
        'logo' => 'images/sylloo-logo.png',
    ];

    /**
     * The receipt printer's settings, with their defaults: this till's hardware, kept on release
     * (LocalDataReset::computerSettings()). The receipt design is the ERP's ({@see ReceiptDesign},
     * with its own fallback defaults), never a setting of the till; the barcode is always Code 128.
     *
     * @var array<string, string|int|bool|null>
     */
    public const RECEIPT_DEFAULTS = [
        'receipt_printer' => null,
        // 'outlet' (the outlet's roll width from the ERP), 58 or 80
        'receipt_paper_width' => 'outlet',
        'receipt_print_mode' => 'silent',
        'receipt_copies' => 1,
        'receipt_margins' => 'none',
        'receipt_offset_x' => 0,
        'receipt_scale' => 100,
        'receipt_auto_print' => 'ask',
    ];

    /**
     * Default value of every setting (general and receipt), as stored. Inserted on first run by SettingSeeder and used
     * whenever a parameter has no row.
     *
     * @return array<string, string|null>
     */
    public static function defaults(): array
    {
        return array_map(fn ($value) => static::encode($value), [...self::GENERAL_DEFAULTS, ...self::RECEIPT_DEFAULTS]);
    }

    /**
     * The given parameters' values, saved values over defaults.
     *
     * @param  list<string>  $parameters
     * @return array<string, string|null>
     */
    public static function valuesOf(array $parameters): array
    {
        $wanted = array_flip($parameters);

        return array_merge(array_intersect_key(static::defaults(), $wanted), array_intersect_key(app(SettingValues::class)->all(), $wanted));
    }

    /**
     * One parameter's value, or the default when it has none.
     */
    public static function valueOf(string $parameter, ?string $default = null): ?string
    {
        foreach ([app(SettingValues::class)->all(), static::defaults()] as $values) {
            if (array_key_exists($parameter, $values)) {
                return $values[$parameter];
            }
        }

        return $default;
    }

    /**
     * Save a parameter, creating it when new.
     */
    public static function put(string $parameter, string|int|float|bool|null $value): void
    {
        static::updateOrCreate(['parameter' => $parameter], ['value' => static::encode($value)]);
        app(SettingValues::class)->forget();
    }

    /**
     * Text form of a value as stored in the value column.
     */
    public static function encode(string|int|float|bool|null $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_bool($value) => $value ? '1' : '0',
            default => (string) $value,
        };
    }
}
