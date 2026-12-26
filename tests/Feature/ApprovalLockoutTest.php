<?php

use Illuminate\Support\Facades\Hash;
use Rishadblack\SyllooAppBase\Events\PersonSignedIn;
use Rishadblack\SyllooPosCore\Models\PosStaff;
use Rishadblack\SyllooPosCore\Models\User;
use Rishadblack\SyllooPosCore\Services\ApprovalLockout;
use Rishadblack\SyllooPosCore\Services\StaffDirectory;

/*
 * Wrong manager PINs (speed-security-updates-plan.md 3.2): a name first, counted per person and per till, a wait that
 * grows with every lockout, kept over a restart and cleared only by an approval that goes through.
 */

beforeEach(function () {
    foreach (['karim' => '4321', 'anika' => '9876', 'salma' => '2580'] as $id => $pin) {
        PosStaff::query()->create(['id' => $id, 'name' => ucfirst($id), 'permissions' => ['drawer'], 'pin_hash' => Hash::make($pin)]);
    }

    $this->freezeTime();
});

/** The sentence for one try, null when it was approved. */
function tryApproval(?string $staffId, string $pin, string $right = 'drawer'): ?string
{
    return app(StaffDirectory::class)->approverForPin($pin, $right, null, $staffId)['problem'];
}

function wrongPins(string $staffId, int $times): void
{
    foreach (range(1, $times) as $try) {
        expect(tryApproval($staffId, '0000'))->toBe(__('device.approval_unknown_pin'));
    }
}

it('tries no PIN on anybody without a name, and does not count it', function (?string $name) {
    foreach (range(1, 20) as $try) {
        expect(tryApproval($name, '4321'))->toBe(__('device.approval_choose_name'));
    }

    expect(tryApproval('karim', '4321'))->toBeNull();
})->with([null, '', ' ']);

it('counts per person: another manager still approves', function () {
    wrongPins('karim', 5);

    expect(tryApproval('karim', '4321'))->toBe(__('device.approval_wait'))
        ->and(tryApproval('anika', '9876'))->toBeNull()
        // Anika's approval does not open Karim's lockout.
        ->and(tryApproval('karim', '4321'))->toBe(__('device.approval_wait'));
});

it('counts for the whole till too, whoever\'s name is chosen, also a name the till does not know', function () {
    wrongPins('karim', 4);
    wrongPins('anika', 4);
    wrongPins('nobody', 2);

    expect(tryApproval('salma', '2580'))->toBe(__('device.approval_wait'));

    $this->travel(61)->seconds();

    expect(tryApproval('salma', '2580'))->toBeNull();
});

it('waits longer after every lockout, at most an hour, and starts again after an approval', function () {
    foreach ([1, 5, 15, 60, 60] as $minutes) {
        wrongPins('karim', 5);

        $wait = $minutes === 1 ? __('device.approval_wait') : __('device.approval_wait_minutes', ['minutes' => $minutes]);
        expect(tryApproval('karim', '4321'))->toBe($wait);

        $this->travel($minutes * 60 - 1)->seconds();
        expect(tryApproval('karim', '4321'))->toBe(__('device.approval_wait'));

        // The till's own count is not what this test is about.
        cache()->forget(ApprovalLockout::CACHE_PREFIX.'till');
        $this->travel(1)->seconds();
    }

    expect(tryApproval('karim', '4321'))->toBeNull();

    wrongPins('karim', 5);
    expect(tryApproval('karim', '4321'))->toBe(__('device.approval_wait'));
});

it('counts a right PIN without the right as a failed try that clears nothing', function () {
    wrongPins('karim', 4);

    expect(tryApproval('karim', '4321', 'refund'))->toBe(__('device.approval_not_allowed', ['name' => 'Karim']))
        ->and(tryApproval('karim', '4321'))->toBe(__('device.approval_wait'));
});

it('stays locked after the app starts again', function () {
    config(['cache.default' => 'file', 'cache.stores.file.path' => $path = sys_get_temp_dir().'/sylloo-lockout-'.uniqid()]);

    try {
        wrongPins('karim', 5);
        app('cache')->forgetDriver('file');
        app()->forgetInstance(StaffDirectory::class);

        expect(tryApproval('karim', '4321'))->toBe(__('device.approval_wait'));
    } finally {
        app('files')->deleteDirectory($path);
    }
});

it('never waits longer because the computer\'s clock was set back', function () {
    wrongPins('karim', 5);
    $this->travel(-30)->days();

    expect(tryApproval('karim', '4321'))->toBe(__('device.approval_wait'));

    $this->travel(61)->seconds();

    expect(tryApproval('karim', '4321'))->toBeNull();
});

it('never keeps the whole till waiting longer than 5 minutes, however many wrong PINs are typed', function () {
    foreach ([1, 5, 5, 5] as $minutes) {
        // Names this till does not know, so only the till counts.
        wrongPins('nobody', 10);

        expect(tryApproval('karim', '4321'))->toBe($minutes === 1 ? __('device.approval_wait') : __('device.approval_wait_minutes', ['minutes' => $minutes]));

        $this->travel($minutes * 60)->seconds();
    }

    expect(tryApproval('karim', '4321'))->toBeNull();
});

it('lets a manager who signs in here approve again, but a sign-in never opens another name or the till', function () {
    $signIn = fn (string $id) => event(new PersonSignedIn('entry', (new User)->forceFill(['id' => $id])));

    wrongPins('karim', 5);
    $signIn('anika');
    expect(tryApproval('karim', '4321'))->toBe(__('device.approval_wait'));

    $signIn('karim');
    expect(tryApproval('karim', '4321'))->toBeNull();

    wrongPins('nobody', 10);
    $signIn('karim');
    expect(tryApproval('karim', '4321'))->toBe(__('device.approval_wait'));
});
