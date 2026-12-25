<?php

namespace Rishadblack\SyllooPosCore\Printing;

use RuntimeException;

/**
 * A receipt printer on the shop's own network, chosen as `net:192.168.1.50:9100` (the Android till's form; port 9100
 * when left out). Only a private IPv4 address (10.x, 172.16–31.x, 192.168.x) is taken, never this computer or an
 * address on the internet: a receipt must not leave the shop.
 */
class NetworkPrinter
{
    public const PREFIX = 'net:';

    public const DEFAULT_PORT = 9100;

    public const MIN_PORT = 1024;

    public const CONNECT_SECONDS = 3;

    /** The most time for the whole job, so a printer that hangs does not hold the till. */
    public const SEND_SECONDS = 10;

    final public function __construct(public readonly string $address, public readonly int $port) {}

    public static function isTarget(?string $printer): bool
    {
        return $printer !== null && str_starts_with($printer, self::PREFIX);
    }

    /**
     * From `net:192.168.1.50:9100` or what a person types (`192.168.1.50`); null when it is not a private address with
     * a valid port.
     */
    public static function parse(?string $target): ?static
    {
        $text = trim((string) $target);
        $text = self::isTarget($text) ? substr($text, strlen(self::PREFIX)) : $text;

        if (preg_match('/\A(\d{1,3}(?:\.\d{1,3}){3})(?::(\d{1,5}))?\z/', $text, $parts) !== 1) {
            return null;
        }

        $port = (int) ($parts[2] ?? self::DEFAULT_PORT);

        if (! self::isPrivate($parts[1]) || $port < self::MIN_PORT || $port > 65535) {
            return null;
        }

        return new static($parts[1], $port);
    }

    public function target(): string
    {
        return self::PREFIX.$this->address.':'.$this->port;
    }

    /**
     * Send the bytes. Throws with a clear reason; taken by the printer does not mean that paper came out.
     */
    public function send(string $bytes): void
    {
        $where = $this->address.':'.$this->port;
        $connection = @stream_socket_client("tcp://{$where}", $code, $error, self::CONNECT_SECONDS);

        if ($connection === false) {
            throw new RuntimeException("The network printer {$where} does not answer. Check that it is switched on and on this shop's network.");
        }

        try {
            stream_set_blocking($connection, false);
            $until = microtime(true) + self::SEND_SECONDS;

            while ($bytes !== '') {
                $read = null;
                $write = [$connection];
                $except = null;
                $left = $until - microtime(true);
                $ready = $left > 0 ? @stream_select($read, $write, $except, 0, (int) min(500000, $left * 1000000)) : false;

                if ($ready === false) {
                    throw new RuntimeException("The network printer {$where} stopped taking the receipt. Check its paper and cover.");
                }

                if ($ready === 0) {
                    continue;
                }

                $sent = @fwrite($connection, substr($bytes, 0, 8192));

                if ($sent === false || $sent === 0) {
                    throw new RuntimeException("The network printer {$where} closed the connection before the receipt was through.");
                }

                $bytes = substr($bytes, $sent);
            }

            stream_socket_shutdown($connection, STREAM_SHUT_WR);
        } finally {
            fclose($connection);
        }
    }

    protected static function isPrivate(string $address): bool
    {
        $number = ip2long($address);

        if ($number === false) {
            return false;
        }

        foreach ([['10.0.0.0', 8], ['172.16.0.0', 12], ['192.168.0.0', 16]] as [$network, $bits]) {
            if (($number >> (32 - $bits)) === (ip2long($network) >> (32 - $bits))) {
                return true;
            }
        }

        return false;
    }
}
