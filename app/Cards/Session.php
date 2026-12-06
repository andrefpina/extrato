<?php

namespace App\Cards;

final readonly class Session
{
    /**
     * @param  array<string, mixed>  $data  token, jwt or a Guzzle CookieJar, per provider
     */
    public function __construct(public string $provider, public array $data) {}
}
