<?php

namespace App\Cards\Providers\Novobanco;

use App\Cards\DateRange;
use App\Cards\Exceptions\ProviderResponseChanged;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Reads the cards and the credit card movements of a Novobanco session.
 * Each request is sent once and redirects are never followed. Messages
 * name what is wrong, and never quote the answer.
 */
final class NovobancoMovementService extends AbstractNovobancoService
{
    private const int PAGE_SIZE = 20;

    private const int MAX_PAGES = 25;

    /**
     * Every card of the session, with its id and, when Novobanco gives it
     * as text, its masked number.
     *
     * @return non-empty-list<array{id: string, number: ?string}>
     *
     * @throws ProviderResponseChanged when the list is blocked, empty, or holds a card without an id
     * @throws ConnectionException
     */
    public function cards(#[\SensitiveParameter] CookieJar $jar): array
    {
        $response = $this->json($jar, $this->pageUrl('/web/ocp/cartoesconsultas/nbo-area-cartoes/menu'))
            ->get('/web/ocb/cartoesconsultas/area-cartoes/cartoes');

        if ($this->isBlocked($response)) {
            throw new ProviderResponseChanged('the card list request was blocked.');
        }

        $cards = $response->status() === 200 ? $response->json('data.cartoes') : null;

        if (! is_array($cards) || ! array_is_list($cards) || $cards === []) {
            throw new ProviderResponseChanged('the card list changed.');
        }

        $list = [];

        foreach ($cards as $card) {
            $id = is_array($card) ? ($card['uniqueId'] ?? null) : null;

            if (! is_array($card) || ! is_string($id) || $id === '') {
                throw new ProviderResponseChanged('the card list changed.');
            }

            $number = $card['numeroCartao'] ?? null;
            $list[] = ['id' => $id, 'number' => is_string($number) ? $number : null];
        }

        return $list;
    }

    /**
     * Pages through the card's movements, newest statement first, as the
     * bank's page does: until a cursor is null, absent or 0, or every row
     * of a page is dated before $from, as rows are grouped by statement and
     * not sorted by date. A page with comSCA true says the next one needs a
     * second approval in the app: its rows are kept and, when the listing
     * would go on, it stops there, as that approval is never asked for.
     *
     * @throws ProviderResponseChanged
     * @throws ConnectionException
     */
    public function fetch(#[\SensitiveParameter] CookieJar $jar, string $cardId, CarbonInterface $from): NovobancoMovements
    {
        $referer = $this->pageUrl('/web/ocp/cartoesconsultas/nbo-movimentos-pendentes/?uniqueId='.rawurlencode($cardId));
        $firstDay = CarbonImmutable::instance($from)->setTimezone(DateRange::TIMEZONE)->toDateString();
        $cursor = [0, 0];
        $seenCursors = [];
        $rows = [];
        $lastPageNewestDay = null;

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $data = $this->page($this->json($jar, $referer)->post('/web/ocb/cartoesconsultas/movimentos-cartao-credito', [
                'comSCA' => false,
                'numExtPaginacao' => $cursor[0],
                'numMovPaginacao' => $cursor[1],
                'numMovimentos' => self::PAGE_SIZE,
                'uniqueId' => $cardId,
                'indicadorTransacoes' => $page === 1,
            ]));

            $nextNeedsApproval = ($data['comSCA'] ?? null) === true;
            $cursor = $this->nextCursor($data);
            $pageRows = $this->rows($data, $nextNeedsApproval);
            $newestDay = $pageRows === [] ? null : max(array_map($this->dateOf(...), $pageRows));

            array_push($rows, ...$pageRows);
            $lastPageNewestDay = $newestDay ?? $lastPageNewestDay;

            if ($cursor === null || ($newestDay !== null && $newestDay->toDateString() < $firstDay)) {
                return new NovobancoMovements($rows, stoppedForApproval: false, lastPageNewestDay: $lastPageNewestDay);
            }

            if ($nextNeedsApproval) {
                if ($rows === []) {
                    throw new ProviderResponseChanged('a second approval in the app is needed before any movement is listed.');
                }

                return new NovobancoMovements($rows, stoppedForApproval: true, lastPageNewestDay: $lastPageNewestDay);
            }

            $key = implode(':', $cursor);

            if (isset($seenCursors[$key])) {
                throw new ProviderResponseChanged('the movements repeated a page.');
            }

            $seenCursors[$key] = true;
        }

        throw new ProviderResponseChanged('the movements did not end within '.self::MAX_PAGES.' pages.');
    }

    /**
     * The Lisbon day of a movement, from a dataMovimento such as
     * 2026-12-05T00:00:00, which has no timezone.
     *
     * @param  array<mixed>  $row
     *
     * @throws ProviderResponseChanged when it is not a real day written so
     */
    public function dateOf(array $row): CarbonImmutable
    {
        $value = $row['dataMovimento'] ?? null;

        if (
            ! is_string($value)
            || preg_match('/\A((\d{4})-(\d{2})-(\d{2}))T\d{2}:\d{2}:\d{2}\z/', $value, $match) !== 1
            || ! checkdate((int) $match[3], (int) $match[4], (int) $match[2])
        ) {
            throw new ProviderResponseChanged('a movement has no readable date.');
        }

        return CarbonImmutable::parse($match[1], DateRange::TIMEZONE);
    }

    /**
     * The browser client for the JSON calls of the card pages.
     */
    private function json(#[\SensitiveParameter] CookieJar $jar, string $referer): PendingRequest
    {
        return $this->referred($jar, $referer)
            ->acceptJson()
            ->withHeaders(['X-Security-Request' => 'required', 'x-nb-oc-channel' => '1.2']);
    }

    /**
     * The data of a movements page, unless Novobanco blocked it or
     * answered with something else.
     *
     * @return array<mixed>
     *
     * @throws ProviderResponseChanged
     */
    private function page(Response $response): array
    {
        if ($this->isBlocked($response)) {
            throw new ProviderResponseChanged('the movements request was blocked.');
        }

        $data = $response->status() === 200 ? $response->json('data') : null;

        if (! is_array($data)) {
            throw new ProviderResponseChanged('the movements changed.');
        }

        return $data;
    }

    /**
     * The rows of a page, which must be a list of objects. A page whose
     * next one needs a second approval may come without any.
     *
     * @param  array<mixed>  $data
     * @return list<array<mixed>>
     *
     * @throws ProviderResponseChanged
     */
    private function rows(array $data, bool $nextNeedsApproval): array
    {
        $rows = $data['movimentos'] ?? null;

        if ($rows === null && $nextNeedsApproval) {
            return [];
        }

        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new ProviderResponseChanged('the movements changed.');
        }

        $objects = [];

        foreach ($rows as $row) {
            if (! is_array($row) || array_is_list($row)) {
                throw new ProviderResponseChanged('the movements changed.');
            }

            $objects[] = $row;
        }

        return $objects;
    }

    /**
     * The cursor of the next page, or null when the listing ended: as on
     * the bank's page, only two cursors that are not 0 load more.
     *
     * @param  array<mixed>  $data
     * @return array{int, int}|null
     *
     * @throws ProviderResponseChanged when a cursor is not a whole number
     */
    private function nextCursor(array $data): ?array
    {
        $statement = $data['numExtPaginacao'] ?? null;
        $movement = $data['numMovPaginacao'] ?? null;

        if (($statement !== null && ! is_int($statement)) || ($movement !== null && ! is_int($movement))) {
            throw new ProviderResponseChanged('the movements changed.');
        }

        if (! $statement || ! $movement) {
            return null;
        }

        return [$statement, $movement];
    }
}
