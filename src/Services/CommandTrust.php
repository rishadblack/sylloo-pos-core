<?php

namespace Rishadblack\SyllooPosCore\Services;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Rishadblack\SyllooPosCore\Facades\Settings;
use Rishadblack\SyllooPosCore\Jobs\SendHeartbeat;
use Rishadblack\SyllooPosCore\Support\ActivationKey;
use Rishadblack\SyllooPosCore\Support\CommandSignature;

/**
 * Whether a live command really comes from the ERP (speed-security-updates-plan.md 3.7).
 *
 * The ERP hands this device its command secret in the heartbeat reply (`data.command_signing`), which only the holder
 * of the device key gets. From then on every command on the terminal's channel must be signed with it; nothing on the
 * socket can switch that off. An ERP that never handed one out is an older one: its commands run as before.
 *
 * Kept encrypted in the till's settings, so LocalDataReset (a release, a reset, another activation code) removes it. It
 * belongs to one terminal and one device key: after a new activation the ERP hands out a new one.
 */
class CommandTrust
{
    public const SETTING = 'command_signing';

    public const UNSIGNED = 'unsigned';

    public const OTHER_TERMINAL = 'other_terminal';

    public const WRONG_SIGNATURE = 'wrong_signature';

    public const OUTSIDE_TIME = 'outside_time';

    public const REPEATED = 'repeated';

    /** Prefix of the cache keys that remember the one-time numbers already used. */
    public const NONCE_CACHE_PREFIX = 'pos.erp_command.nonce.';

    /** Seconds a command may seem to come from the future (the clock difference is measured in whole seconds, over a network). */
    public const FUTURE_SECONDS = 120;

    /** Longest life a command may ask for: well under the day its one-time number is remembered. */
    public const MAX_TTL_SECONDS = 3600;

    /**
     * Take the command secret of an authenticated ERP reply (`data` of the heartbeat). A reply without one (an older
     * ERP) changes nothing, so a till that was told once keeps asking for signatures.
     */
    public function rememberFromReply(mixed $data): void
    {
        $signing = is_array($data) ? ($data['command_signing'] ?? null) : null;
        $secret = is_array($signing) && ($signing['version'] ?? null) === CommandSignature::VERSION ? ($signing['secret'] ?? null) : null;
        $terminal = Settings::get('desktop_pos_id');
        $device = $this->deviceMark();

        if (! is_string($secret) || strlen($secret) < 32 || blank($terminal) || $device === null) {
            return;
        }

        $kept = $this->kept();

        if ($kept !== null && $kept['terminal'] === (string) $terminal && $kept['device'] === $device && $this->secret($kept) === $secret) {
            return;
        }

        Settings::set(self::SETTING, ['terminal' => (string) $terminal, 'device' => $device, 'secret' => Crypt::encryptString($secret)]);
    }

    /**
     * Whether the ERP told this activation that it signs its commands.
     */
    public function isRequired(): bool
    {
        return $this->keptForThisActivation() !== null;
    }

    /**
     * Whether the command's content is the ERP's own: signed for this terminal, or no signature is asked for (older
     * ERP). Looks at the content only; {@see self::accepts()} also checks its time and that it is new.
     *
     * @param  array<string, mixed>  $command
     */
    public function isGenuine(array $command): bool
    {
        $kept = $this->keptForThisActivation();

        return $kept === null || $this->contentProblem($command, $kept) === null;
    }

    /**
     * Whether a command that just arrived may run. Its one-time number is used up by this call. A refused one is
     * logged (never its content or signature), and the ERP is asked with a heartbeat: that brings the real lock and
     * release state, a renewed secret and the clock difference.
     *
     * @param  array<string, mixed>  $command
     */
    public function accepts(array $command): bool
    {
        $kept = $this->keptForThisActivation();

        if ($kept === null) {
            return true;
        }

        $problem = $this->contentProblem($command, $kept) ?? $this->timeProblem($command) ?? $this->repeatProblem($command);

        if ($problem === null) {
            return true;
        }

        $context = ['reason' => $problem, 'action' => is_string($command['action'] ?? null) ? mb_substr($command['action'], 0, 40) : null];

        // Two open pages hear the same command: the second one is no alarm.
        if ($problem === self::REPEATED) {
            logger()->info('ERP command dropped: it was already run', $context);

            return false;
        }

        logger()->warning('ERP command refused: it is not proven to come from the ERP', $context);

        if ($problem !== self::OTHER_TERMINAL) {
            SendHeartbeat::dispatchDebounced('failure');
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $command
     * @param  array{terminal: string, device: string, secret: string}  $kept
     */
    protected function contentProblem(array $command, array $kept): ?string
    {
        if (! is_string($command['signature'] ?? null) || $command['signature'] === '') {
            return self::UNSIGNED;
        }

        $terminal = $command['desktop_pos_id'] ?? null;

        if (! is_scalar($terminal) || (string) $terminal !== $kept['terminal']) {
            return self::OTHER_TERMINAL;
        }

        $secret = $this->secret($kept);

        return $secret !== null && CommandSignature::isValid($command, $secret) ? null : self::WRONG_SIGNATURE;
    }

    /**
     * Too old or from the future, on the server's clock as the heartbeat last measured it (a till's clock can be wrong).
     *
     * @param  array<string, mixed>  $command
     */
    protected function timeProblem(array $command): ?string
    {
        $issuedAt = $command['server_time'] ?? null;
        $ttl = $command['ttl'] ?? null;

        if (! is_int($issuedAt) || ! is_int($ttl)) {
            return self::OUTSIDE_TIME;
        }

        $age = ErpCommands::serverNow() - $issuedAt;

        return $age > min($ttl, self::MAX_TTL_SECONDS) || $age < -self::FUTURE_SECONDS ? self::OUTSIDE_TIME : null;
    }

    /**
     * @param  array<string, mixed>  $command
     */
    protected function repeatProblem(array $command): ?string
    {
        $nonce = $command['nonce'] ?? null;

        if (! is_string($nonce) || strlen($nonce) < 16) {
            return self::WRONG_SIGNATURE;
        }

        return Cache::add(self::NONCE_CACHE_PREFIX.hash('sha256', $nonce), true, now()->addDay()) ? null : self::REPEATED;
    }

    /**
     * @return array{terminal: string, device: string, secret: string}|null
     */
    protected function kept(): ?array
    {
        $kept = Settings::get(self::SETTING);

        return is_array($kept) && is_string($kept['terminal'] ?? null) && is_string($kept['device'] ?? null) && is_string($kept['secret'] ?? null)
            ? $kept
            : null;
    }

    /**
     * What is kept, unless this terminal was activated again since (another terminal or device key): then the ERP has
     * not told this activation yet.
     *
     * @return array{terminal: string, device: string, secret: string}|null
     */
    protected function keptForThisActivation(): ?array
    {
        $kept = $this->kept();

        if ($kept === null || $kept['terminal'] !== (string) Settings::get('desktop_pos_id')) {
            return null;
        }

        $device = $this->deviceMark();

        // A device key that can not be read is no new activation: signatures stay needed.
        return $device === null || $device === $kept['device'] ? $kept : null;
    }

    /**
     * The secret, or null when it can not be read here (then nothing passes until a heartbeat brings it again).
     *
     * @param  array{terminal: string, device: string, secret: string}  $kept
     */
    protected function secret(array $kept): ?string
    {
        try {
            return Crypt::decryptString($kept['secret']);
        } catch (DecryptException) {
            return null;
        }
    }

    /**
     * Tells one activation from another without keeping its key.
     */
    protected function deviceMark(): ?string
    {
        $key = ActivationKey::get();

        return filled($key) ? substr(hash('sha256', 'command-signing|'.$key), 0, 16) : null;
    }
}
