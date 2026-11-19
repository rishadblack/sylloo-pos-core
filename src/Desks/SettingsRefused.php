<?php

namespace Rishadblack\SyllooPosCore\Desks;

use RuntimeException;

/**
 * The Settings desk refuses: the message is the sentence for the cashier (till.*, in the till's language).
 */
class SettingsRefused extends RuntimeException {}
