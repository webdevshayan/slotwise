<?php

namespace App\Enums;

enum AppointmentSource: string
{
    case Public = 'public';
    case Dashboard = 'dashboard';
    case System = 'system';
}
