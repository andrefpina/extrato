<?php

namespace App\Cards;

final readonly class Session
{
    /**
     * @param  array<string, mixed>  $data  token, jwt or a Guzzle CookieJar, per provider
     * @param  list<string>  $warnings  what went wrong without stopping the login, such as a device token that could not be kept; written in code, never holding a credential
     */
    public function __construct(public string $provider, public array $data, public array $warnings = []) {}
}
