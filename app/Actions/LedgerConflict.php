<?php

namespace App\Actions;

use RuntimeException;

/** The data changed after the user saw it. The message is safe to display. */
final class LedgerConflict extends RuntimeException {}
