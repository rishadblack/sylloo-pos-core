<?php

use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Rishadblack\SyllooPosCore\Jobs\PullErpJob;
use Rishadblack\SyllooPosCore\Jobs\PullStart;
use Rishadblack\SyllooPosCore\Models\User;
use Rishadblack\SyllooPosCore\Support\LogText;

/*
 * The sync's log lines name what and why, never a customer, a token or a whole record
 * (speed-security-updates-plan.md 3.4).
 */

const LOG_SECRETS = ['Rahima Begum', '01711000999', 'rahima@example.com', 'secret-token'];

beforeEach(function () {
    Queue::fake();
    config(['erp.base_url' => 'https://erp.test']);
    User::factory()->create(['api_token' => 'cashier-token', 'token_expires_at' => now()->addDay()]);
    $this->lines = [];
    Event::listen(function (MessageLogged $line) {
        $context = array_map(fn (mixed $value) => $value instanceof Throwable ? (string) $value : $value, $line->context);
        $this->lines[] = $line->message.' '.json_encode($context);
    });
});

/** Everything logged so far, checked to hold nothing private. */
function loggedWithoutSecrets(): string
{
    $log = implode("\n", test()->lines);

    foreach (LOG_SECRETS as $secret) {
        expect($log)->not->toContain($secret);
    }

    return $log;
}

it('logs a refused pull by status and code, without the answer', function () {
    Http::fake(['*' => Http::response(['code' => 'terminal_inactive', 'message' => 'Rahima Begum 01711000999', 'token' => 'secret-token'], 500)]);

    expect(fn () => (new PullErpJob('pull', 'Contact', null, 1, 1))->handle())->toThrow(Exception::class, 'ERP Sync failed: 500');
    (new PullStart(models: 'Contact'))->handle();

    expect(loggedWithoutSecrets())->toContain('ERP Sync failed: 500')->toContain('terminal_inactive')->toContain('"models":"Contact"');
});

it('names a customer the till could not save by id only, also in the failed job', function () {
    Http::fake(['*' => Http::response(['data' => ['models' => ['Contact' => [
        ['id' => '01JCONTACT0000000000000001', 'name' => 'Rahima Begum', 'mobile' => '01711000999', 'email' => 'rahima@example.com'],
    ]]]])]);
    DB::statement('create trigger refuse_contact before insert on contacts begin select raise(abort, \'disk is full\'); end');

    try {
        (new PullErpJob('pull', 'Contact', null, 1, 1))->handle();
    } catch (Throwable $exception) {
        // What Laravel keeps in failed_jobs and writes to the log.
        foreach (LOG_SECRETS as $secret) {
            expect((string) $exception)->not->toContain($secret);
        }
    }

    expect(loggedWithoutSecrets())->toContain('Contact')->toContain('disk is full');
});

it('gives the database\'s reason without the values of the query', function () {
    try {
        DB::table('no_such_table')->insert(['name' => 'Rahima Begum']);
    } catch (QueryException $exception) {
        expect(LogText::reason($exception))->toContain('no such table')->not->toContain('Rahima')
            ->and((string) LogText::withoutValues($exception, 'Pull'))->toContain('Pull: Database:')->not->toContain('Rahima');
    }

    expect(Schema::hasTable('no_such_table'))->toBeFalse()
        ->and(LogText::reason(new RuntimeException('Bearer secret-token rahima@example.com '.str_repeat('x', 900))))
        ->not->toContain('secret-token')->not->toContain('rahima@example.com')
        ->and(mb_strlen(LogText::reason(new RuntimeException(str_repeat('word ', 900)))))->toBeLessThanOrEqual(LogText::MAX_LENGTH + 3);
});
