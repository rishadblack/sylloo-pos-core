<?php

namespace Rishadblack\SyllooPosCore\Support;

use Illuminate\Support\Str;
use Rishadblack\SyllooAppBase\Device\ActivationKey as BaseActivationKey;
use Rishadblack\SyllooAppBase\Device\DeviceState as BaseDeviceState;
use Rishadblack\SyllooPosCore\Services\SyncStatusService;

/**
 * The shared base's device state with the till's own parts: a terminal also needs its ERP terminal id
 * (`desktop_pos_id`) to count as activated, keeps whether its outlet is chosen (`outlet_ready`: the Terminal almost
 * ready state, registered in the base's StateRegistry by AppServiceProvider), keeps the live socket address the office
 * named for its business (`socket`, {@see self::socket()}) and forgets the ERP health it showed with the activation.
 * The till reads it through {@see DeviceState}; where its calls go is {@see BusinessAddress}.
 */
class TerminalDeviceState extends BaseDeviceState
{
    /** The till's state screen after the shared ones: no POS outlet chosen yet. */
    public const ALMOST_READY = 'almost_ready';

    /**
     * The shared keys of the activation plus the till's own.
     *
     * @var list<string>
     */
    public const SETTINGS = [...BaseDeviceState::SETTINGS, 'desktop_pos_id', 'outlet_ready', self::SOCKET_SETTING];

    /** The live socket of the business's own server, as the office named it (activation, `GET state`, heartbeat). */
    public const SOCKET_SETTING = 'business_socket';

    /**
     * Keep what the office says, and the business's live socket address when the answer names one (`socket`, at the
     * top or under `business`: `{host, port, scheme, key}` or an address such as `wss://ws-eu1.sylloo.app`). An answer
     * without it keeps the one the till holds.
     *
     * @param  array<string, mixed>  $state
     */
    public function remember(array $state): void
    {
        parent::remember($state);

        $business = is_array($state['business'] ?? null) ? $state['business'] : [];

        foreach ([$state, $business] as $part) {
            foreach (['socket', 'socket_url'] as $field) {
                if (array_key_exists($field, $part)) {
                    $this->store->set(self::SOCKET_SETTING, self::socketFrom($part[$field]));

                    return;
                }
            }
        }
    }

    /**
     * The business's live socket the office named, over the given fallback (the signed remote config's or the build's
     * socket: it gives the parts the office left out, e.g. the app key), or the fallback when the office named none.
     *
     * @param  array<string, mixed>|null  $fallback
     * @return array<string, mixed>|null
     */
    public function socket(?array $fallback = null): ?array
    {
        $kept = $this->get(self::SOCKET_SETTING);
        $kept = is_array($kept) ? self::socketFrom($kept) : null;

        if ($kept === null) {
            return $fallback;
        }

        return [...($fallback ?? []), ...array_filter($kept, fn ($value) => $value !== null)];
    }

    /**
     * A socket address as the till keeps it, `{host, port, scheme (https|http), key|null}`, or null when it is not one
     * the till may open (production: wss/https on a Sylloo domain).
     *
     * @return array{host: string, port: int, scheme: string, key: ?string}|null
     */
    public static function socketFrom(mixed $socket): ?array
    {
        if (is_string($socket)) {
            $parts = parse_url(trim($socket));
            $socket = is_array($parts) ? ['host' => $parts['host'] ?? null, 'port' => $parts['port'] ?? null, 'scheme' => $parts['scheme'] ?? null] : null;
        }

        if (! is_array($socket) || ! is_string($socket['host'] ?? null)) {
            return null;
        }

        $scheme = match (Str::lower((string) ($socket['scheme'] ?? 'https'))) {
            'https', 'wss' => 'https',
            'http', 'ws' => 'http',
            default => null,
        };
        $host = Str::lower(trim($socket['host']));
        $port = is_numeric($socket['port'] ?? null) ? (int) $socket['port'] : ($scheme === 'http' ? 80 : 443);
        $key = $socket['key'] ?? null;

        if ($scheme === null || ($scheme === 'http' && app()->isProduction()) || ! BusinessAddress::isAllowedHost($host)
            || preg_match('/^[a-z0-9.-]+$/', $host) !== 1 || $port < 1 || $port > 65535) {
            return null;
        }

        return [
            'host' => $host,
            'port' => $port,
            'scheme' => $scheme,
            'key' => is_string($key) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $key) === 1 ? $key : null,
        ];
    }

    public function forgetActivation(): void
    {
        parent::forgetActivation();

        rescue(fn () => cache()->forget(SyncStatusService::SERVER_HEALTH_CACHE_KEY), report: false);
    }

    protected function requiredSettings(): array
    {
        return [BaseActivationKey::SETTING, 'desktop_pos_id'];
    }
}
