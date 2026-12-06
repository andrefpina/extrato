<?php

namespace App\Output;

use InvalidArgumentException;

/**
 * The intl extension has no data for the locale asked for.
 */
class UnknownLocale extends InvalidArgumentException {}
