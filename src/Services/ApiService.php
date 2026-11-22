<?php

namespace Rishadblack\SyllooPosCore\Services;

use Closure;
use Illuminate\Support\Facades\Auth;
use Rishadblack\SyllooAppBase\Erp\ApiService as BaseApiService;
use Rishadblack\SyllooPosCore\Models\User;
use Rishadblack\SyllooPosCore\Support\ActivationKey;
use Rishadblack\SyllooPosCore\Support\BusinessAddress;
use Rishadblack\SyllooPosCore\Support\DeviceState;

/**
 * Calls to the ERP from this terminal. The rules are the shared base's ({@see BaseApiService}: the device key in
 * `X-Device-Key`, the app version in `X-Sylloo-App`, the shared offline breaker, tries and backoff, https only in a
 * production build, a 401 `device_released` marks the terminal as releasing). The till adds its POS API
 * (`/pos/api/`, the default here; `onDeviceApi()` for `device/api/`) on the business's own address once the office named
 * it, else on the central `erp.base_url` ({@see BusinessAddress}, D8), and its cashiers: requests carry the given
 * cashier's sign-in token, by default the signed-in cashier's; an expired token is not sent.
 */
class ApiService extends BaseApiService
{
    /**
     * The cashier whose sign-in token the requests carry, or null when they carry none.
     */
    protected ?User $tokenUser = null;

    /**
     * The cashier working now on a till without a web session (the Android till keeps them in its own store), asked
     * when no cashier is given and nobody is signed in. Without it a lookup the cashier waits on (store credit, the
     * customer's figures) went without a token and the office refused it as `session_expired` (phone check 2026-11-20).
     *
     * @var (Closure(): ?User)|null
     */
    protected static ?Closure $currentCashier = null;

    /**
     * @param  (Closure(): ?User)|null  $resolver
     */
    public static function currentCashierUsing(?Closure $resolver): void
    {
        self::$currentCashier = $resolver;
    }

    public function __construct(?User $user = null)
    {
        $user ??= Auth::user() instanceof User ? Auth::user() : (self::$currentCashier !== null ? (self::$currentCashier)() : null);
        $user = $user?->hasValidToken() ? $user : null;

        parent::__construct(DeviceState::instance(), $user?->api_token);

        $this->baseUrl = BusinessAddress::erp().'/pos/api/';
        $this->tokenUser = $user;
    }

    /**
     * Calls from this instance go to the device API of the business's own address (else the central one).
     */
    public function onDeviceApi(): static
    {
        $this->baseUrl = BusinessAddress::erp().'/device/api/';

        return $this;
    }

    public function tokenUser(): ?User
    {
        return $this->tokenUser;
    }

    /**
     * Keep the device key the ERP gave at activation (encrypted, see ActivationKey); null forgets it.
     */
    public function setActivationKey(?string $key = null): void
    {
        $this->activationKey = $key;
        ActivationKey::put($key);
    }
}
