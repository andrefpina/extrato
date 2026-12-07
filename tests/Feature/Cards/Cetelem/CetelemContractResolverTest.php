<?php

use App\Cards\Exceptions\ProviderResponseChanged;
use App\Cards\Providers\Cetelem\CetelemContractResolver;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set('extrato.providers.cetelem.base_url', 'https://hb.cetelem.pt');
});

it('discovers every card contract', function () {
    Http::fake([
        'https://hb.cetelem.pt/api/contract/cards' => Http::response([
            ['contractNumber' => '111', 'insignia' => 'CETELEM', 'prodAlpha' => 'CTLM'],
            ['contractNumber' => '222', 'insignia' => 'EXEMPLO GO', 'prodAlpha' => 'EGO'],
            ['contractNumber' => '111', 'insignia' => 'CETELEM', 'prodAlpha' => 'CTLM'],
            ['insignia' => 'NO NUMBER'],
        ], 200),
    ]);

    expect(app(CetelemContractResolver::class)->resolve('jwt-1'))->toBe(['111' => 'CETELEM', '222' => 'EXEMPLO GO']);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->header('Authorization')[0] === 'Bearer jwt-1'
        && $request->header('Source')[0] === 'homebanking');
});

it('names a card without an insignia after its product', function () {
    Http::fake([
        'https://hb.cetelem.pt/api/contract/cards' => Http::response([
            ['contractNumber' => '111', 'insignia' => '', 'prodAlpha' => 'CTLM'],
        ], 200),
    ]);

    expect(app(CetelemContractResolver::class)->resolve('jwt-1'))->toBe(['111' => 'CTLM']);
});

it('fails when there is no contract', function (mixed $body) {
    Http::fake([
        'https://hb.cetelem.pt/api/contract/cards' => Http::response($body, 200),
    ]);

    expect(fn () => app(CetelemContractResolver::class)->resolve('jwt-1'))
        ->toThrow(ProviderResponseChanged::class, 'no card contract was found.');
})->with([
    'empty list' => [[]],
    'unexpected shape' => [['unexpected' => true]],
]);
