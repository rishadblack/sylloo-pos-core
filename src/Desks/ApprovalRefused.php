<?php

namespace Rishadblack\SyllooPosCore\Desks;

use RuntimeException;

/**
 * The Approval desk refuses a manager's PIN: the message is the sentence for the cashier (device.approval_*, in the
 * till's language).
 */
class ApprovalRefused extends RuntimeException {}
