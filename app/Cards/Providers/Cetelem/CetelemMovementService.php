<?php

namespace App\Cards\Providers\Cetelem;

use App\Cards\Exceptions\ProviderResponseChanged;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;

final class CetelemMovementService extends AbstractCetelemService
{
    /**
     * Read the movements of one contract, newest first, until a page reaches back past the window start.
     *
     * @return list<mixed>
     *
     * @throws ProviderResponseChanged
     * @throws RequestException|ConnectionException
     */
    public function fetch(#[\SensitiveParameter] string $jwt, string $contractNumber, CarbonInterface $from): array
    {
        $movements = [];
        $page = 1;

        do {
            $response = $this->api($jwt)->get("/api/contract/{$contractNumber}/movements/{$page}");

            $response->throw();

            $pageMovements = $response->json('movements');

            if (! is_array($pageMovements)) {
                throw new ProviderResponseChanged('a movements page has no movement list.');
            }

            array_push($movements, ...array_values($pageMovements));

            $reachedWindowStart = $this->oldestTimestampMs($pageMovements) < $from->getTimestampMs();
            $pages = $response->json('pages', 1);
            $page++;
        } while ($pageMovements !== [] && ! $reachedWindowStart && $page <= (is_numeric($pages) ? (int) $pages : 1));

        return $movements;
    }

    /**
     * @param  array<array-key, mixed>  $movements
     */
    private function oldestTimestampMs(array $movements): float
    {
        $timestamps = [];

        foreach ($movements as $movement) {
            if (is_array($movement) && is_numeric($movement['transactionDate'] ?? null)) {
                $timestamps[] = (float) $movement['transactionDate'];
            }
        }

        return $timestamps === [] ? INF : min($timestamps);
    }
}
