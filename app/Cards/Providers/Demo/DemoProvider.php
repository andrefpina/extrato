<?php

namespace App\Cards\Providers\Demo;

use App\Cards\Account;
use App\Cards\Amount;
use App\Cards\CodePolicy;
use App\Cards\Contracts\Provider;
use App\Cards\Credentials;
use App\Cards\DateRange;
use App\Cards\Exceptions\CodeRejected;
use App\Cards\Movement;
use App\Cards\MovementBatch;
use App\Cards\PendingLogin;
use App\Cards\ProviderInfo;
use App\Cards\Session;
use Carbon\CarbonImmutable;

/**
 * Synthetic movements dated from today, so anyone can try the two-step
 * login and the date filters without a card. Its code is public.
 */
final class DemoProvider implements Provider
{
    public const string CODE = '123456';

    private const string NAME = 'demo';

    private const int HISTORY_DAYS = 60;

    /**
     * Account id, days before today, description, details, cents, settled
     * and id, in the order movements() returns them: by date descending,
     * then by id, within each account.
     *
     * @var list<array{string, int, string, ?string, int, bool, string}>
     */
    private const array MOVEMENTS = [
        ['DEMO00004321', 0, 'Pending: Farmácia', 'Health', -1200, false, 'demo-4'],
        ['DEMO00004321', 1, 'Café Central', 'Restaurants', -340, true, 'demo-1'],
        ['DEMO00004321', 3, 'Livraria "Bertrand", Lisboa', null, -2490, true, 'demo-2'],
        ['DEMO00004321', 10, 'Supermercado | Loja 12', 'Groceries', -123456, true, 'demo-3'],
        ['DEMO00008765', 5, 'Transferência recebida', "Ref:\tsalary\nDecember", 150000, true, 'demo-5'],
        ['DEMO00008765', 40, 'Old movement', null, -500, true, 'demo-6'],
    ];

    public function info(): ProviderInfo
    {
        return new ProviderInfo(self::NAME, 'Demo', CodePolicy::EveryLogin, historyDays: self::HISTORY_DAYS, needsCredentials: false);
    }

    public function login(#[\SensitiveParameter] Credentials $credentials): PendingLogin
    {
        return new PendingLogin(self::NAME, [], 'the demo; type '.self::CODE);
    }

    public function completeLogin(#[\SensitiveParameter] Credentials $credentials, PendingLogin $pending, #[\SensitiveParameter] string $code): Session
    {
        if ($code !== self::CODE) {
            throw new CodeRejected('Demo did not accept the code.');
        }

        return new Session(self::NAME, []);
    }

    /** @return list<Account> */
    public function accounts(#[\SensitiveParameter] Session $session): array
    {
        return [
            new Account('DEMO00004321', 'Demo credit …4321'),
            new Account('DEMO00008765', 'Demo debit …8765'),
        ];
    }

    public function movements(#[\SensitiveParameter] Session $session, Account $account, DateRange $range): MovementBatch
    {
        $today = CarbonImmutable::now('Europe/Lisbon')->startOfDay();
        $earliest = $today->subDays(self::HISTORY_DAYS);
        $unfetchedBefore = $range->from->lessThan($earliest) ? $earliest : null;
        $range = $range->clampedTo($earliest);

        if ($range === null) {
            return new MovementBatch([], $unfetchedBefore);
        }

        $movements = [];

        foreach (self::MOVEMENTS as [$accountId, $daysAgo, $description, $details, $cents, $settled, $id]) {
            $date = $today->subDays($daysAgo);

            if ($accountId === $account->id && $range->contains($date)) {
                $movements[] = new Movement(self::NAME, $account->label, $date->toDateString(), $description, $details, Amount::fromCents($cents), 'EUR', $settled, $id);
            }
        }

        return new MovementBatch($movements, $unfetchedBefore);
    }
}
