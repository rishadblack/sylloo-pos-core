<?php

namespace Rishadblack\SyllooPosCore\Services;

use Rishadblack\SyllooPosCore\Support\BusinessAddress;
use Rishadblack\SyllooPosCore\Support\DeviceState;

/**
 * Whether the addresses this till already uses (the ERP and its live socket) take a connection, and how fast, for the
 * diagnosis ({@see TillDiagnosis}). Opens a connection and closes it again; sends nothing.
 */
class NetworkProbe
{
    public const TIMEOUT_SECONDS = 4;

    /**
     * @return array<string, string>
     */
    public function read(): array
    {
        $erp = parse_url(BusinessAddress::erp());
        $erp = is_array($erp) ? $erp : [];
        $secure = ($erp['scheme'] ?? 'https') !== 'http';

        $fallback = app(RemoteConfig::class)->reverb() ?? config('broadcasting.connections.reverb.options');
        $socket = DeviceState::instance()->socket(is_array($fallback) ? $fallback : null) ?? [];

        return [
            'ERP' => $this->answer($erp['host'] ?? null, (int) ($erp['port'] ?? ($secure ? 443 : 80))),
            'Live socket' => $this->answer($socket['host'] ?? null, (int) ($socket['port'] ?? 443)),
        ];
    }

    protected function answer(mixed $host, int $port): string
    {
        if (! is_string($host) || $host === '') {
            return 'no address';
        }

        [$milliseconds, $error] = $this->connect($host, $port);

        return "{$host}:{$port} ".($milliseconds === null ? 'does not answer: '.$error : "answers in {$milliseconds} ms");
    }

    /**
     * @return array{0: int|null, 1: string}
     */
    protected function connect(string $host, int $port): array
    {
        $start = hrtime(true);
        $connection = @stream_socket_client("tcp://{$host}:{$port}", $code, $error, self::TIMEOUT_SECONDS);

        if ($connection === false) {
            return [null, trim(mb_scrub((string) $error)) ?: 'no answer'];
        }

        fclose($connection);

        return [(int) round((hrtime(true) - $start) / 1e6), ''];
    }
}
