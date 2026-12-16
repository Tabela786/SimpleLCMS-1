<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A letter action the member of staff can correct (already sent, no email,
 * wrong file). Shown as a flash message, not a server error.
 */
class LetterActionException extends RuntimeException {}
