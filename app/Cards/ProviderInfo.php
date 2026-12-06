<?php

namespace App\Cards;

final readonly class ProviderInfo
{
    /**
     * @param  int|null  $historyDays  how many days back the provider serves, null when it has no limit
     */
    public function __construct(
        public string $name,
        public string $label,
        public CodePolicy $code,
        public ?int $historyDays,
        public bool $needsCredentials = true,
    ) {}

    /**
     * @return array{0: string, 1: string} e.g. ['CETELEM_USERNAME', 'CETELEM_PASSWORD']
     */
    public function credentialVariables(): array
    {
        $prefix = strtoupper($this->name);

        return ["{$prefix}_USERNAME", "{$prefix}_PASSWORD"];
    }
}
