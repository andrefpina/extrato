<?php

namespace App\Cards\Providers\Coverflex;

use App\Cards\Exceptions\ProviderResponseChanged;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;

final class CoverflexMovementService extends AbstractCoverflexService
{
    /**
     * Fetch the pocket's operations executed from $from until $to, in one
     * unpaged request. Coverflex reads both as instants, so they go in UTC.
     *
     * @return list<array<mixed>>
     *
     * @throws RequestException
     * @throws ConnectionException
     * @throws ProviderResponseChanged when the answer has no list of operations, or counts more than it lists
     */
    public function fetch(#[\SensitiveParameter] string $token, string $pocketId, CarbonInterface $from, CarbonInterface $to): array
    {
        // The pocket id goes as one plain value: as a list, filters[pocket_id_in][], it matches nothing.
        $response = $this->client()
            ->withToken($token)
            ->get('/employee/operations', [
                'filters' => [
                    'executed_from' => $from->toIso8601ZuluString(),
                    'executed_to' => $to->toIso8601ZuluString(),
                    'pocket_id_in' => $pocketId,
                ],
                'pagination' => 'no',
            ]);

        $response->throw();

        $operations = $response->json('operations.list');

        if (! is_array($operations)) {
            throw new ProviderResponseChanged('the operations answer has no operation list.');
        }

        $list = [];

        foreach ($operations as $operation) {
            if (! is_array($operation)) {
                throw new ProviderResponseChanged('the operations answer has an operation that is not an object.');
            }

            $list[] = $operation;
        }

        // Exporting part of the range, with nothing to say so, is worse than stopping.
        $total = $response->json('operations.total_results');

        if (is_int($total) && $total > count($list)) {
            throw new ProviderResponseChanged(sprintf('the operations answer lists %d of its %d operations.', count($list), $total));
        }

        return $list;
    }
}
