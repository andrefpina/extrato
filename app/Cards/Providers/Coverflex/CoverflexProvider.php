<?php

namespace App\Cards\Providers\Coverflex;

use App\Cards\Account;
use App\Cards\Amount;
use App\Cards\CodePolicy;
use App\Cards\Contracts\Provider;
use App\Cards\Contracts\StateStore;
use App\Cards\Credentials;
use App\Cards\DateRange;
use App\Cards\Exceptions\CodeRejected;
use App\Cards\Exceptions\ProviderResponseChanged;
use App\Cards\Exceptions\StateNotSaved;
use App\Cards\Movement;
use App\Cards\MovementBatch;
use App\Cards\PendingLogin;
use App\Cards\ProviderInfo;
use App\Cards\Session;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * The meal pocket of a Coverflex card. Coverflex asks for a code until it
 * remembers the device; the token that proves it is the one thing kept
 * between runs, in the state store.
 */
final class CoverflexProvider implements Provider
{
    private const string NAME = 'coverflex';

    private const string TIMEZONE = 'Europe/Lisbon';

    private const string DEVICE_TOKEN_KEY = 'coverflex.user_agent_token';

    /** The statuses of operations that did not go through. */
    private const array LEFT_OUT_STATUSES = ['cancelled', 'rejected'];

    /** The description of a top-up of the meal pocket, which has no merchant. */
    private const string TOP_UP_DESCRIPTION = 'Carregamento de alimentação';

    /** The description of any other operation without a merchant. */
    private const string NO_MERCHANT_DESCRIPTION = 'Coverflex';

    public function __construct(
        private readonly StateStore $state,
        private readonly CoverflexAuthService $auth,
        private readonly CoverflexMovementService $movementService,
    ) {}

    public function info(): ProviderInfo
    {
        return new ProviderInfo(self::NAME, 'Coverflex', CodePolicy::UntilDeviceRemembered, null);
    }

    /**
     * Logs in with the remembered-device token when there is one, so no
     * code is needed; otherwise Coverflex sends a code.
     */
    public function login(#[\SensitiveParameter] Credentials $credentials): Session|PendingLogin
    {
        $token = $this->auth->attemptLogin($credentials, null, $this->state->get(self::DEVICE_TOKEN_KEY));

        return $token === null ? new PendingLogin(self::NAME, []) : new Session(self::NAME, ['token' => $token]);
    }

    /**
     * Logs in with the code, then asks Coverflex to remember the device and
     * keeps the token it gives for the next run. The token only spares the
     * next run a code, so when the state store can't keep it the login goes
     * on, and the session warns of it.
     *
     * @throws CodeRejected when Coverflex refuses the code
     */
    public function completeLogin(#[\SensitiveParameter] Credentials $credentials, PendingLogin $pending, #[\SensitiveParameter] string $code): Session
    {
        // Asking for a code again, after one was sent, is refusing it.
        $token = $this->auth->attemptLogin($credentials, $code) ?? throw new CodeRejected('the code was not accepted.');
        $trusted = $this->auth->registerTrustedDevice($token);
        $warnings = [];

        if ($trusted['user_agent_token'] !== null) {
            try {
                $this->state->put(self::DEVICE_TOKEN_KEY, $trusted['user_agent_token']);
            } catch (StateNotSaved $e) {
                $warnings[] = 'the device could not be remembered, so the next run asks for a code again. '.$e->getMessage();
            }
        }

        return new Session(self::NAME, ['token' => $trusted['token']], $warnings);
    }

    /** @return list<Account> */
    public function accounts(#[\SensitiveParameter] Session $session): array
    {
        $pocketId = $this->auth->fetchMealPocketId($this->token($session));

        return $pocketId === null ? [] : [new Account($pocketId, 'Meal')];
    }

    /**
     * Coverflex is asked for the pocket's operations from the Lisbon
     * midnight that starts the range to the one that ends it. Only those
     * whose Lisbon date is in the range are kept, so one at the closing
     * midnight is left out, whether or not Coverflex counts that instant in.
     */
    public function movements(#[\SensitiveParameter] Session $session, Account $account, DateRange $range): MovementBatch
    {
        $movements = [];

        foreach ($this->movementService->fetch($this->token($session), $account->id, $range->from, $range->to->addDay()) as $operation) {
            if (in_array($operation['status'] ?? null, self::LEFT_OUT_STATUSES, true)) {
                continue;
            }

            $executedAt = $this->executedAt($operation);

            if ($range->contains($executedAt)) {
                $movements[] = $this->movement($operation, $account, $executedAt);
            }
        }

        return new MovementBatch($movements);
    }

    /**
     * @param  array<mixed>  $operation
     *
     * @throws ProviderResponseChanged when the id, amount or direction cannot be read
     */
    private function movement(array $operation, Account $account, CarbonImmutable $executedAt): Movement
    {
        $id = $operation['id'] ?? null;
        $amount = $operation['amount'] ?? null;
        $cents = is_array($amount) ? ($amount['amount'] ?? null) : null;
        $isDebit = $operation['is_debit'] ?? null;

        // The sign comes only from is_debit, so a negative amount is unreadable.
        if (
            ! ((is_string($id) && $id !== '') || is_int($id))
            || ! ((is_int($cents) && $cents >= 0) || (is_string($cents) && ctype_digit($cents)))
            || ! is_bool($isDebit)
        ) {
            throw new ProviderResponseChanged('a movement has no readable id, amount or direction.');
        }

        return new Movement(
            provider: self::NAME,
            account: $account->label,
            date: $executedAt->toDateString(),
            description: $this->text($operation, 'merchant_name') ?? $this->descriptionWithoutMerchant($operation),
            details: $this->text($operation, 'category_slug'),
            amount: Amount::fromCents(($this->mealPocketCents($operation) ?? (int) $cents) * ($isDebit ? -1 : 1)),
            currency: 'EUR',
            settled: ($operation['status'] ?? null) === 'confirmed',
            id: (string) $id,
        );
    }

    /**
     * The meal pocket's part of the operation, in cents without a sign, from
     * its `meals` money parameter. A purchase paid partly from another pocket
     * has an amount larger than this part.
     *
     * @param  array<mixed>  $operation
     * @return int|null null when the operation lists no such part
     *
     * @throws ProviderResponseChanged when the part has no readable amount
     */
    private function mealPocketCents(array $operation): ?int
    {
        $parameters = $operation['description_params'] ?? null;

        if (! is_array($parameters)) {
            return null;
        }

        foreach ($parameters as $parameter) {
            if (! is_array($parameter) || ($parameter['key'] ?? null) !== 'meals' || ($parameter['type'] ?? null) !== 'money') {
                continue;
            }

            $value = $parameter['value'] ?? null;
            $cents = is_array($value) ? ($value['amount'] ?? null) : null;

            if (! is_int($cents)) {
                throw new ProviderResponseChanged('a movement has no readable id, amount or direction.');
            }

            return abs($cents);
        }

        return null;
    }

    /**
     * @param  array<mixed>  $operation
     */
    private function descriptionWithoutMerchant(array $operation): string
    {
        return ($operation['type'] ?? null) === 'attribution' ? self::TOP_UP_DESCRIPTION : self::NO_MERCHANT_DESCRIPTION;
    }

    /**
     * The operation's `executed_at`, an ISO 8601 instant, in Lisbon.
     *
     * @param  array<mixed>  $operation
     *
     * @throws ProviderResponseChanged when it cannot be read
     */
    private function executedAt(array $operation): CarbonImmutable
    {
        $value = $operation['executed_at'] ?? null;

        if (
            ! is_string($value)
            || preg_match('/\A(\d{4})-(\d{2})-(\d{2})T([01]\d|2[0-3]):[0-5]\d:[0-5]\d(\.\d{1,6})?(Z|[+-]\d{2}:?\d{2})\z/', $value, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
        ) {
            throw new ProviderResponseChanged('a movement has an unreadable date.');
        }

        return CarbonImmutable::parse($value)->setTimezone(self::TIMEZONE);
    }

    /**
     * @param  array<mixed>  $operation
     * @return string|null null when the field is missing, empty or not text
     */
    private function text(array $operation, string $field): ?string
    {
        $value = $operation[$field] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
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
