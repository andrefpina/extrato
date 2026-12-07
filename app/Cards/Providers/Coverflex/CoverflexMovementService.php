<?php

namespace App\Cards\Providers\Coverflex;

use App\Cards\Exceptions\ProviderResponseChanged;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;

final class CoverflexMovementService extends AbstractCoverflexService
{
    private const array EXCLUDED_SUBCATEGORIES = ['budget_expiration', 'budget_reset', 'budget_removal'];

    /**
     * Fetch every movement in the window, across all pockets, in one unpaged request.
     *
     * @return list<array<mixed>>
     *
     * @throws RequestException
     * @throws ConnectionException
     * @throws ProviderResponseChanged when the answer has no list of movements
     */
    public function fetch(#[\SensitiveParameter] string $token, CarbonInterface $from, CarbonInterface $to): array
    {
        $response = $this->client()
            ->withToken($token)
            ->get('/employee/movements', $this->buildQuery($from, $to));

        $response->throw();

        $movements = $response->json('movements.list');

        if (! is_array($movements)) {
            throw new ProviderResponseChanged('the movements answer has no movement list.');
        }

        $list = [];

        foreach ($movements as $movement) {
            if (! is_array($movement)) {
                throw new ProviderResponseChanged('the movements answer has a movement that is not an object.');
            }

            $list[] = $movement;
        }

        return $list;
    }

    /**
     * Build the query string by hand: the exclusion list must repeat as
     * `filters[subcategory_not_in][]=…` with no index, which http_build_query cannot produce.
     */
    private function buildQuery(CarbonInterface $from, CarbonInterface $to): string
    {
        $parts = [
            'filters[movement_from]='.$from->toDateString(),
            'filters[movement_to]='.$to->toDateString(),
        ];

        foreach (self::EXCLUDED_SUBCATEGORIES as $subcategory) {
            $parts[] = 'filters[subcategory_not_in][]='.$subcategory;
        }

        $parts[] = 'pagination=no';

        return implode('&', $parts);
    }
}
