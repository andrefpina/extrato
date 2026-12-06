<?php

namespace App\Output;

use InvalidArgumentException;

/**
 * No output format goes by the name asked for.
 */
class UnknownFormat extends InvalidArgumentException {}
