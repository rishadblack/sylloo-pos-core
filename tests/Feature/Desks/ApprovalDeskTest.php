<?php

use Illuminate\Support\Facades\Hash;
use Rishadblack\SyllooPosCore\Contracts\DrawerKick;
use Rishadblack\SyllooPosCore\Desks\ApprovalDesk;
use Rishadblack\SyllooPosCore\Desks\ApprovalRefused;
use Rishadblack\SyllooPosCore\Desks\ShiftDesk;
use Rishadblack\SyllooPosCore\Desks\ShiftRefused;
use Rishadblack\SyllooPosCore\Models\AuditLog;
use Rishadblack\SyllooPosCore\Models\PosStaff;
use Rishadblack\SyllooPosCore\Models\Setting;
use Rishadblack\SyllooPosCore\Models\User;
use Rishadblack\SyllooPosCore\Services\CashDrawer;
use Rishadblack\SyllooPosCore\Services\StaffDirectory;

/*
 * The Approval desk (plain values, every till): what the cashier may do alone, the managers' name tiles, a manager's
 * PIN checked with the PC's rules (a wait after five wrong tries that grows), refusals in the audit trail; and the drawer opened
 * without a sale, with the right or a manager's approval, kept as `drawer_open`.
 */

beforeEach(function () {
    $this->cashier = User::factory()->create(['name' => 'Rahim']);
    PosStaff::query()->create(['id' => $this->cashier->id, 'name' => 'Rahim', 'permissions' => [], 'max_discount_percent' => 5, 'pin_hash' => Hash::make('1111')]);
    $this->manager = PosStaff::query()->create(['id' => 'mgr-1', 'name' => 'Karim', 'permissions' => ['drawer', 'void'], 'max_discount_percent' => 30, 'pin_hash' => Hash::make('4321')]);
    PosStaff::query()->create(['id' => 'mgr-2', 'name' => 'Anika', 'permissions' => ['refund'], 'max_discount_percent' => 10, 'pin_hash' => Hash::make('9876')]);
    PosStaff::query()->create(['id' => 'no-pin', 'name' => 'Babul', 'permissions' => ['drawer']]);
    $this->desk = app(ApprovalDesk::class);
});

it('says what the cashier may do alone: a right, or a discount up to their own limit', function () {
    $id = (string) $this->cashier->id;

    expect($this->desk->cashierMay($id, ApprovalDesk::DRAWER))->toBeFalse()
        ->and($this->desk->cashierMay($id, null))->toBeTrue()
        ->and($this->desk->cashierMay($id, null, 5.0))->toBeTrue()
        ->and($this->desk->cashierMay($id, null, 6.0))->toBeFalse()
        ->and($this->desk->cashierMay(null, null))->toBeFalse();

    PosStaff::query()->whereKey($id)->update(['permissions' => json_encode(['drawer'])]);

    expect($this->desk->cashierMay($id, ApprovalDesk::DRAWER))->toBeTrue();
});

it('lists as name tiles who has a PIN and the right, everyone with a PIN for a discount', function () {
    expect($this->desk->approvers(ApprovalDesk::DRAWER))->toBe([['id' => 'mgr-1', 'name' => 'Karim']])
        ->and(array_column($this->desk->approvers(null, 20.0), 'name'))->toBe(['Anika', 'Karim', 'Rahim'])
        ->and($this->desk->approvers(ApprovalDesk::CREDIT_LIMIT))->toBe([]);
});

it('gives the approver\'s id for the chosen name and the right PIN', function () {
    expect($this->desk->approve((string) $this->cashier->id, 'Open the cash drawer', ApprovalDesk::DRAWER, ' 4321 ', 'mgr-1'))->toBe('mgr-1')
        ->and(AuditLog::query()->count())->toBe(0);
});

it('refuses a wrong PIN, and a PIN that may not approve this, and keeps both in the audit trail', function () {
    $id = (string) $this->cashier->id;

    expect(fn () => $this->desk->approve($id, 'Open the cash drawer', ApprovalDesk::DRAWER, '0000', 'mgr-1', orderCode: 'S-1'))
        ->toThrow(ApprovalRefused::class, __('device.approval_unknown_pin'))
        ->and(fn () => $this->desk->approve($id, 'Open the cash drawer', ApprovalDesk::DRAWER, '9876', 'mgr-2'))
        ->toThrow(ApprovalRefused::class, __('device.approval_not_allowed', ['name' => 'Anika']));

    $entries = AuditLog::query()->orderBy('occurred_at')->get();

    expect($entries)->toHaveCount(2)
        ->and($entries->pluck('action')->unique()->all())->toBe(['approval_refused'])
        ->and($entries->pluck('user_id')->unique()->all())->toBe([$id])
        ->and($entries->firstWhere('order_code', 'S-1')?->details)->toBe(['title' => 'Open the cash drawer', 'problem' => __('device.approval_unknown_pin')]);
});

it('checks a discount against the approver\'s own limit', function () {
    expect($this->desk->approve((string) $this->cashier->id, '20% off', null, '4321', 'mgr-1', 20.0))->toBe('mgr-1')
        ->and(fn () => $this->desk->approve((string) $this->cashier->id, '20% off', null, '9876', 'mgr-2', 20.0))
        ->toThrow(ApprovalRefused::class, __('device.approval_not_allowed', ['name' => 'Anika']));
});

it('stops after five wrong PINs, even the right one', function () {
    foreach (range(1, StaffDirectory::MAX_PIN_ATTEMPTS) as $try) {
        expect(fn () => $this->desk->approve((string) $this->cashier->id, 'Drawer', ApprovalDesk::DRAWER, '0000', 'mgr-1'))->toThrow(ApprovalRefused::class);
    }

    expect(fn () => $this->desk->approve((string) $this->cashier->id, 'Drawer', ApprovalDesk::DRAWER, '4321', 'mgr-1'))
        ->toThrow(ApprovalRefused::class, __('device.approval_wait'));
});

it('asks for a name before any PIN is tried', function () {
    expect(fn () => $this->desk->approve((string) $this->cashier->id, 'Drawer', ApprovalDesk::DRAWER, '4321'))
        ->toThrow(ApprovalRefused::class, __('device.approval_choose_name'));
});

describe('opening the drawer without a sale', function () {
    beforeEach(function () {
        $this->kick = new class implements DrawerKick
        {
            public int $kicks = 0;

            public function kick(array $bytes, ?string $printer): bool
            {
                $this->kicks++;

                return true;
            }
        };
        app()->instance(DrawerKick::class, $this->kick);
        $this->shifts = app(ShiftDesk::class);
    });

    it('needs a drawer set up', function () {
        expect(fn () => $this->shifts->openDrawer((string) $this->cashier->id))->toThrow(ShiftRefused::class, __('shift.drawer_off'));
    });

    it('needs the drawer right, or a manager\'s approval, and keeps it in the audit trail', function () {
        Setting::put(CashDrawer::SETTING, 'cash');
        $id = (string) $this->cashier->id;

        expect(fn () => $this->shifts->openDrawer($id))->toThrow(ShiftRefused::class, __('shift.drawer_needs_right'))
            ->and($this->kick->kicks)->toBe(0);

        $approvedBy = $this->desk->approve($id, 'Open the cash drawer', ApprovalDesk::DRAWER, '4321', 'mgr-1');

        expect($this->shifts->openDrawer($id, $approvedBy))->toBeTrue()
            ->and($this->kick->kicks)->toBe(1);

        $entry = AuditLog::query()->sole();

        expect($entry->action)->toBe('drawer_open')
            ->and($entry->user_id)->toBe($id)
            ->and($entry->approved_by)->toBe('mgr-1');

        PosStaff::query()->whereKey($id)->update(['permissions' => json_encode(['drawer'])]);

        expect($this->shifts->openDrawer($id))->toBeTrue()
            ->and(AuditLog::query()->whereNull('approved_by')->where('action', 'drawer_open')->count())->toBe(1);
    });
});
