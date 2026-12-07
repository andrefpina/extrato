<?php

namespace App\Cards\Providers\Universo;

use App\Cards\Exceptions\ProviderResponseChanged;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;

final class UniversoMovementService extends AbstractUniversoService
{
    /**
     * Search one account over the window. The search pages its results but its paging parameters are unknown,
     * so a window that comes back as several pages is split in two and each half searched again; a single day
     * that still spans several pages fails the run rather than dropping movements.
     *
     * @return list<array<mixed>>
     *
     * @throws ProviderResponseChanged
     * @throws RequestException|ConnectionException
     */
    public function fetch(#[\SensitiveParameter] string $token, string $accountNumber, CarbonInterface $from, CarbonInterface $to): array
    {
        [$rows, $pageCount] = $this->search($token, $accountNumber, $from, $to);

        if ($pageCount <= 1) {
            return $rows;
        }

        $days = (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay());

        if ($days < 1) {
            throw new ProviderResponseChanged('the transaction search returned more than one page for a single day.');
        }

        $middle = $from->copy()->startOfDay()->addDays(intdiv($days, 2));

        return [
            ...$this->fetch($token, $accountNumber, $from, $middle),
            ...$this->fetch($token, $accountNumber, $middle->copy()->addDay(), $to),
        ];
    }

    /**
     * One search call: its rows and the number of pages it reports.
     *
     * @return array{0: list<array<mixed>>, 1: int}
     *
     * @throws ProviderResponseChanged
     * @throws RequestException|ConnectionException
     */
    private function search(#[\SensitiveParameter] string $token, string $accountNumber, CarbonInterface $from, CarbonInterface $to): array
    {
        $response = $this->client()
            ->withToken($token)
            ->withQueryParameters([
                'dateFrom' => $from->format('Ymd'),
                'dateTo' => $to->format('Ymd'),
                'category' => '',
            ])
            ->post('/api/v1/transactions/search', ['accounts' => [$accountNumber]]);

        $response->throw();

        $data = $response->json('data');

        if (! is_array($data)) {
            throw new ProviderResponseChanged('the transaction search answered without data.');
        }

        $rows = [];

        foreach ($data as $row) {
            if (! is_array($row)) {
                throw new ProviderResponseChanged('the transaction search answered with a movement that is not an object.');
            }

            $rows[] = $row;
        }

        $pageCount = $response->json('pageCount', 1);

        return [$rows, is_numeric($pageCount) ? (int) $pageCount : 1];
    }
}
