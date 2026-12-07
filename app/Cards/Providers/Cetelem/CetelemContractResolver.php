<?php

namespace App\Cards\Providers\Cetelem;

use App\Cards\Exceptions\ProviderResponseChanged;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;

final class CetelemContractResolver extends AbstractCetelemService
{
    /**
     * Discover the contract of every card, with the name Cetelem gives the card.
     *
     * @return array<int|string, string> Cetelem contract number => insignia;
     *                                   PHP turns a key of digits alone into an int
     *
     * @throws ProviderResponseChanged
     * @throws RequestException|ConnectionException
     */
    public function resolve(#[\SensitiveParameter] string $jwt): array
    {
        $response = $this->api($jwt)->get('/api/contract/cards');

        $response->throw();

        $contracts = [];

        foreach ((array) $response->json() as $card) {
            $number = is_array($card) ? ($card['contractNumber'] ?? null) : null;

            if (! is_array($card) || ! ((is_string($number) && $number !== '') || is_int($number))) {
                continue;
            }

            $contracts[(string) $number] ??= $this->text($card['insignia'] ?? null)
                ?? $this->text($card['prodAlpha'] ?? null)
                ?? 'Cetelem';
        }

        if ($contracts === []) {
            throw new ProviderResponseChanged('no card contract was found.');
        }

        return $contracts;
    }

    /**
     * The value, when it is text that is not blank.
     */
    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
