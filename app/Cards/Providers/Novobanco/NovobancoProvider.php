<?php

namespace App\Cards\Providers\Novobanco;

use App\Cards\Account;
use App\Cards\Amount;
use App\Cards\CodePolicy;
use App\Cards\Contracts\Provider;
use App\Cards\Credentials;
use App\Cards\DateRange;
use App\Cards\Exceptions\LoginFailed;
use App\Cards\Exceptions\LoginNotApproved;
use App\Cards\Exceptions\ProviderResponseChanged;
use App\Cards\Movement;
use App\Cards\MovementBatch;
use App\Cards\PendingLogin;
use App\Cards\ProviderInfo;
use App\Cards\Session;
use Carbon\CarbonImmutable;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Support\Str;
use LogicException;

/**
 * The credit cards of a Novobanco login. Novobanco sends no code: every
 * login is approved in its app, which the login waits for.
 */
final class NovobancoProvider implements Provider
{
    private const string NAME = 'novobanco';

    /**
     * How many characters of a fixed-width description hold the merchant;
     * the city and the country follow.
     */
    private const int MERCHANT_WIDTH = 25;

    /**
     * The shortest description that holds the merchant, the city and the
     * country.
     */
    private const int FIXED_WIDTH_LENGTH = 37;

    public function __construct(
        private readonly NovobancoAuthService $auth,
        private readonly NovobancoMovementService $movementService,
    ) {}

    public function info(): ProviderInfo
    {
        return new ProviderInfo(self::NAME, 'Novobanco', CodePolicy::AppApproval, null);
    }

    /**
     * Logs in up to the approval in the app, which Novobanco asks for on
     * every login. The pending login holds the session cookies and what
     * the approval is polled with, never the PIN, the username or the PIN
     * as encoded for the site.
     *
     * @throws LoginFailed when the username or the PIN is refused, or cannot be one
     */
    public function login(#[\SensitiveParameter] Credentials $credentials): PendingLogin
    {
        return new PendingLogin(self::NAME, $this->auth->start($credentials)->toArray());
    }

    /**
     * Waits for the login to be approved in the app, for at most 90 seconds
     * from now, and finishes it. There is no code, so $code is ignored.
     *
     * @throws LoginNotApproved when the login is refused, expires, fails or is not approved in time
     * @throws LogicException when the pending login is not one login() made
     */
    public function completeLogin(
        #[\SensitiveParameter] Credentials $credentials,
        #[\SensitiveParameter] PendingLogin $pending,
        #[\SensitiveParameter] string $code,
    ): Session {
        $challenge = NovobancoChallenge::fromArray($pending->state)
            ?? throw new LogicException('The pending login holds no Novobanco challenge.');

        return new Session(self::NAME, ['cookies' => $this->auth->finish($challenge)]);
    }

    /**
     * Every card of the login, labelled by the last 4 digits of its number
     * when Novobanco gives them. Cards that would share a label are
     * numbered, so each label names one card.
     *
     * @return list<Account>
     */
    public function accounts(#[\SensitiveParameter] Session $session): array
    {
        $accounts = [];
        $seen = [];

        foreach ($this->movementService->cards($this->jar($session)) as $card) {
            $digits = $card['number'] !== null && preg_match('/(\d{4})\z/', trim($card['number']), $match) === 1 ? $match[1] : '';
            $seen[$digits] = ($seen[$digits] ?? 0) + 1;
            $label = $seen[$digits] === 1 ? 'Card' : "Card {$seen[$digits]}";

            $accounts[] = new Account($card['id'], $digits === '' ? $label : "{$label} ".Account::masked($digits));
        }

        return $accounts;
    }

    /**
     * Reads the card's movements back to the start of the range, and keeps
     * only those whose Lisbon date is in it. When the listing stopped for a
     * second approval in the app, the days before the newest day of the
     * last page read, or before the end of the range when that is sooner,
     * may be missing: rows are grouped by statement and not sorted by date,
     * so the unread pages can hold movements up to that day.
     */
    public function movements(#[\SensitiveParameter] Session $session, Account $account, DateRange $range): MovementBatch
    {
        $listing = $this->movementService->fetch($this->jar($session), $account->id, $range->from);
        $movements = [];

        foreach ($listing->rows as $row) {
            [$id, $date, $description, $cents] = $this->read($row);

            if (! $range->contains($date)) {
                continue;
            }

            $movements[] = new Movement(
                provider: self::NAME,
                account: $account->label,
                date: $date->toDateString(),
                description: $this->payee($description),
                details: null,
                amount: Amount::fromCents($cents),
                currency: 'EUR',
                settled: true,
                id: $id,
            );
        }

        if (! $listing->stoppedForApproval || $listing->lastPageNewestDay === null) {
            return new MovementBatch($movements);
        }

        return new MovementBatch($movements, $listing->lastPageNewestDay->min($range->to), partial: true);
    }

    /**
     * The movement's id, its Lisbon day, its description and its amount in
     * cents.
     *
     * @param  array<mixed>  $row
     * @return array{string, CarbonImmutable, string, int}
     *
     * @throws ProviderResponseChanged when any of them cannot be read, or the movement is not in euros
     */
    private function read(array $row): array
    {
        $number = $row['numeroMovimento'] ?? null;
        $description = $row['descMovimento'] ?? null;
        $cents = $this->cents($row['montante'] ?? null);

        if (! is_int($number) || ! is_string($description) || $cents === null) {
            throw new ProviderResponseChanged('a movement has no readable number, description or amount.');
        }

        $date = $this->movementService->dateOf($row);

        if (($row['moeda'] ?? null) !== 'EUR') {
            throw new ProviderResponseChanged('a movement is not in euros.');
        }

        return [(string) $number, $date, $description, $cents];
    }

    /**
     * The amount in cents. Novobanco gives it in euros as a JSON number,
     * negative for a purchase; one that is not whole cents, or does not fit
     * in them, is not read.
     */
    private function cents(mixed $amount): ?int
    {
        if (! is_int($amount) && ! is_float($amount)) {
            return null;
        }

        $cents = $amount * 100;

        if (! is_finite($cents) || abs($cents) >= PHP_INT_MAX || abs($cents - round($cents)) > 1e-6) {
            return null;
        }

        return (int) round($cents);
    }

    /**
     * A fixed-width description holds the merchant in its first 25
     * characters, then the city and the country; a shorter one is used
     * whole.
     */
    private function payee(string $description): string
    {
        if (mb_strlen($description) >= self::FIXED_WIDTH_LENGTH) {
            $description = mb_substr($description, 0, self::MERCHANT_WIDTH);
        }

        $payee = Str::squish($description);

        return $payee !== '' ? $payee : 'Novobanco';
    }

    private function jar(#[\SensitiveParameter] Session $session): CookieJar
    {
        $jar = $session->data['cookies'] ?? null;

        if (! $jar instanceof CookieJar) {
            throw new LogicException('The session holds no cookies.');
        }

        return $jar;
    }
}
