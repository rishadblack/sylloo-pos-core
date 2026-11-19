<?php

namespace Rishadblack\SyllooPosCore\Services;

/**
 * What a till's screen does after an ERP command ({@see ErpCommands::run()}): nothing; show a notice (`title`,
 * `message`, `type` info / success / warning); go to the state screen (locked, releasing); go to sign-in (unlocked);
 * sign the cashier out; restart the app; close it (the phone: sign the cashier out to the lock screen).
 */
final class ErpCommandOutcome
{
    public const NOTHING = 'nothing';

    public const NOTICE = 'notice';

    public const STATE = 'state';

    public const SIGN_IN = 'sign_in';

    public const SIGN_OUT = 'sign_out';

    public const RESTART = 'restart';

    public const CLOSE = 'close';

    public function __construct(
        public readonly string $do,
        public readonly ?string $title = null,
        public readonly ?string $message = null,
        public readonly string $type = 'info',
        public readonly string $reference = '',
    ) {}

    public static function nothing(): self
    {
        return new self(self::NOTHING);
    }

    public static function notice(string $title, string $message, string $type = 'info', string $reference = ''): self
    {
        return new self(self::NOTICE, $title, $message, $type, $reference);
    }
}
