<?php

use App\Cards\Providers\Novobanco\NovobancoPin;

it('encodes the key id, the uppercase hex of RC4 and an even run of uppercase hex padding', function (string $key, string $plaintext, string $rc4) {
    expect(NovobancoPin::encode('3', $key, $plaintext))->toMatch("/\\A3{$rc4}(?:[0-9A-F]{2}){1,5}\\z/");
})->with([
    // The published RC4 test vectors.
    'Key, Plaintext' => ['Key', 'Plaintext', 'BBF316E8D940AF0AD3'],
    'Wiki, pedia' => ['Wiki', 'pedia', '1021BF0420'],
    'Secret, Attack at dawn' => ['Secret', 'Attack at dawn', '45A01F645FC35B383552544B9BF5'],
    'a six digit PIN' => ['SyntheticKey', '246810', '894881026C29'],
]);

it('starts with the key id it is given', function (string $id) {
    expect(NovobancoPin::encode($id, 'SyntheticKey', '246810'))->toMatch("/\\A{$id}894881026C29(?:[0-9A-F]{2}){1,5}\\z/");
})->with(['0', '4', '9']);

it('pads with 2, 4, 6, 8 or 10 random hex characters', function () {
    $paddings = collect(range(1, 300))->map(fn (): string => substr(NovobancoPin::encode('7', 'SyntheticKey', '246810'), strlen('7894881026C29')));

    expect($paddings->map(fn (string $padding): int => strlen($padding))->unique()->sort()->values()->all())->toBe([2, 4, 6, 8, 10])
        ->and($paddings->unique()->count())->toBeGreaterThan(5);
});

it('hex-decodes a key that starts with 0x, as the bank script does', function (string $raw) {
    $rc4 = fn (string $key): string => substr(NovobancoPin::encode('7', $key, '246810'), 1, 12);

    expect($rc4('0x'.bin2hex($raw)))->toBe($rc4($raw))
        ->and($rc4('0x'.strtoupper(bin2hex($raw))))->toBe($rc4($raw));
})->with([
    'a text key' => 'SyntheticKey',
    'a binary key' => "\x00\x7f\x80\xff\x10\x20\x30\x40",
]);

it('reads 0x4B6579 as the key Key', function () {
    expect(NovobancoPin::encode('7', '0x4B6579', '246810'))->toMatch('/\A7D9AB41B98604(?:[0-9A-F]{2}){1,5}\z/');
});

it('refuses a 0x key whose rest is not hex of an even length, without showing it', function (string $key) {
    expect(fn () => NovobancoPin::encode('7', $key, '246810'))
        ->toThrow(fn (InvalidArgumentException $e) => expect($e->getMessage())->toBe('The PIN key is not valid hex.'));
})->with([
    'odd length' => '0x4B657',
    'not hex' => '0x4B65zz',
    'a space inside' => '0x4B 6579',
    'nothing after 0x' => '0x',
    'a line break after it' => "0x4B6579\n",
]);

it('refuses an empty key', function () {
    NovobancoPin::encode('7', '', '246810');
})->throws(InvalidArgumentException::class, 'The PIN key is empty.');

it('refuses a key id that is not one digit, without showing it', function (string $id) {
    expect(fn () => NovobancoPin::encode($id, 'SyntheticKey', '246810'))
        ->toThrow(fn (InvalidArgumentException $e) => expect($e->getMessage())->toBe('The PIN key id is not one digit.'));
})->with([
    'empty' => '',
    'two digits' => '12',
    'a letter' => 'Q',
    'negative' => '-1',
    'a space before it' => ' 5',
    'a line break after it' => "5\n",
    'a full-width digit' => '５',
]);

it('marks the key and the PIN as sensitive', function (string $method, string $parameter) {
    expect((new ReflectionParameter([NovobancoPin::class, $method], $parameter))->getAttributes(SensitiveParameter::class))->toHaveCount(1);
})->with([
    'encode key' => ['encode', 'key'],
    'encode PIN' => ['encode', 'pin'],
    'RC4 key' => ['rc4', 'key'],
    'RC4 data' => ['rc4', 'data'],
]);
