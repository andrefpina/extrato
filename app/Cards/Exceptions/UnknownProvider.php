<?php

namespace App\Cards\Exceptions;

use RuntimeException;

/**
 * No provider is registered under the name asked for.
 */
class UnknownProvider extends RuntimeException {}
