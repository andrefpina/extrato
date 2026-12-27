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

    /** Every login is approved in the provider's own app, and there is no code. */
    case AppApproval = 'no, approve in the app';
}
