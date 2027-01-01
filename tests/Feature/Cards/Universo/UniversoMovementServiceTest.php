<?php

use App\Cards\Exceptions\ProviderResponseChanged;
use App\Cards\Exceptions\ProviderUnderMaintenance;
use App\Cards\Providers\Universo\UniversoMovementService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set('extrato.providers.universo.base_url', 'https://my.universo.pt');
});

it('searches the window for one account', function () {
    Http::fake([
        'https://my.universo.pt/api/v1/transactions/search*' => Http::response([
            'data' => [
                ['transactionId' => 1, 'operationDate' => '2026-10-03T14:22:10'],
                ['transactionId' => 2, 'operationDate' => '2026-10-04T09:00:00'],
            ],
        ], 200),
    ]);

    $movements = app(UniversoMovementService::class)->fetch(
        'token-abc',
        'C1',
        Carbon::parse('2026-09-01'),
        Carbon::parse('2026-10-20'),
    );

    expect($movements)->toHaveCount(2)
        ->and($movements[0]['transactionId'])->toBe(1);

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request): bool {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $request->method() === 'POST'
            && str_starts_with($request->url(), 'https://my.universo.pt/api/v1/transactions/search?')
            && $query === ['dateFrom' => '20260901', 'dateTo' => '20261020', 'category' => '']
            && str_contains($request->url(), 'category=')
            && $request->data() === ['accounts' => ['C1']]
            && $request->header('Authorization')[0] === 'Bearer token-abc';
    });
});

it('returns an empty list when the window has no movements', function () {
    Http::fake([
        'https://my.universo.pt/api/v1/transactions/search*' => Http::response(['data' => []], 200),
    ]);

    $movements = app(UniversoMovementService::class)->fetch('token-abc', 'C1', Carbon::parse('2026-09-01'), Carbon::parse('2026-10-20'));

    expect($movements)->toBe([]);
});

it('fails when the response has no data', function () {
    Http::fake([
        'https://my.universo.pt/api/v1/transactions/search*' => Http::response(['unexpected' => true], 200),
    ]);

    app(UniversoMovementService::class)->fetch('token-abc', 'C1', Carbon::parse('2026-09-01'), Carbon::parse('2026-10-20'));
})->throws(ProviderResponseChanged::class, 'the transaction search answered without data.');

it('fails when a movement is not an object', function () {
    Http::fake([
        'https://my.universo.pt/api/v1/transactions/search*' => Http::response(['data' => [['transactionId' => 1], 'oops']], 200),
    ]);

    app(UniversoMovementService::class)->fetch('token-abc', 'C1', Carbon::parse('2026-09-01'), Carbon::parse('2026-10-20'));
})->throws(ProviderResponseChanged::class, 'the transaction search answered with a movement that is not an object.');

it('splits a window that comes back as several pages until each half fits one page', function () {
    Http::fake(function (Request $request) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $from = Carbon::createFromFormat('Ymd', $query['dateFrom'])->startOfDay();
        $to = Carbon::createFromFormat('Ymd', $query['dateTo'])->startOfDay();

        if ($from->diffInDays($to) > 10) {
            return Http::response(['data' => [['transactionId' => 'partial']], 'pageCount' => 2], 200);
        }

        return Http::response(['data' => [['transactionId' => "{$query['dateFrom']}-{$query['dateTo']}"]], 'pageCount' => 1], 200);
    });

    $rows = app(UniversoMovementService::class)->fetch('token-abc', 'C1', Carbon::parse('2026-09-01'), Carbon::parse('2026-10-20'));

    $ids = array_column($rows, 'transactionId');

    expect($ids)->not->toContain('partial')
        ->and($ids[0])->toStartWith('20260901-')
        ->and(end($ids))->toEndWith('-20261020');

    foreach (array_keys($ids) as $index) {
        if ($index > 0) {
            $previousTo = Carbon::createFromFormat('Ymd', explode('-', $ids[$index - 1])[1]);
            expect(explode('-', $ids[$index])[0])->toBe($previousTo->addDay()->format('Ymd'));
        }
    }
});

it('fails when a single day still spans several pages', function () {
    Http::fake([
        'https://my.universo.pt/api/v1/transactions/search*' => Http::response(['data' => [], 'pageCount' => 2], 200),
    ]);

    app(UniversoMovementService::class)->fetch('token-abc', 'C1', Carbon::parse('2026-10-20'), Carbon::parse('2026-10-20 18:00'));
})->throws(ProviderResponseChanged::class, 'the transaction search returned more than one page for a single day.');

it('reports maintenance when Universo answers the search with its maintenance page', function () {
    Http::fake([
        'https://my.universo.pt/api/v1/transactions/search*' => universoMaintenancePage(),
    ]);

    app(UniversoMovementService::class)->fetch('token-abc', 'C1', Carbon::parse('2026-09-01'), Carbon::parse('2026-10-20'));
})->throws(ProviderUnderMaintenance::class, 'under maintenance; try again later.');
