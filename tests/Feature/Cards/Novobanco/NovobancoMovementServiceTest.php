<?php

use App\Cards\Exceptions\ProviderResponseChanged;
use App\Cards\Providers\Novobanco\NovobancoMovementService;
use Carbon\CarbonImmutable;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const NOVOBANCO_MOVEMENTS_URL = 'https://sec.novobanco.pt/web/ocb/cartoesconsultas/movimentos-cartao-credito';

beforeEach(function () {
    config()->set('extrato.providers.novobanco.base_url', 'https://sec.novobanco.pt');

    $this->from = CarbonImmutable::parse('2026-11-01', 'Europe/Lisbon');
    $this->fetch = fn (): mixed => (new NovobancoMovementService)->fetch(new CookieJar, 'synthetic+card/1=', $this->from);
});

/**
 * @return list<Request> every movements request sent so far, in order
 */
function novobancoMovementRequests(): array
{
    return Http::recorded()
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => $request->url() === NOVOBANCO_MOVEMENTS_URL)
        ->values()
        ->all();
}

/**
 * Runs fetch() expecting ProviderResponseChanged, and returns its message.
 */
function novobancoFetchFailure(CarbonImmutable $from): string
{
    try {
        (new NovobancoMovementService)->fetch(new CookieJar, 'synthetic+card/1=', $from);
    } catch (ProviderResponseChanged $e) {
        return $e->getMessage();
    }

    test()->fail('Expected ProviderResponseChanged.');
}

it('lists every card, as a JSON request with the card area as Referer', function () {
    fakeNovobancoMovements([], Http::response(['data' => ['cartoes' => [
        ['uniqueId' => 'synthetic+card/1=', 'numeroCartao' => '4000 **** **** 1234'],
        ['uniqueId' => 'synthetic+card/2=', 'numeroCartao' => '4000 **** **** 5678'],
        ['uniqueId' => 'synthetic+card/3='],
        ['uniqueId' => 'synthetic+card/4=', 'numeroCartao' => 4321],
    ]]]));

    expect((new NovobancoMovementService)->cards(new CookieJar))->toBe([
        ['id' => 'synthetic+card/1=', 'number' => '4000 **** **** 1234'],
        ['id' => 'synthetic+card/2=', 'number' => '4000 **** **** 5678'],
        ['id' => 'synthetic+card/3=', 'number' => null],
        ['id' => 'synthetic+card/4=', 'number' => null],
    ]);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://sec.novobanco.pt/web/ocb/cartoesconsultas/area-cartoes/cartoes'
        && $request->method() === 'GET'
        && $request->header('X-Security-Request') === ['required']
        && $request->header('x-nb-oc-channel') === ['1.2']
        && $request->header('Accept') === ['application/json']
        && $request->header('Referer') === ['https://sec.novobanco.pt/web/ocp/cartoesconsultas/nbo-area-cartoes/menu']);
});

it('fails when the card list has a card it cannot use, without showing it', function (string $body, int $status, string $message) {
    fakeNovobancoMovements([], Http::response($body, $status));

    expect(fn () => (new NovobancoMovementService)->cards(new CookieJar))
        ->toThrow(fn (ProviderResponseChanged $e) => expect($e->getMessage())->toBe($message)->not->toContain('secret-card'));
})->with(fn (): array => [
    'no card' => ['{"data":{"cartoes":[]}}', 200, 'the card list changed.'],
    'no cards key' => ['{"data":{}}', 200, 'the card list changed.'],
    'cards not a list' => ['{"data":{"cartoes":{"a":{"uniqueId":"secret-card"}}}}', 200, 'the card list changed.'],
    'a card without an id' => ['{"data":{"cartoes":[{"numeroCartao":"secret-card"}]}}', 200, 'the card list changed.'],
    'an empty id' => ['{"data":{"cartoes":[{"uniqueId":""}]}}', 200, 'the card list changed.'],
    'a numeric id' => ['{"data":{"cartoes":[{"uniqueId":12345}]}}', 200, 'the card list changed.'],
    'a card that is not an object' => ['{"data":{"cartoes":["secret-card"]}}', 200, 'the card list changed.'],
    'a second card without an id' => ['{"data":{"cartoes":[{"uniqueId":"secret-card"},{"numeroCartao":"secret-card"}]}}', 200, 'the card list changed.'],
    'not JSON' => ['<html>secret-card</html>', 200, 'the card list changed.'],
    'an error status' => ['{"data":{"cartoes":[{"uniqueId":"secret-card"}]}}', 500, 'the card list changed.'],
    'a redirect' => ['', 302, 'the card list changed.'],
    'blocked' => [novobancoFixture('rejected.html'), 200, 'the card list request was blocked.'],
]);

it('asks for the first page with the body, headers and Referer the site sends', function () {
    fakeNovobancoMovements([['movimentos' => [novobancoMovement()], 'numExtPaginacao' => null, 'numMovPaginacao' => null]]);

    $movements = ($this->fetch)();
    $request = novobancoMovementRequests()[0];

    expect($movements->rows)->toBe([novobancoMovement()])
        ->and($movements->stoppedForApproval)->toBeFalse()
        ->and($request->method())->toBe('POST')
        ->and($request->isJson())->toBeTrue()
        ->and(json_decode($request->body(), true))->toBe([
            'comSCA' => false,
            'numExtPaginacao' => 0,
            'numMovPaginacao' => 0,
            'numMovimentos' => 20,
            'uniqueId' => 'synthetic+card/1=',
            'indicadorTransacoes' => true,
        ])
        ->and($request->header('X-Security-Request'))->toBe(['required'])
        ->and($request->header('x-nb-oc-channel'))->toBe(['1.2'])
        ->and($request->header('Accept'))->toBe(['application/json'])
        ->and($request->header('Referer'))->toBe(['https://sec.novobanco.pt/web/ocp/cartoesconsultas/nbo-movimentos-pendentes/?uniqueId=synthetic%2Bcard%2F1%3D']);
});

it('follows the cursors of each page until one of them is null, absent or 0', function (array $end) {
    fakeNovobancoMovements([
        ['movimentos' => [novobancoMovement(['numeroMovimento' => 1])], 'numExtPaginacao' => 1, 'numMovPaginacao' => 20, 'transacoes' => [['exemplo' => 'valor']]],
        ['movimentos' => [novobancoMovement(['numeroMovimento' => 2])], 'numExtPaginacao' => 2, 'numMovPaginacao' => 5],
        ['movimentos' => [novobancoMovement(['numeroMovimento' => 3])], ...$end],
        ['movimentos' => [novobancoMovement(['numeroMovimento' => 4])], 'numExtPaginacao' => null, 'numMovPaginacao' => null],
    ]);

    $movements = ($this->fetch)();
    $bodies = array_map(fn (Request $request): array => json_decode($request->body(), true), novobancoMovementRequests());

    expect(array_column($movements->rows, 'numeroMovimento'))->toBe([1, 2, 3])
        ->and($movements->stoppedForApproval)->toBeFalse()
        ->and($bodies)->toHaveCount(3)
        ->and($bodies[1])->toBe([
            'comSCA' => false,
            'numExtPaginacao' => 1,
            'numMovPaginacao' => 20,
            'numMovimentos' => 20,
            'uniqueId' => 'synthetic+card/1=',
            'indicadorTransacoes' => false,
        ])
        ->and([$bodies[2]['comSCA'], $bodies[2]['numExtPaginacao'], $bodies[2]['numMovPaginacao'], $bodies[2]['indicadorTransacoes']])->toBe([false, 2, 5, false]);
})->with([
    'both null' => [['numExtPaginacao' => null, 'numMovPaginacao' => null]],
    'both absent' => [[]],
    'both 0' => [['numExtPaginacao' => 0, 'numMovPaginacao' => 0]],
    'the statement cursor null' => [['numExtPaginacao' => null, 'numMovPaginacao' => 20]],
    'the movement cursor null' => [['numExtPaginacao' => 3, 'numMovPaginacao' => null]],
    'the statement cursor absent' => [['numMovPaginacao' => 20]],
    'the movement cursor absent' => [['numExtPaginacao' => 3]],
    'the statement cursor 0' => [['numExtPaginacao' => 0, 'numMovPaginacao' => 20]],
    'the movement cursor 0' => [['numExtPaginacao' => 3, 'numMovPaginacao' => 0]],
]);

it('stops only once every row of a page is dated before the start', function () {
    fakeNovobancoMovements([
        ['movimentos' => [
            novobancoMovement(['numeroMovimento' => 1, 'dataMovimento' => '2026-10-20T00:00:00']),
            novobancoMovement(['numeroMovimento' => 2, 'dataMovimento' => '2026-11-03T00:00:00']),
        ], 'numExtPaginacao' => 1, 'numMovPaginacao' => 20],
        ['movimentos' => [
            novobancoMovement(['numeroMovimento' => 3, 'dataMovimento' => '2026-10-31T00:00:00']),
            novobancoMovement(['numeroMovimento' => 4, 'dataMovimento' => '2026-10-12T00:00:00']),
        ], 'numExtPaginacao' => 2, 'numMovPaginacao' => 20],
    ]);

    expect(array_column(($this->fetch)()->rows, 'numeroMovimento'))->toBe([1, 2, 3, 4])
        ->and(novobancoMovementRequests())->toHaveCount(2);
});

it('keeps paging past a page without rows', function () {
    fakeNovobancoMovements([
        ['movimentos' => [], 'numExtPaginacao' => 1, 'numMovPaginacao' => 20],
        ['movimentos' => [novobancoMovement()], 'numExtPaginacao' => null, 'numMovPaginacao' => null],
    ]);

    expect(($this->fetch)()->rows)->toHaveCount(1)
        ->and(novobancoMovementRequests())->toHaveCount(2);
});

it('refuses a page that repeats an earlier cursor', function () {
    fakeNovobancoMovements([
        ['movimentos' => [novobancoMovement(['numeroMovimento' => 1])], 'numExtPaginacao' => 1, 'numMovPaginacao' => 20],
        ['movimentos' => [novobancoMovement(['numeroMovimento' => 2])], 'numExtPaginacao' => 2, 'numMovPaginacao' => 20],
        ['movimentos' => [novobancoMovement(['numeroMovimento' => 3])], 'numExtPaginacao' => 1, 'numMovPaginacao' => 20],
    ]);

    expect(novobancoFetchFailure($this->from))->toBe('the movements repeated a page.')
        ->and(novobancoMovementRequests())->toHaveCount(3);
});

it('gives up after 25 pages', function () {
    fakeNovobancoMovements(array_map(
        fn (int $page): array => ['movimentos' => [novobancoMovement(['numeroMovimento' => $page])], 'numExtPaginacao' => $page, 'numMovPaginacao' => 20],
        range(1, 26),
    ));

    expect(novobancoFetchFailure($this->from))->toBe('the movements did not end within 25 pages.')
        ->and(novobancoMovementRequests())->toHaveCount(25);
});

it('keeps the rows of a page whose next page needs a second approval, and stops without asking for it', function () {
    fakeNovobancoMovements([
        ['movimentos' => [
            novobancoMovement(['numeroMovimento' => 1, 'dataMovimento' => '2026-12-20T00:00:00']),
        ], 'numExtPaginacao' => 1, 'numMovPaginacao' => 20],
        ['comSCA' => true, 'movimentos' => [
            novobancoMovement(['numeroMovimento' => 2, 'dataMovimento' => '2026-11-10T00:00:00']),
            novobancoMovement(['numeroMovimento' => 3, 'dataMovimento' => '2026-12-03T00:00:00']),
            novobancoMovement(['numeroMovimento' => 4, 'dataMovimento' => '2026-10-15T00:00:00']),
        ], 'numExtPaginacao' => 2, 'numMovPaginacao' => 20],
        ['movimentos' => [novobancoMovement(['numeroMovimento' => 5])], 'numExtPaginacao' => null, 'numMovPaginacao' => null],
    ]);

    $movements = ($this->fetch)();

    expect(array_column($movements->rows, 'numeroMovimento'))->toBe([1, 2, 3, 4])
        ->and($movements->stoppedForApproval)->toBeTrue()
        ->and($movements->lastPageNewestDay?->format('Y-m-d H:i:s e'))->toBe('2026-12-03 00:00:00 Europe/Lisbon')
        ->and(novobancoMovementRequests())->toHaveCount(2)
        ->and(array_map(fn (Request $request): bool => json_decode($request->body(), true)['comSCA'], novobancoMovementRequests()))->toBe([false, false]);
});

it('keeps the rows of a first page whose next page needs a second approval', function () {
    fakeNovobancoMovements([
        ['comSCA' => true, 'movimentos' => [novobancoMovement(['numeroMovimento' => 1])], 'numExtPaginacao' => 1, 'numMovPaginacao' => 20],
        ['movimentos' => [novobancoMovement(['numeroMovimento' => 2])], 'numExtPaginacao' => null, 'numMovPaginacao' => null],
    ]);

    $movements = ($this->fetch)();

    expect(array_column($movements->rows, 'numeroMovimento'))->toBe([1])
        ->and($movements->stoppedForApproval)->toBeTrue()
        ->and($movements->lastPageNewestDay?->toDateString())->toBe('2026-12-05')
        ->and(novobancoMovementRequests())->toHaveCount(1);
});

it('dates the stop by the last page that had rows when the page asking for approval has none', function (array $page) {
    fakeNovobancoMovements([
        ['movimentos' => [
            novobancoMovement(['numeroMovimento' => 1, 'dataMovimento' => '2026-11-20T00:00:00']),
            novobancoMovement(['numeroMovimento' => 2, 'dataMovimento' => '2026-12-01T00:00:00']),
        ], 'numExtPaginacao' => 1, 'numMovPaginacao' => 20],
        ['comSCA' => true, ...$page, 'numExtPaginacao' => 2, 'numMovPaginacao' => 20],
    ]);

    $movements = ($this->fetch)();

    expect(array_column($movements->rows, 'numeroMovimento'))->toBe([1, 2])
        ->and($movements->stoppedForApproval)->toBeTrue()
        ->and($movements->lastPageNewestDay?->toDateString())->toBe('2026-12-01')
        ->and(novobancoMovementRequests())->toHaveCount(2);
})->with([
    'empty movements' => [['movimentos' => []]],
    'null movements' => [['movimentos' => null]],
    'no movements' => [[]],
]);

it('ends as usual when the page asking for approval is the last one', function (array $end) {
    fakeNovobancoMovements([
        ['comSCA' => true, 'movimentos' => [novobancoMovement()], ...$end],
    ]);

    $movements = ($this->fetch)();

    expect($movements->rows)->toBe([novobancoMovement()])
        ->and($movements->stoppedForApproval)->toBeFalse()
        ->and(novobancoMovementRequests())->toHaveCount(1);
})->with([
    'no cursors' => [['numExtPaginacao' => null, 'numMovPaginacao' => null]],
    'a 0 cursor' => [['numExtPaginacao' => 4, 'numMovPaginacao' => 0]],
]);

it('ends as usual when every row of the page asking for approval is older than the start', function () {
    fakeNovobancoMovements([
        ['movimentos' => [novobancoMovement(['numeroMovimento' => 1, 'dataMovimento' => '2026-11-03T00:00:00'])], 'numExtPaginacao' => 1, 'numMovPaginacao' => 20],
        ['comSCA' => true, 'movimentos' => [
            novobancoMovement(['numeroMovimento' => 2, 'dataMovimento' => '2026-10-31T00:00:00']),
            novobancoMovement(['numeroMovimento' => 3, 'dataMovimento' => '2026-10-02T00:00:00']),
        ], 'numExtPaginacao' => 2, 'numMovPaginacao' => 20],
    ]);

    $movements = ($this->fetch)();

    expect(array_column($movements->rows, 'numeroMovimento'))->toBe([1, 2, 3])
        ->and($movements->stoppedForApproval)->toBeFalse()
        ->and(novobancoMovementRequests())->toHaveCount(2);
});

it('fails when Novobanco wants a second approval before any row was read', function (array $page) {
    fakeNovobancoMovements([
        ['comSCA' => true, ...$page, 'numExtPaginacao' => 1, 'numMovPaginacao' => 20],
    ]);

    expect(novobancoFetchFailure($this->from))->toBe('a second approval in the app is needed before any movement is listed.')
        ->and(novobancoMovementRequests())->toHaveCount(1);
})->with([
    'empty movements' => [['movimentos' => []]],
    'null movements' => [['movimentos' => null]],
    'no movements' => [[]],
]);

it('fails when Novobanco wants a second approval after pages without any row', function () {
    fakeNovobancoMovements([
        ['movimentos' => [], 'numExtPaginacao' => 1, 'numMovPaginacao' => 20],
        ['comSCA' => true, 'movimentos' => [], 'numExtPaginacao' => 2, 'numMovPaginacao' => 20],
    ]);

    expect(novobancoFetchFailure($this->from))->toBe('a second approval in the app is needed before any movement is listed.');
});

it('fails when the movements answer changes, without showing it', function (string $body, int $status, string $message) {
    fakeNovobancoMovements([Http::response($body, $status)]);

    expect(novobancoFetchFailure($this->from))->toBe($message)->not->toContain('secret-row')
        ->and(novobancoMovementRequests())->toHaveCount(1);
})->with(fn (): array => [
    'an error status' => ['{"data":{"movimentos":[]}}', 500, 'the movements changed.'],
    'a redirect' => ['', 302, 'the movements changed.'],
    'not JSON' => ['<html>secret-row</html>', 200, 'the movements changed.'],
    'no data' => ['{"movimentos":[]}', 200, 'the movements changed.'],
    'no movements' => ['{"data":{"numExtPaginacao":null}}', 200, 'the movements changed.'],
    'null movements without asking for approval' => ['{"data":{"movimentos":null,"comSCA":false}}', 200, 'the movements changed.'],
    'movements not a list on a page asking for approval' => ['{"data":{"comSCA":true,"movimentos":"secret-row"}}', 200, 'the movements changed.'],
    'movements not a list' => ['{"data":{"movimentos":{"a":{"x":"secret-row"}}}}', 200, 'the movements changed.'],
    'a row that is not an object' => ['{"data":{"movimentos":["secret-row"]}}', 200, 'the movements changed.'],
    'a cursor that is not a number' => ['{"data":{"movimentos":[{"numeroMovimento":1,"dataMovimento":"2026-12-05T00:00:00","descMovimento":"X","montante":1,"moeda":"EUR"}],"numExtPaginacao":"secret-row","numMovPaginacao":20}}', 200, 'the movements changed.'],
    'a cursor as a numeric string' => ['{"data":{"movimentos":[],"numExtPaginacao":1,"numMovPaginacao":"20"}}', 200, 'the movements changed.'],
    'a cursor as a decimal' => ['{"data":{"movimentos":[],"numExtPaginacao":1.5,"numMovPaginacao":20}}', 200, 'the movements changed.'],
    'a cursor as a boolean' => ['{"data":{"movimentos":[],"numExtPaginacao":true,"numMovPaginacao":20}}', 200, 'the movements changed.'],
    'a cursor as a string next to a null one' => ['{"data":{"movimentos":[],"numExtPaginacao":null,"numMovPaginacao":"secret-row"}}', 200, 'the movements changed.'],
    'a cursor that is not a number on a page asking for approval' => ['{"data":{"comSCA":true,"movimentos":[{"numeroMovimento":1,"dataMovimento":"2026-12-05T00:00:00","descMovimento":"X","montante":1,"moeda":"EUR"}],"numExtPaginacao":"secret-row","numMovPaginacao":20}}', 200, 'the movements changed.'],
    'an unreadable row date' => ['{"data":{"movimentos":[{"numeroMovimento":1,"dataMovimento":"secret-row","descMovimento":"X","montante":1,"moeda":"EUR"}],"numExtPaginacao":1,"numMovPaginacao":20}}', 200, 'a movement has no readable date.'],
    'blocked' => [novobancoFixture('rejected.html'), 200, 'the movements request was blocked.'],
]);

it('reads the Lisbon day of a movement', function () {
    expect((new NovobancoMovementService)->dateOf(novobancoMovement())->format('Y-m-d H:i:s e'))->toBe('2026-12-05 00:00:00 Europe/Lisbon');
});

it('refuses a movement date it cannot read', function (mixed $date) {
    (new NovobancoMovementService)->dateOf(novobancoMovement(['dataMovimento' => $date]));
})->with([
    'missing' => [null],
    'without a time' => ['2026-12-05'],
    'with a zone' => ['2026-12-05T00:00:00Z'],
    'a day that does not exist' => ['2026-02-30T00:00:00'],
    'text' => ['soon'],
    'a number' => [20261205],
])->throws(ProviderResponseChanged::class, 'a movement has no readable date.');

it('marks every cookie jar as sensitive', function (string $method, string $parameter) {
    expect((new ReflectionParameter([NovobancoMovementService::class, $method], $parameter))->getAttributes(SensitiveParameter::class))->toHaveCount(1);
})->with([
    'cards cookie jar' => ['cards', 'jar'],
    'fetch cookie jar' => ['fetch', 'jar'],
    'json cookie jar' => ['json', 'jar'],
]);
