<?php

use App\Cards\Exceptions\ProviderResponseChanged;
use App\Cards\Providers\Unibanco\UnibancoMovementService;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set('extrato.providers.unibanco.base_url', 'https://homebanking.unibanco.pt');
});

it('reads the card id from the client area', function () {
    Http::fake([
        'https://homebanking.unibanco.pt/area-cliente' => Http::response(file_get_contents(base_path('tests/Fixtures/unibanco/area-cliente.html')), 200),
    ]);

    expect(app(UnibancoMovementService::class)->cardId(new CookieJar))->toBe('card-1');
});

it('fails when the client area is not served', function () {
    Http::fake(['https://homebanking.unibanco.pt/area-cliente' => Http::response('', 302, ['Location' => '/'])]);

    app(UnibancoMovementService::class)->cardId(new CookieJar);
})->throws(ProviderResponseChanged::class, 'the client area answered HTTP 302.');

it('searches the window in one call', function () {
    Http::fake([
        'https://homebanking.unibanco.pt/SearchMovements/DoSearch*' => Http::response(file_get_contents(base_path('tests/Fixtures/unibanco/movements.html')), 200),
    ]);

    $rows = app(UnibancoMovementService::class)->fetch(
        new CookieJar,
        'card-1',
        Carbon::parse('2026-09-01'),
        Carbon::parse('2026-10-20'),
    );

    expect($rows)->toHaveCount(3)
        ->and($rows[0]['targaKey'])->toBe('key-1');

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request): bool {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return str_starts_with($request->url(), 'https://homebanking.unibanco.pt/SearchMovements/DoSearch?')
            && $query === ['value' => 'card-1', 'dateMax' => '2026-10-20', 'dateMin' => '2026-09-01', 'keywordFilter' => '']
            && str_contains($request->url(), 'keywordFilter=');
    });
});

it('treats a results page without movements as an empty window', function () {
    Http::fake([
        'https://homebanking.unibanco.pt/SearchMovements/DoSearch*' => Http::response('<label literal="pesquisa_movimentos_resultado"></label>', 200),
    ]);

    $rows = app(UnibancoMovementService::class)->fetch(new CookieJar, 'card-1', Carbon::parse('2026-09-01'), Carbon::parse('2026-10-20'));

    expect($rows)->toBe([]);
});

it('fails when the search is not served', function () {
    Http::fake(['https://homebanking.unibanco.pt/SearchMovements/DoSearch*' => Http::response('', 500)]);

    app(UnibancoMovementService::class)->fetch(new CookieJar, 'card-1', Carbon::parse('2026-09-01'), Carbon::parse('2026-10-20'));
})->throws(ProviderResponseChanged::class, 'the movements search answered HTTP 500.');
