<?php

namespace App\Exceptions;

use Exception;

/**
 * Layer-3 booking defense outcome (contracts/booking.md): the composite
 * unique index rejected the insert. Rendered as a friendly 422 SLOT_TAKEN —
 * never a 500 — regardless of which layer surfaced the conflict.
 */
final class SlotTakenException extends Exception
{
    public static function slotTaken(): self
    {
        return new self('That slot was just taken — pick another.');
    }
}
