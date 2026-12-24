<?php

declare(strict_types=1);

namespace Ivanange\Billing\Console;

use Illuminate\Console\Command;

/** Never overwrites a published file without --force, and never runs migrations. */
class InstallCommand extends Command
{
    protected $signature = 'billing:install {--force : Overwrite files that are already published}';

    protected $description = 'Publish the billing configuration and show the next steps';

    public function handle(): int
    {
        $this->publish('billing-config');

        if ($this->input->isInteractive() && $this->confirm(__('billing::billing.console.publish_migrations'))) {
            $this->publish('billing-migrations');
            $this->warn(__('billing::billing.console.migrations_published'));
        }

        $this->newLine();
        $this->line(__('billing::billing.console.next_keys'));
        $this->line(__('billing::billing.console.next_migrate'));
        $this->line(__('billing::billing.console.next_schedule'));
        $this->newLine();
        $this->line("    Schedule::command('billing:check-coverage')->dailyAt('08:00');");
        $this->line("    Schedule::command('billing:reconcile-payments')->everyFifteenMinutes();");

        return self::SUCCESS;
    }

    private function publish(string $tag): void
    {
        $this->call('vendor:publish', ['--tag' => $tag, '--force' => (bool) $this->option('force')]);
    }
}
