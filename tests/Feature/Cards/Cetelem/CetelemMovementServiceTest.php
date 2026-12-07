<?php

use App\Cards\Exceptions\ProviderResponseChanged;
use App\Cards\Providers\Cetelem\CetelemMovementService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set('extrato.providers.cetelem.base_url', 'https://hb.cetelem.pt');
});

/**
 * @return array<string, mixed>
 */
function cetelemMovementOn(string $date, string $id): array
{
    return [
        'label' => 'Utilização: Loja',
        'transactionDate' => Carbon::parse($date, 'UTC')->getTimestampMs(),
        'transactionAmount' => '-10,00€',
        'transactionId' => $id,
    ];
}

it('pages until a page reaches past the window start', function () {
    Http::fake([
        'https://hb.cetelem.pt/api/contract/111/movements/1' => Http::response([
            'movements' => [cetelemMovementOn('2026-10-10 12:00', 'a'), cetelemMovementOn('2026-10-05 12:00', 'b')],
            'pages' => 3,
        ], 200),
        'https://hb.cetelem.pt/api/contract/111/movements/2' => Http::response([
            'movements' => [cetelemMovementOn('2026-09-10 12:00', 'c'), cetelemMovementOn('2026-08-20 12:00', 'd')],
            'pages' => 3,
        ], 200),
    ]);

    $movements = app(CetelemMovementService::class)->fetch('jwt-1', '111', Carbon::parse('2026-09-01'));

    expect(array_column($movements, 'transactionId'))->toBe(['a', 'b', 'c', 'd']);

    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->header('Authorization')[0] === 'Bearer jwt-1'
        && $request->header('Source')[0] === 'homebanking');
});

it('stops at the last page', function () {
    Http::fake([
        'https://hb.cetelem.pt/api/contract/111/movements/1' => Http::response([
            'movements' => [cetelemMovementOn('2026-10-10 12:00', 'a')],
            'pages' => 2,
        ], 200),
        'https://hb.cetelem.pt/api/contract/111/movements/2' => Http::response([
            'movements' => [cetelemMovementOn('2026-10-09 12:00', 'b')],
            'pages' => 2,
        ], 200),
    ]);

    $movements = app(CetelemMovementService::class)->fetch('jwt-1', '111', Carbon::parse('2026-09-01'));

    expect(array_column($movements, 'transactionId'))->toBe(['a', 'b']);

    Http::assertSentCount(2);
});

it('returns nothing for a card without movements', function () {
    Http::fake([
        'https://hb.cetelem.pt/api/contract/111/movements/1' => Http::response(['movements' => [], 'pages' => 0], 200),
    ]);

    expect(app(CetelemMovementService::class)->fetch('jwt-1', '111', Carbon::parse('2026-09-01')))->toBe([]);

    Http::assertSentCount(1);
});

it('fails when a page has no movement list', function () {
    Http::fake([
        'https://hb.cetelem.pt/api/contract/111/movements/1' => Http::response(['unexpected' => true], 200),
    ]);

    app(CetelemMovementService::class)->fetch('jwt-1', '111', Carbon::parse('2026-09-01'));
})->throws(ProviderResponseChanged::class, 'a movements page has no movement list.');
