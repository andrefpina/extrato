<?php

namespace App\Cards\Providers\Universo;

use App\Cards\Account;
use App\Cards\Amount;
use App\Cards\CodePolicy;
use App\Cards\Contracts\Provider;
use App\Cards\Credentials;
use App\Cards\DateRange;
use App\Cards\Exceptions\CodeRejected;
use App\Cards\Exceptions\ProviderResponseChanged;
use App\Cards\Movement;
use App\Cards\MovementBatch;
use App\Cards\PendingLogin;
use App\Cards\ProviderInfo;
use App\Cards\Session;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * The credit and debit accounts of Universo cards. Universo asks for a
 * code on every login, and serves only the last 89 days.
 */
final class UniversoProvider implements Provider
{
    private const string NAME = 'universo';

    private const string TIMEZONE = 'Europe/Lisbon';

    /**
     * How many days back a search may start. Universo refuses older ones with HTTP 423, however short the
     * search: a five-day search from 95 to 91 days back was refused, while one starting 89 days back worked.
     */
    private const int HISTORY_DAYS = 89;

    public function __construct(
        private readonly UniversoAuthService $auth,
        private readonly UniversoAccountResolver $resolver,
        private readonly UniversoMovementService $movementService,
    ) {}

    public function info(): ProviderInfo
    {
        return new ProviderInfo(self::NAME, 'Universo', CodePolicy::EveryLogin, self::HISTORY_DAYS);
    }

    /**
     * Universo answers a login with a challenge for the code it sends. The
     * pending login keeps that challenge, never the password, so the code
     * can be given in another process.
     */
    public function login(#[\SensitiveParameter] Credentials $credentials): Session|PendingLogin
    {
        $result = $this->auth->attemptLogin($credentials);

        return $result instanceof AuthContext
            ? new PendingLogin(self::NAME, $result->toArray())
            : new Session(self::NAME, ['token' => $result]);
    }

    /**
     * Logs in again, answering the pending login's challenge with the code.
     *
     * @throws CodeRejected when Universo refuses the code
     * @throws LogicException when the pending login holds no challenge
     */
    public function completeLogin(
        #[\SensitiveParameter] Credentials $credentials,
        #[\SensitiveParameter] PendingLogin $pending,
        #[\SensitiveParameter] string $code,
    ): Session {
        $context = AuthContext::fromArray($pending->state)
            ?? throw new LogicException('The pending login holds no Universo challenge.');

        $result = $this->auth->attemptLogin($credentials, $code, $context);

        // Asking for a code again, after one was sent, is refusing it.
        if ($result instanceof AuthContext) {
            throw new CodeRejected('the code was not accepted.');
        }

        return new Session(self::NAME, ['token' => $result]);
    }

    /** @return list<Account> */
    public function accounts(#[\SensitiveParameter] Session $session): array
    {
        $accounts = [];

        foreach ($this->resolver->resolve($this->token($session)) as $number => $type) {
            $number = (string) $number;
            $accounts[] = new Account($number, "{$type} ".Account::masked($number));
        }

        return $accounts;
    }

    /**
     * Searches the range from no earlier than 89 days ago, and keeps only
     * the movements whose Lisbon date is in what was searched.
     */
    public function movements(#[\SensitiveParameter] Session $session, Account $account, DateRange $range): MovementBatch
    {
        $earliest = CarbonImmutable::now(self::TIMEZONE)->startOfDay()->subDays(self::HISTORY_DAYS);
        $unfetchedBefore = $range->from->lessThan($earliest) ? $earliest : null;
        $range = $range->clampedTo($earliest);

        if ($range === null) {
            return new MovementBatch([], $unfetchedBefore);
        }

        $movements = [];

        foreach ($this->movementService->fetch($this->token($session), $account->id, $range->from, $range->to) as $row) {
            [$id, $date, $totalAmount] = $this->read($row);

            if (! $range->contains($date)) {
                continue;
            }

            $movements[] = new Movement(
                provider: self::NAME,
                account: $account->label,
                date: $date->toDateString(),
                description: $this->text($row['merchant'] ?? null, 'name') ?? 'Universo',
                details: $this->text($row['context'] ?? null, 'transactionGroup'),
                amount: Amount::fromCents((int) round($totalAmount * 100)),
                currency: 'EUR',
                settled: ($row['isClear'] ?? null) === true,
                id: $id,
            );
        }

        return new MovementBatch($movements, $unfetchedBefore);
    }

    /**
     * The movement's id, its date and its amount in euros. The date is the
     * day `operationDate` starts with; it has no timezone, so it is taken
     * as a Lisbon date.
     *
     * @param  array<mixed>  $row
     * @return array{string, CarbonImmutable, float}
     *
     * @throws ProviderResponseChanged when any of them cannot be read
     */
    private function read(array $row): array
    {
        $id = $row['transactionId'] ?? null;
        $operationDate = $row['operationDate'] ?? null;
        $amount = $row['amount'] ?? null;
        $totalAmount = is_array($amount) ? ($amount['totalAmount'] ?? null) : null;

        if (
            ! ((is_string($id) && $id !== '') || is_int($id))
            || ! is_string($operationDate)
            || preg_match('/\A(\d{4})-(\d{2})-(\d{2})/', $operationDate, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            || ! is_numeric($totalAmount)
        ) {
            throw new ProviderResponseChanged('a movement has no readable id, date or amount.');
        }

        return [(string) $id, CarbonImmutable::parse($parts[0], self::TIMEZONE), (float) $totalAmount];
    }

    /**
     * The field of an object in the row, when it is text that is not blank.
     */
    private function text(mixed $object, string $field): ?string
    {
        $value = is_array($object) ? ($object[$field] ?? null) : null;

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    private function token(#[\SensitiveParameter] Session $session): string
    {
        $token = $session->data['token'] ?? null;

        if (! is_string($token) || $token === '') {
            throw new LogicException('The session holds no token.');
        }

        return $token;
    }
}
