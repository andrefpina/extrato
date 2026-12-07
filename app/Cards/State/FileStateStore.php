<?php

namespace App\Cards\State;

use App\Cards\Contracts\StateStore;
use App\Cards\Exceptions\StateNotSaved;
use InvalidArgumentException;
use RuntimeException;

/**
 * One file per key in a folder only its owner can read.
 */
final readonly class FileStateStore implements StateStore
{
    /**
     * @throws StateNotSaved when the folder is missing and can't be made
     */
    public function __construct(private string $directory)
    {
        if (is_dir($directory)) {
            return;
        }

        // @ because the exception says it, naming the folder.
        if (! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new StateNotSaved(sprintf('Could not create the state folder %s.', $directory));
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

    /**
     * @throws StateNotSaved when the value can't be written to the folder
     */
    public function put(string $key, #[\SensitiveParameter] string $value): void
    {
        $path = $this->path($key);

        // tempnam() creates the file with mode 0600, so the value is never
        // in a file anyone else can open, even for a moment. The rename
        // then replaces the old file whole, mode included.
        //
        // When it can't create the file in the folder, tempnam() creates it
        // in the system's temporary folder instead, with a notice. The
        // notice is silenced, as the exception says as much, and such a file
        // is refused before the value goes in. tempnam() gives the folder's
        // real path, hence realpath().
        $temporary = @tempnam($this->directory, ".{$key}.");

        if ($temporary === false) {
            throw $this->notSaved($key);
        }

        try {
            if (
                dirname($temporary) !== realpath($this->directory)
                || @file_put_contents($temporary, $value) === false
                || ! @rename($temporary, $path)
            ) {
                throw $this->notSaved($key);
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

    private function notSaved(string $key): StateNotSaved
    {
        return new StateNotSaved(sprintf('Could not write %s to the state folder %s.', $key, $this->directory));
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
