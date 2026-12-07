<?php

namespace App\Cards\Providers\Universo;

/**
 * The challenge of a login waiting for its code: what Universo checks the
 * code against. It is what a pending login keeps, so it never holds the
 * password.
 */
final readonly class AuthContext
{
    public function __construct(
        public string $operationId,
        #[\SensitiveParameter] public string $serverSecret,
        public string $loginId,
    ) {}

    /**
     * @param  array<mixed>  $data  what toArray() made
     * @return self|null null when a part is missing or empty
     */
    public static function fromArray(#[\SensitiveParameter] array $data): ?self
    {
        $operationId = $data['operation_id'] ?? null;
        $serverSecret = $data['server_secret'] ?? null;
        $loginId = $data['login_id'] ?? null;

        if (
            ! is_string($operationId) || $operationId === ''
            || ! is_string($serverSecret) || $serverSecret === ''
            || ! is_string($loginId) || $loginId === ''
        ) {
            return null;
        }

        return new self($operationId, $serverSecret, $loginId);
    }

    /**
     * @return array{operation_id: string, server_secret: string, login_id: string}
     */
    public function toArray(): array
    {
        return [
            'operation_id' => $this->operationId,
            'server_secret' => $this->serverSecret,
            'login_id' => $this->loginId,
        ];
    }
}
