<?php

use App\Cards\Exceptions\ProviderResponseChanged;
use App\Cards\Providers\Coverflex\CoverflexMovementService;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set('extrato.providers.coverflex.base_url', 'https://menhir-api.coverflex.com/api');
});

it('fetches movements and returns the list', function () {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/movements*' => Http::response([
            'movements' => [
                'list' => [
                    ['id' => 'a', 'description' => 'Coffee'],
                    ['id' => 'b', 'description' => 'Lunch'],
                ],
            ],
        ], 200),
    ]);

    $movements = app(CoverflexMovementService::class)->fetch('token-123', Carbon::parse('2026-09-01'), Carbon::parse('2026-10-20'));

    expect($movements)->toHaveCount(2)
        ->and($movements[0]['description'])->toBe('Coffee')
        ->and($movements[1]['description'])->toBe('Lunch');
});

it('returns empty array when no movements exist', function () {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/movements*' => Http::response([
            'movements' => ['list' => []],
        ], 200),
    ]);

    $movements = app(CoverflexMovementService::class)->fetch('token-123', Carbon::parse('2026-09-01'), Carbon::parse('2026-10-20'));

    expect($movements)->toBeEmpty();
});

it('requests the window without paging or pocket filter', function () {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/movements*' => Http::response([
            'movements' => ['list' => []],
        ], 200),
    ]);

    app(CoverflexMovementService::class)->fetch('token-123', Carbon::parse('2026-09-01'), Carbon::parse('2026-10-20'));

    Http::assertSentCount(1);
    Http::assertSent(function (Request $request) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $request->hasHeader('Authorization', 'Bearer token-123')
            && $query['filters']['movement_from'] === '2026-09-01'
            && $query['filters']['movement_to'] === '2026-10-20'
            && $query['filters']['subcategory_not_in'] === ['budget_expiration', 'budget_reset', 'budget_removal']
            && $query['pagination'] === 'no'
            && ! array_key_exists('pocket_id', $query);
    });
});

it('repeats the exclusion filter without an index', function () {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/movements*' => Http::response([
            'movements' => ['list' => []],
        ], 200),
    ]);

    app(CoverflexMovementService::class)->fetch('token-123', Carbon::parse('2026-09-01'), Carbon::parse('2026-10-20'));

    Http::assertSent(function (Request $request) {
        $url = urldecode($request->url());

        return str_contains($url, 'filters[subcategory_not_in][]=budget_expiration')
            && str_contains($url, 'filters[subcategory_not_in][]=budget_reset')
            && str_contains($url, 'filters[subcategory_not_in][]=budget_removal')
            && ! str_contains($url, 'filters[subcategory_not_in][0]')
            && str_contains($url, 'filters[movement_from]=2026-09-01')
            && str_contains($url, 'filters[movement_to]=2026-10-20')
            && str_contains($url, 'pagination=no');
    });
});

it('fails when the response has no movement list', function () {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/movements*' => Http::response(['movements' => []], 200),
    ]);

    app(CoverflexMovementService::class)->fetch('token-123', Carbon::parse('2026-09-01'), Carbon::parse('2026-10-20'));
})->throws(ProviderResponseChanged::class, 'the movements answer has no movement list.');

it('fails when a movement in the list is not an object', function () {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/movements*' => Http::response([
            'movements' => ['list' => [['id' => 'a'], 'b']],
        ], 200),
    ]);

    app(CoverflexMovementService::class)->fetch('token-123', Carbon::parse('2026-09-01'), Carbon::parse('2026-10-20'));
})->throws(ProviderResponseChanged::class, 'the movements answer has a movement that is not an object.');

it('fails with the response when coverflex refuses the request', function () {
    Http::fake([
        'https://menhir-api.coverflex.com/api/employee/movements*' => Http::response('', 401),
    ]);

    app(CoverflexMovementService::class)->fetch('token-123', Carbon::parse('2026-09-01'), Carbon::parse('2026-10-20'));
})->throws(RequestException::class);
