<?php

namespace App\Cards\Providers\Novobanco;

use InvalidArgumentException;

final class NovobancoPin
{
    /**
     * The `nx` value of the login form, as the bank's script makes it: the
     * one-digit key id the page gives with the key, the uppercase hex of
     * RC4(key, PIN), then 2 to 10 random uppercase hex characters. RC4 is
     * done here because OpenSSL 3 no longer offers it. As in the bank's
     * `cvt1`, a key that starts with `0x` is hex-decoded first.
     *
     * @throws InvalidArgumentException when the key id is not one digit, or the key is empty or not valid hex
     */
    public static function encode(string $id, #[\SensitiveParameter] string $key, #[\SensitiveParameter] string $pin): string
    {
        if (preg_match('/\A\d\z/', $id) !== 1) {
            throw new InvalidArgumentException('The PIN key id is not one digit.');
        }

        if ($key === '') {
            throw new InvalidArgumentException('The PIN key is empty.');
        }

        if (str_starts_with($key, '0x')) {
            if (preg_match('/\A(?:[0-9A-Fa-f]{2})+\z/', substr($key, 2)) !== 1) {
                throw new InvalidArgumentException('The PIN key is not valid hex.');
            }

            $key = (string) hex2bin(substr($key, 2));
        }

        return $id.strtoupper(bin2hex(self::rc4($key, $pin))).strtoupper(bin2hex(random_bytes(random_int(1, 5))));
    }

    private static function rc4(#[\SensitiveParameter] string $key, #[\SensitiveParameter] string $data): string
    {
        $state = range(0, 255);
        $keyLength = strlen($key);

        for ($i = 0, $j = 0; $i < 256; $i++) {
            $j = ($j + $state[$i] + ord($key[$i % $keyLength])) % 256;
            [$state[$i], $state[$j]] = [$state[$j], $state[$i]];
        }

        $output = '';

        for ($n = 0, $i = 0, $j = 0, $length = strlen($data); $n < $length; $n++) {
            $i = ($i + 1) % 256;
            $j = ($j + $state[$i]) % 256;
            [$state[$i], $state[$j]] = [$state[$j], $state[$i]];
            $output .= chr(ord($data[$n]) ^ $state[($state[$i] + $state[$j]) % 256]);
        }

        return $output;
    }
}
