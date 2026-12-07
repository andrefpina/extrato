<?php

use App\Cards\Exceptions\ProviderResponseChanged;
use App\Cards\Providers\Unibanco\UnibancoPageParser;

function unibancoFixture(string $name): string
{
    return file_get_contents(base_path("tests/Fixtures/unibanco/{$name}"));
}

it('builds the authorize url with the real nonce and our login hint', function () {
    $url = (new UnibancoPageParser)->authorizeUrl(unibancoFixture('home.html'), 'user@test');

    $parts = parse_url($url);
    parse_str($parts['query'], $query);

    expect($parts['host'])->toBe('b2c.test')
        ->and($query['nonce'])->toBe('nonce-real')
        ->and($query['login_hint'])->toBe('user@test')
        ->and($query['client_id'])->toBe('00000000-0000-0000-0000-000000000001')
        ->and($query['redirect_uri'])->toBe('https://homebanking.unibanco.pt/HomePublic');
});

it('reads the b2c settings', function () {
    expect((new UnibancoPageParser)->b2cSettings(unibancoFixture('authorize.html')))->toBe([
        'csrf' => 'csrf-1',
        'transId' => 'StateProperties=tx-1',
        'tenant' => '/tenant.test/B2C_1_Test',
        'policy' => 'B2C_1_Test',
    ]);
});

it('detects the sms token branch', function () {
    $parser = new UnibancoPageParser;
    $home = unibancoFixture('home.html');

    expect($parser->asksForSmsToken($home))->toBeFalse()
        ->and($parser->asksForSmsToken(str_replace('error = null;', 'error = "need_new_smstoken";', $home)))->toBeTrue();
});

it('reads the selected card id', function () {
    expect((new UnibancoPageParser)->cardId(unibancoFixture('area-cliente.html')))->toBe('card-1');
});

it('reads every movement block as name value pairs', function () {
    $rows = (new UnibancoPageParser)->movements(unibancoFixture('movements.html'));

    expect($rows)->toHaveCount(3)
        ->and($rows[0]['Descritivo'])->toBe('  Café   & Co  ')
        ->and($rows[0]['DebitoDouble'])->toBe('1234')
        ->and($rows[0]['CreditoDouble'])->toBe('0')
        ->and($rows[0]['Tipo'])->toBe('isFirm')
        ->and($rows[0]['targaKey'])->toBe('key-1')
        ->and($rows[1]['CreditoDouble'])->toBe('50000')
        ->and($rows[2]['CreditoDouble'])->toBe('300')
        ->and($rows[2]['DebitoDouble'])->toBe('1000');
});

it('returns no movements for an empty results page', function () {
    $html = '<html><body><label literal="pesquisa_movimentos_resultado"></label></body></html>';

    expect((new UnibancoPageParser)->movements($html))->toBe([]);
});

it('skips movement blocks without named inputs', function () {
    $html = '<label literal="pesquisa_movimentos_resultado"></label>'
        .'<div hidden="hidden" movement-data></div>'
        .'<div hidden="hidden" movement-data><input type="hidden" name="Tipo" value="isFirm" /></div>';

    expect((new UnibancoPageParser)->movements($html))->toBe([['Tipo' => 'isFirm']]);
});

it('unescapes json escapes in the b2c settings', function () {
    $html = 'var SETTINGS = {"csrf":"a\\u0026b","transId":"StateProperties=tx\\/1","hosts":{"tenant":"\\/t\\/P","policy":"P"}};';

    expect((new UnibancoPageParser)->b2cSettings($html))->toBe([
        'csrf' => 'a&b',
        'transId' => 'StateProperties=tx/1',
        'tenant' => '/t/P',
        'policy' => 'P',
    ]);
});

it('fails when a value is missing', function (string $method, array $arguments) {
    (new UnibancoPageParser)->{$method}('<html></html>', ...$arguments);
})->with([
    'authorize url' => ['authorizeUrl', ['user@test']],
    'b2c settings' => ['b2cSettings', []],
    'card id' => ['cardId', []],
    'movements' => ['movements', []],
])->throws(ProviderResponseChanged::class);
