<?php

namespace App\Cards;

final readonly class Credentials
{
    public function __construct(public string $username, #[\SensitiveParameter] public string $password) {}

    /**
     * For providers that need no credentials.
     */
    public static function none(): self
    {
        return new self('', '');
    }

    /**
     * @return array{username: string, password: string}
     */
    public function __debugInfo(): array
    {
        return ['username' => $this->username, 'password' => '***'];
    }
}
