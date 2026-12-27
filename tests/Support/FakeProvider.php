<?php

namespace Tests\Support;

use App\Cards\Account;
use App\Cards\CodePolicy;
use App\Cards\Contracts\Provider;
use App\Cards\Contracts\StateStore;
use App\Cards\Credentials;
use App\Cards\DateRange;
use App\Cards\Exceptions\CodeRejected;
use App\Cards\MovementBatch;
use App\Cards\PendingLogin;
use App\Cards\ProviderInfo;
use App\Cards\Session;
use App\Cards\State\NullStateStore;
use Closure;

/**
 * A provider that needs credentials and, unless told otherwise, a code at
 * every login, without saying where it sent the code. It keeps what it was
 * given, so tests can check what reached it.
 */
final class FakeProvider implements Provider
{
    public const string CODE = '654321';

    /** The credentials login() was given, null until it is called. */
    public ?Credentials $credentials = null;

    /** The code completeLogin() was given, null until it is called. */
    public ?string $codeGiven = null;

    /** @var list<DateRange> the ranges movements() was asked for, in order */
    public array $ranges = [];

    /**
     * @param  list<Account>|(Closure(): list<Account>)|null  $accounts  what accounts() gives, or does; by default one card, …1111
     * @param  (Closure(Account, DateRange): MovementBatch)|null  $movements  what movements() gives, or does; by default no movements
     * @param  list<string>  $warnings  what its sessions warn of; by default nothing
     */
    public function __construct(
        public readonly StateStore $state = new NullStateStore,
        private readonly CodePolicy $code = CodePolicy::EveryLogin,
        private readonly array|Closure|null $accounts = null,
        private readonly ?Closure $movements = null,
        private readonly array $warnings = [],
    ) {}

    public function info(): ProviderInfo
    {
        return new ProviderInfo('fake', 'Fake', $this->code, historyDays: null);
    }

    public function login(Credentials $credentials): Session|PendingLogin
    {
        $this->credentials = $credentials;

        return $this->code === CodePolicy::Never ? new Session('fake', [], $this->warnings) : new PendingLogin('fake', []);
    }

    /**
     * Accepts CODE, or no code at all when the login is approved in the
     * app.
     */
    public function completeLogin(Credentials $credentials, PendingLogin $pending, #[\SensitiveParameter] string $code): Session
    {
        $this->codeGiven = $code;

        if ($code !== ($this->code === CodePolicy::AppApproval ? '' : self::CODE)) {
            throw new CodeRejected('Fake did not accept the code.');
        }

        return new Session('fake', [], $this->warnings);
    }

    /** @return list<Account> */
    public function accounts(Session $session): array
    {
        $accounts = $this->accounts instanceof Closure ? ($this->accounts)() : $this->accounts;

        return $accounts ?? [new Account('FAKE00001111', 'Fake card …1111')];
    }

    public function movements(Session $session, Account $account, DateRange $range): MovementBatch
    {
        $this->ranges[] = $range;

        return $this->movements === null ? new MovementBatch([]) : ($this->movements)($account, $range);
    }
}
