<?php

namespace App\Cards\Contracts;

/**
 * What the core keeps between runs, such as a remembered-device token.
 */
interface StateStore
{
    public function get(string $key): ?string;

    public function put(string $key, #[\SensitiveParameter] string $value): void;

    public function forget(string $key): void;
}
