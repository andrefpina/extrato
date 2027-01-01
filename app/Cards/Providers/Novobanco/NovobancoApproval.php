<?php

namespace App\Cards\Providers\Novobanco;

/**
 * The `Estado` of an approval in the Novobanco app, as the push handler
 * reports it.
 */
enum NovobancoApproval: int
{
    case Pending = 1;
    case Refused = 2;
    case Approved = 3;
    case Expired = 4;
    case Failed = 5;
}
