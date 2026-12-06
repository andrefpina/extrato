<?php

use App\Cards\PendingLogin;

it('serialises to an array', function () {
    $pending = new PendingLogin('universo', ['operation_id' => 'op', 'server_secret' => 's', 'login_id' => 'l'], 'phone …123');

    expect($pending->toArray())->toBe([
        'provider' => 'universo',
        'state' => ['operation_id' => 'op', 'server_secret' => 's', 'login_id' => 'l'],
        'sent_to' => 'phone …123',
    ]);
});

it('is restored from its array', function () {
    $p = new PendingLogin('universo', ['operation_id' => 'op', 'server_secret' => 's', 'login_id' => 'l'], 'phone …123');

    expect(PendingLogin::fromArray($p->toArray()))->toEqual($p);
});

it('is restored when the code destination is unknown', function () {
    $restored = PendingLogin::fromArray(['provider' => 'coverflex', 'state' => [], 'sent_to' => null]);

    expect($restored)->toEqual(new PendingLogin('coverflex', []));
});

it('treats a missing code destination as unknown', function () {
    expect(PendingLogin::fromArray(['provider' => 'coverflex', 'state' => ['a' => 'b']]))
        ->toEqual(new PendingLogin('coverflex', ['a' => 'b']));
});

it('refuses a malformed array', function (array $data) {
    expect(fn () => PendingLogin::fromArray($data))->toThrow(InvalidArgumentException::class);
})->with([
    'no provider' => [['state' => []]],
    'provider not a string' => [['provider' => 1, 'state' => []]],
    'no state' => [['provider' => 'universo']],
    'state not an array' => [['provider' => 'universo', 'state' => 'op']],
    'state value not a string' => [['provider' => 'universo', 'state' => ['operation_id' => 1]]],
    'state key not a string' => [['provider' => 'universo', 'state' => ['op']]],
    'sent_to not a string' => [['provider' => 'universo', 'state' => [], 'sent_to' => 123]],
]);
