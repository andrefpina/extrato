<?php

namespace App\Cards\Contracts;

use App\Cards\Account;
use App\Cards\Credentials;
use App\Cards\DateRange;
use App\Cards\MovementBatch;
use App\Cards\PendingLogin;
use App\Cards\ProviderInfo;
use App\Cards\Session;

interface Provider
{
    public function info(): ProviderInfo;

    /**
     * Start a login: a session when no code is needed, otherwise a pending
     * login to complete with the code the provider sent.
     */
    public function login(#[\SensitiveParameter] Credentials $credentials): Session|PendingLogin;

    public function completeLogin(#[\SensitiveParameter] Credentials $credentials, PendingLogin $pending, #[\SensitiveParameter] string $code): Session;

    /** @return list<Account> */
    public function accounts(#[\SensitiveParameter] Session $session): array;

    public function movements(#[\SensitiveParameter] Session $session, Account $account, DateRange $range): MovementBatch;
}
