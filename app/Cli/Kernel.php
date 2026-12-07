<?php

namespace App\Cli;

use Illuminate\Console\Command;
use LaravelZero\Framework\Kernel as LaravelZeroKernel;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Throwable;

/**
 * Laravel Zero's kernel, except that bad usage Symfony's console catches
 * itself, such as a missing argument or an unknown option, exits 2, as the
 * commands' own bad usage does, rather than 1, and that the error which
 * ends a run goes to standard error, so standard output carries only data.
 */
final class Kernel extends LaravelZeroKernel
{
    /** Whether the error that ended the run was bad usage. */
    private bool $badUsage = false;

    public function handle($input, $output = null)
    {
        $status = parent::handle($input, $output);
        $badUsage = $this->badUsage;
        $this->badUsage = false;

        return $badUsage ? Command::INVALID : $status;
    }

    /**
     * The parent's handle() renders here the error that ended the run, then
     * returns 1. It renders to standard output, unless told otherwise.
     */
    protected function renderException($output, Throwable $e)
    {
        $this->badUsage = $e instanceof ExceptionInterface;

        parent::renderException($output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output, $e);
    }
}
