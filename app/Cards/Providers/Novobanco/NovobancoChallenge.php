<?php

namespace App\Cards\Providers\Novobanco;

use GuzzleHttp\Cookie\CookieJar;
use InvalidArgumentException;

/**
 * A Novobanco login that reached the challenge page and waits for its
 * approval in the app: what finishing it needs, and what a pending login
 * keeps. It never holds the PIN, the username or the nx value sent with
 * them, but it does hold the session cookies so far, which a program
 * that stores it must keep as safe as a session.
 */
final readonly class NovobancoChallenge
{
    /**
     * @param  array<string, string>  $fields  the hidden fields of the challenge form, in page order
     */
    public function __construct(
        #[\SensitiveParameter] public CookieJar $cookies,
        #[\SensitiveParameter] public string $pushToken,
        public string $handlerPath,
        public string $challengeUrl,
        public array $fields,
    ) {}

    /**
     * Whether the URLs in it stay on Novobanco's /web/ is for the login to
     * check, as for any URL it is sent.
     *
     * @param  array<mixed>  $data  what toArray() made
     * @return self|null null when a part is missing, empty or unreadable
     */
    public static function fromArray(#[\SensitiveParameter] array $data): ?self
    {
        $pushToken = $data['push_token'] ?? null;
        $handlerPath = $data['handler_path'] ?? null;
        $challengeUrl = $data['challenge_url'] ?? null;
        $cookies = self::cookies($data['cookies'] ?? null);
        $fields = self::fields($data['challenge_fields'] ?? null);

        if (
            ! is_string($pushToken) || $pushToken === ''
            || ! is_string($handlerPath) || $handlerPath === ''
            || ! is_string($challengeUrl) || $challengeUrl === ''
            || $cookies === null
            || $fields === null
        ) {
            return null;
        }

        return new self($cookies, $pushToken, $handlerPath, $challengeUrl, $fields);
    }

    /**
     * @return array{cookies: string, push_token: string, handler_path: string, challenge_url: string, challenge_fields: string}
     */
    public function toArray(): array
    {
        return [
            'cookies' => json_encode($this->cookies->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'push_token' => $this->pushToken,
            'handler_path' => $this->handlerPath,
            'challenge_url' => $this->challengeUrl,
            'challenge_fields' => json_encode((object) $this->fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ];
    }

    /**
     * The cookie jar from the JSON list toArray() made of it, or null when
     * it is not one.
     */
    private static function cookies(#[\SensitiveParameter] mixed $json): ?CookieJar
    {
        $cookies = is_string($json) ? json_decode($json, true) : null;

        if (! is_array($cookies) || ! array_is_list($cookies)) {
            return null;
        }

        foreach ($cookies as $cookie) {
            if (
                ! is_array($cookie)
                || ! is_string($cookie['Name'] ?? null)
                || ! is_string($cookie['Value'] ?? null)
                || ! is_string($cookie['Domain'] ?? null)
                || array_filter($cookie, fn (mixed $value): bool => ! is_scalar($value) && $value !== null) !== []
            ) {
                return null;
            }
        }

        try {
            return new CookieJar(false, $cookies);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * The fields from the JSON object toArray() made of them, or null when
     * it is not one that maps names to strings.
     *
     * @return array<string, string>|null
     */
    private static function fields(mixed $json): ?array
    {
        $fields = is_string($json) ? json_decode($json, true) : null;

        if (! is_array($fields)) {
            return null;
        }

        $strings = [];

        foreach ($fields as $name => $value) {
            if (! is_string($name) || ! is_string($value)) {
                return null;
            }

            $strings[$name] = $value;
        }

        return $strings;
    }
}
