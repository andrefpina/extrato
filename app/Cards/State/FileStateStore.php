<?php

namespace App\Cards\State;

use App\Cards\Contracts\StateStore;
use InvalidArgumentException;
use RuntimeException;

/**
 * One file per key in a folder only its owner can read.
 */
final readonly class FileStateStore implements StateStore
{
    public function __construct(private string $directory)
    {
        if (is_dir($directory)) {
            return;
        }

        if (! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException(sprintf('Could not create the state folder %s.', $directory));
        }
    }

    public function get(string $key): ?string
    {
        $path = $this->path($key);

        if (! is_file($path)) {
            return null;
        }

        $value = file_get_contents($path);

        if ($value === false) {
            throw new RuntimeException(sprintf('Could not read %s.', $path));
        }

        return $value;
    }

    public function put(string $key, #[\SensitiveParameter] string $value): void
    {
        $path = $this->path($key);

        // tempnam() creates the file with mode 0600, so the value is never
        // in a file anyone else can open, even for a moment. The rename
        // then replaces the old file whole, mode included.
        $temporary = tempnam($this->directory, ".{$key}.");

        if ($temporary === false) {
            throw new RuntimeException(sprintf('Could not write %s.', $path));
        }

        try {
            if (file_put_contents($temporary, $value) === false || ! rename($temporary, $path)) {
                throw new RuntimeException(sprintf('Could not write %s.', $path));
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    public function forget(string $key): void
    {
        $path = $this->path($key);

        if (is_file($path) && ! unlink($path)) {
            throw new RuntimeException(sprintf('Could not delete %s.', $path));
        }
    }

    /**
     * @throws InvalidArgumentException when $key is not a plain file name
     */
    private function path(string $key): string
    {
        if (preg_match('/\A[a-z0-9._-]+\z/', $key) !== 1 || $key === '.' || $key === '..') {
            throw new InvalidArgumentException(sprintf('State keys are lower-case letters, digits, ".", "_" and "-", not "%s".', $key));
        }

        return $this->directory.DIRECTORY_SEPARATOR.$key;
    }
}
