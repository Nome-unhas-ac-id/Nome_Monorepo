<?php

namespace App\Enums;

enum AttendeeSource: string
{
    case SigapSync = 'sigap_sync';
    case Manual = 'manual';
}