<?php

namespace App\Commands\Concerns;

use App\Cards\Exceptions\LoginFailed;
use App\Cards\Exceptions\ProviderResponseChanged;
use App\Cards\Exceptions\ProviderUnderMaintenance;
use App\Cards\ProviderInfo;
use App\Commands\MissingInput;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Throwable;

/**
 * Turns an error that ended a run into one line for standard error. It
 * prints the message only of the exceptions this code writes, which never
 * hold a credential: an HTTP exception's message holds the response body,
 * and an unexpected one's may hold anything.
 */
trait SummarisesErrors
{
    /**
     * Writes a line to standard error, as LogsIn does.
     */
    abstract protected function note(string $line): void;

    protected function summarise(Throwable $e, ProviderInfo $info): string
    {
        return match (true) {
            $e instanceof RequestException => sprintf('%s answered HTTP %d.', $info->label, $e->response->status()),
            $e instanceof ConnectionException => sprintf('Could not reach %s.', $info->label),
            $this->hasOwnMessage($e) => sprintf('%s: %s', $info->label, $e->getMessage()),
            default => sprintf('%s: unexpected error (%s)', $info->label, class_basename($e)),
        };
    }

    /**
     * Ends a run that an error stopped: its summary on standard error and,
     * under -v, the trace of an unexpected one. Returns the exit code.
     *
     * The trace lists each frame's place and function, never its arguments:
     * a string argument may be a card number or a username, and PHP prints
     * part of it unless zend.exception_ignore_args is on, which the ini of
     * the release image doesn't set.
     */
    protected function failed(Throwable $e, ProviderInfo $info): int
    {
        $this->note($this->summarise($e, $info));

        if ($this->output->isVerbose() && ! $this->isExpected($e)) {
            $this->note(sprintf('at %s:%d', $e->getFile(), $e->getLine()));

            foreach ($e->getTrace() as $i => $frame) {
                $this->note(sprintf(
                    '#%d %s %s%s%s()',
                    $i,
                    isset($frame['file']) ? $frame['file'].':'.($frame['line'] ?? 0) : '[internal function]',
                    $frame['class'] ?? '',
                    $frame['type'] ?? '',
                    $frame['function'],
                ));
            }
        }

        return self::FAILURE;
    }

    private function hasOwnMessage(Throwable $e): bool
    {
        return $e instanceof LoginFailed
            || $e instanceof ProviderResponseChanged
            || $e instanceof ProviderUnderMaintenance
            || $e instanceof MissingInput;
    }

    private function isExpected(Throwable $e): bool
    {
        return $e instanceof RequestException || $e instanceof ConnectionException || $this->hasOwnMessage($e);
    }
}
