<?php

namespace App\Actions;

use RuntimeException;

/** Data dah berubah sejak pengguna melihatnya. Mesejnya selamat untuk dipaparkan. */
final class LedgerConflict extends RuntimeException {}
