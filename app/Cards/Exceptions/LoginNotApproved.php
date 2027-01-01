<?php

namespace App\Cards\Exceptions;

/**
 * The login was not approved in the provider's app: it was refused, it
 * expired or failed, or no one answered in time.
 */
class LoginNotApproved extends LoginFailed {}
