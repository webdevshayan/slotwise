<?php

namespace App\Exceptions;

use App\Enums\AppointmentStatus;
use Exception;

/**
 * Illegal appointment lifecycle transition (contracts/booking.md state
 * machine): terminal states accept no further changes. Rendered as a
 * friendly 422 TRANSITION_INVALID; no audit row is written for it.
 */
final class TransitionInvalidException extends Exception
{
    public static function from(AppointmentStatus $from, AppointmentStatus $to): self
    {
        return new self(sprintf(
            "An appointment that is '%s' cannot become '%s'.",
            $from->value,
            $to->value,
        ));
    }
}
