<?php

use App\Cards\Credentials;

it('hides the password when dumped', function () {
    $dump = print_r(new Credentials('me', 'S3cret!'), true);

    expect($dump)->not->toContain('S3cret!')
        ->and($dump)->toContain('me')
        ->and($dump)->toContain('***');
});

it('marks the password as a sensitive parameter', function () {
    expect((new ReflectionParameter([Credentials::class, '__construct'], 'password'))->getAttributes(SensitiveParameter::class))->toHaveCount(1);
});

it('has empty credentials for providers that need none', function () {
    $none = Credentials::none();

    expect($none->username)->toBe('')
        ->and($none->password)->toBe('');
});
