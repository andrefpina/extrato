<?php

namespace App\Cards\Providers\Unibanco;

use App\Cards\Account;
use App\Cards\Amount;
use App\Cards\CodePolicy;
use App\Cards\Contracts\Provider;
use App\Cards\Credentials;
use App\Cards\DateRange;
use App\Cards\Exceptions\ProviderResponseChanged;
use App\Cards\Movement;
use App\Cards\MovementBatch;
use App\Cards\PendingLogin;
use App\Cards\ProviderInfo;
use App\Cards\Session;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Support\Str;
use LogicException;

/**
 * One card per login, its movements read from the homebanking's HTML.
 * Unibanco never asks for a code, and has no movement IDs.
 */
final class UnibancoProvider implements Provider
{
    private const string NAME = 'unibanco';

    private const string TIMEZONE = 'Europe/Lisbon';

    public function __construct(
        private readonly UnibancoAuthService $auth,
        private readonly UnibancoMovementService $movementService,
    ) {}

    public function info(): ProviderInfo
    {
        return new ProviderInfo(self::NAME, 'Unibanco', CodePolicy::Never, null);
    }

    /**
     * Every run logs in from scratch; the session holds the cookie jar.
     */
    public function login(#[\SensitiveParameter] Credentials $credentials): Session
    {
        return new Session(self::NAME, ['jar' => $this->auth->login($credentials)]);
    }

    /**
     * @throws LogicException always: login() never returns a pending login
     */
    public function completeLogin(#[\SensitiveParameter] Credentials $credentials, PendingLogin $pending, #[\SensitiveParameter] string $code): Session
    {
        throw new LogicException('This provider never asks for a code, so it has no login to complete.');
    }

    /** @return list<Account> */
    public function accounts(#[\SensitiveParameter] Session $session): array
    {
        return [new Account($this->movementService->cardId($this->jar($session)), 'Unibanco card')];
    }

    /**
     * The site is asked for the range only, and only the movements whose
     * date is in it are kept all the same.
     */
    public function movements(#[\SensitiveParameter] Session $session, Account $account, DateRange $range): MovementBatch
    {
        $movements = [];

        foreach ($this->movementService->fetch($this->jar($session), $account->id, $range->from, $range->to) as $row) {
            $date = $this->date($row);

            if (! $range->contains($date)) {
                continue;
            }

            $movements[] = new Movement(
                provider: self::NAME,
                account: $account->label,
                date: $date->toDateString(),
                description: Str::squish($row['Descritivo'] ?? ''),
                details: null,
                amount: Amount::fromCents($this->cents($row, 'CreditoDouble') - $this->cents($row, 'DebitoDouble')),
                currency: 'EUR',
                settled: ($row['Tipo'] ?? '') === 'isFirm',
                id: null,
            );
        }

        return new MovementBatch($movements);
    }

    private function jar(#[\SensitiveParameter] Session $session): CookieJar
    {
        $jar = $session->data['jar'] ?? null;

        if (! $jar instanceof CookieJar) {
            throw new LogicException('The session holds no cookie jar.');
        }

        return $jar;
    }

    /**
     * The movement's `Data`, written YYYYMMDD, as a day in Lisbon.
     *
     * @param  array<string, string>  $row
     */
    private function date(array $row): CarbonImmutable
    {
        $value = $row['Data'] ?? '';

        if (preg_match('/^\d{8}$/', $value) !== 1) {
            throw $this->unreadable('date');
        }

        try {
            $date = CarbonImmutable::createFromFormat('!Ymd', $value, self::TIMEZONE);
        } catch (InvalidFormatException) {
            throw $this->unreadable('date');
        }

        if ($date === null || $date->format('Ymd') !== $value) {
            throw $this->unreadable('date');
        }

        return $date;
    }

    /**
     * Integer cents; "0" means empty. A missing or non-numeric value is a changed page, not zero.
     *
     * @param  array<string, string>  $row
     */
    private function cents(array $row, string $field): int
    {
        $value = $row[$field] ?? null;

        if ($value === null || preg_match('/^\d+$/', $value) !== 1) {
            throw $this->unreadable($field);
        }

        return (int) $value;
    }

    private function unreadable(string $what): ProviderResponseChanged
    {
        return new ProviderResponseChanged("a movement has an unreadable {$what}.");
    }
}
