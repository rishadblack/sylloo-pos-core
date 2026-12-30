<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Rishadblack\SyllooPosCore\Contracts\QueueWorkers;
use Rishadblack\SyllooPosCore\Jobs\CacheErpImages;
use Rishadblack\SyllooPosCore\Jobs\PullErpJob;
use Rishadblack\SyllooPosCore\Jobs\PullStaff;
use Rishadblack\SyllooPosCore\Jobs\PullStart;
use Rishadblack\SyllooPosCore\Jobs\PullTerminalProfile;
use Rishadblack\SyllooPosCore\Jobs\PushErpJob;
use Rishadblack\SyllooPosCore\Jobs\RefreshMemberPins;
use Rishadblack\SyllooPosCore\Jobs\RefreshRemoteConfig;
use Rishadblack\SyllooPosCore\Jobs\RegisterSync;
use Rishadblack\SyllooPosCore\Jobs\RunDiagnosis;
use Rishadblack\SyllooPosCore\Jobs\SendHeartbeat;
use Rishadblack\SyllooPosCore\Models\Brand;
use Rishadblack\SyllooPosCore\Services\LocalDataReset;
use Rishadblack\SyllooPosCore\Services\TerminalReleaseSteps;
use Rishadblack\SyllooPosCore\Support\TillQueues;

/*
 * The queues of the till's jobs and workers come from `sylloo-pos-core.queues`: the PC till keeps a queue per kind of
 * work, the Android till (one worker, the default queue) maps them all to `default`.
 */

/**
 * @return array<string, ?string>
 */
function tillJobQueues(): array
{
    return [
        'push' => (new PushErpJob)->queue,
        'register' => (new RegisterSync)->queue,
        'heartbeat' => (new SendHeartbeat)->queue,
        'pull' => (new PullErpJob('pull', 'Product'))->queue,
        'pull start' => (new PullStart)->queue,
        'staff' => (new PullStaff)->queue,
        'profile' => (new PullTerminalProfile)->queue,
        'images' => (new CacheErpImages)->queue,
    ];
}

function recordingQueueWorkers(): object
{
    $workers = new class implements QueueWorkers
    {
        /** @var list<string> */
        public array $calls = [];

        public function up(string $queue): void
        {
            $this->calls[] = "up:$queue";
        }

        public function down(string $queue): void
        {
            $this->calls[] = "down:$queue";
        }
    };

    app()->instance(QueueWorkers::class, $workers);

    return $workers;
}

function oneQueue(): void
{
    config(['sylloo-pos-core.queues' => ['push' => 'default', 'pull' => 'default', 'images' => 'default', 'default' => 'default']]);
}

it('keeps the queue of each kind of work by default, as the PC till runs them', function () {
    expect(tillJobQueues())->toBe([
        'push' => 'push', 'register' => 'push', 'heartbeat' => 'push',
        'pull' => 'pull', 'pull start' => 'pull', 'staff' => 'pull', 'profile' => 'pull',
        'images' => 'images',
    ])->and(TillQueues::workers())->toBe(['default', 'images']);
});

it('puts every job on the queue the till names', function () {
    oneQueue();

    expect(array_values(array_unique(tillJobQueues())))->toBe(['default'])
        ->and(TillQueues::workers())->toBe(['default']);
});

it('falls back to the kind of work when a queue is not named', function () {
    config(['sylloo-pos-core.queues' => ['push' => '']]);

    expect(TillQueues::name('push'))->toBe('push')
        ->and(TillQueues::name('pull'))->toBe('pull');
});

it('starts and stops the workers the till names', function () {
    $workers = recordingQueueWorkers();

    app(LocalDataReset::class)->handle();
    app(TerminalReleaseSteps::class)->afterClean();

    expect($workers->calls)->toBe(['down:default', 'down:images', 'up:default', 'up:images']);

    oneQueue();
    $workers->calls = [];

    app(LocalDataReset::class)->handle();
    app(TerminalReleaseSteps::class)->afterClean();

    expect($workers->calls)->toBe(['down:default', 'up:default', 'up:default']);
});

it('takes an image download up again after the till was closed in the middle of it', function () {
    config(['queue.default' => 'database', 'queue.connections.database' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90, 'connection' => null]]);
    Schema::dropIfExists('jobs');
    Schema::create('jobs', function (Blueprint $table) {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedSmallInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
    $failed = [];
    Event::listen(JobFailed::class, function (JobFailed $event) use (&$failed) {
        $failed[] = $event->exception->getMessage();
    });

    CacheErpImages::dispatch(Brand::class, []);
    // The worker took the job, and the till was closed.
    expect(Queue::connection('database')->pop('images'))->not->toBeNull();

    $this->travel(2)->minutes();
    $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'images', '--once' => true, '--sleep' => 0]);

    expect($failed)->toBe([])->and(DB::table('jobs')->count())->toBe(0);
});

it('runs a job the till was closed in the middle of again, but still ends it at the first real error', function (object $job) {
    // A job taken by a worker that was then stopped comes back with one attempt used: with a single try it would fail
    // ("attempted too many times") without ever running again.
    expect($job->tries)->toBeGreaterThan(1)
        ->and($job->maxExceptions)->toBe(1);
})->with([
    'push' => fn () => new PushErpJob,
    'heartbeat' => fn () => new SendHeartbeat,
    'remote config' => fn () => new RefreshRemoteConfig,
    'member PINs' => fn () => new RefreshMemberPins,
    'diagnosis' => fn () => new RunDiagnosis,
    'images' => fn () => new CacheErpImages,
]);
