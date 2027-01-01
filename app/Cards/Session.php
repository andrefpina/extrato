<?php

namespace App\Cards;

final readonly class Session
{
    /**
     * @param  array<string, mixed>  $data  the token the provider answered the login with, as a string under token for Coverflex and Universo or jwt for Cetelem, or the cookie jar under cookies for Novobanco; empty for the demo
     * @param  list<string>  $warnings  what went wrong without stopping the login, such as a device token that could not be kept; written in code, never holding a credential
     */
    public function __construct(public string $provider, public array $data, public array $warnings = []) {}
}
