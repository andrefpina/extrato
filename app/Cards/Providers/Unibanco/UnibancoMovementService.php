<?php

namespace App\Cards\Providers\Unibanco;

use App\Cards\Exceptions\ProviderResponseChanged;
use Carbon\CarbonInterface;
use GuzzleHttp\Cookie\CookieJar;

final class UnibancoMovementService extends AbstractUnibancoService
{
    public function __construct(private readonly UnibancoPageParser $parser) {}

    public function cardId(#[\SensitiveParameter] CookieJar $jar): string
    {
        $response = $this->browser($jar)->get('/area-cliente');

        if ($response->status() !== 200) {
            throw new ProviderResponseChanged("the client area answered HTTP {$response->status()}.");
        }

        return $this->parser->cardId($response->body());
    }

    /**
     * Search the whole window in one call; the site has no paging.
     *
     * @return list<array<string, string>>
     */
    public function fetch(#[\SensitiveParameter] CookieJar $jar, string $cardId, CarbonInterface $from, CarbonInterface $to): array
    {
        $response = $this->browser($jar)->get('/SearchMovements/DoSearch', [
            'value' => $cardId,
            'dateMax' => $to->format('Y-m-d'),
            'dateMin' => $from->format('Y-m-d'),
            'keywordFilter' => '',
        ]);

        if ($response->status() !== 200) {
            throw new ProviderResponseChanged("the movements search answered HTTP {$response->status()}.");
        }

        return $this->parser->movements($response->body());
    }
}
