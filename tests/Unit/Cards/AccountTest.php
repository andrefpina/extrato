<?php

use App\Cards\Account;

it('masks a number to its last 4 digits', function () {
    expect(Account::masked('1234567890'))->toBe('…7890');
});

it('matches the last 4 digits of its id or its label', function () {
    expect((new Account('1234567890', 'CREDIT …7890'))->matches('7890'))->toBeTrue()
        ->and((new Account('1234567890', 'CREDIT …7890'))->matches('credit …7890'))->toBeTrue()
        ->and((new Account('1234567890', 'CREDIT …7890'))->matches('1234'))->toBeFalse();
});

it('matches only the last 4 digits exactly', function () {
    $account = new Account('1234567890', 'CREDIT …7890');

    expect($account->matches('67890'))->toBeFalse()
        ->and($account->matches('890'))->toBeFalse();
});

it('matches its label ignoring the case of accented letters', function () {
    expect((new Account('1234567890', 'Cartão …7890'))->matches('CARTÃO …7890'))->toBeTrue();
});

it('does not match part of its label', function () {
    expect((new Account('1234567890', 'CREDIT …7890'))->matches('credit'))->toBeFalse();
});

it('matches the last 4 digits its label ends in, when its id is opaque', function () {
    $account = new Account('c3ludGhldGlj+/=', 'Card …1234');

    expect($account->matches('1234'))->toBeTrue()
        ->and($account->matches('234'))->toBeFalse()
        ->and($account->matches('01234'))->toBeFalse()
        ->and((new Account('c3ludGhldGlj+/=', 'Card'))->matches('1234'))->toBeFalse()
        ->and((new Account('c3ludGhldGlj+/=', 'Card …1234 extra'))->matches('1234'))->toBeFalse();
});
