<?php

namespace Rishadblack\SyllooPosCore\Services;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Rishadblack\SyllooPosCore\Models\PosStaff;
use Rishadblack\SyllooPosCore\Models\Setting;
use Rishadblack\SyllooPosCore\Models\User;
use Rishadblack\SyllooPosCore\Support\LogText;
use Throwable;

/**
 * Who may work on this terminal and what they may approve (audit Phase 3, manager override), from the ERP (erp:
 * PosStaff): a cashier does what their permissions allow, anything more needs the PIN of someone who may. The list is
 * taken at sign-in, on Sync now and when the heartbeat shows another version; the PIN is checked against its hash
 * here, offline too, with a few tries before it waits (ApprovalLockout).
 */
class StaffDirectory
{
    public const VERSION_SETTING = 'staff_version';

    /** Wrong PINs for one staff member before their approvals wait. */
    public const MAX_PIN_ATTEMPTS = ApprovalLockout::MAX_WRONG;

    public function __construct(protected ApprovalLockout $lockout = new ApprovalLockout) {}

    /**
     * Take the list from the ERP. Returns whether it was taken.
     */
    public function refresh(?User $cashier = null): bool
    {
        $cashier ??= User::latestWithValidToken();

        if (! $cashier) {
            return false;
        }

        try {
            $response = (new ErpApiService($cashier))->staff();
        } catch (Throwable $exception) {
            Log::info('Staff list: the ERP could not be reached: '.LogText::reason($exception));

            return false;
        }

        $staff = $response->successful() ? $response->json('data.staff') : null;

        if (! is_array($staff)) {
            return false;
        }

        DB::transaction(function () use ($staff, $response) {
            $ids = [];

            foreach ($staff as $member) {
                if (! is_array($member) || ! is_string($member['id'] ?? null)) {
                    continue;
                }

                $ids[] = $member['id'];
                PosStaff::query()->updateOrCreate(['id' => $member['id']], [
                    'name' => $member['name'] ?? null,
                    'pin_hash' => $member['pin_hash'] ?? null,
                    'permissions' => array_values(array_filter((array) ($member['permissions'] ?? []), 'is_string')),
                    'max_discount_percent' => max(0, min(100, (int) ($member['max_discount_percent'] ?? 0))),
                ]);
            }

            PosStaff::query()->whereKeyNot($ids)->delete();
            Setting::put(self::VERSION_SETTING, (string) $response->json('data.version'));
        });

        return true;
    }

    public function isOlderThan(?string $remoteVersion): bool
    {
        return filled($remoteVersion) && $remoteVersion !== Setting::valueOf(self::VERSION_SETTING);
    }

    /**
     * Whether the signed-in cashier may do it alone: a permission, or (with $discountPercent) a discount that large.
     * A till without a web session (the phone) names its cashier.
     */
    public function cashierMay(?string $permission, ?float $discountPercent = null, ?User $cashier = null): bool
    {
        $user = $cashier ?? Auth::user();

        if (! $user instanceof User) {
            return false;
        }

        return $this->allows(PosStaff::query()->find($user->id), $permission, $discountPercent, $user->max_discount_percent);
    }

    /**
     * The discount a cashier may give alone, in percent, as cashierMay() checks it: the office's staff list first (it is
     * newer than the sign-in), then what came with the sign-in. Null without a limit.
     */
    public function discountLimit(?User $cashier): ?int
    {
        return $cashier === null ? null : (PosStaff::query()->find($cashier->id)?->max_discount_percent ?? $cashier->max_discount_percent);
    }

    /**
     * People who may approve something: a PIN on this terminal and the permission (or any approval right when null).
     *
     * @return Collection<int, PosStaff>
     */
    public function approvers(?string $permission = null): Collection
    {
        return PosStaff::query()->whereNotNull('pin_hash')->orderBy('name')->get()
            ->filter(fn (PosStaff $staff) => $staff->hasPin() && ($permission === null || $staff->may($permission)))
            ->values();
    }

    /**
     * The staff member who approves, chosen by name, with their own PIN (members choose their PIN, so two may share
     * one), when they may do it. Without a name no PIN is tried on anybody. Every failed try counts for that person
     * and for the till, and too many make approvals wait ({@see ApprovalLockout}); only an approval that goes through
     * clears that.
     *
     * @return array{staff: ?PosStaff, problem: ?string}
     */
    public function approverForPin(string $pin, ?string $permission, ?float $discountPercent = null, ?string $staffId = null): array
    {
        if ($staffId === null || trim($staffId) === '') {
            return ['staff' => null, 'problem' => __('device.approval_choose_name')];
        }

        try {
            // One try at a time: tries sent together are counted one after the other.
            return Cache::lock('pos.approval_pin', 10)->block(5, fn () => $this->tryPin($staffId, $pin, $permission, $discountPercent));
        } catch (LockTimeoutException) {
            return ['staff' => null, 'problem' => __('device.approval_wait')];
        }
    }

    /**
     * @return array{staff: ?PosStaff, problem: ?string}
     */
    protected function tryPin(string $staffId, string $pin, ?string $permission, ?float $discountPercent): array
    {
        $minutes = $this->lockout->minutesLeft($staffId);

        if ($minutes > 0) {
            return ['staff' => null, 'problem' => $minutes === 1 ? __('device.approval_wait') : __('device.approval_wait_minutes', ['minutes' => $minutes])];
        }

        $staff = PosStaff::query()->find($staffId);

        if (! $staff?->hasPin() || ! $staff->pinMatches($pin)) {
            $this->lockout->failed($staff !== null ? $staffId : null);

            return ['staff' => null, 'problem' => __('device.approval_unknown_pin')];
        }

        // A PIN that may not approve this (a cashier's own) is a failed try too and never resets the count (audit P1):
        // only an approval that goes through does.
        if (! $this->allows($staff, $permission, $discountPercent)) {
            $this->lockout->failed($staffId);

            return ['staff' => null, 'problem' => __('device.approval_not_allowed', ['name' => $staff->name])];
        }

        $this->lockout->clear($staffId);

        return ['staff' => $staff, 'problem' => null];
    }

    protected function allows(?PosStaff $staff, ?string $permission, ?float $discountPercent, ?int $fallbackDiscount = null): bool
    {
        if ($discountPercent !== null) {
            $limit = $staff?->max_discount_percent ?? $fallbackDiscount;

            // A cashier the ERP sent no limit for (an older ERP) is not limited.
            return $limit === null || $discountPercent <= $limit + 0.01;
        }

        return $permission === null || ($staff?->may($permission) ?? false);
    }
}
