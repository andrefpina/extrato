<?php

namespace App\Cards\Exceptions;

/**
 * The provider wants the password changed before it lets anyone in.
 */
class PasswordExpired extends LoginFailed {}
