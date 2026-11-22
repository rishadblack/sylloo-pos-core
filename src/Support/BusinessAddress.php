<?php

namespace Rishadblack\SyllooPosCore\Support;

use Closure;
use Illuminate\Support\Str;
use Rishadblack\SyllooAppBase\Device\DeviceState as BaseDeviceState;

/**
 * Where this till's calls go (decentralised tenant, ../sylloo-erp-docs/erp/regional-servers-plan.md D8):
 *
 * - Activation goes to the portal's one central door, `<portal>/device/v1/activate` ({@see self::portal()}); while the
 *   portal answers 404 (the door is not deployed yet) the till asks today's central ERP (`erp.base_url`).
 * - After activation every call (device API, POS API, broadcasting auth, REST) goes to the business's own address,
 *   `business.host_url` of the last activation, `GET state` or heartbeat answer ({@see self::business()}). A till that
 *   only knows the central address keeps calling it until the office names the host (the next `GET state`); the key and
 *   every waiting sale stay as they are.
 * - The central address (`erp.base_url`) is only the first-run fallback ({@see self::central()}), and where a till whose
 *   business host gives no answer at all asks where its business lives now ({@see self::fallbackCentral()}).
 *
 * Production only takes https addresses on Sylloo's domains (`sylloo-pos-core.addresses.business_domains`, each with
 * its subdomains), so the device key never goes to another host. Nothing here dials: it only reads what the till keeps,
 * so selling offline never waits for it.
 */
final class BusinessAddress
{
    /** The production central ERP: its portal is {@see self::PRODUCTION_PORTAL}. */
    public const PRODUCTION_CENTRAL = 'https://sylloo.app';

    public const PRODUCTION_PORTAL = 'https://sylloo.eu';

    /** The portal's device activation door (portal-contract.md "Regional API v1"). */
    public const PORTAL_ACTIVATE_PATH = '/device/v1/activate';

    /** Today's central ERP activation, asked while the portal has no door yet (404). */
    public const ERP_ACTIVATE_PATH = '/device/api/v1/activate';

    /**
     * The central ERP address the till was built with or the signed remote config named: used only before the office
     * named the business's own address (first activation fallback, an existing till before its next state call).
     */
    public static function central(): string
    {
        return rtrim((string) config('erp.base_url'), '/');
    }

    /**
     * The portal address activation goes to, or null when there is none: `sylloo-pos-core.addresses.portal_url`
     * (empty = off), else the production portal when the till talks to the production ERP (a development till against
     * a local ERP never sends codes to the live portal).
     */
    public static function portal(): ?string
    {
        $configured = config('sylloo-pos-core.addresses.portal_url');

        if ($configured === null) {
            $configured = self::central() === self::PRODUCTION_CENTRAL ? self::PRODUCTION_PORTAL : '';
        }

        $url = rtrim((string) $configured, '/');

        return $url !== '' && self::isAllowedUrl($url) ? self::origin($url) : null;
    }

    /**
     * The business's own address this till calls (`business.host_url` of its side), or null before the office named
     * one (or when it is not an allowed address).
     */
    public static function business(): ?string
    {
        $url = rescue(fn () => app(BaseDeviceState::class)->hostUrl(), null, false);

        return is_string($url) && self::isAllowedUrl($url) ? self::origin($url) : null;
    }

    /**
     * The ERP address the till's calls start from: the business's own, else the central one.
     */
    public static function erp(): string
    {
        return self::business() ?? self::central();
    }

    /**
     * Run code that reads `erp.base_url` itself (e.g. the phone SMS job's start) with the business's own address in it.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function whileOnBusiness(Closure $callback): mixed
    {
        $central = config('erp.base_url');
        $business = self::business();

        if ($business === null) {
            return $callback();
        }

        config(['erp.base_url' => $business]);

        try {
            return $callback();
        } finally {
            config(['erp.base_url' => $central]);
        }
    }

    /**
     * The office named another address for this business (a 421 "wrong server" answer): keep it for every next call.
     */
    public static function remember(string $url): void
    {
        if (! self::isAllowedUrl($url)) {
            return;
        }

        rescue(fn () => app(BaseDeviceState::class)->remember(['business' => ['host_url' => self::origin($url)]]), report: false);
    }

    /**
     * The till keeps the central address it was activated against (origin), so a dead business host is only ever left
     * for that same address ({@see self::fallbackCentral()}).
     */
    public const ACTIVATED_CENTRAL_SETTING = 'business_activated_central';

    /** Calls in a row that could not reach the business host (no answer at all: DNS, refused, timed out). */
    public const HOST_FAILURES_SETTING = 'business_host_failures';

    /** After this many calls in a row without an answer from the business host, the till asks the central address. */
    public const FALLBACK_AFTER_FAILURES = 3;

    /**
     * A new activation: keep the central address it was made against (the only one a dead host may be left for).
     */
    public static function rememberActivatedCentral(): void
    {
        rescue(function () {
            $store = app(BaseDeviceState::class)->store();
            $store->set(self::ACTIVATED_CENTRAL_SETTING, self::origin(self::central()));
            $store->set(self::HOST_FAILURES_SETTING, null);
        }, report: false);
    }

    /**
     * The central address a till whose business host does not answer may ask where its business lives now, or null
     * when it may not (its key would go where it was never activated):
     *
     * - the central address must be an allowed one, and not the business host itself;
     * - a test or development build never falls back to the production ERP (`https://sylloo.app` is the code default
     *   of `erp.base_url`: a build without ERP_BASE_URL would send a test key and cashier to production);
     * - the till was activated against this very address (kept since this version); a till activated before that
     *   only on a production build whose central is the production ERP (the only one tills were activated against).
     */
    public static function fallbackCentral(): ?string
    {
        $central = self::central();

        if (! self::isAllowedUrl($central)) {
            return null;
        }

        $central = self::origin($central);
        $production = app()->isProduction();

        if (! $production && $central === self::PRODUCTION_CENTRAL) {
            return null;
        }

        $activated = rescue(fn () => app(BaseDeviceState::class)->get(self::ACTIVATED_CENTRAL_SETTING), null, false);

        if (is_string($activated) && $activated !== '') {
            $allowed = $activated === $central;
        } else {
            $allowed = $production && $central === self::PRODUCTION_CENTRAL;
        }

        return $allowed && $central !== self::business() ? $central : null;
    }

    /**
     * One more call could not reach the business host; returns how many in a row.
     */
    public static function hostFailed(): int
    {
        return (int) rescue(function () {
            $store = app(BaseDeviceState::class)->store();
            $failures = (int) $store->get(self::HOST_FAILURES_SETTING) + 1;
            $store->set(self::HOST_FAILURES_SETTING, $failures);

            return $failures;
        }, 0, false);
    }

    /**
     * The business host answered (or the till just asked the central address): count again from zero.
     */
    public static function hostReached(): void
    {
        rescue(function () {
            $store = app(BaseDeviceState::class)->store();

            if ($store->get(self::HOST_FAILURES_SETTING) !== null) {
                $store->set(self::HOST_FAILURES_SETTING, null);
            }
        }, report: false);
    }

    /**
     * Keep what the central address said about this device (`GET state`): its business host, or none (then the
     * till's calls go to the central address until the office names one).
     *
     * @param  array<string, mixed>  $state
     */
    public static function rememberCentralAnswer(array $state): void
    {
        $business = is_array($state['business'] ?? null) ? $state['business'] : [];
        $hostUrl = $business['host_url'] ?? null;

        rescue(fn () => app(BaseDeviceState::class)->remember([
            ...$state,
            'business' => [...$business, 'host_url' => self::isAllowedUrl($hostUrl) ? self::origin($hostUrl) : null],
        ]), report: false);
    }

    /**
     * Whether the till may send its key to this address: https (http only outside production) and, in production, a
     * host on one of the Sylloo domains or their subdomains.
     */
    public static function isAllowedUrl(mixed $url): bool
    {
        if (! is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $scheme = Str::lower((string) parse_url($url, PHP_URL_SCHEME));

        if ($scheme !== 'https' && ! ($scheme === 'http' && ! app()->isProduction())) {
            return false;
        }

        return self::isAllowedHost((string) parse_url($url, PHP_URL_HOST));
    }

    /**
     * Whether a host is one the till may call: any outside production, else a Sylloo domain or one of its subdomains.
     */
    public static function isAllowedHost(string $host): bool
    {
        $host = Str::lower(trim($host));

        if ($host === '') {
            return false;
        }

        if (! app()->isProduction()) {
            return true;
        }

        foreach ((array) config('sylloo-pos-core.addresses.business_domains', []) as $domain) {
            $domain = Str::lower(trim((string) $domain, " \t\n\r\0\x0B."));

            if ($domain !== '' && ($host === $domain || Str::endsWith($host, '.'.$domain))) {
                return true;
            }
        }

        return false;
    }

    /**
     * `scheme://host[:port]` of an address (no path, no trailing slash).
     */
    public static function origin(string $url): string
    {
        $parts = parse_url($url);
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return Str::lower(($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '')).$port;
    }
}
