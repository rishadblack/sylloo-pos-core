<?php

namespace Rishadblack\SyllooPosCore\Support;

/**
 * The signature of an ERP live command (../sylloo-erp-docs/erp/device-api.md, "Signed commands"): HMAC-SHA256 with the
 * device's command secret over the command written in one fixed way (sorted keys, JSON), so the order of keys after a
 * trip through a browser or a phone does not matter. The ERP signs with the same rules (Modules/Pos
 * `Support\CommandSignature`); both test suites hold the same example, so neither can change alone.
 */
final class CommandSignature
{
    public const VERSION = 1;

    /**
     * The exact text that is signed.
     *
     * @param  array<string, mixed>  $command  the command as it is broadcast
     */
    public static function canonical(array $command): string
    {
        $signed = [
            'action' => $command['action'] ?? null,
            'command_id' => $command['command_id'] ?? null,
            'data' => $command['data'] ?? null,
            'models' => $command['models'] ?? null,
            'nonce' => $command['nonce'] ?? null,
            'server_time' => $command['server_time'] ?? null,
            'terminal' => (string) ($command['desktop_pos_id'] ?? ''),
            'ttl' => $command['ttl'] ?? null,
        ];

        // Through JSON first, so both sides sign what really travels.
        $signed = json_decode(json_encode($signed, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        return 'sylloo-pos-command-v'.self::VERSION."\n"
            .json_encode(self::sorted($signed), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>  $command
     */
    public static function sign(array $command, string $secret): string
    {
        return hash_hmac('sha256', self::canonical($command), $secret);
    }

    /**
     * Whether the command carries the right signature. Anything that can not be read is not signed.
     *
     * @param  array<string, mixed>  $command
     */
    public static function isValid(array $command, string $secret): bool
    {
        $signature = $command['signature'] ?? null;

        if (! is_string($signature) || $signature === '' || ! is_scalar($command['desktop_pos_id'] ?? null)) {
            return false;
        }

        try {
            return hash_equals(self::sign($command, $secret), $signature);
        } catch (\JsonException) {
            return false;
        }
    }

    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::sorted(...), $value);
    }
}
