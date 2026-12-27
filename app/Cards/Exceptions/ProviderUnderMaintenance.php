<?php

namespace App\Cards\Exceptions;

use RuntimeException;

/**
 * The provider says it is down for maintenance. It is not a refused login:
 * the same credentials should work once the provider is back.
 */
class ProviderUnderMaintenance extends RuntimeException {}
