<?php

namespace App\Commands;

use App\Cards\Exceptions\UnknownProvider;
use App\Cards\ProviderRegistry;
use App\Commands\Concerns\LogsIn;
use App\Commands\Concerns\SummarisesErrors;
use InvalidArgumentException;
use LaravelZero\Framework\Commands\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

final class AccountsCommand extends Command
{
    use LogsIn;
    use SummarisesErrors;

    /** @var string */
    protected $signature = 'accounts
        {provider : The provider to log in to, as "providers" lists it}
        {--state-dir= : A folder for state kept between runs (also EXTRATO_STATE_DIR)}';

    /** @var string */
    protected $description = 'List the cards or accounts a login can see, for use with --account';

    /** @var string */
    protected $help = <<<'HELP'
        Logs in as export does and writes one label per line, with numbers masked to
        their last 4 digits. Give export --account a label, or its last 4 digits.

        Try it with the demo, whose code is 123456:
          <info>extrato accounts demo</info>
        HELP;

    public function handle(ProviderRegistry $registry): int
    {
        // Bad usage, a state folder that can't be written to included, ends
        // the run before login is tried.
        try {
            $info = $this->providerInfo($registry);
            $state = $this->stateStore();
        } catch (UnknownProvider|InvalidArgumentException $e) {
            $this->note($e->getMessage());

            return self::INVALID;
        }

        try {
            $provider = $registry->make($this->argument('provider'), $state);
            $accounts = $provider->accounts($this->logIn($provider));
        } catch (Throwable $e) {
            return $this->failed($e, $info);
        }

        // Even under -q, which quiets messages, not data.
        foreach ($accounts as $account) {
            $this->output->writeln($account->label, OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET);
        }

        return self::SUCCESS;
    }
}
