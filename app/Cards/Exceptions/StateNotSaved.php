<?php

namespace App\Cards\Exceptions;

use RuntimeException;

/**
 * The state store could not make its folder, or keep a value in it. The
 * message names the folder, never the value.
 */
class StateNotSaved extends RuntimeException {}
