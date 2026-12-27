<?php

declare(strict_types=1);

/**
 * Lives under Unit so RefreshDatabase does not wrap these runs: the installer
 * switches to a file SQLite DB and must not share the Feature suite PDO.
 */

use App\Console\Commands\InstallCommand;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Encryption\Encrypter;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;

beforeEach(function (): void {
    $directory = storage_path('framework/testing/install-'.Str::random(12));
    File::ensureDirectoryExists($directory);
    app()->useEnvironmentPath($directory);
    app()->useDatabasePath($directory);
});

afterEach(function (): void {
    File::deleteDirectory(app()->environmentPath());
});

it('registers externa:install', function () {
    expect(Artisan::all())->toHaveKey('externa:install');
});

it('cannot overwrite a production dotenv file even with --force', function () {
    $path = app()->environmentFilePath();
    $backup = File::exists($path) ? File::get($path) : null;
    File::put($path, "APP_ENV=production\nAPP_KEY=\n");

    try {
        app()->instance(InstallCommand::RUNTIME_CONFIGURATION_BINDING, false);

        $this->artisan(InstallCommand::class, ['--force' => true])
            ->expectsOutputToContain('Refusing to write .env')
            ->assertFailed();
        expect(File::get($path))->toBe("APP_ENV=production\nAPP_KEY=\n");
    } finally {
        if ($backup === null) {
            File::delete($path);
        } else {
            File::put($path, $backup);
        }
    }
});

it('refuses a cached configuration before it writes or migrates anything', function (): void {
    $cachedConfigurationPath = app()->environmentPath().'/config.php';
    File::put($cachedConfigurationPath, '<?php return [];');
    File::put(app()->environmentFilePath(), "APP_ENV=local\n");
    app()->instance(InstallCommand::RUNTIME_CONFIGURATION_BINDING, false);
    $previousCachePath = $_SERVER['APP_CONFIG_CACHE'] ?? null;
    $_SERVER['APP_CONFIG_CACHE'] = $cachedConfigurationPath;
    Process::fake();

    try {
        $this->artisan(InstallCommand::class, ['--force' => true])
            ->expectsOutputToContain('php artisan config:clear')
            ->assertFailed();
    } finally {
        if ($previousCachePath === null) {
            unset($_SERVER['APP_CONFIG_CACHE']);
        } else {
            $_SERVER['APP_CONFIG_CACHE'] = $previousCachePath;
        }
    }

    Process::assertNothingRan();
    expect(File::get(app()->environmentFilePath()))->toBe("APP_ENV=local\n");
});

it('protects the process environment under every installer command spelling', function (string $commandName): void {
    expect(app(InstallCommand::RUNTIME_CONFIGURATION_BINDING))->toBeTrue();
    File::partialMock()->shouldReceive('put')->never();

    $output = new BufferedOutput;
    $arguments = new ArgvInput(['artisan', $commandName, '--force', '--no-npm', '--no-interaction']);
    $result = app(Kernel::class)->handle($arguments, $output);

    expect($result)->toBe(InstallCommand::FAILURE)
        ->and($output->fetch())->toContain('php artisan externa:setup-link');
})->with(['externa:install', 'externa:instal', 'e:inst']);

it('preserves a valid in-memory APP_KEY into the rewritten .env', function () {
    [$envPath, $envBackup, $sqlite, $sqliteBackup, $originalDefault] = beginInstallFixtures();

    $existingKey = 'base64:'.base64_encode(Encrypter::generateKey(config('app.cipher')));
    config(['app.key' => $existingKey, 'cache.default' => 'redis', 'queue.default' => 'redis']);
    $_ENV['APP_KEY'] = $existingKey;
    $_SERVER['APP_KEY'] = $existingKey;
    putenv('APP_KEY='.$existingKey);

    File::put($envPath, "APP_ENV=local\nAPP_KEY=\nCACHE_STORE=redis\nQUEUE_CONNECTION=redis\n");

    try {
        expectInstallQuestions()->assertSuccessful();

        $written = File::get($envPath);
        expect($written)->toContain('APP_KEY='.$existingKey)
            ->and($written)->toMatch('/^CACHE_STORE=database$/m')
            ->and(config('app.key'))->toBe($existingKey)
            ->and(config('cache.default'))->toBe('database')
            ->and(config('database.default'))->toBe('sqlite')
            ->and(Schema::connection('sqlite')->hasTable('migrations'))->toBeTrue();
    } finally {
        restoreInstallFixtures($envPath, $envBackup, $sqlite, $sqliteBackup, $originalDefault);
    }
});

it('generates APP_KEY when none is present in .env or config', function () {
    [$envPath, $envBackup, $sqlite, $sqliteBackup, $originalDefault] = beginInstallFixtures();

    config(['app.key' => '']);
    putenv('APP_KEY');
    unset($_ENV['APP_KEY'], $_SERVER['APP_KEY']);

    File::delete($envPath);

    try {
        expectInstallQuestions()->assertSuccessful();

        expect(File::get($envPath))->toMatch('/^APP_KEY=base64:.+/m')
            ->and(config('app.key'))->toStartWith('base64:');
    } finally {
        restoreInstallFixtures($envPath, $envBackup, $sqlite, $sqliteBackup, $originalDefault);
    }
});

it('migrates the minimal profile without Redis', function () {
    [$envPath, $envBackup, $sqlite, $sqliteBackup, $originalDefault] = beginInstallFixtures();

    config([
        'cache.default' => 'redis',
        'queue.default' => 'redis',
    ]);

    try {
        expectInstallQuestions(shouldSeed: true)
            ->expectsOutputToContain('php artisan externa:setup-link')
            ->assertSuccessful();

        expect(config('cache.default'))->toBe('database')
            ->and(config('queue.default'))->toBe('database')
            ->and(config('database.default'))->toBe('sqlite')
            ->and(Schema::connection('sqlite')->hasTable('permissions'))->toBeTrue()
            ->and(DB::table('roles')->where('name', 'super-admin')->exists())->toBeTrue()
            ->and(DB::table('users')->count())->toBe(0);
    } finally {
        restoreInstallFixtures($envPath, $envBackup, $sqlite, $sqliteBackup, $originalDefault);
    }
});

it('is safely re-runnable with --force', function () {
    [$envPath, $envBackup, $sqlite, $sqliteBackup, $originalDefault] = beginInstallFixtures();

    try {
        expectInstallQuestions()->assertSuccessful();

        $keyAfterFirst = config('app.key');

        expectInstallQuestions()
            ->expectsOutputToContain('Install complete.')
            ->assertSuccessful();

        expect(config('app.key'))->toBe($keyAfterFirst)
            ->and(File::get($envPath))->toContain('APP_KEY='.$keyAfterFirst)
            ->and(Schema::connection('sqlite')->hasTable('permissions'))->toBeTrue();
    } finally {
        restoreInstallFixtures($envPath, $envBackup, $sqlite, $sqliteBackup, $originalDefault);
    }
});

it('migrates and seeds the database the operator names', function (string $driver, string $port): void {
    [$envPath, $envBackup, $sqlite, $sqliteBackup, $originalDefault] = beginInstallFixtures();
    $originalConnection = config('database.connections.'.$driver);
    Process::fake();

    try {
        expectInstallQuestions(shouldSeed: true, database: $driver)
            ->expectsQuestion('DB_HOST', 'db.internal')
            ->expectsQuestion('DB_PORT', $port)
            ->expectsQuestion('DB_DATABASE', 'chosen_database')
            ->expectsQuestion('DB_USERNAME', 'chosen_user')
            ->expectsQuestion('DB_PASSWORD', 'chosen password')
            ->assertSuccessful();

        foreach (['migrate', 'db:seed'] as $artisanCommand) {
            Process::assertRan(fn (PendingProcess $process): bool => in_array($artisanCommand, (array) $process->command, true)
                && array_intersect_key($process->environment, array_flip(['DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'])) === [
                    'DB_CONNECTION' => $driver,
                    'DB_HOST' => 'db.internal',
                    'DB_PORT' => $port,
                    'DB_DATABASE' => 'chosen_database',
                    'DB_USERNAME' => 'chosen_user',
                    'DB_PASSWORD' => 'chosen password',
                ]);
        }

        expect(File::get($envPath))->toMatch('/^DB_DATABASE=chosen_database$/m');
    } finally {
        config(['database.connections.'.$driver => $originalConnection]);
        restoreInstallFixtures($envPath, $envBackup, $sqlite, $sqliteBackup, $originalDefault);
    }
})->with([
    'MySQL' => ['mysql', '3306'],
    'MariaDB' => ['mariadb', '3306'],
    'PostgreSQL' => ['pgsql', '5432'],
]);

/**
 * @return array{0: string, 1: string|null, 2: string, 3: string|null, 4: string}
 */
function beginInstallFixtures(): array
{
    app()->instance(InstallCommand::RUNTIME_CONFIGURATION_BINDING, false);

    $envPath = app()->environmentFilePath();
    $sqlite = database_path('database.sqlite');
    $sqliteBackup = File::exists($sqlite) ? File::get($sqlite) : null;

    // Fresh empty SQLite file for each install test (installer always uses this path).
    File::put($sqlite, '');
    config([
        'database.connections.sqlite.database' => $sqlite,
        'cache.default' => 'array',
        'permission.cache.store' => 'array',
    ]);
    DB::purge('sqlite');

    return [
        $envPath,
        File::exists($envPath) ? File::get($envPath) : null,
        $sqlite,
        $sqliteBackup,
        (string) config('database.default'),
    ];
}

function expectInstallQuestions(bool $shouldSeed = false, string $database = 'sqlite'): PendingCommand
{
    $databaseOptions = [
        'sqlite' => 'SQLite (local default)',
        'pgsql' => 'PostgreSQL',
        'mysql' => 'MySQL 8+',
        'mariadb' => 'MariaDB',
    ];
    $stackOptions = [
        'minimal' => 'Minimal (database queue, log broadcast — no Redis)',
        'full' => 'Full (redis queue, reverb broadcast — needs Redis)',
    ];

    $command = test()->artisan(InstallCommand::class, [
        '--force' => true,
        '--no-npm' => true,
        '--no-owner' => true,
        '--no-seed' => ! $shouldSeed,
    ])
        ->expectsQuestion('APP_NAME', 'Externa')
        ->expectsQuestion('APP_URL', 'http://localhost')
        ->expectsChoice('Database', $database, $databaseOptions)
        ->expectsChoice('Queue / broadcast profile', 'minimal', $stackOptions);

    if ($shouldSeed) {
        $command->expectsConfirmation('Run db:seed (permissions and roles)?', 'yes');
    }

    return $command->expectsQuestion('LOCAL_AI_URL (optional, blank to skip)', '');
}

function restoreInstallFixtures(
    string $envPath,
    ?string $envBackup,
    string $sqlite,
    ?string $sqliteBackup,
    string $originalDefault,
): void {
    config(['database.default' => $originalDefault]);
    DB::purge('sqlite');

    if ($envBackup === null) {
        File::delete($envPath);
    } else {
        File::put($envPath, $envBackup);
    }

    if ($sqliteBackup !== null) {
        File::put($sqlite, $sqliteBackup);
    } elseif (File::exists($sqlite)) {
        File::delete($sqlite);
    }

    putenv('APP_KEY');
    unset($_ENV['APP_KEY'], $_SERVER['APP_KEY']);
}
