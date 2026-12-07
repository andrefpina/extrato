<?php

namespace App\Cards\State;

use App\Cards\Contracts\StateStore;
use App\Cards\Exceptions\StateNotSaved;
use Closure;
use InvalidArgumentException;
use RuntimeException;

/**
 * One file per key in a folder only its owner can read.
 */
final readonly class FileStateStore implements StateStore
{
    /**
     * @param  (Closure(string): void)|null  $onUnreadable  told, with a message naming the key and the folder, when a value can't be read
     *
     * @throws StateNotSaved when the folder is missing and can't be made
     */
    public function __construct(private string $directory, private ?Closure $onUnreadable = null)
    {
        if (is_dir($directory)) {
            return;
        }

        // @ because the exception says it, naming the folder.
        if (! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new StateNotSaved(sprintf('Could not create the state folder %s.', $directory));
        }
    }

    /**
     * A value that can't be read counts as none, and $onUnreadable is told.
     */
    public function get(string $key): ?string
    {
        $path = $this->path($key);

        if (! is_file($path)) {
            return null;
        }

        // @ because $onUnreadable is told, with the key and the folder.
        $value = @file_get_contents($path);

        if ($value === false) {
            if ($this->onUnreadable !== null) {
                ($this->onUnreadable)(sprintf('Could not read %s from the state folder %s.', $key, $this->directory));
            }

            return null;
        }

        return $value;
    }

    /**
     * @throws StateNotSaved when the value can't be written to the folder
     */
    public function put(string $key, #[\SensitiveParameter] string $value): void
    {
        $path = $this->path($key);
        $temporary = $this->directory.DIRECTORY_SEPARATOR.'.'.$key.'.'.bin2hex(random_bytes(8));

        // A new file in the folder itself, or none: 'x' never opens a file
        // that is already there, and nothing falls back to another folder.
        // It is created under a umask of 0077, then made 0600 before the
        // value goes in, as a default ACL on the folder would override the
        // umask. So the value is never in a file anyone else can open, even
        // for a moment. The rename then replaces the old file whole, mode
        // included. @ because the exception says as much, naming the folder.
        $umask = umask(0077);

        try {
            $handle = @fopen($temporary, 'x');
        } finally {
            umask($umask);
        }

        if ($handle === false) {
            throw $this->notSaved($key);
        }

        if (! @chmod($temporary, 0600)) {
            @fclose($handle);
            @unlink($temporary);

            throw $this->notSaved($key);
        }

        $written = @fwrite($handle, $value) === strlen($value);

        if (@fclose($handle) && $written && @rename($temporary, $path)) {
            return;
        }

        @unlink($temporary);

        throw $this->notSaved($key);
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
