<?php

namespace App\Import;

use RuntimeException;

/** The PDF is locked, and the password is missing or wrong. */
final class PdfPassword extends RuntimeException {}
