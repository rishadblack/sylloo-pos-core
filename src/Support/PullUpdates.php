<?php

namespace Rishadblack\SyllooPosCore\Support;

use Illuminate\Support\Facades\Cache;
use Rishadblack\SyllooPosCore\Events\PullUpdateEvent;

/**
 * Tells the till's screens that a pull changed something ({@see PullUpdateEvent}). Every page of a pull has news, but
 * the screens redraw for each event while the cashier sells, so one goes out at most every {@see self::SECONDS}
 * seconds. News held back is never lost: it goes with a later page, or when the pull ends, fails or is cancelled.
 */
class PullUpdates
{
    /** Seconds between two events of a running pull. */
    public const SECONDS = 3;

    private const SENT = 'pos.pull_update.sent';

    private const HELD_BACK = 'pos.pull_update.held_back';

    /**
     * Something was pulled: tell the screens now, or later when they were told a moment ago.
     */
    public static function changed(): void
    {
        Cache::add(self::SENT, true, self::SECONDS) ? self::send() : Cache::forever(self::HELD_BACK, true);
    }

    /**
     * No page follows for now: send what was held back.
     */
    public static function flush(): void
    {
        if (Cache::get(self::HELD_BACK) === true) {
            self::send();
        }
    }

    /**
     * The whole pull is over: always told.
     */
    public static function finished(): void
    {
        self::send();
    }

    private static function send(): void
    {
        Cache::forget(self::HELD_BACK);
        PullUpdateEvent::dispatch();
    }
}
