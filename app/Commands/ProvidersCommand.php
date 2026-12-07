<?php

namespace App\Commands;

use App\Cards\ProviderRegistry;
use App\Cards\State\NullStateStore;
use LaravelZero\Framework\Commands\Command;

final class ProvidersCommand extends Command
{
    /** @var string */
    protected $signature = 'providers';

    /** @var string */
    protected $description = 'List the providers, whether they ask for a code, how far back they go and the variables they read';

    /** @var string */
    protected $help = <<<'HELP'
        Writes a table with a row per provider: when it asks for a code at login, how
        many days back it serves movements ("unknown" when no limit is known), and the
        environment variables it reads the username and password from.

          <info>extrato providers</info>
        HELP;

    public function handle(ProviderRegistry $registry): int
    {
        $rows = [];

        foreach ($registry->names() as $name) {
            $info = $registry->make($name, new NullStateStore)->info();

            $rows[] = [
                $name,
                $info->code->value,
                $info->historyDays === null ? 'unknown' : "{$info->historyDays} days",
                $info->needsCredentials ? implode(', ', $info->credentialVariables()) : 'none',
            ];
        }

        $this->table(['Provider', 'Needs a code', 'History', 'Credentials'], $rows);

        return self::SUCCESS;
    }
}
