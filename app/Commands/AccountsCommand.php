<?php

namespace App\Commands;

use App\Cards\Exceptions\LoginFailed;
use App\Cards\Exceptions\UnknownProvider;
use App\Cards\ProviderRegistry;
use App\Commands\Concerns\LogsIn;
use LaravelZero\Framework\Commands\Command;
use Symfony\Component\Console\Output\OutputInterface;

final class AccountsCommand extends Command
{
    use LogsIn;

    /** @var string */
    protected $signature = 'accounts
        {provider : The provider to log in to, as "providers" lists it}
        {--state-dir= : A folder for state kept between runs (also EXTRATO_STATE_DIR)}';

    /** @var string */
    protected $description = 'List the cards or accounts a login can see, for use with --account';

    public function handle(ProviderRegistry $registry): int
    {
        try {
            $provider = $registry->make($this->argument('provider'), $this->stateStore());
            $session = $this->logIn($provider);
        } catch (UnknownProvider $e) {
            $this->note($e->getMessage());

            return self::INVALID;
        } catch (MissingInput|LoginFailed $e) {
            $this->note($e->getMessage());

            return self::FAILURE;
        }

        foreach ($provider->accounts($session) as $account) {
            $this->output->writeln($account->label, OutputInterface::OUTPUT_RAW);
        }

        return self::SUCCESS;
    }
}
