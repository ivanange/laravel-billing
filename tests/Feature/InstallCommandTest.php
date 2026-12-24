<?php

declare(strict_types=1);

namespace Ivanange\Billing\Tests\Feature;

use Ivanange\Billing\Tests\TestCase;

class InstallCommandTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/billing-install-'.bin2hex(random_bytes(6));
        mkdir($this->folder.'/config', 0700, true);
        mkdir($this->folder.'/database', 0700);

        parent::setUp();
    }

    protected function getEnvironmentSetUp($app): void
    {
        // Published files go here, never into the shared test app.
        $app->useConfigPath($this->folder.'/config');
        $app->useDatabasePath($this->folder.'/database');
    }

    protected function tearDown(): void
    {
        $this->app['files']->deleteDirectory($this->folder);

        parent::tearDown();
    }

    public function test_without_a_terminal_it_publishes_the_configuration_only(): void
    {
        $this->artisan('billing:install', ['--no-interaction' => true])
            ->expectsOutputToContain('billing:check-coverage')
            ->expectsOutputToContain('billing:reconcile-payments')
            ->assertSuccessful();

        $this->assertFileExists($this->folder.'/config/billing.php');
        $this->assertDirectoryDoesNotExist($this->folder.'/database/migrations');
    }

    public function test_it_keeps_the_apps_changes_unless_forced(): void
    {
        file_put_contents($file = $this->folder.'/config/billing.php', '<?php return ["mine" => true];');

        $this->artisan('billing:install', ['--no-interaction' => true])->assertSuccessful();
        $this->assertStringContainsString('mine', (string) file_get_contents($file));

        $this->artisan('billing:install', ['--no-interaction' => true, '--force' => true])->assertSuccessful();
        $this->assertStringNotContainsString('mine', (string) file_get_contents($file));
    }

    public function test_it_publishes_the_migrations_when_asked(): void
    {
        $this->artisan('billing:install')
            ->expectsConfirmation('Publish the migrations too? Only needed to change them.', 'yes')
            ->expectsOutputToContain('run_migrations')
            ->assertSuccessful();

        $this->assertNotEmpty(glob($this->folder.'/database/migrations/*_add_receipts.php'));
    }
}
