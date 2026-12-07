<?php

use App\Cards\Account;
use App\Cards\CodePolicy;
use App\Cards\Contracts\Provider;
use App\Cards\Contracts\StateStore;
use App\Cards\Credentials;
use App\Cards\DateRange;
use App\Cards\Exceptions\UnknownProvider;
use App\Cards\MovementBatch;
use App\Cards\PendingLogin;
use App\Cards\ProviderInfo;
use App\Cards\ProviderRegistry;
use App\Cards\Session;
use App\Cards\State\NullStateStore;

function fakeProvider(string $name, ?StateStore $state = null): Provider
{
    return new class($name, $state) implements Provider
    {
        public function __construct(public string $name, public ?StateStore $state) {}

        public function info(): ProviderInfo
        {
            return new ProviderInfo($this->name, ucfirst($this->name), CodePolicy::Never, null, needsCredentials: false);
        }

        public function login(Credentials $credentials): Session|PendingLogin
        {
            return new Session($this->name, []);
        }

        public function completeLogin(Credentials $credentials, PendingLogin $pending, #[SensitiveParameter] string $code): Session
        {
            return new Session($this->name, []);
        }

        public function accounts(Session $session): array
        {
            return [new Account('1234567890', 'CARD …7890')];
        }

        public function movements(Session $session, Account $account, DateRange $range): MovementBatch
        {
            return new MovementBatch([]);
        }
    };
}

it('refuses a provider it does not know', function () {
    expect(fn () => app(ProviderRegistry::class)->make('nope', new NullStateStore))->toThrow(UnknownProvider::class);
});

it('makes a registered provider with the given state store', function () {
    $registry = new ProviderRegistry;
    $registry->register('fake', fn (StateStore $state) => fakeProvider('fake', $state));
    $state = new NullStateStore;

    $provider = $registry->make('fake', $state);

    expect($provider->info()->name)->toBe('fake')
        ->and($provider->state)->toBe($state);
});

it('lists providers in registration order', function () {
    $registry = new ProviderRegistry;
    $before = $registry->names();

    $registry->register('zeta', fn (StateStore $state) => fakeProvider('zeta'));
    $registry->register('alpha', fn (StateStore $state) => fakeProvider('alpha'));

    expect($registry->names())->toBe([...$before, 'zeta', 'alpha']);
});

it('replaces a provider registered again under the same name', function () {
    $registry = new ProviderRegistry;
    $registry->register('fake', fn (StateStore $state) => fakeProvider('first'));
    $registry->register('fake', fn (StateStore $state) => fakeProvider('second'));

    expect($registry->make('fake', new NullStateStore)->info()->name)->toBe('second')
        ->and(array_count_values($registry->names())['fake'])->toBe(1);
});

it('is shared across the application', function () {
    app(ProviderRegistry::class)->register('fake', fn (StateStore $state) => fakeProvider('fake'));

    expect(app(ProviderRegistry::class)->make('fake', new NullStateStore)->info()->name)->toBe('fake');
});

it('marks every parameter of the provider contract carrying a secret as sensitive', function (string $method, string $parameter) {
    expect((new ReflectionParameter([Provider::class, $method], $parameter))->getAttributes(SensitiveParameter::class))->toHaveCount(1);
})->with([
    'login credentials' => ['login', 'credentials'],
    'complete login credentials' => ['completeLogin', 'credentials'],
    'complete login code' => ['completeLogin', 'code'],
    'accounts session' => ['accounts', 'session'],
    'movements session' => ['movements', 'session'],
]);
