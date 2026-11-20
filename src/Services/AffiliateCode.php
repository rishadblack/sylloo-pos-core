<?php

namespace Rishadblack\SyllooPosCore\Services;

use Illuminate\Http\Client\Response;
use Throwable;

/**
 * The affiliate code a cashier types for a sale (erp: ../sylloo-erp-docs/erp/affiliate.md AF5), the same on the PC
 * and the Android till. The code is optional and never stops a sale: it is kept as typed (normalised: upper-case
 * letters and digits, at most 40, "ava-2026" = "AVA2026") and sent with the sale as `Order.affiliate_code`. The office
 * links the sale to the affiliate or, for a code it can not use, books the sale without one and answers the warning
 * `affiliate_unknown` (Order::warningText()).
 *
 * Online the till may ask the office first ({@see self::check()}, `POST pos/api/v1/affiliate-check`) to show the
 * affiliate's name or a warning; offline, or when the office can not answer, the code is kept unchecked.
 */
class AffiliateCode
{
    /** The longest code the office takes. */
    public const MAX_LENGTH = 40;

    /** The office knows the code and the sale goes to its affiliate. */
    public const FOUND = 'found';

    /** The code is the sale's customer's own: the office books the sale without an affiliate. */
    public const OWN_ORDER = 'own_order';

    /** The office does not know the code (or the affiliate is paused, refused or waiting). */
    public const NOT_FOUND = 'not_found';

    /** The business does not use affiliates. */
    public const OFF = 'affiliate_off';

    /** The office could not be asked (offline, slow, signed out): the code is kept and checked when the sale goes up. */
    public const UNCHECKED = 'unchecked';

    /** The warning code the office answers for a sale whose code it could not use. */
    public const WARNING = 'affiliate_unknown';

    /**
     * The code as the office reads it: upper-case letters and digits only, at most 40; null when nothing is left.
     */
    public static function normalize(mixed $code): ?string
    {
        if (! is_scalar($code)) {
            return null;
        }

        $code = preg_replace('/[^A-Z0-9]/', '', mb_strtoupper(trim((string) $code))) ?? '';
        $code = mb_substr($code, 0, self::MAX_LENGTH);

        return $code === '' ? null : $code;
    }

    /**
     * Ask the office about a code (one quick try). Never throws: an office that can not answer gives `unchecked`.
     *
     * @return array{code: string, affiliate_code: ?string, name: ?string}
     */
    public function check(mixed $code, ?string $contactId = null, ?ErpApiService $api = null): array
    {
        $normalized = self::normalize($code);

        if ($normalized === null) {
            return ['code' => self::NOT_FOUND, 'affiliate_code' => null, 'name' => null];
        }

        if (ErpCircuitBreaker::isOpen()) {
            return self::unchecked($normalized);
        }

        try {
            $response = ($api ?? new ErpApiService)->affiliateCheck($normalized, filled($contactId) ? $contactId : null);
        } catch (Throwable) {
            return self::unchecked($normalized);
        }

        return self::fromResponse($normalized, $response);
    }

    /**
     * What an `affiliate-check` answer says about the code.
     *
     * @return array{code: string, affiliate_code: ?string, name: ?string}
     */
    public static function fromResponse(string $normalized, ?Response $response): array
    {
        if ($response === null) {
            return self::unchecked($normalized);
        }

        if ($response->status() === 403 && $response->json('code') === self::OFF) {
            return ['code' => self::OFF, 'affiliate_code' => $normalized, 'name' => null];
        }

        $answer = $response->successful() ? $response->json('data.code') : null;

        if (! in_array($answer, [self::FOUND, self::OWN_ORDER, self::NOT_FOUND], true)) {
            return self::unchecked($normalized);
        }

        $name = $response->json('data.name');

        return [
            'code' => $answer,
            'affiliate_code' => self::normalize($response->json('data.affiliate_code')) ?? $normalized,
            'name' => $answer === self::FOUND && is_string($name) && trim($name) !== '' ? mb_substr(trim($name), 0, 191) : null,
        ];
    }

    /**
     * The line the sale screen shows under the code, in plain words, with its tone (`success`, `warning`, `muted`).
     *
     * @param  array{code: string, affiliate_code: ?string, name: ?string}  $result
     * @return array{tone: string, text: string}
     */
    public static function message(array $result): array
    {
        return match ($result['code']) {
            self::FOUND => ['tone' => 'success', 'text' => filled($result['name']) ? 'Affiliate: '.$result['name'] : 'Affiliate code found.'],
            self::OWN_ORDER => ['tone' => 'warning', 'text' => 'This is the customer\'s own code. The sale is saved without an affiliate.'],
            self::NOT_FOUND => ['tone' => 'warning', 'text' => 'The office does not know this code. The sale is saved without an affiliate.'],
            self::OFF => ['tone' => 'warning', 'text' => 'This business does not use affiliate codes. The sale is saved without an affiliate.'],
            default => ['tone' => 'muted', 'text' => 'Not checked (offline). The code is sent with the sale and checked by the office.'],
        };
    }

    /**
     * The words for an `affiliate_unknown` warning the office answered for a kept sale.
     *
     * @param  array<string, mixed>  $warning
     */
    public static function warningText(array $warning): string
    {
        $code = self::normalize($warning['affiliate_code'] ?? null);
        $named = $code !== null ? "The affiliate code {$code}" : 'The affiliate code';

        return ($warning['reason'] ?? null) === self::OWN_ORDER
            ? "{$named} is the customer's own, so the office saved the sale without an affiliate."
            : "{$named} was not used by the office; the sale was saved without an affiliate.";
    }

    /**
     * @return array{code: string, affiliate_code: ?string, name: ?string}
     */
    protected static function unchecked(string $normalized): array
    {
        return ['code' => self::UNCHECKED, 'affiliate_code' => $normalized, 'name' => null];
    }
}
