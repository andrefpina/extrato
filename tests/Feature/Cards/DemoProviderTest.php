<?php

use App\Cards\Account;
use App\Cards\CodePolicy;
use App\Cards\Credentials;
use App\Cards\DateRange;
use App\Cards\Exceptions\CodeRejected;
use App\Cards\Movement;
use App\Cards\PendingLogin;
use App\Cards\ProviderInfo;
use App\Cards\ProviderRegistry;
use App\Cards\Providers\Demo\DemoProvider;
use App\Cards\Session;
use App\Cards\State\NullStateStore;
use Carbon\CarbonImmutable;

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-06 12:00', 'Europe/Lisbon'));

    $this->demo = app(ProviderRegistry::class)->make('demo', new NullStateStore);
    $this->session = new Session('demo', []);
    $this->credit = new Account('DEMO00004321', 'Demo credit …4321');
    $this->debit = new Account('DEMO00008765', 'Demo debit …8765');
    $this->range = fn (string $from, string $to) => new DateRange(
        CarbonImmutable::parse($from, 'Europe/Lisbon'),
        CarbonImmutable::parse($to, 'Europe/Lisbon'),
    );
    $this->ids = fn (Account $account, DateRange $range) => array_map(
        fn (Movement $movement) => $movement->id,
        $this->demo->movements($this->session, $account, $range)->movements,
    );
});

it('needs no credentials and asks for a code at every login', function () {
    expect($this->demo->info())->toEqual(new ProviderInfo('demo', 'Demo', CodePolicy::EveryLogin, historyDays: 60, needsCredentials: false));
});

it('always asks for the code it shows on screen', function () {
    expect($this->demo->login(Credentials::none()))->toEqual(new PendingLogin('demo', [], 'the demo; type 123456'));
});

it('rejects any code but 123456', function () {
    $pending = $this->demo->login(Credentials::none());

    expect(fn () => $this->demo->completeLogin(Credentials::none(), $pending, '000000'))
        ->toThrow(CodeRejected::class, 'Demo did not accept the code.');
});

it('logs in with the code 123456', function () {
    $pending = $this->demo->login(Credentials::none());

    expect($this->demo->completeLogin(Credentials::none(), $pending, '123456'))->toBeInstanceOf(Session::class);
});

it('has a credit and a debit account', function () {
    expect($this->demo->accounts($this->session))->toEqual([$this->credit, $this->debit]);
});

it('returns the credit movements in the range, newest first', function () {
    $range = ($this->range)('2026-11-06', '2026-12-06');

    expect(($this->ids)($this->credit, $range))->toBe(['demo-4', 'demo-1', 'demo-2', 'demo-3'])
        ->and($this->demo->movements($this->session, $this->credit, $range)->unfetchedBefore)->toBeNull();
});

it('returns the debit movements in the range', function () {
    expect(($this->ids)($this->debit, ($this->range)('2026-11-06', '2026-12-06')))->toBe(['demo-5']);
});

it('includes the movements on both ends of the range', function () {
    expect(($this->ids)($this->credit, ($this->range)('2026-11-26', '2026-12-03')))->toBe(['demo-2', 'demo-3']);
});

it('clamps a range to 60 days back and says so', function () {
    $range = ($this->range)('2026-09-01', '2026-12-06');

    expect($this->demo->movements($this->session, $this->debit, $range)->unfetchedBefore?->toDateString())->toBe('2026-10-07')
        ->and(($this->ids)($this->debit, $range))->toBe(['demo-5', 'demo-6']);
});

it('returns no movements for a range entirely before its history', function () {
    $batch = $this->demo->movements($this->session, $this->debit, ($this->range)('2026-09-01', '2026-09-30'));

    expect($batch->movements)->toBe([])
        ->and($batch->unfetchedBefore?->toDateString())->toBe('2026-10-07');
});

it('keeps the tab and the newline in the details of demo-5', function () {
    $movements = $this->demo->movements($this->session, $this->debit, ($this->range)('2026-12-01', '2026-12-01'))->movements;

    expect($movements[0]->id)->toBe('demo-5')
        ->and($movements[0]->details)->toContain("\t")
        ->and($movements[0]->details)->toContain("\n");
});

it('returns the synthetic movements, dated from today', function () {
    $range = ($this->range)('2026-10-07', '2026-12-06');
    $rows = fn (Account $account) => array_map(
        fn (Movement $movement) => $movement->toArray(),
        $this->demo->movements($this->session, $account, $range)->movements,
    );

    expect($rows($this->credit))->toBe([
        ['provider' => 'demo', 'account' => 'Demo credit …4321', 'date' => '2026-12-06', 'description' => 'Pending: Farmácia', 'details' => 'Health', 'amount' => '-12.00', 'currency' => 'EUR', 'settled' => false, 'id' => 'demo-4'],
        ['provider' => 'demo', 'account' => 'Demo credit …4321', 'date' => '2026-12-05', 'description' => 'Café Central', 'details' => 'Restaurants', 'amount' => '-3.40', 'currency' => 'EUR', 'settled' => true, 'id' => 'demo-1'],
        ['provider' => 'demo', 'account' => 'Demo credit …4321', 'date' => '2026-12-03', 'description' => 'Livraria "Bertrand", Lisboa', 'details' => null, 'amount' => '-24.90', 'currency' => 'EUR', 'settled' => true, 'id' => 'demo-2'],
        ['provider' => 'demo', 'account' => 'Demo credit …4321', 'date' => '2026-11-26', 'description' => 'Supermercado | Loja 12', 'details' => 'Groceries', 'amount' => '-1234.56', 'currency' => 'EUR', 'settled' => true, 'id' => 'demo-3'],
    ])->and($rows($this->debit))->toBe([
        ['provider' => 'demo', 'account' => 'Demo debit …8765', 'date' => '2026-12-01', 'description' => 'Transferência recebida', 'details' => "Ref:\tsalary\nDecember", 'amount' => '1500.00', 'currency' => 'EUR', 'settled' => true, 'id' => 'demo-5'],
        ['provider' => 'demo', 'account' => 'Demo debit …8765', 'date' => '2026-10-27', 'description' => 'Old movement', 'details' => null, 'amount' => '-5.00', 'currency' => 'EUR', 'settled' => true, 'id' => 'demo-6'],
    ]);
});

it('marks every parameter carrying a secret as sensitive', function (string $class, string $method, string $parameter) {
    expect((new ReflectionParameter([$class, $method], $parameter))->getAttributes(SensitiveParameter::class))->toHaveCount(1);
})->with([
    'login credentials' => [DemoProvider::class, 'login', 'credentials'],
    'complete login credentials' => [DemoProvider::class, 'completeLogin', 'credentials'],
    'complete login code' => [DemoProvider::class, 'completeLogin', 'code'],
    'accounts session' => [DemoProvider::class, 'accounts', 'session'],
    'movements session' => [DemoProvider::class, 'movements', 'session'],
]);
