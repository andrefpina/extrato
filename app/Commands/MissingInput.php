<?php

namespace App\Commands;

use RuntimeException;

/**
 * A login needs something the environment does not give, and there is no
 * terminal to ask for it.
 */
final class MissingInput extends RuntimeException
{
    /**
     * @param  non-empty-list<string>  $variables  e.g. ['CETELEM_PASSWORD']
     */
    public static function credentials(array $variables): self
    {
        return new self(sprintf(
            'Set %s, or run with a terminal (docker run -it …) to type %s.',
            implode(' and ', $variables),
            count($variables) === 1 ? 'it' : 'them',
        ));
    }

    public static function code(string $provider): self
    {
        return new self(sprintf('%s sent a code; run with a terminal (docker run -it …) to type it.', $provider));
    }
}
