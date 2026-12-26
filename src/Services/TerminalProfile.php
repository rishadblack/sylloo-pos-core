<?php

namespace Rishadblack\SyllooPosCore\Services;

use DateTimeZone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Rishadblack\SyllooPosCore\Jobs\PullErpJob;
use Rishadblack\SyllooPosCore\Jobs\PullStart;
use Rishadblack\SyllooPosCore\Models\Setting;
use Rishadblack\SyllooPosCore\Support\LogText;
use Rishadblack\SyllooPosCore\Support\RestaurantMode;
use Throwable;

/**
 * The business and outlet details this terminal prints and shows (audit §7.2), from the ERP (erp: Modules/Pos
 * TerminalProfile): name, slogan, website, VAT number, the outlet's address and contacts, its time zone and receipt
 * width, and the logo. One copy is kept in the settings table and replaced whenever the ERP's copy is newer
 * (heartbeat `profile_updated_at`). Nothing about the store is typed in on the terminal; until the first copy
 * arrives receipts print without a header. LocalDataReset removes it with the settings table.
 */
class TerminalProfile
{
    public const SETTING = 'terminal_profile';

    public function __construct(protected ImageCache $images) {}

    /**
     * The stored profile, or null before the first one arrived.
     *
     * @return array{updated_at: ?string, business: array<string, ?string>, outlet: array<string, mixed>, logo: array{url: ?string, path?: ?string}, fetched_at?: string, branding?: mixed, features?: mixed, receipt?: mixed, scale_barcode?: mixed}|null
     */
    public function current(): ?array
    {
        try {
            $profile = json_decode((string) Setting::valueOf(self::SETTING), true);
        } catch (Throwable) {
            return null;
        }

        return is_array($profile) ? $profile : null;
    }

    /**
     * Whether the ERP has a newer profile than the stored one.
     */
    public function isOlderThan(?string $remoteUpdatedAt): bool
    {
        if (! filled($remoteUpdatedAt)) {
            return false;
        }

        $local = $this->current()['updated_at'] ?? null;

        return ! $local || rescue(fn () => Carbon::parse($remoteUpdatedAt)->gt(Carbon::parse($local)), true, false);
    }

    /**
     * Ask the ERP for its profile and keep it (with a local copy of the logo). Returns whether a profile is stored.
     */
    public function refresh(?ErpApiService $erp = null): bool
    {
        try {
            $response = ($erp ?? new ErpApiService)->terminalProfile();
        } catch (Throwable $exception) {
            Log::info('Terminal profile: the ERP could not be reached: '.LogText::reason($exception));

            return $this->current() !== null;
        }

        $profile = $response->successful() ? $response->json('data') : null;

        if (! is_array($profile) || ! is_array($profile['business'] ?? null) || ! is_array($profile['outlet'] ?? null)) {
            Log::warning('Terminal profile: the ERP did not send one', ['status' => $response->status()]);

            return $this->current() !== null;
        }

        $this->store($profile);

        return true;
    }

    /**
     * Keep a profile from the ERP: its logo downloaded for printing offline, and the outlet's time zone used. The whole
     * profile is kept as sent, with its `receipt` design and `scale_barcode` rules (read where they are used).
     *
     * @param  array<string, mixed>  $profile
     */
    public function store(array $profile): void
    {
        $logoUrl = is_string($profile['logo']['url'] ?? null) ? $profile['logo']['url'] : null;
        $profile['logo'] = ['url' => $logoUrl, 'path' => $logoUrl ? $this->images->cache($logoUrl) : null];
        $profile['branding'] = $this->brandingFrom($profile['branding'] ?? null);
        $profile['fetched_at'] = now()->toIso8601String();
        $wasRestaurant = RestaurantMode::isOn();

        Setting::put(self::SETTING, json_encode($profile, JSON_UNESCAPED_UNICODE));

        // The switch was just turned on: the tables come now, not at the next pull.
        if (! $wasRestaurant && RestaurantMode::isOn()) {
            PullStart::dispatch(models: implode(',', PullErpJob::RESTAURANT_MODELS));
        }

        $timeZone = $profile['outlet']['time_zone'] ?? null;

        if (is_string($timeZone) && in_array($timeZone, DateTimeZone::listIdentifiers(), true)) {
            Setting::put('timezone', $timeZone);
        }
    }

    /**
     * The client's own brand (ERP `branding`, ../sylloo-erp-docs/erp/client-branding.md): the brand colour and its text
     * colour, the partner who brought the business in (name and local copy of the logo) and Powered by Sylloo, which is
     * always on. Sylloo's look (no colour, no partner) before the first profile or from an older ERP.
     *
     * @return array{color: ?string, on_color: ?string, partner: array{name: string, logo_path: ?string}|null, powered_by: bool}
     */
    public function branding(): array
    {
        return $this->brandingFrom($this->current()['branding'] ?? null, download: false);
    }

    /**
     * The branding as kept: a colour only as `#RRGGBB`, the partner's logo downloaded (ImageCache: https, Sylloo hosts).
     *
     * @return array{color: ?string, on_color: ?string, partner: array{name: string, logo_path: ?string}|null, powered_by: bool}
     */
    protected function brandingFrom(mixed $branding, bool $download = true): array
    {
        $branding = is_array($branding) ? $branding : [];
        $color = $this->hexColor($branding['color'] ?? null);
        $partner = is_array($branding['partner'] ?? null) && filled($branding['partner']['name'] ?? null) ? $branding['partner'] : null;
        $logoUrl = is_string($partner['logo_url'] ?? null) ? $partner['logo_url'] : null;

        return [
            'color' => $color,
            'on_color' => $color ? ($this->hexColor($branding['on_color'] ?? null) ?? '#FFFFFF') : null,
            'partner' => $partner ? [
                'name' => (string) $partner['name'],
                'logo_url' => $logoUrl,
                'logo_path' => $download ? ($logoUrl ? $this->images->cache($logoUrl) : null) : ($partner['logo_path'] ?? null),
            ] : null,
            'powered_by' => true,
        ];
    }

    protected function hexColor(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^#[0-9A-Fa-f]{6}$/', $value) === 1 ? strtoupper($value) : null;
    }

    /**
     * The store details a receipt prints, from the profile; empty values before the first profile.
     *
     * @return array{name: ?string, outlet_name: ?string, sologan: ?string, address: ?string, mobile: ?string, phone: ?string, email: ?string, website_address: ?string, vat_reg_no: ?string, logo: ?string, partner_name: ?string}
     */
    public function storeDetails(): array
    {
        $profile = $this->current() ?? [];
        $business = (array) ($profile['business'] ?? []);
        $outlet = (array) ($profile['outlet'] ?? []);
        $logoPath = $profile['logo']['path'] ?? null;

        return [
            'name' => $business['name'] ?? null,
            'outlet_name' => $outlet['name'] ?? null,
            // `sologan` as the ERP's settings spell it, so older receipt code reads it the same way.
            'sologan' => $business['slogan'] ?? null,
            'address' => $outlet['address'] ?? $business['address'] ?? null,
            'mobile' => $outlet['mobile'] ?? $business['mobile'] ?? null,
            'phone' => $outlet['phone'] ?? $business['phone'] ?? null,
            'email' => $outlet['email'] ?? $business['email'] ?? null,
            'website_address' => $business['website'] ?? null,
            'vat_reg_no' => $business['vat_reg_no'] ?? null,
            // The local copy on the public disk (ReceiptPrintService::printableLogo() inlines it).
            'logo' => is_string($logoPath) && $logoPath !== '' ? $logoPath : null,
            // The partner who brought the business in, next to Powered by Sylloo on the last line (client-branding.md).
            'partner_name' => $this->branding()['partner']['name'] ?? null,
        ];
    }

    /**
     * The ERP's receipt design (`receipt: {version, options, return_options?, kitchen_options?}`, ReceiptDesign), kept
     * whole as sent, or null before one arrived or from an older ERP.
     *
     * @return array<string, mixed>|null
     */
    public function receipt(): ?array
    {
        $receipt = $this->current()['receipt'] ?? null;

        return is_array($receipt) ? $receipt : null;
    }

    /**
     * Whether the heartbeat's `receipt_version` names another design than the stored one (the design is pulled again).
     * An ERP that sends none never asks for a pull.
     */
    public function receiptVersionDiffers(mixed $remoteVersion): bool
    {
        if (! is_scalar($remoteVersion) || (string) $remoteVersion === '') {
            return false;
        }

        return (string) $remoteVersion !== (string) ($this->receipt()['version'] ?? '');
    }

    /**
     * The ERP's scale-barcode rules (`scale_barcode`, ScaleBarcode), or null when it sent none.
     *
     * @return array<string, mixed>|null
     */
    public function scaleBarcode(): ?array
    {
        $rules = $this->current()['scale_barcode'] ?? null;

        return is_array($rules) ? $rules : null;
    }

    /**
     * The receipt width the outlet prints on (58 or 80 mm), or null when the ERP sent none.
     */
    public function receiptWidth(): ?int
    {
        $width = (int) ($this->current()['outlet']['receipt_width'] ?? 0);

        return in_array($width, [58, 80], true) ? $width : null;
    }
}
