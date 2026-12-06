<?php

namespace App\Cards\Exceptions;

use RuntimeException;

/**
 * The provider answered in a shape the core does not know.
 */
class ProviderResponseChanged extends RuntimeException {}
