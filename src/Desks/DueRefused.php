<?php

namespace Rishadblack\SyllooPosCore\Desks;

use RuntimeException;

/**
 * The Due desk refuses a payment of old dues: the message is the sentence for the cashier (till.*).
 */
class DueRefused extends RuntimeException {}
