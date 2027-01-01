<?php

namespace App\Cards;

use InvalidArgumentException;

/**
 * A login waiting for its code, or for its approval in the provider's app.
 * It can be stored and completed in another process, so it never holds the
 * password. Novobanco's holds the cookies of the login under way, so a
 * stored copy needs the care of a session.
 */
final readonly class PendingLogin
{
    /**
     * @param  array<string, string>  $state
     */
    public function __construct(public string $provider, public array $state, public ?string $sentTo = null) {}

    /**
     * @return array{provider: string, state: array<string, string>, sent_to: ?string}
     */
    public function toArray(): array
    {
        return ['provider' => $this->provider, 'state' => $this->state, 'sent_to' => $this->sentTo];
    }

    /**
     * @param  array<mixed>  $data
     *
     * @throws InvalidArgumentException when the array is not one toArray() made
     */
    public static function fromArray(array $data): self
    {
        $provider = $data['provider'] ?? null;
        $state = $data['state'] ?? null;
        $sentTo = $data['sent_to'] ?? null;

        if (! is_string($provider)) {
            throw new InvalidArgumentException('A pending login needs its provider name.');
        }

        if (! is_array($state)) {
            throw new InvalidArgumentException('A pending login needs its state.');
        }

        $strings = [];

        foreach ($state as $key => $value) {
            if (! is_string($key) || ! is_string($value)) {
                throw new InvalidArgumentException('A pending login state maps names to strings.');
            }

            $strings[$key] = $value;
        }

        if ($sentTo !== null && ! is_string($sentTo)) {
            throw new InvalidArgumentException('A pending login says where the code was sent with a string.');
        }

        return new self($provider, $strings, $sentTo);
    }
}
