<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Rishadblack\SyllooPosCore\Facades\Settings;
use Rishadblack\SyllooPosCore\Jobs\PushErpJob;
use Rishadblack\SyllooPosCore\Jobs\SendHeartbeat;
use Rishadblack\SyllooPosCore\Services\CommandTrust;
use Rishadblack\SyllooPosCore\Services\ErpCommandOutcome;
use Rishadblack\SyllooPosCore\Services\ErpCommands;
use Rishadblack\SyllooPosCore\Services\LocalDataReset;
use Rishadblack\SyllooPosCore\Services\SyncStatusService;
use Rishadblack\SyllooPosCore\Support\ActivationKey;
use Rishadblack\SyllooPosCore\Support\CommandSignature;

/*
 * Signed ERP commands (speed-security-updates-plan.md 3.7): once an authenticated reply handed the till its command
 * secret, only commands signed with it run.
 */

const COMMAND_SECRET = 'a-command-secret-of-this-device-0123456789';

beforeEach(function () {
    $this->freezeTime();
    Queue::fake();
    Settings::set('desktop_pos_id', '01JTERM');
    ActivationKey::put('device-key-1');
});

/**
 * The part of a heartbeat reply that hands out the secret.
 *
 * @return array<string, mixed>
 */
function signingReply(string $secret = COMMAND_SECRET, int $version = 1): array
{
    return ['terminal_status' => 'active', 'command_signing' => ['version' => $version, 'secret' => $secret]];
}

/**
 * A command as the ERP broadcasts it.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function signedCommand(string $action, array $overrides = [], string $secret = COMMAND_SECRET): array
{
    $command = [
        'action' => $action,
        'models' => null,
        'data' => null,
        'desktop_pos_id' => '01JTERM',
        'server_time' => now()->getTimestamp(),
        'command_id' => (string) Str::ulid(),
        'ttl' => 600,
        'nonce' => bin2hex(random_bytes(16)),
        ...$overrides,
    ];

    return [...$command, 'signature' => CommandSignature::sign($command, $secret)];
}

it('signs the shared example the same way as the ERP', function () {
    // The same example is in the ERP: Modules/Pos tests/Feature/Services/SignedCommandsTest.php.
    $command = [
        'action' => 'notification',
        'models' => null,
        'data' => ['title' => 'বন্ধ/Closed', 'message' => 'a "b"', 'flags' => ['z' => true, 'a' => 1.5, 'none' => []], 'ids' => ['p2', 'p1']],
        'desktop_pos_id' => '01JTERMINAL',
        'server_time' => 1798243200,
        'command_id' => '01JCOMMAND',
        'ttl' => 600,
        'nonce' => '000102030405060708090a0b0c0d0e0f',
    ];

    expect(CommandSignature::sign($command, 'shared-example-secret'))->toBe('e0d5c47ea95ee0befd94b46b3f2e95ae730be4b7aaa7bd9c4c96a06c20346286');

    // Another order of keys, as a browser or a phone may hand it over, is the same command.
    $shuffled = array_reverse($command, true);
    $shuffled['data'] = array_reverse($command['data'], true);
    $shuffled['data']['flags'] = array_reverse($command['data']['flags'], true);

    expect(CommandSignature::sign($shuffled, 'shared-example-secret'))->toBe('e0d5c47ea95ee0befd94b46b3f2e95ae730be4b7aaa7bd9c4c96a06c20346286');

    $shuffled['data']['ids'] = ['p1', 'p2'];

    expect(CommandSignature::sign($shuffled, 'shared-example-secret'))->not->toBe('e0d5c47ea95ee0befd94b46b3f2e95ae730be4b7aaa7bd9c4c96a06c20346286');
});

it('runs the unsigned commands of an ERP that never said it signs', function () {
    app(CommandTrust::class)->rememberFromReply(['terminal_status' => 'active']);

    expect(app(CommandTrust::class)->isRequired())->toBeFalse()
        ->and(ErpCommands::shouldRun(['action' => 'lock']))->toBeTrue()
        ->and(app(ErpCommands::class)->run(['action' => 'lock'])->do)->toBe(ErpCommandOutcome::STATE);
});

it('runs a signed command, also before the till was told', function () {
    expect(ErpCommands::shouldRun(signedCommand('push')))->toBeTrue();

    app(CommandTrust::class)->rememberFromReply(signingReply());
    $command = signedCommand('push');

    expect(ErpCommands::shouldRun($command))->toBeTrue()
        ->and(app(ErpCommands::class)->run($command)->do)->toBe(ErpCommandOutcome::NOTHING);

    Queue::assertPushed(PushErpJob::class);
});

it('refuses every unsigned command once told, and asks the ERP instead', function (string $action) {
    app(CommandTrust::class)->rememberFromReply(signingReply());

    expect(ErpCommands::shouldRun(['action' => $action, 'desktop_pos_id' => '01JTERM']))->toBeFalse()
        ->and(app(ErpCommands::class)->run(['action' => $action])->do)->toBe(ErpCommandOutcome::NOTHING)
        ->and(Settings::get('is_locked'))->toBeNull();

    Queue::assertPushed(SendHeartbeat::class, 1);
    Queue::assertNotPushed(PushErpJob::class);
})->with(['lock', 'logout', 'release', 'unlock', 'restart', 'close', 'push']);

it('refuses a wrong signature and a command changed on the way', function () {
    app(CommandTrust::class)->rememberFromReply(signingReply());
    $changed = [...signedCommand('sync'), 'action' => 'logout'];

    expect(ErpCommands::shouldRun(signedCommand('lock', secret: str_repeat('x', 64))))->toBeFalse()
        ->and(ErpCommands::shouldRun($changed))->toBeFalse()
        ->and(app(ErpCommands::class)->run($changed)->do)->toBe(ErpCommandOutcome::NOTHING)
        ->and(ErpCommands::shouldRun([...signedCommand('lock'), 'data' => ['locked' => false]]))->toBeFalse()
        ->and(ErpCommands::shouldRun([...signedCommand('lock'), 'signature' => ['x']]))->toBeFalse();
});

it('refuses a command for another terminal', function () {
    app(CommandTrust::class)->rememberFromReply(signingReply());

    expect(ErpCommands::shouldRun(signedCommand('lock', ['desktop_pos_id' => '01JOTHER'])))->toBeFalse()
        ->and(ErpCommands::shouldRun([...signedCommand('lock', ['desktop_pos_id' => '01JOTHER']), 'desktop_pos_id' => '01JTERM']))->toBeFalse();
});

it('refuses a command outside its time', function (int $offset, bool $runs) {
    app(CommandTrust::class)->rememberFromReply(signingReply());

    expect(ErpCommands::shouldRun(signedCommand('lock', ['server_time' => now()->getTimestamp() + $offset])))->toBe($runs);
})->with([
    'in time' => [-599, true],
    'expired' => [-601, false],
    'a little ahead' => [100, true],
    'from the future' => [121, false],
]);

it('refuses a signed command without a time or with an endless one', function () {
    app(CommandTrust::class)->rememberFromReply(signingReply());

    expect(ErpCommands::shouldRun(signedCommand('lock', ['ttl' => null])))->toBeFalse()
        ->and(ErpCommands::shouldRun(signedCommand('lock', ['ttl' => 999999, 'server_time' => now()->getTimestamp() - 4000])))->toBeFalse();
});

it('measures the time on the server\'s clock when the till\'s own is wrong', function () {
    app(CommandTrust::class)->rememberFromReply(signingReply());
    $serverNow = now()->getTimestamp() - 7200;

    expect(ErpCommands::shouldRun(signedCommand('lock', ['server_time' => $serverNow])))->toBeFalse();

    // The heartbeat measured that this till runs two hours ahead.
    SyncStatusService::rememberServerHealth(['checked_at' => now()->toIso8601String(), 'server_time' => null, 'clock_skew_seconds' => 7200, 'outlet_ready' => true, 'terminal_status' => 'active', 'vat_after_discount' => true]);

    expect(ErpCommands::shouldRun(signedCommand('lock', ['server_time' => $serverNow])))->toBeTrue();
});

it('refuses a one-time number used before, and a forged command does not use one up', function () {
    app(CommandTrust::class)->rememberFromReply(signingReply());
    $command = signedCommand('lock');

    expect(ErpCommands::shouldRun([...$command, 'action' => 'logout']))->toBeFalse()
        ->and(ErpCommands::shouldRun($command))->toBeTrue()
        ->and(ErpCommands::shouldRun($command))->toBeFalse()
        ->and(ErpCommands::shouldRun(signedCommand('lock', ['nonce' => $command['nonce']])))->toBeFalse()
        ->and(ErpCommands::shouldRun(signedCommand('lock', ['nonce' => null])))->toBeFalse();
});

it('can not be talked out of signatures by a message or a reply without them', function () {
    app(CommandTrust::class)->rememberFromReply(signingReply());

    ErpCommands::shouldRun(['action' => 'refresh_config', 'command_signing' => null, 'data' => ['command_signing' => null]]);
    app(CommandTrust::class)->rememberFromReply(['terminal_status' => 'active']);
    app(CommandTrust::class)->rememberFromReply(['command_signing' => null]);
    app(CommandTrust::class)->rememberFromReply(signingReply('short'));
    app(CommandTrust::class)->rememberFromReply(signingReply(str_repeat('y', 64), 2));
    Cache::flush();

    expect(app(CommandTrust::class)->isRequired())->toBeTrue()
        ->and(ErpCommands::shouldRun(['action' => 'lock']))->toBeFalse()
        ->and(ErpCommands::shouldRun(signedCommand('lock')))->toBeTrue();
});

it('takes a renewed secret and keeps it encrypted', function () {
    app(CommandTrust::class)->rememberFromReply(signingReply());
    $kept = Settings::get(CommandTrust::SETTING);
    app(CommandTrust::class)->rememberFromReply(signingReply());

    expect(json_encode($kept))->not->toContain(COMMAND_SECRET)->not->toContain('device-key-1')
        ->and(Settings::get(CommandTrust::SETTING))->toBe($kept);

    $renewed = str_repeat('n', 64);
    app(CommandTrust::class)->rememberFromReply(signingReply($renewed));

    expect(ErpCommands::shouldRun(signedCommand('lock')))->toBeFalse()
        ->and(ErpCommands::shouldRun(signedCommand('lock', secret: $renewed)))->toBeTrue();
});

it('refuses everything while the kept secret can not be read, until a heartbeat brings it again', function () {
    app(CommandTrust::class)->rememberFromReply(signingReply());
    Settings::set(CommandTrust::SETTING, [...Settings::get(CommandTrust::SETTING), 'secret' => 'damaged']);

    expect(ErpCommands::shouldRun(signedCommand('lock')))->toBeFalse();

    app(CommandTrust::class)->rememberFromReply(signingReply());

    expect(ErpCommands::shouldRun(signedCommand('lock')))->toBeTrue();
});

it('starts again with a new activation and after a reset', function () {
    app(CommandTrust::class)->rememberFromReply(signingReply());
    ActivationKey::put('device-key-2');

    expect(app(CommandTrust::class)->isRequired())->toBeFalse();

    app(CommandTrust::class)->rememberFromReply(signingReply());

    expect(app(CommandTrust::class)->isRequired())->toBeTrue();

    app(LocalDataReset::class)->handle(keepComputerSettings: true);

    expect(Settings::get(CommandTrust::SETTING))->toBeNull();
});

it('logs a refusal without the secret, the signature or the content', function () {
    app(CommandTrust::class)->rememberFromReply(signingReply());
    Log::spy();

    ErpCommands::shouldRun([...signedCommand('notification', ['data' => ['message' => 'private words']]), 'signature' => 'forged-signature']);

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context === ['reason' => CommandTrust::WRONG_SIGNATURE, 'action' => 'notification']);
});

it('learns the secret from the heartbeat reply, and an older ERP\'s reply asks for nothing', function () {
    Http::preventStrayRequests();
    config(['erp.base_url' => 'https://sylloo.app']);
    readyTill();
    Settings::set('desktop_pos_id', '01JTERM');
    ActivationKey::put('device-key-1');
    // The till keeps both in one store; these tests' stores are two.
    Settings::set('activation_key', 'device-key-1');
    Http::fake(['*/v1/health' => Http::sequence()
        ->push(['success' => true, 'data' => ['terminal_status' => 'active']])
        ->push(['success' => true, 'data' => signingReply()])]);

    (new SendHeartbeat('interval'))->handle();

    expect(app(CommandTrust::class)->isRequired())->toBeFalse();

    (new SendHeartbeat('interval'))->handle();

    Http::assertSentCount(2);
    expect(app(CommandTrust::class)->isRequired())->toBeTrue()
        ->and(ErpCommands::shouldRun([...signedCommand('lock'), 'signature' => null]))->toBeFalse();
});
