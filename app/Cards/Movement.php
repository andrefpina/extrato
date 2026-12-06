<?php

namespace App\Cards;

final readonly class Movement
{
    /**
     * The column order of every output format.
     */
    public const array COLUMNS = ['provider', 'account', 'date', 'description', 'details', 'amount', 'currency', 'settled', 'id'];

    public function __construct(
        public string $provider,
        public string $account,
        public string $date,
        public string $description,
        public ?string $details,
        public string $amount,
        public string $currency,
        public bool $settled,
        public ?string $id,
    ) {}

    /**
     * @return array{provider: string, account: string, date: string, description: string, details: ?string, amount: string, currency: string, settled: bool, id: ?string}
     */
    public function toArray(): array
    {
        return [
            'provider' => $this->provider,
            'account' => $this->account,
            'date' => $this->date,
            'description' => $this->description,
            'details' => $this->details,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'settled' => $this->settled,
            'id' => $this->id,
        ];
    }
}
