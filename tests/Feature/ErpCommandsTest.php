<?php

use Illuminate\Support\Facades\Queue;
use Rishadblack\SyllooPosCore\Facades\Settings;
use Rishadblack\SyllooPosCore\Jobs\PullStart;
use Rishadblack\SyllooPosCore\Jobs\PullTerminalProfile;
use Rishadblack\SyllooPosCore\Jobs\PushErpJob;
use Rishadblack\SyllooPosCore\Services\ErpCommandOutcome;
use Rishadblack\SyllooPosCore\Services\ErpCommands;

/*
 * The ERP's live commands (features.md §10), shared by the PC and the Android till: which are run, the till's part of
 * each, and what the screen must do afterwards.
 */

beforeEach(function () {
    Queue::fake();
    $this->commands = app(ErpCommands::class);
});

it('runs only known commands, each id once, and not after its ttl', function () {
    expect(ErpCommands::shouldRun(['action' => 'format_disk']))->toBeFalse()
        ->and(ErpCommands::shouldRun(['action' => 'sync', 'command_id' => 'c1']))->toBeTrue()
        ->and(ErpCommands::shouldRun(['action' => 'sync', 'command_id' => 'c1']))->toBeFalse()
        ->and(ErpCommands::shouldRun(['action' => 'lock', 'ttl' => 60, 'server_time' => now()->subMinutes(5)->getTimestamp()]))->toBeFalse()
        ->and(ErpCommands::shouldRun(['action' => 'lock', 'ttl' => 60, 'server_time' => now()->getTimestamp()]))->toBeTrue()
        ->and(ErpCommands::shouldRun(['action' => 'lock']))->toBeTrue();
});

it('names the terminal channel and knows the command event', function () {
    expect(ErpCommands::channel())->toBeNull();

    Settings::set('desktop_pos_id', '01JTERM');

    expect(ErpCommands::channel())->toBe('private-pos.terminal.01JTERM')
        ->and(ErpCommands::isCommandEvent('.update_event'))->toBeTrue()
        ->and(ErpCommands::isCommandEvent('update_event'))->toBeTrue()
        ->and(ErpCommands::isCommandEvent('.ping_event'))->toBeFalse();
});

it('pulls and pushes on sync, and gathers stock changes into one pull', function () {
    expect($this->commands->run(['action' => 'sync'])->do)->toBe(ErpCommandOutcome::NOTHING);

    Queue::assertPushed(PullStart::class);
    Queue::assertPushed(PushErpJob::class);

    Queue::fake();
    $stock = ['action' => 'pull', 'models' => 'StockLevel', 'data' => ['reason' => 'stock_changed']];
    $this->commands->run($stock);
    $this->commands->run($stock);

    Queue::assertPushed(PullStart::class, 1);
});

it('pulls the terminal profile when the ERP says the receipt design changed', function () {
    expect(ErpCommands::shouldRun(['action' => 'refresh_profile']))->toBeTrue()
        ->and($this->commands->run(['action' => 'refresh_profile'])->do)->toBe(ErpCommandOutcome::NOTHING);

    Queue::assertPushed(PullTerminalProfile::class);
});

it('locks at once and says to show the state screen', function () {
    expect($this->commands->run(['action' => 'lock'])->do)->toBe(ErpCommandOutcome::STATE)
        ->and((int) Settings::get('is_locked'))->toBe(1);
});

it('does not unlock or release unless the ERP confirms it', function () {
    Settings::set('is_locked', 1);

    expect($this->commands->run(['action' => 'unlock'])->do)->toBe(ErpCommandOutcome::NOTHING)
        ->and((int) Settings::get('is_locked'))->toBe(1)
        ->and($this->commands->run(['action' => 'release'])->do)->toBe(ErpCommandOutcome::NOTHING);
});

it('hands the screen a notice, a sign-out, a restart and a close', function () {
    $notice = $this->commands->run(['action' => 'notification', 'data' => ['title' => 'Hi', 'message' => 'Stock count at 6']]);

    expect($notice->do)->toBe(ErpCommandOutcome::NOTICE)
        ->and($notice->title)->toBe('Hi')
        ->and($notice->message)->toBe('Stock count at 6')
        ->and($this->commands->run(['action' => 'notification', 'data' => []])->do)->toBe(ErpCommandOutcome::NOTHING)
        ->and($this->commands->run(['action' => 'logout'])->do)->toBe(ErpCommandOutcome::SIGN_OUT)
        ->and($this->commands->run(['action' => 'restart'])->do)->toBe(ErpCommandOutcome::RESTART)
        ->and($this->commands->run(['action' => 'close'])->do)->toBe(ErpCommandOutcome::CLOSE);
});

it('reads a force_push date and ignores one that is not a date', function () {
    expect(ErpCommands::commandTime('2026-11-19 10:00'))->toBe('2026-11-19 10:00:00')
        ->and(ErpCommands::commandTime('soon'))->toBeNull()
        ->and(ErpCommands::commandTime(null))->toBeNull();
});
