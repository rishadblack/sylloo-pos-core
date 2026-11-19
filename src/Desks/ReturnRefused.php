<?php

namespace Rishadblack\SyllooPosCore\Desks;

use RuntimeException;

/**
 * A return the desk will not find or save (no such receipt, nothing chosen, no reason, no open shift): the message is
 * the sentence the cashier sees.
 */
class ReturnRefused extends RuntimeException {}
