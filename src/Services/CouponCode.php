<?php

namespace Rishadblack\SyllooPosCore\Services;

use Illuminate\Http\Client\Response;
use Rishadblack\SyllooPosCore\Support\TillNumbers;
use Throwable;

/**
 * The coupon a cashier types for a sale (erp: ../sylloo-erp-docs/pos/features.md "Coupons", affiliate.md AF5), the
 * same on the PC and the Android till. Optional and never a reason to stop a sale.
 *
 * Online the till asks the office ({@see self::check()}, `POST pos/api/v1/coupon-check`): a usable coupon gives its
 * fixed discount and order limits, so the till takes the discount off ({@see self::amounts()}) and keeps it right while
 * the cart changes; a coupon with an affiliate names them ("Affiliate: <name>"). The sale goes up with
 * `Order.coupon_code` and `Order.coupon_discount` (what the till took off). Offline, or when the office can not answer,
 * the code is kept unchecked: no discount is taken off and the office records the coupon with the sale. A coupon the
 * office can not use when the sale goes up is the warning `coupon_refused` ({@see self::warningText()}).
 */
class CouponCode
{
    /** The longest code the office takes. */
    public const MAX_LENGTH = 100;

    /** The office knows the coupon and it can be used (within its order limits). */
    public const FOUND = 'found';

    /** The office knows the coupon but it can not be used (not started, expired, used up, first order only, ...). */
    public const REFUSED = 'refused';

    /** The office does not know the coupon (or it is inactive, or another outlet's). */
    public const NOT_FOUND = 'not_found';

    /** The business does not use coupons. */
    public const OFF = 'coupon_off';

    /** The office could not be asked (offline, slow, signed out): the code is kept and checked when the sale goes up. */
    public const UNCHECKED = 'unchecked';

    /** The warning code the office answers for a sale whose coupon it could not use. */
    public const WARNING = 'coupon_refused';

    /**
     * The code as typed, without the spaces around it, at most 100; null when nothing is left.
     */
    public static function normalize(mixed $code): ?string
    {
        if (! is_scalar($code)) {
            return null;
        }

        $code = mb_substr(trim((string) $code), 0, self::MAX_LENGTH);

        return $code === '' ? null : $code;
    }

    /**
     * Ask the office about a coupon (one quick try) for the sale's known customer and its value now. Never throws: an
     * office that can not answer gives `unchecked`.
     *
     * @return array{code: string, coupon_code: ?string, discount: float, minimum: float, maximum: float, reason: ?string, affiliate_name: ?string}
     */
    public function check(mixed $code, ?string $contactId = null, ?float $orderValue = null, ?ErpApiService $api = null): array
    {
        $normalized = self::normalize($code);

        if ($normalized === null) {
            return self::result(self::NOT_FOUND, null);
        }

        if (ErpCircuitBreaker::isOpen()) {
            return self::result(self::UNCHECKED, $normalized);
        }

        try {
            $response = ($api ?? new ErpApiService)->couponCheck($normalized, filled($contactId) ? $contactId : null, $orderValue);
        } catch (Throwable) {
            return self::result(self::UNCHECKED, $normalized);
        }

        return self::fromResponse($normalized, $response);
    }

    /**
     * What a `coupon-check` answer says about the code.
     *
     * @return array{code: string, coupon_code: ?string, discount: float, minimum: float, maximum: float, reason: ?string, affiliate_name: ?string}
     */
    public static function fromResponse(string $normalized, ?Response $response): array
    {
        if ($response === null) {
            return self::result(self::UNCHECKED, $normalized);
        }

        if ($response->status() === 403 && $response->json('code') === self::OFF) {
            return self::result(self::OFF, $normalized);
        }

        $answer = $response->successful() ? $response->json('data.code') : null;

        if (! in_array($answer, [self::FOUND, self::REFUSED, self::NOT_FOUND], true)) {
            return self::result(self::UNCHECKED, $normalized);
        }

        $text = fn (mixed $value) => is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, 191) : null;
        $money = fn (mixed $value) => is_numeric($value) ? max(0.0, round((float) $value, 2)) : 0.0;

        return [
            ...self::result($answer, self::normalize($response->json('data.coupon_code')) ?? $normalized),
            'discount' => $answer === self::FOUND ? $money($response->json('data.discount')) : 0.0,
            'minimum' => $answer === self::FOUND ? $money($response->json('data.minimum_order_amount')) : 0.0,
            'maximum' => $answer === self::FOUND ? $money($response->json('data.maximum_order_amount')) : 0.0,
            'reason' => $answer === self::REFUSED ? $text($response->json('data.reason')) : null,
            'affiliate_name' => $answer === self::FOUND ? $text($response->json('data.affiliate_name')) : null,
        ];
    }

    /**
     * The sale's amounts with the coupon taken off after the cashier's own discount, the way the office works them out
     * (ReceivePosOrder): the coupon's fixed discount comes off the value without tax that is left, never more, and only
     * while the order's value (with the cashier's discount, before the coupon) is within the coupon's limits. Adds
     * `coupon_discount` (0 without a usable coupon) and `coupon_order_value` (the value the limits are checked on) to
     * OrderCalculator::calculate()'s amounts; without an answer the amounts are OrderCalculator's own.
     *
     * @param  array<int|string, array<string, mixed>>  $lines
     * @param  array<string, mixed>|null  $check  the office's answer ({@see self::check()}), or null
     * @return array<string, mixed>
     */
    public static function amounts(array $lines, mixed $discount, float $charges, ?array $check): array
    {
        $calculator = app(OrderCalculator::class);
        $amounts = $calculator->calculate($lines, $discount, $charges);

        if ($check === null) {
            return $amounts;
        }

        $coupon = self::discountFor($check, $amounts);
        $orderValue = (float) $amounts['net_amount'];

        if ($coupon > 0) {
            $amounts = $calculator->calculate($lines, (string) round((float) $amounts['discount_amount'] + $coupon, 2), $charges);
        }

        return [...$amounts, 'coupon_discount' => $coupon, 'coupon_order_value' => $orderValue];
    }

    /**
     * The coupon's discount on a sale with these amounts (the cashier's discount taken off), or 0.
     *
     * @param  array<string, mixed>|null  $check
     * @param  array{subtotal: float, discount_amount: float, net_amount: float}  $amounts
     */
    public static function discountFor(?array $check, array $amounts): float
    {
        if (($check['code'] ?? null) !== self::FOUND || self::limitProblem($check, (float) $amounts['net_amount']) !== null) {
            return 0.0;
        }

        $left = max(0.0, round((float) $amounts['subtotal'] - (float) $amounts['discount_amount'], 2));

        return round(min(max((float) ($check['discount'] ?? 0), 0.0), $left), 2);
    }

    /**
     * `too_small` or `too_large` when the order's value is outside the coupon's limits (0 = no limit), else null.
     *
     * @param  array<string, mixed>  $check
     */
    public static function limitProblem(array $check, float $orderValue): ?string
    {
        $minimum = (float) ($check['minimum'] ?? 0);
        $maximum = (float) ($check['maximum'] ?? 0);

        return match (true) {
            $minimum > 0 && $orderValue < $minimum => 'too_small',
            $maximum > 0 && $orderValue > $maximum => 'too_large',
            default => null,
        };
    }

    /**
     * The line the sale screen shows for the coupon, in the till's words (`tone`: success, warning or muted), for the
     * sale's amounts now (SaleDesk::amounts(), Terminal::order_amounts()).
     *
     * @param  array<string, mixed>  $check
     * @param  array<string, mixed>  $amounts  with `coupon_discount` and `net_amount`
     * @return array{tone: string, text: string}
     */
    public static function message(array $check, array $amounts): array
    {
        $code = (string) ($check['coupon_code'] ?? '');

        if (($check['code'] ?? null) === self::FOUND) {
            $taken = (float) ($amounts['coupon_discount'] ?? 0);
            $orderValue = (float) ($amounts['coupon_order_value'] ?? ((float) ($amounts['net_amount'] ?? 0) + $taken));

            return match (self::limitProblem($check, $orderValue)) {
                'too_small' => ['tone' => 'warning', 'text' => __('till.coupon_too_small', ['code' => $code, 'amount' => TillNumbers::format((float) $check['minimum'], true)])],
                'too_large' => ['tone' => 'warning', 'text' => __('till.coupon_too_large', ['code' => $code, 'amount' => TillNumbers::format((float) $check['maximum'], true)])],
                default => ['tone' => 'success', 'text' => filled($check['affiliate_name'] ?? null)
                    ? __('till.coupon_found_affiliate', ['code' => $code, 'amount' => TillNumbers::format($taken, true), 'name' => $check['affiliate_name']])
                    : __('till.coupon_found', ['code' => $code, 'amount' => TillNumbers::format($taken, true)])],
            };
        }

        return match ($check['code'] ?? null) {
            self::REFUSED => ['tone' => 'warning', 'text' => __('till.coupon_refused', ['reason' => (string) ($check['reason'] ?? __('till.coupon_not_found'))])],
            self::NOT_FOUND => ['tone' => 'warning', 'text' => __('till.coupon_not_found')],
            self::OFF => ['tone' => 'warning', 'text' => __('till.coupon_off')],
            default => ['tone' => 'muted', 'text' => __('till.coupon_unchecked')],
        };
    }

    /**
     * The words for a `coupon_refused` warning the office answered for a kept sale.
     *
     * @param  array<string, mixed>  $warning
     */
    public static function warningText(array $warning): string
    {
        $code = self::normalize($warning['coupon_code'] ?? null);
        $reason = is_string($warning['reason'] ?? null) ? trim($warning['reason']) : '';

        return __('till.coupon_warning', ['code' => $code ?? '', 'reason' => $reason]);
    }

    /**
     * @return array{code: string, coupon_code: ?string, discount: float, minimum: float, maximum: float, reason: ?string, affiliate_name: ?string}
     */
    protected static function result(string $answer, ?string $code): array
    {
        return ['code' => $answer, 'coupon_code' => $code, 'discount' => 0.0, 'minimum' => 0.0, 'maximum' => 0.0, 'reason' => null, 'affiliate_name' => null];
    }
}
