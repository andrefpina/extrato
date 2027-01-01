<?php

namespace App\Commands;

use App\Cards\Account;
use App\Cards\Contracts\Provider;
use App\Cards\DateRange;
use App\Cards\Exceptions\UnknownProvider;
use App\Cards\Movement;
use App\Cards\ProviderInfo;
use App\Cards\ProviderRegistry;
use App\Cards\Session;
use App\Commands\Concerns\LogsIn;
use App\Commands\Concerns\SummarisesErrors;
use App\Output\Formats;
use App\Output\NumberStyle;
use App\Output\UnknownLocale;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LaravelZero\Framework\Commands\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

final class ExportCommand extends Command
{
    use LogsIn;
    use SummarisesErrors;

    /** @var string */
    protected $signature = 'export
        {provider : The provider to export from, as "providers" lists it}
        {--from= : The first day, YYYY-MM-DD (default: 30 days before --to)}
        {--to= : The last day, YYYY-MM-DD (default: today in Lisbon)}
        {--account= : Only this card or account: its last 4 digits, or its full label as "accounts" lists it}
        {--format=csv : json, csv, tsv or markdown}
        {--o|output= : A file to write instead of standard output}
        {--locale= : Write numbers as this locale does, for example pt-PT (also EXTRATO_LOCALE)}
        {--state-dir= : A folder for state kept between runs (also EXTRATO_STATE_DIR)}';

    /** @var string */
    protected $description = 'Export the movements of a date range as JSON, CSV, TSV or Markdown';

    /** @var string */
    protected $help = <<<'HELP'
        Writes the movements from --from to --to, both days included, of every card or
        account the login can see, or only of --account. Credentials come from the
        environment, or else a prompt; "providers" lists the variables each one reads.

        Try it with the demo, whose code is 123456:
          <info>extrato export demo</info>

        Cetelem's movements in November, as a CSV file for Excel in Portugal:
          <info>extrato export cetelem --from=2026-11-01 --to=2026-11-30 --locale=pt-PT -o november.csv</info>
        HELP;

    public function handle(ProviderRegistry $registry): int
    {
        // Bad usage, an --output folder that can't be written to included,
        // ends the run before login is tried. The state folder comes after,
        // as it is made when missing: bad usage makes no folder.
        // A bare --format gives null rather than the default, hence ?? 'csv'.
        try {
            $info = $this->providerInfo($registry);
            $formatter = Formats::make($this->option('format') ?? 'csv', $this->numberStyle());
            $range = $this->range();
            $this->checkOutputFolder();
        } catch (UnknownProvider|InvalidArgumentException $e) {
            $this->note($e->getMessage());

            return self::INVALID;
        }

        $state = $this->stateStore($info);

        try {
            $provider = $registry->make($this->argument('provider'), $state);
            $session = $this->logIn($provider);
            $accounts = $this->selectAccounts($provider->accounts($session));

            if ($accounts === null) {
                return self::INVALID;
            }

            $movements = $this->fetch($provider, $session, $accounts, $range, $info);
            $export = $formatter->format($movements);
        } catch (Throwable $e) {
            return $this->failed($e, $info);
        }

        return $this->write($export, count($movements));
    }

    /**
     * From --locale, else EXTRATO_LOCALE. With neither, or an empty one,
     * the neutral style.
     *
     * @throws UnknownLocale when the intl extension has no data for the locale
     */
    private function numberStyle(): NumberStyle
    {
        $locale = $this->option('locale') ?? $this->environment('EXTRATO_LOCALE');

        return $locale === null || $locale === '' ? NumberStyle::neutral() : NumberStyle::forLocale($locale);
    }

    /**
     * @throws InvalidArgumentException when a date is not a real one written YYYY-MM-DD, or --from is after --to
     */
    private function range(): DateRange
    {
        $to = $this->day('to') ?? CarbonImmutable::now(DateRange::TIMEZONE)->startOfDay();
        $from = $this->day('from') ?? $to->subDays(30);

        if ($from->greaterThan($to)) {
            throw new InvalidArgumentException(sprintf('--from %s is after --to %s.', $from->toDateString(), $to->toDateString()));
        }

        return new DateRange($from, $to);
    }

    /**
     * The day an option names, read in Lisbon whatever PHP's default
     * timezone, or null when the option is not given.
     *
     * @throws InvalidArgumentException when it is not a real date written YYYY-MM-DD
     */
    private function day(string $option): ?CarbonImmutable
    {
        $value = $this->option($option);

        if (! is_string($value)) {
            return null;
        }

        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $parts) !== 1 || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new InvalidArgumentException(sprintf('--%s must be a real date written YYYY-MM-DD, not "%s".', $option, $value));
        }

        return CarbonImmutable::parse($value, DateRange::TIMEZONE);
    }

    /**
     * The folder --output names a file in must exist and be writable. It is
     * checked before login, so a typo or a read-only mount is found before
     * a code is typed rather than after.
     *
     * @throws InvalidArgumentException when the folder does not exist, or can't be written to
     */
    private function checkOutputFolder(): void
    {
        $path = $this->option('output');

        if ($path === null || $path === '') {
            return;
        }

        $folder = dirname($path);

        if (! is_dir($folder)) {
            throw new InvalidArgumentException(sprintf('The --output folder %s does not exist.', $folder));
        }

        if (! is_writable($folder)) {
            throw new InvalidArgumentException(sprintf('Could not write to the --output folder %s.', $folder));
        }
    }

    /**
     * Every account, or only the one --account names. When it names none,
     * or more than one, it says so on standard error and returns null.
     *
     * @param  list<Account>  $accounts
     * @return list<Account>|null
     */
    private function selectAccounts(array $accounts): ?array
    {
        $needle = $this->option('account');

        if ($needle === null) {
            return $accounts;
        }

        $matches = array_values(array_filter($accounts, fn (Account $account) => $account->matches($needle)));

        if (count($matches) === 1) {
            return $matches;
        }

        $this->note($matches === []
            ? '--account matches no account; give the last 4 digits or the full label of one of: '.self::labels($accounts).'.'
            : '--account matches more than one account; give the full label of one of: '.self::labels($matches).'.');

        return null;
    }

    /**
     * @param  list<Account>  $accounts
     */
    private static function labels(array $accounts): string
    {
        return implode(', ', array_map(fn (Account $account) => "\"{$account->label}\"", $accounts));
    }

    /**
     * One movements() call per account, in order. It warns on standard
     * error when the provider served only part of the range, listed part
     * of it only in part, or served nothing.
     *
     * @param  list<Account>  $accounts
     * @return list<Movement>
     */
    private function fetch(Provider $provider, Session $session, array $accounts, DateRange $range, ProviderInfo $info): array
    {
        $movements = [];
        $servedFrom = [];
        $partialBefore = [];

        foreach ($accounts as $account) {
            $batch = $provider->movements($session, $account, $range);
            array_push($movements, ...$batch->movements);

            if ($batch->unfetchedBefore !== null) {
                $date = $batch->unfetchedBefore->setTimezone(DateRange::TIMEZONE)->toDateString();

                if ($batch->partial) {
                    $partialBefore[$date] = true;
                } else {
                    $servedFrom[$date] = true;
                }
            }
        }

        foreach (array_keys($servedFrom) as $date) {
            $this->note("Warning: {$info->label} only serves movements from {$date}; earlier days were not fetched.");
        }

        foreach (array_keys($partialBefore) as $date) {
            $this->note("Warning: {$info->label}: movements before {$date} may be missing, as listing them needs a second approval in the app.");
        }

        if ($movements === []) {
            $this->note(sprintf('Warning: no movements from %s to %s.', $range->from->toDateString(), $range->to->toDateString()));
        }

        return $movements;
    }

    /**
     * Writes the export to standard output as it is, even under -q, which
     * quiets messages, not data; or whole to --output. Returns the exit code.
     */
    private function write(string $export, int $count): int
    {
        $path = $this->option('output');

        if ($path === null || $path === '') {
            $this->output->write($export, false, OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET);

            return self::SUCCESS;
        }

        if (! $this->writeFile($path, $export)) {
            $this->note(sprintf('Could not write %s.', $path));

            return self::FAILURE;
        }

        $this->note(sprintf('Wrote %d %s to %s', $count, Str::plural('movement', $count), $path));

        return self::SUCCESS;
    }

    /**
     * Writes to a temporary file beside $path, then renames it over $path,
     * so a failure leaves $path as it was. The temporary file is removed on
     * any failure.
     */
    private function writeFile(string $path, string $content): bool
    {
        $temporary = sprintf('%s.tmp-%s', $path, bin2hex(random_bytes(6)));

        // Created under a umask of 0077, then made 0600 before anything is
        // in it, as a default ACL on the folder would override the umask.
        // So no one else can open it, even before anything is in it; the
        // rename keeps the mode.
        $umask = umask(0077);
        $handle = @fopen($temporary, 'x');
        umask($umask);

        if ($handle === false) {
            return false;
        }

        if (! @chmod($temporary, 0600)) {
            @fclose($handle);
            @unlink($temporary);

            return false;
        }

        $written = @fwrite($handle, $content) === strlen($content);

        if (@fclose($handle) && $written && @rename($temporary, $path)) {
            return true;
        }

        @unlink($temporary);

        return false;
    }
}
