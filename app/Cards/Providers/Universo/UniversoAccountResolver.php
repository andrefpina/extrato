<?php

namespace App\Cards\Providers\Universo;

use App\Cards\Exceptions\ProviderResponseChanged;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;

final class UniversoAccountResolver extends AbstractUniversoService
{
    private const string PRODUCT = 'UniversoCard';

    /**
     * Discover the accounts of the active Universo cards, with the type of each.
     *
     * @return array<int|string, string> Universo account number => account type (CREDIT, DEBIT, ...);
     *                                   PHP turns a key of digits alone into an int
     *
     * @throws ProviderResponseChanged
     * @throws RequestException|ConnectionException
     */
    public function resolve(#[\SensitiveParameter] string $token): array
    {
        $accounts = [];

        foreach ($this->accountNumbers($token) as $accountNumber) {
            $accounts[$accountNumber] = $this->accountType($token, $accountNumber);
        }

        return $accounts;
    }

    /**
     * @return list<string>
     *
     * @throws ProviderResponseChanged when no active card has an account
     * @throws RequestException|ConnectionException
     */
    private function accountNumbers(#[\SensitiveParameter] string $token): array
    {
        $response = $this->client()->withToken($token)->get('/api/v1/subscriptions');

        $response->throw();

        $numbers = [];

        foreach ((array) $response->json('data', []) as $subscription) {
            if (! is_array($subscription) || ($subscription['product'] ?? null) !== self::PRODUCT || ($subscription['isActive'] ?? null) !== true) {
                continue;
            }

            foreach ((array) ($subscription['items'] ?? []) as $item) {
                $value = is_array($item) && ($item['key'] ?? null) === 'ACCOUNT' ? ($item['value'] ?? null) : null;

                if ((is_string($value) && trim($value) !== '') || is_int($value)) {
                    $numbers[] = (string) $value;
                }
            }
        }

        if ($numbers === []) {
            throw new ProviderResponseChanged('no active card account was found.');
        }

        return array_values(array_unique($numbers));
    }

    /**
     * @throws ProviderResponseChanged when the details cannot be fetched or have no account type
     * @throws RequestException
     */
    private function accountType(#[\SensitiveParameter] string $token, string $accountNumber): string
    {
        try {
            $response = $this->client()
                ->withToken($token)
                ->get("/api/v1/customers/wallet/mpts/accounts/{$accountNumber}/details");
        } catch (ConnectionException) {
            // The connection error names the URL, which holds the account number, so it is not chained.
            throw new ProviderResponseChanged('the account details could not be fetched.');
        }

        $response->throw();

        $type = $response->json('data.accounts.0.accountType');

        if (! is_string($type) || $type === '') {
            throw new ProviderResponseChanged('the account details have no account type.');
        }

        return $type;
    }
}
