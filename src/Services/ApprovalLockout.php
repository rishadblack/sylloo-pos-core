<?php

namespace Rishadblack\SyllooPosCore\Services;

/**
 * The wrong PINs of manager approvals (StaffDirectory::approverForPin()), counted for the staff member whose name was
 * chosen and for the whole till, so nobody tries PIN after PIN on one manager or on one manager after the other. Too
 * many make approvals wait, longer every time. An approval that goes through starts both counts again; a staff member's
 * own sign-in starts theirs again. The whole till never waits long: otherwise a cashier could keep every manager from
 * approving with wrong PINs. Kept like the PIN sign-in's count (the base's PinSignIn): in the cache for good, so a
 * restart changes nothing.
 */
class ApprovalLockout
{
    public const CACHE_PREFIX = 'pos.approval_lockout.';

    /** Wrong PINs for one staff member before their approvals wait. */
    public const MAX_WRONG = 5;

    /** Wrong PINs on this till, whoever's name was chosen, before every approval waits. */
    public const MAX_WRONG_ON_TILL = 10;

    /** Minutes one staff member waits after the first, second, … lockout in a row; the last one repeats. */
    public const WAIT_MINUTES = [1, 5, 15, 60];

    /** The same for the whole till. */
    public const TILL_WAIT_MINUTES = [1, 5];

    private const TILL = 'till';

    /**
     * Minutes until this staff member may approve on this till again, 0 when now.
     */
    public function minutesLeft(string $staffId): int
    {
        return max($this->minutesLeftOf(self::TILL), $this->minutesLeftOf('staff.'.$staffId));
    }

    /**
     * A wrong PIN; without a staff member this till knows it counts for the till only.
     */
    public function failed(?string $staffId): void
    {
        $this->count(self::TILL, self::MAX_WRONG_ON_TILL);

        if ($staffId !== null) {
            $this->count('staff.'.$staffId, self::MAX_WRONG);
        }
    }

    /**
     * An approval of this staff member went through.
     */
    public function clear(string $staffId): void
    {
        cache()->forget(self::CACHE_PREFIX.self::TILL);
        cache()->forget(self::CACHE_PREFIX.'staff.'.$staffId);
    }

    /**
     * This staff member signed in on this till themself, so the wrong PINs on their name were not a way in. The till's
     * count stays: a cashier's own sign-in must not open it.
     */
    public function signedIn(string $staffId): void
    {
        cache()->forget(self::CACHE_PREFIX.'staff.'.$staffId);
    }

    private function count(string $who, int $max): void
    {
        ['wrong' => $wrong, 'lockouts' => $lockouts] = $this->state($who);
        $wrong++;

        $this->keep($who, $wrong < $max
            ? ['wrong' => $wrong, 'lockouts' => $lockouts, 'until' => 0]
            : ['wrong' => 0, 'lockouts' => $lockouts + 1, 'until' => now()->getTimestamp() + self::waitSeconds($who, $lockouts + 1)]);
    }

    private function minutesLeftOf(string $who): int
    {
        $state = $this->state($who);
        $seconds = $state['until'] - now()->getTimestamp();

        if ($seconds <= 0) {
            return 0;
        }

        // The computer's clock was set back: the wait starts again, it never grows by the difference.
        if ($seconds > self::waitSeconds($who, $state['lockouts'])) {
            $seconds = self::waitSeconds($who, $state['lockouts']);
            $this->keep($who, [...$state, 'until' => now()->getTimestamp() + $seconds]);
        }

        return (int) ceil($seconds / 60);
    }

    private static function waitSeconds(string $who, int $lockouts): int
    {
        $minutes = $who === self::TILL ? self::TILL_WAIT_MINUTES : self::WAIT_MINUTES;

        return 60 * $minutes[min(max($lockouts, 1), count($minutes)) - 1];
    }

    /**
     * @return array{wrong: int, lockouts: int, until: int}
     */
    private function state(string $who): array
    {
        $state = cache()->get(self::CACHE_PREFIX.$who);
        $state = is_array($state) ? $state : [];

        return ['wrong' => (int) ($state['wrong'] ?? 0), 'lockouts' => (int) ($state['lockouts'] ?? 0), 'until' => (int) ($state['until'] ?? 0)];
    }

    /**
     * @param  array{wrong: int, lockouts: int, until: int}  $state
     */
    private function keep(string $who, array $state): void
    {
        cache()->forever(self::CACHE_PREFIX.$who, $state);
    }
}
