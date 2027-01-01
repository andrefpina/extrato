<?php

use App\Cards\Exceptions\ProviderResponseChanged;
use App\Cards\Exceptions\ProviderUnderMaintenance;
use App\Cards\Providers\Universo\UniversoAccountResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set('extrato.providers.universo.base_url', 'https://my.universo.pt');
});

/**
 * @return array<string, mixed>
 */
function universoSubscriptions(): array
{
    return [
        'data' => [
            [
                'product' => 'UniversoCard',
                'isActive' => true,
                'items' => [
                    ['key' => 'ACCOUNT', 'value' => 'C1', 'type' => 'Included'],
                    ['key' => 'CARD', 'value' => 'K9', 'type' => 'Included'],
                    ['key' => 'ACCOUNT', 'value' => 'D1', 'type' => 'Additional'],
                    ['key' => 'ACCOUNT', 'value' => 'C1', 'type' => 'Included'],
                ],
            ],
            [
                'product' => 'UniversoCard',
                'isActive' => false,
                'items' => [['key' => 'ACCOUNT', 'value' => 'X1', 'type' => 'Included']],
            ],
            [
                'product' => 'OtherProduct',
                'isActive' => true,
                'items' => [['key' => 'ACCOUNT', 'value' => 'Y1', 'type' => 'Included']],
            ],
        ],
    ];
}

it('discovers every account of active universo cards', function () {
    Http::fake([
        'https://my.universo.pt/api/v1/subscriptions' => Http::response(universoSubscriptions(), 200),
        'https://my.universo.pt/api/v1/customers/wallet/mpts/accounts/C1/details' => Http::response(['data' => ['accounts' => [['accountType' => 'CREDIT']]]], 200),
        'https://my.universo.pt/api/v1/customers/wallet/mpts/accounts/D1/details' => Http::response(['data' => ['accounts' => [['accountType' => 'DEBIT']]]], 200),
    ]);

    expect(app(UniversoAccountResolver::class)->resolve('token-abc'))->toBe(['C1' => 'CREDIT', 'D1' => 'DEBIT']);

    Http::assertSentCount(3);
});

it('fails when no account is found', function () {
    Http::fake([
        'https://my.universo.pt/api/v1/subscriptions' => Http::response(['data' => []], 200),
    ]);

    app(UniversoAccountResolver::class)->resolve('token-abc');
})->throws(ProviderResponseChanged::class, 'no active card account was found.');

it('fails when the details have no account type', function () {
    Http::fake([
        'https://my.universo.pt/api/v1/subscriptions' => Http::response(universoSubscriptions(), 200),
        'https://my.universo.pt/api/v1/customers/wallet/mpts/accounts/*' => Http::response(['data' => ['accounts' => []]], 200),
    ]);

    app(UniversoAccountResolver::class)->resolve('token-abc');
})->throws(ProviderResponseChanged::class);

it('never puts an account number in the failure message', function () {
    Http::fake([
        'https://my.universo.pt/api/v1/subscriptions' => Http::response(universoSubscriptions(), 200),
        'https://my.universo.pt/api/v1/customers/wallet/mpts/accounts/*' => Http::response(['data' => ['accounts' => []]], 200),
    ]);

    try {
        app(UniversoAccountResolver::class)->resolve('token-abc');
    } catch (ProviderResponseChanged $exception) {
        expect($exception->getMessage())->not->toContain('C1')->not->toContain('D1');

        return;
    }

    $this->fail('Expected a ProviderResponseChanged.');
});

it('sends the bearer token', function () {
    Http::fake([
        'https://my.universo.pt/api/v1/subscriptions' => Http::response(['data' => []], 200),
    ]);

    try {
        app(UniversoAccountResolver::class)->resolve('token-abc');
    } catch (ProviderResponseChanged) {
    }

    Http::assertSent(fn ($request): bool => $request->header('Authorization')[0] === 'Bearer token-abc');
});

it('hides the account number when the details request cannot connect', function () {
    Http::fake([
        'https://my.universo.pt/api/v1/subscriptions' => Http::response(universoSubscriptions(), 200),
        'https://my.universo.pt/api/v1/customers/wallet/mpts/accounts/*' => fn () => throw new ConnectionException('cURL error 28: Operation timed out for https://my.universo.pt/api/v1/customers/wallet/mpts/accounts/C1/details'),
    ]);

    try {
        app(UniversoAccountResolver::class)->resolve('token-abc');
    } catch (ProviderResponseChanged $exception) {
        expect($exception->getMessage())->not->toContain('C1')
            ->and($exception->getPrevious())->toBeNull();

        return;
    }

    $this->fail('Expected a ProviderResponseChanged.');
});

it('reports maintenance when Universo answers with its maintenance page', function (string $path) {
    Http::fake(function (Request $request) use ($path) {
        if (str_ends_with($request->url(), $path)) {
            return universoMaintenancePage();
        }

        if (str_ends_with($request->url(), '/api/v1/subscriptions')) {
            return Http::response(universoSubscriptions(), 200);
        }

        return Http::response(['data' => ['accounts' => [['accountType' => 'CREDIT']]]], 200);
    });

    expect(fn () => app(UniversoAccountResolver::class)->resolve('token-abc'))
        ->toThrow(fn (ProviderUnderMaintenance $e) => expect($e->getMessage())->toBe('under maintenance; try again later.')
            ->not->toContain('C1'));
})->with([
    'the subscriptions' => ['/api/v1/subscriptions'],
    'the account details' => ['/details'],
]);
