<?php

use App\Cards\Exceptions\ProviderResponseChanged;
use App\Cards\Providers\Coverflex\CoverflexMovementService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function () {
    config()->set('extrato.providers.coverflex.base_url', 'https://menhir-api.coverflex.com/api');

    /**
     * Serves the body as Coverflex's operations answer and fetches the
     * operations of a pocket for July and August 2026.
     *
     * @param  array<array-key, mixed>  $body
     * @return list<array<mixed>>
     */
    $this->fetch = function (array $body, int $status = 200): array {
        Http::fake(['https://menhir-api.coverflex.com/api/employee/operations*' => Http::response($body, $status)]);

        return app(CoverflexMovementService::class)->fetch(
            'token-123',
            'pocket-meal',
            CarbonImmutable::parse('2026-07-01', 'Europe/Lisbon'),
            CarbonImmutable::parse('2026-09-01', 'Europe/Lisbon'),
        );
    };
});

/**
 * An operations answer as Coverflex gives it unpaged: every operation in
 * one page.
 *
 * @param  list<mixed>  $list
 * @param  array<string, mixed>  $overrides
 * @return array{operations: array<string, mixed>}
 */
function coverflexOperationsAnswer(array $list, array $overrides = []): array
{
    return ['operations' => array_replace([
        'list' => $list,
        'total_pages' => 1,
        'total_results' => count($list),
        'current_page' => 1,
        'results_per_page' => count($list),
        'has_older' => false,
    ], $overrides)];
}

it('returns the operations Coverflex lists', function () {
    $operations = ($this->fetch)(coverflexOperationsAnswer([
        ['id' => 'a', 'merchant_name' => 'Café Sintético'],
        ['id' => 'b', 'merchant_name' => 'Cantina Sintética'],
    ]));

    expect($operations)->toBe([
        ['id' => 'a', 'merchant_name' => 'Café Sintético'],
        ['id' => 'b', 'merchant_name' => 'Cantina Sintética'],
    ]);
});

it('returns no operations for an empty list', function () {
    expect(($this->fetch)(coverflexOperationsAnswer([])))->toBe([]);
});

it('asks for the operations of the pocket between two instants in UTC, unpaged, with the token', function (string $from, string $to, string $query) {
    Http::fake(['https://menhir-api.coverflex.com/api/employee/operations*' => Http::response(coverflexOperationsAnswer([]), 200)]);

    app(CoverflexMovementService::class)->fetch('token-123', 'pocket-meal', CarbonImmutable::parse($from, 'Europe/Lisbon'), CarbonImmutable::parse($to, 'Europe/Lisbon'));

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && Str::before($request->url(), '?') === 'https://menhir-api.coverflex.com/api/employee/operations'
        && $request->hasHeader('Authorization', 'Bearer token-123')
        && urldecode((string) parse_url($request->url(), PHP_URL_QUERY)) === $query);
})->with([
    'winter' => ['2026-12-01', '2027-01-01', 'filters[executed_from]=2026-12-01T00:00:00Z&filters[executed_to]=2027-01-01T00:00:00Z&filters[pocket_id_in]=pocket-meal&pagination=no'],
    'summer' => ['2026-07-01', '2026-09-01', 'filters[executed_from]=2026-06-30T23:00:00Z&filters[executed_to]=2026-08-31T23:00:00Z&filters[pocket_id_in]=pocket-meal&pagination=no'],
]);

it('sends the pocket id as one plain value, encoded', function () {
    Http::fake(['https://menhir-api.coverflex.com/api/employee/operations*' => Http::response(coverflexOperationsAnswer([]), 200)]);

    app(CoverflexMovementService::class)->fetch('token-123', 'pocket meal&pagination=yes+1#x', CarbonImmutable::parse('2026-07-01', 'Europe/Lisbon'), CarbonImmutable::parse('2026-09-01', 'Europe/Lisbon'));

    Http::assertSent(function (Request $request): bool {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $query === [
            'filters' => [
                'executed_from' => '2026-06-30T23:00:00Z',
                'executed_to' => '2026-08-31T23:00:00Z',
                'pocket_id_in' => 'pocket meal&pagination=yes+1#x',
            ],
            'pagination' => 'no',
        ];
    });
});

it('fails when the answer has no operation list', function (array $body) {
    ($this->fetch)($body);
})->throws(ProviderResponseChanged::class, 'the operations answer has no operation list.')->with([
    'no operations' => [['movements' => ['list' => []]]],
    'no list' => [['operations' => ['total_results' => 0, 'has_older' => false]]],
    'null list' => [['operations' => ['list' => null]]],
    'text list' => [['operations' => ['list' => 'none']]],
]);

it('fails when an operation in the list is not an object', function () {
    ($this->fetch)(coverflexOperationsAnswer([['id' => 'a'], 'b']));
})->throws(ProviderResponseChanged::class, 'the operations answer has an operation that is not an object.');

it('fails when Coverflex counts more operations than it lists', function () {
    ($this->fetch)(coverflexOperationsAnswer([['id' => 'a'], ['id' => 'b']], ['total_pages' => 2, 'total_results' => 3, 'results_per_page' => 2]));
})->throws(ProviderResponseChanged::class, 'the operations answer lists 2 of its 3 operations.');

it('takes the list as whole when its total is no larger whole number', function (array $body) {
    expect(($this->fetch)($body))->toHaveCount(2);
})->with([
    'the same total' => [coverflexOperationsAnswer([['id' => 'a'], ['id' => 'b']])],
    'a smaller total' => [coverflexOperationsAnswer([['id' => 'a'], ['id' => 'b']], ['total_results' => 1])],
    'a null total' => [coverflexOperationsAnswer([['id' => 'a'], ['id' => 'b']], ['total_results' => null])],
    'no total' => [['operations' => ['list' => [['id' => 'a'], ['id' => 'b']]]]],
]);

it('does not take older history for missing operations', function () {
    expect(($this->fetch)(coverflexOperationsAnswer([['id' => 'a']], ['has_older' => true])))->toBe([['id' => 'a']]);
});

it('fails with the response when coverflex refuses the request', function () {
    ($this->fetch)([], 401);
})->throws(RequestException::class);
