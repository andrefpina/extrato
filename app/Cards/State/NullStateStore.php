<?php

namespace App\Cards\State;

use App\Cards\Contracts\StateStore;

/**
 * Keeps nothing, so every run starts afresh.
 */
final readonly class NullStateStore implements StateStore
{
    public function get(string $key): ?string
    {
        return null;
    }

    public function put(string $key, #[\SensitiveParameter] string $value): void
    {
        //
    }

    public function forget(string $key): void
    {
        //
    }
}
