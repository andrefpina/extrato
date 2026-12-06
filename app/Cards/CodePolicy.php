<?php

namespace App\Cards;

/**
 * When a provider asks for a code at login.
 */
enum CodePolicy: string
{
    case Never = 'never';
    case EveryLogin = 'every login';
    case UntilDeviceRemembered = 'until the device is remembered';
}
