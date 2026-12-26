<?php

namespace Rishadblack\SyllooPosCore\Desks;

use Rishadblack\SyllooPosCore\Models\PosStaff;
use Rishadblack\SyllooPosCore\Models\User;
use Rishadblack\SyllooPosCore\Services\AuditTrail;
use Rishadblack\SyllooPosCore\Services\StaffDirectory;

/**
 * Manager approval as plain values (android-pos-plan.md §5.1, §6.4): the rules of the PC till's `WithManagerApproval`.
 * A cashier does alone what their rights allow (or a discount up to their own limit); anything more needs a manager,
 * chosen by name, then their PIN, checked here on the till against the staff list ({@see StaffDirectory}), offline
 * too, with a wait after five wrong PINs that grows (ApprovalLockout). A refused PIN is kept in the audit trail
 * (`approval_refused`); the approved work itself names its approver in its own audit entry, as on the PC. A face sends
 * the cashier's user id and what the manager typed, and gets the approver's id or the {@see ApprovalRefused} sentence.
 * It names no screen and no platform.
 */
class ApprovalDesk
{
    /** Change a line's price (WithTerminalItems::changeLine()). */
    public const PRICE_CHANGE = 'price_override';

    /** Clear an order, take a line off the kitchen order (Terminal::clearOrder(), WithTerminalKitchen). */
    public const VOID = 'void';

    /** Refund without a receipt (WithTerminalReturn). */
    public const REFUND = 'refund';

    /** Open the drawer, take cash out, close another cashier's shift (WithTerminalShift). */
    public const DRAWER = 'drawer';

    /** Leave a customer owing more than their credit limit (WithCustomerCredit). */
    public const CREDIT_LIMIT = 'credit_limit';

    /** Move or join a bill someone else opened (WithTerminalTables). */
    public const TABLE_TRANSFER = 'table_transfer';

    /** Change the till's settings (Settings). */
    public const SETTINGS = 'settings';

    public function __construct(protected StaffDirectory $staff) {}

    /**
     * Whether the cashier may do it alone: the right (none needed when null), or with $discountPercent a discount
     * that large (their own limit; no limit sent means none).
     */
    public function cashierMay(?string $cashierId, ?string $right, ?float $discountPercent = null): bool
    {
        $cashier = blank($cashierId) ? null : User::query()->find($cashierId);

        return $cashier !== null && $this->staff->cashierMay($right, $discountPercent, $cashier);
    }

    /**
     * The name tiles: who has a PIN on this till and the right (anyone who may approve when it is a discount, as the
     * PC lists them; their own limit is checked with the PIN).
     *
     * @return list<array{id: string, name: string}>
     */
    public function approvers(?string $right, ?float $discountPercent = null): array
    {
        return $this->staff->approvers($discountPercent === null ? $right : null)
            ->map(fn (PosStaff $staff) => ['id' => (string) $staff->id, 'name' => (string) $staff->name])
            ->values()
            ->all();
    }

    /**
     * The manager chose their name and typed their PIN: the id of the staff member who approves. A wrong PIN, a PIN
     * whose owner may not approve this, or too many tries refuse with the sentence and are kept in the audit trail.
     *
     * @throws ApprovalRefused
     */
    public function approve(?string $cashierId, string $title, ?string $right, string $pin, ?string $staffId = null, ?float $discountPercent = null, ?string $orderCode = null): string
    {
        $result = $this->staff->approverForPin(trim($pin), $right, $discountPercent, filled($staffId) ? $staffId : null);

        if ($result['problem'] !== null || $result['staff'] === null) {
            $problem = (string) ($result['problem'] ?? __('device.approval_unknown_pin'));
            AuditTrail::record('approval_refused', ['title' => $title, 'problem' => $problem], orderCode: $orderCode, userId: $cashierId);

            throw new ApprovalRefused($problem);
        }

        return (string) $result['staff']->id;
    }
}
