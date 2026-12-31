<?php

namespace App\Enums;

enum AppointmentStatus: string
{
    case Booked = 'booked';
    case Done = 'done';
    case Cancelled = 'cancelled';
    case NoShow = 'no_show';
}
