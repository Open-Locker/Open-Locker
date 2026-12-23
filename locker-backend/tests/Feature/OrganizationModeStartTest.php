<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\MultiOrganizationModeOffException;
use App\Models\Organization;
use App\Services\OrganizationModeGuard;
use Closure;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * ADR-0067 decision 21: multi-organization mode is one-way. With more than one
 * organization, no serving process starts while the mode is off.
 */
class OrganizationModeStartTest extends TestCase
{
    use RefreshDatabase;
    use WithConsoleEvents;

    #[DataProvider('servingCommands')]
    public function test_a_serving_command_does_not_start_in_the_forbidden_state(string $command): void
    {
        $this->assertArrayHasKey($command, Artisan::all());
        $this->useMode(false, organizations: 2);

        $this->expectException(MultiOrganizationModeOffException::class);

        $this->startCommand($command);
    }

    #[DataProvider('servingCommands')]
    public function test_a_serving_command_starts_in_the_permitted_states(string $command): void
    {
        $this->useMode(false, organizations: 1);
        $this->startCommand($command);

        $this->useMode(true, organizations: 1);
        $this->startCommand($command);

        $this->useMode(true, organizations: 2);
        $this->startCommand($command);

        $this->addToAssertionCount(1);
    }

    /**
     * Written out, so that a command removed from the guard fails a test.
     *
     * @return array<string, array{string}>
     */
    public static function servingCommands(): array
    {
        return [
            'mqtt:listen' => ['mqtt:listen'],
            'queue:listen' => ['queue:listen'],
            'queue:work' => ['queue:work'],
            'reverb:start' => ['reverb:start'],
            'schedule:run' => ['schedule:run'],
            'schedule:work' => ['schedule:work'],
            'serve' => ['serve'],
        ];
    }

    public function test_the_guard_runs_when_artisan_runs_a_worker(): void
    {
        $this->useMode(false, organizations: 1);
        $this->assertSame(0, Artisan::call('queue:work', ['--once' => true, '--sleep' => 0]));

        $this->useMode(false, organizations: 2);
        $this->expectException(MultiOrganizationModeOffException::class);

        Artisan::call('queue:work', ['--once' => true, '--sleep' => 0]);
    }

    public function test_the_error_says_what_is_wrong_and_how_to_correct_it(): void
    {
        $this->useMode(false, organizations: 3);

        try {
            app(OrganizationModeGuard::class)->ensureAllowed();
            $this->fail('The guard must refuse the forbidden state.');
        } catch (MultiOrganizationModeOffException $exception) {
            $this->assertStringContainsString('3 organizations', $exception->getMessage());
            $this->assertStringContainsString('Set MULTI_ORGANIZATION=true', $exception->getMessage());
            $this->assertStringContainsString('--force-recreate', $exception->getMessage());
            $this->assertStringContainsString('php artisan config:clear', $exception->getMessage());
        }
    }

    public function test_the_web_server_check_fails_only_in_the_forbidden_state(): void
    {
        $this->useMode(false, organizations: 1);
        $this->artisan('organizations:check-mode')->assertSuccessful();

        $this->useMode(false, organizations: 2);
        $this->artisan('organizations:check-mode')
            ->expectsOutputToContain('Set MULTI_ORGANIZATION=true')
            ->assertFailed();

        $this->useMode(true, organizations: 2);
        $this->artisan('organizations:check-mode')->assertSuccessful();
    }

    #[DataProvider('recoveryCommands')]
    public function test_a_recovery_command_runs_in_the_forbidden_state(string $command): void
    {
        $this->useMode(false, organizations: 2);

        $this->assertSame(0, Artisan::call($command));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function recoveryCommands(): array
    {
        return [
            'config:clear' => ['config:clear'],
            'config:cache' => ['config:cache'],
            'package:discover' => ['package:discover'],
            'migrate' => ['migrate'],
            'migrate:status' => ['migrate:status'],
            'first-admin:create' => ['first-admin:create'],
        ];
    }

    public function test_a_database_without_the_organizations_table_is_permitted(): void
    {
        config()->set('organizations.multi_organization', false);
        DB::statement('DROP TABLE organizations CASCADE');

        app(OrganizationModeGuard::class)->ensureAllowed();
        $this->startCommand('queue:work');

        $this->addToAssertionCount(1);
    }

    public function test_an_unreachable_database_stops_no_build_or_install_command(): void
    {
        $this->withUnreachableDatabase(function (): void {
            $this->assertSame(0, Artisan::call('package:discover'));
            $this->assertSame(0, Artisan::call('config:clear'));
            $this->assertSame(0, Artisan::call('config:cache'));
        });
    }

    /**
     * A worker that starts before the database must not skip the check. It
     * stops with the connection error, and its supervisor starts it again.
     */
    public function test_an_unreachable_database_reports_the_connection_not_the_mode(): void
    {
        $this->expectException(PDOException::class);

        $this->withUnreachableDatabase(fn () => $this->startCommand('queue:work'));
    }

    #[DataProvider('composeFiles')]
    public function test_the_guard_knows_every_artisan_command_that_a_compose_service_runs(string $file): void
    {
        $commands = [];
        foreach (Yaml::parseFile(base_path($file))['services'] as $service) {
            if (preg_match('/^php artisan (\S+)/', (string) ($service['command'] ?? ''), $match) === 1) {
                $commands[] = $match[1];
            }
        }

        $this->assertNotEmpty($commands);
        $this->assertSame([], array_diff($commands, OrganizationModeGuard::SERVING_COMMANDS));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function composeFiles(): array
    {
        return [
            'development' => ['docker-compose.yml'],
            'production' => ['docker-compose.prod.yml'],
            'coolify' => ['docker-compose.prod.coolify.yml'],
        ];
    }

    public function test_the_entrypoint_checks_only_a_container_that_serves_web_requests(): void
    {
        [$exitCode, $output] = $this->runEntrypointScript('true', artisanExitCode: 1);
        $this->assertSame(1, $exitCode, 'A refused check must stop the container.');
        $this->assertStringContainsString('/var/www/html/artisan organizations:check-mode', $output);

        [$exitCode] = $this->runEntrypointScript('true', artisanExitCode: 0);
        $this->assertSame(0, $exitCode);

        // `docker compose run app php artisan config:clear` must stay possible.
        [$exitCode, $output] = $this->runEntrypointScript('false', artisanExitCode: 1);
        $this->assertSame(0, $exitCode);
        $this->assertSame('', $output);
    }

    public function test_the_image_contains_the_entrypoint_check(): void
    {
        $this->assertStringContainsString(
            'COPY --chmod=755 docker/entrypoint.d/60-organization-mode.sh /etc/entrypoint.d/60-organization-mode.sh',
            (string) file_get_contents(base_path('docker/8.4/Dockerfile')),
        );
    }

    /**
     * Runs the script with a `php` that prints its arguments.
     *
     * @return array{int|null, string}
     */
    private function runEntrypointScript(string $isDefaultCommand, int $artisanExitCode): array
    {
        $script = 'php() { echo "$@"; return '.$artisanExitCode.'; }; . "$0"';
        $process = new Process(
            ['sh', '-c', $script, base_path('docker/entrypoint.d/60-organization-mode.sh')],
            env: ['SERVERSIDEUP_DEFAULT_COMMAND' => $isDefaultCommand],
        );
        $process->run();

        return [$process->getExitCode(), $process->getOutput()];
    }

    private function useMode(bool $multiOrganization, int $organizations): void
    {
        config()->set('organizations.multi_organization', $multiOrganization);

        for ($number = Organization::query()->count() + 1; $number <= $organizations; $number++) {
            Organization::query()->create(['name' => 'Organization '.$number, 'slug' => 'organization-'.$number]);
        }

        $this->assertSame($organizations, Organization::query()->count());
    }

    /**
     * Restores the default connection, which RefreshDatabase rolls back.
     */
    private function withUnreachableDatabase(Closure $callback): void
    {
        $default = config('database.default');
        config()->set('organizations.multi_organization', false);
        config()->set('database.connections.unreachable', [...config('database.connections.pgsql'), 'host' => '127.0.0.1', 'port' => 1]);
        config()->set('database.default', 'unreachable');

        try {
            $callback();
        } finally {
            config()->set('database.default', $default);
        }
    }

    private function startCommand(string $command): void
    {
        event(new CommandStarting($command, new ArrayInput([]), new NullOutput));
    }
}
