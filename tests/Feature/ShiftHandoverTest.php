<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Rishadblack\SyllooPosCore\Desks\ShiftDesk;
use Rishadblack\SyllooPosCore\Jobs\RegisterSync;
use Rishadblack\SyllooPosCore\Models\Shift;
use Rishadblack\SyllooPosCore\Models\User;
use Rishadblack\SyllooPosCore\Services\ShiftRegister;

/*
 * Cash handed over to the main office at the close of a shift (../sylloo-erp-docs/erp/cash-handover.md §4): the same
 * check on every till (ShiftRegister), and the handover sent with the register close (RegisterSync).
 */

beforeEach(function () {
    Queue::fake();
    config(['erp.base_url' => 'https://erp.test']);
    $this->cashier = User::factory()->create(['api_token' => 'cashier-token', 'token_expires_at' => now()->addDay()]);
});

/**
 * A shift closed on the till whose register session is open in the office.
 *
 * @param  array<string, mixed>  $attributes
 */
function handoverShift(array $attributes = []): Shift
{
    return Shift::query()->create([
        'number' => Shift::query()->count() + 1,
        'user_id' => test()->cashier->id,
        'opened_at' => now()->subHours(8),
        'closed_at' => now(),
        'opening_float' => 100,
        'counted_cash' => 1500,
        'handover_amount' => 1000,
        'register_status' => RegisterSync::OPEN,
        'cash_register_session_id' => (string) Str::ulid(),
        ...$attributes,
    ]);
}

/**
 * @return array<string, mixed>
 */
function closedSessionReply(bool $withHandover = true): array
{
    return ['data' => ['session' => [
        'id' => (string) Str::ulid(),
        'status' => 'closed',
        'expected' => 1500.0,
        'difference' => 0.0,
        'closing_float' => 500.0,
        ...($withHandover ? ['handover' => ['id' => (string) Str::ulid(), 'amount' => 1000.0, 'status' => 1, 'to_account_id' => (string) Str::ulid(), 'to_account' => 'Main Office Cash']] : []),
    ]]];
}

it('checks the handover against the counted cash and works out the closing float', function (float $counted, float $handover, ?string $problem, float $float) {
    $register = app(ShiftRegister::class);

    expect($register->handoverProblem($counted, $handover))->toBe($problem === null ? null : __($problem))
        ->and($register->closingFloat($counted, $handover))->toBe($float);
})->with([
    'none' => [1500, 0, null, 1500.0],
    'part of the cash' => [1500, 1000, null, 500.0],
    'all of the cash' => [1500, 1500, null, 0.0],
    'more than counted' => [1500, 1500.01, 'shift.handover_more_than_counted', 0.0],
    'negative' => [1500, -1, 'shift.handover_negative', 1500.0],
]);

it('keeps the handover on the closed shift', function () {
    $shift = app(ShiftRegister::class)->open($this->cashier, 100);

    app(ShiftRegister::class)->close($shift, 1500, null, 1000);

    expect($shift->fresh())
        ->handover_amount->toBe(1000.0)
        ->closingFloat()->toBe(500.0)
        ->hasHandover()->toBeTrue();
});

it('refuses a handover of more than the counted cash and leaves the shift open', function () {
    $shift = app(ShiftRegister::class)->open($this->cashier, 100);

    expect(fn () => app(ShiftRegister::class)->close($shift, 500, null, 600))
        ->toThrow(InvalidArgumentException::class, __('shift.handover_more_than_counted'));

    expect($shift->fresh())->isOpen()->toBeTrue()->handover_amount->toBe(0.0);
});

it('sends the handover with the register close and keeps the main-office account of the answer', function () {
    $shift = handoverShift();
    Http::fake(['*/v1/register/close' => Http::response(closedSessionReply())]);

    (new RegisterSync)->handle();

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/v1/register/close')
        && $request['handover_amount'] === 1000.0
        && $request['counted_cash'] === 1500.0
        && $request['cash_register_session_id'] === $shift->cash_register_session_id);

    expect($shift->fresh())
        ->register_status->toBe(RegisterSync::CLOSED)
        ->register_message->toBeNull()
        ->handover_account->toBe('Main Office Cash')
        ->and(app(ShiftRegister::class)->previousShiftNotice())->toContain('Main Office Cash')->toContain('Shift 1');
});

it('sends no handover field without a handover', function () {
    handoverShift(['handover_amount' => 0]);
    Http::fake(['*/v1/register/close' => Http::response(closedSessionReply(withHandover: false))]);

    (new RegisterSync)->handle();

    Http::assertSent(fn (Request $request) => ! array_key_exists('handover_amount', $request->data()));
    expect(app(ShiftRegister::class)->previousShiftNotice())->toBeNull();
});

it('tells the cashier to hand the cash over by hand when the office closed without taking it', function () {
    $shift = handoverShift();
    Http::fake(['*/v1/register/close' => Http::response(closedSessionReply(withHandover: false))]);

    (new RegisterSync)->handle();

    expect($shift->fresh())
        ->register_status->toBe(RegisterSync::CLOSED)
        ->register_message->toBe(__('shift.handover_not_taken', ['amount' => numberFormat(1000, true)]));
});

it('keeps the close and tries it again while the office has no account for the handover', function (string $code) {
    $shift = handoverShift();
    Http::fake(['*/v1/register/close' => Http::sequence()
        ->push(['code' => $code, 'message' => 'Set it in Ledger Settings first.'], 409)
        ->push(closedSessionReply())]);

    (new RegisterSync)->handle();

    expect($shift->fresh())
        ->register_status->toBe(RegisterSync::OPEN)
        ->register_message->toBe('Set it in Ledger Settings first.')
        ->and(RegisterSync::hasWork())->toBeTrue()
        ->and(app(ShiftRegister::class)->previousShiftNotice())->toBe('Shift 1: Set it in Ledger Settings first.');

    (new RegisterSync)->handle();

    expect($shift->fresh())->register_status->toBe(RegisterSync::CLOSED)->register_message->toBeNull();
    Http::assertSentCount(2);
})->with(['cash_in_transit_not_set', 'main_cash_not_set']);

it('refuses for good a handover the office finds too large', function () {
    $shift = handoverShift();
    Http::fake(['*/v1/register/close' => Http::response(['code' => 'handover_too_large', 'message' => ''], 422)]);

    (new RegisterSync)->handle();

    expect($shift->fresh())
        ->register_status->toBe(RegisterSync::REFUSED)
        ->register_message->toBe(__('shift.handover_too_large'));
});

it('takes a close answered as already closed, with its handover, after a lost reply', function () {
    $shift = handoverShift();
    Http::fake(['*/v1/register/close' => Http::response(['code' => 'register_closed', 'message' => 'Closed.', ...closedSessionReply()], 409)]);

    (new RegisterSync)->handle();

    expect($shift->fresh())
        ->register_status->toBe(RegisterSync::CLOSED)
        ->handover_account->toBe('Main Office Cash');
});

it('tells the cashier to hand the cash over by hand when the office has no register for the till', function (string $status) {
    $shift = handoverShift(['register_status' => $status, 'register_message' => null, 'cash_register_session_id' => null]);
    $amount = numberFormat(1000, true);

    expect(app(ShiftDesk::class)->closedSentence($shift))
        ->toContain(__('shift.handover_by_hand', ['amount' => $amount]))
        ->not->toContain(__('shift.handover_waiting', ['amount' => $amount]))
        ->and(app(ShiftRegister::class)->previousShiftNotice())
        ->toBe(__('shift.previous_shift', ['number' => 1, 'message' => __('shift.handover_by_hand', ['amount' => $amount])]));
})->with([RegisterSync::NO_REGISTER, RegisterSync::REFUSED]);

it('keeps the no-register answer in the till language', function () {
    $shift = handoverShift(['register_status' => RegisterSync::TO_OPEN, 'closed_at' => null, 'cash_register_session_id' => null]);
    app()->setLocale('bn');
    Http::fake(['*/v1/register/open' => Http::response(['code' => 'register_not_found', 'message' => 'No register.'], 404)]);

    (new RegisterSync)->handle();

    expect($shift->fresh()->register_status)->toBe(RegisterSync::NO_REGISTER)
        ->and($shift->fresh()->register_message)->toBe(__('shift.register_none'))
        ->and(app(ShiftRegister::class)->registerLine($shift->fresh()))->toStartWith('অফিসে');
});

it('shows the office register line for every register state', function (string $status, ?string $message, string $line) {
    $shift = handoverShift(['register_status' => $status, 'register_message' => $message]);

    expect(app(ShiftRegister::class)->registerLine($shift))->toBe($line);
})->with([
    'open' => [RegisterSync::OPEN, null, 'Office register open.'],
    'open with a note' => [RegisterSync::OPEN, 'Carries on.', 'Office register open. Carries on.'],
    'to open' => [RegisterSync::TO_OPEN, null, 'The office register opens when the till is online.'],
    'no register, old English note' => [RegisterSync::NO_REGISTER, 'Old text.', "The office has no cash register for this till. The shift is kept here; cash in and out go to the shop's cash account."],
    'closed' => [RegisterSync::CLOSED, null, 'Office register closed.'],
    'refused' => [RegisterSync::REFUSED, 'The office did not open the register.', 'The office did not open the register.'],
]);

it('says the handover amount in the digits of the till language', function () {
    handoverShift(['register_status' => RegisterSync::NO_REGISTER, 'cash_register_session_id' => null]);
    app()->setLocale('bn');

    expect(app(ShiftRegister::class)->previousShiftNotice())->toContain('১,০০০.০০')->not->toContain('1,000');
});

/*
 * A handover the accountant refuses with a reason (owner 2026-12-10, ../sylloo-erp-docs/erp/cash-handover.md): the till
 * asks again about handovers in transit (`register/sessions`) and says "Refused" with the reason; the cash came back
 * to the counter, so the next shift's drawer hint has it once.
 */

/**
 * @return array<string, mixed>
 */
function sessionsReply(Shift $shift, int $status, ?string $reason = null): array
{
    return ['data' => ['sessions' => [[
        'id' => $shift->cash_register_session_id,
        'status' => 'closed',
        'closing_float' => 500.0,
        'handover' => [
            'id' => (string) Str::ulid(),
            'amount' => 1000.0,
            'status' => $status,
            'to_account' => 'Main Office Cash',
            ...($status === Shift::HANDOVER_REFUSED ? ['refused_at' => '2026-12-12 10:15:00', 'refuse_reason' => $reason] : []),
        ],
    ]]]];
}

it('keeps the handover status of the close answer', function () {
    $shift = handoverShift();
    Http::fake([
        '*/v1/register/close' => Http::response(closedSessionReply()),
        '*/v1/register/sessions' => Http::response(sessionsReply($shift, Shift::HANDOVER_IN_TRANSIT)),
    ]);

    (new RegisterSync)->handle();

    expect($shift->fresh())->handover_status->toBe(Shift::HANDOVER_IN_TRANSIT)->handoverRefused()->toBeFalse();
});

it('learns that the office refused the handover, with the reason, and says Refused on the next shift panel', function () {
    $shift = handoverShift(['register_status' => RegisterSync::CLOSED, 'handover_status' => Shift::HANDOVER_IN_TRANSIT, 'handover_account' => 'Main Office Cash']);
    Http::fake(['*/v1/register/sessions' => Http::response(sessionsReply($shift, Shift::HANDOVER_REFUSED, 'Counted 900, not 1000.'))]);

    expect(RegisterSync::hasHandoversToCheck())->toBeTrue()
        ->and(RegisterSync::hasWork())->toBeFalse();

    (new RegisterSync)->handle();

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/v1/register/sessions')
        && $request['cash_register_session_ids'] === [$shift->cash_register_session_id]);

    $shift->refresh();
    expect($shift)
        ->handover_status->toBe(Shift::HANDOVER_REFUSED)
        ->handover_refuse_reason->toBe('Counted 900, not 1000.')
        ->handover_refused_at->format('Y-m-d H:i')->toBe('2026-12-12 10:15')
        ->handoverRefused()->toBeTrue()
        ->and(app(ShiftRegister::class)->previousShiftNotice())
        ->toBe('Shift 1: Refused: the office refused the handover of '.numberFormat(1000, true)."; the cash comes back to this till's drawer. Reason: Counted 900, not 1000.")
        ->and(RegisterSync::hasHandoversToCheck())->toBeFalse();
});

it('says Refused without a reason when the office sent none', function () {
    $shift = handoverShift(['register_status' => RegisterSync::CLOSED, 'handover_status' => Shift::HANDOVER_REFUSED]);

    expect(app(ShiftRegister::class)->handoverRefusedSentence($shift))
        ->toBe(__('shift.handover_refused_no_reason', ['amount' => numberFormat(1000, true)]));
});

it('says Refused before what the office said at the close', function () {
    handoverShift(['register_status' => RegisterSync::CLOSED, 'register_message' => 'The register was already closed in the office.', 'handover_status' => Shift::HANDOVER_REFUSED, 'handover_refuse_reason' => 'Short.']);

    expect(app(ShiftRegister::class)->previousShiftNotice())->toContain('Refused')->toContain('Short.');
});

it('learns that the office accepted the handover and stops asking', function () {
    $shift = handoverShift(['register_status' => RegisterSync::CLOSED, 'handover_status' => Shift::HANDOVER_IN_TRANSIT]);
    Http::fake(['*/v1/register/sessions' => Http::response(sessionsReply($shift, Shift::HANDOVER_ACCEPTED))]);

    (new RegisterSync)->handle();

    expect($shift->fresh())->handover_status->toBe(Shift::HANDOVER_ACCEPTED)->handover_refuse_reason->toBeNull()
        ->and(app(ShiftRegister::class)->previousShiftNotice())->toBe('Shift 1: '.__('shift.handover_accepted', ['amount' => numberFormat(1000, true)]))
        ->and(RegisterSync::hasHandoversToCheck())->toBeFalse();
});

it('asks about handovers in transit at most every few minutes', function () {
    $shift = handoverShift(['register_status' => RegisterSync::CLOSED, 'handover_status' => Shift::HANDOVER_IN_TRANSIT]);
    Http::fake(['*/v1/register/sessions' => Http::response(sessionsReply($shift, Shift::HANDOVER_IN_TRANSIT))]);

    (new RegisterSync)->handle();
    (new RegisterSync)->handle();

    Http::assertSentCount(1);
    expect(RegisterSync::hasHandoversToCheck())->toBeFalse();

    $this->travel(RegisterSync::HANDOVER_CHECK_SECONDS + 1)->seconds();
    expect(RegisterSync::hasHandoversToCheck())->toBeTrue();
});

it('leaves the handover alone with an office that can not answer yet', function () {
    $shift = handoverShift(['register_status' => RegisterSync::CLOSED, 'handover_status' => Shift::HANDOVER_IN_TRANSIT]);
    Http::fake(['*/v1/register/sessions' => Http::response(['message' => 'Not found'], 404)]);

    (new RegisterSync)->handle();
    $this->travel(RegisterSync::HANDOVER_CHECK_SECONDS + 1)->seconds();

    expect($shift->fresh()->handover_status)->toBe(Shift::HANDOVER_IN_TRANSIT)
        ->and(RegisterSync::hasHandoversToCheck())->toBeFalse();
});

it('never asks about shifts without a handover, not closed in the office or too old', function (array $attributes) {
    handoverShift(['register_status' => RegisterSync::CLOSED, ...$attributes]);

    expect(RegisterSync::hasHandoversToCheck())->toBeFalse();
})->with([
    'no handover' => [['handover_amount' => 0]],
    'not closed in the office' => [['register_status' => RegisterSync::NO_REGISTER]],
    'accepted' => [['handover_status' => Shift::HANDOVER_ACCEPTED]],
    'too old' => [['closed_at' => now()->subDays(RegisterSync::HANDOVER_CHECK_DAYS + 1)]],
]);

it('counts a refused handover once in what the next shift should find in the drawer', function () {
    $shift = handoverShift(['register_status' => RegisterSync::CLOSED, 'handover_status' => Shift::HANDOVER_IN_TRANSIT]);

    expect(app(ShiftDesk::class)->lastClosingFloat())->toBe(500.0);

    $shift->forceFill(['handover_status' => Shift::HANDOVER_REFUSED])->save();

    expect(app(ShiftDesk::class)->lastClosingFloat())->toBe(1500.0)
        ->and($shift->fresh()->closingFloat())->toBe(500.0);

    // Told again (the same answer on the next check) it is still counted once.
    $shift->forceFill(['handover_status' => Shift::HANDOVER_REFUSED])->save();
    expect(app(ShiftDesk::class)->lastClosingFloat())->toBe(1500.0);
});

it('says Refused in the till language', function () {
    handoverShift(['register_status' => RegisterSync::CLOSED, 'handover_status' => Shift::HANDOVER_REFUSED, 'handover_refuse_reason' => 'কম']);
    app()->setLocale('bn');

    expect(app(ShiftRegister::class)->previousShiftNotice())->toContain('প্রত্যাখ্যাত')->toContain('কম')->toContain('১,০০০.০০');
});
