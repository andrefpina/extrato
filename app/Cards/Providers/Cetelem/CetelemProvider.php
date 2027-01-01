<?php

namespace App\Cards\Providers\Cetelem;

use App\Cards\Account;
use App\Cards\Amount;
use App\Cards\CodePolicy;
use App\Cards\Contracts\Provider;
use App\Cards\Credentials;
use App\Cards\DateRange;
use App\Cards\Exceptions\CodeRejected;
use App\Cards\Exceptions\PasswordExpired;
use App\Cards\Exceptions\ProviderResponseChanged;
use App\Cards\Movement;
use App\Cards\MovementBatch;
use App\Cards\PendingLogin;
use App\Cards\ProviderInfo;
use App\Cards\Session;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use LogicException;

/**
 * The card contracts of a Cetelem login. Cetelem asks for a code on every
 * login, and checks it against a hash that serves one attempt only.
 */
final class CetelemProvider implements Provider
{
    private const string NAME = 'cetelem';

    private const string TIMEZONE = 'Europe/Lisbon';

    public function __construct(
        private readonly CetelemAuthService $auth,
        private readonly CetelemContractResolver $contracts,
        private readonly CetelemMovementService $movementService,
    ) {}

    public function info(): ProviderInfo
    {
        return new ProviderInfo(self::NAME, 'Cetelem', CodePolicy::EveryLogin, null);
    }

    /**
     * Cetelem sends a code on every login. The pending login keeps the hash
     * the code is checked against, never the password, so the code can be
     * given in another process.
     *
     * @throws PasswordExpired when Cetelem wants the password changed first
     */
    public function login(#[\SensitiveParameter] Credentials $credentials): PendingLogin
    {
        return new PendingLogin(self::NAME, ['hash' => $this->auth->startLogin($credentials)]);
    }

    /**
     * @throws CodeRejected when Cetelem refuses the code
     * @throws LogicException when the pending login holds no hash
     */
    public function completeLogin(
        #[\SensitiveParameter] Credentials $credentials,
        #[\SensitiveParameter] PendingLogin $pending,
        #[\SensitiveParameter] string $code,
    ): Session {
        $hash = $pending->state['hash'] ?? '';

        if ($hash === '') {
            throw new LogicException('The pending login holds no Cetelem hash.');
        }

        return new Session(self::NAME, ['jwt' => $this->auth->completeLogin($hash, $code)]);
    }

    /** @return list<Account> */
    public function accounts(#[\SensitiveParameter] Session $session): array
    {
        $accounts = [];

        foreach ($this->contracts->resolve($this->jwt($session)) as $number => $insignia) {
            $number = (string) $number;
            $accounts[] = new Account($number, "{$insignia} ".Account::masked($number));
        }

        return $accounts;
    }

    /**
     * Reads the contract's movements back to the start of the range, and
     * keeps only those whose Lisbon date is in it.
     */
    public function movements(#[\SensitiveParameter] Session $session, Account $account, DateRange $range): MovementBatch
    {
        $movements = [];

        foreach ($this->movementService->fetch($this->jwt($session), $account->id, $range->from) as $row) {
            [$row, $id, $date, $cents] = $this->read($row);

            if (! $range->contains($date)) {
                continue;
            }

            $details = $row['paymentTypeDescription'] ?? null;

            $movements[] = new Movement(
                provider: self::NAME,
                account: $account->label,
                date: $date->toDateString(),
                description: $this->payee(is_string($row['label'] ?? null) ? $row['label'] : ''),
                details: is_string($details) && trim($details) !== '' ? $details : null,
                amount: Amount::fromCents($cents),
                currency: 'EUR',
                settled: $this->isPosted($id),
                id: $id,
            );
        }

        return new MovementBatch($movements);
    }

    /**
     * The movement, its id, its moment in Lisbon and its amount in cents.
     *
     * @return array{array<mixed>, string, CarbonImmutable, int}
     *
     * @throws ProviderResponseChanged when any of them cannot be read
     */
    private function read(mixed $row): array
    {
        $id = is_array($row) ? ($row['transactionId'] ?? null) : null;
        $date = is_array($row) ? ($row['transactionDate'] ?? null) : null;
        $amount = is_array($row) ? ($row['transactionAmount'] ?? null) : null;
        $cents = is_string($amount) ? $this->cents($amount) : null;

        if (
            ! is_array($row)
            || ! ((is_string($id) && $id !== '') || is_int($id))
            || ! is_numeric($date)
            || $cents === null
        ) {
            throw new ProviderResponseChanged('a movement has no readable id, date or amount.');
        }

        return [$row, (string) $id, CarbonImmutable::createFromTimestampMs($date, self::TIMEZONE), $cents];
    }

    /**
     * Whether Cetelem has posted the movement. A posted movement's id is 20
     * digits that start with the day it was posted (`20261001093015000001`).
     * A card hold has another id (`BL000011112222`, `BM000033334444`,
     * `00001234567890`); when it settles, Cetelem lists the charge under a
     * new posted id and drops the hold.
     */
    private function isPosted(string $id): bool
    {
        return preg_match('/\A20\d{18}\z/', $id) === 1;
    }

    /**
     * Format: "-1.234,56€" or "4,19€", where the comma is the decimal mark and the dot separates thousands.
     * More than two decimals cannot be whole cents, so they are not read.
     */
    private function cents(string $amount): ?int
    {
        $cleaned = str_replace(['€', '.', ' ', "\u{00A0}"], '', $amount);
        $cleaned = str_replace(',', '.', $cleaned);

        if (preg_match('/^[+-]?\d+(\.\d{1,2})?$/', $cleaned) !== 1) {
            return null;
        }

        return (int) round((float) $cleaned * 100);
    }

    /**
     * Drop the "Utilização…:" prefix and collapse whitespace; the whole label when nothing is left.
     */
    private function payee(string $label): string
    {
        $stripped = Str::squish((string) preg_replace('/^Utilização[^:]*:\s*/u', '', $label));

        return $stripped !== '' ? $stripped : (Str::squish($label) ?: 'Cetelem');
    }

    private function jwt(#[\SensitiveParameter] Session $session): string
    {
        $jwt = $session->data['jwt'] ?? null;

        if (! is_string($jwt) || $jwt === '') {
            throw new LogicException('The session holds no token.');
        }

        return $jwt;
    }
}
