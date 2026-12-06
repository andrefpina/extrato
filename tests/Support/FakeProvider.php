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

    public function __construct(
        public readonly StateStore $state = new NullStateStore,
        private readonly CodePolicy $code = CodePolicy::EveryLogin,
    ) {}

    public function info(): ProviderInfo
    {
        return new ProviderInfo('fake', 'Fake', $this->code, historyDays: null);
    }

    public function login(Credentials $credentials): Session|PendingLogin
    {
        $this->credentials = $credentials;

        return $this->code === CodePolicy::Never ? new Session('fake', []) : new PendingLogin('fake', []);
    }

    public function completeLogin(Credentials $credentials, PendingLogin $pending, #[\SensitiveParameter] string $code): Session
    {
        if ($code !== self::CODE) {
            throw new CodeRejected('Fake did not accept the code.');
        }

        return new Session('fake', []);
    }

    /** @return list<Account> */
    public function accounts(Session $session): array
    {
        return [new Account('FAKE00001111', 'Fake card …1111')];
    }

    public function movements(Session $session, Account $account, DateRange $range): MovementBatch
    {
        return new MovementBatch([]);
    }
}
