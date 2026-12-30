<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\URL;
use Laravel\Fortify\Fortify;
use Tests\Support\ReleaseUpgradeFixtures;

[, $phase, $evidence, $repository] = $argv;
$installation = getcwd();
require $installation.'/vendor/autoload.php';
$application = require $installation.'/bootstrap/app.php';
$application->make(ConsoleKernel::class)->bootstrap();
// A standalone Laravel bootstrap otherwise renders uncaught failures as Artisan
// output and can return status zero to the shell.
set_exception_handler(static function (Throwable $exception): never {
    fwrite(STDERR, (string) $exception."\n");
    exit(1);
});
require $repository.'/tests/Support/ReleaseUpgradeFixtures.php';
require __DIR__.'/fixture.php';
require __DIR__.'/response.php';

if (DB::getDriverName() !== getenv('DB_CONNECTION') || DB::connection()->getDatabaseName() !== getenv('DB_DATABASE')) {
    throw new RuntimeException('The application is connected to a database outside this rehearsal.');
}

if ($phase === 'upgrade') {
    require __DIR__.'/ownerless.php';
    exit(upgradeWithOwnerlessParity($application->make(ConsoleKernel::class), $evidence));
}

if ($phase === 'seed') {
    $fixture = seedUpgradeInstallation();
    $availableMigrations = array_map(fn (string $file): string => basename($file, '.php'), glob($repository.'/database/migrations/*.php'));
    $ranMigrations = DB::table('migrations')->pluck('migration')->all();
    $prerequisites = [
        ReleaseUpgradeFixtures::LEGACY_OIDC_SUBJECTS_MIGRATION => Schema::hasColumn('users', 'oidc_sub'),
        ReleaseUpgradeFixtures::PENDING_TOOL_CALL_API_KEY_MIGRATION => Schema::hasTable('pending_tool_calls'),
        ReleaseUpgradeFixtures::API_KEY_SCOPES_MIGRATION => Schema::hasColumn('api_keys', 'files_scope') && Schema::hasColumn('api_keys', 'scopes'),
        ReleaseUpgradeFixtures::API_KEY_OAUTH_CLIENT_MIGRATION => Schema::hasColumn('api_keys', 'previous_key_hash') && Schema::hasColumn('pending_tool_calls', 'api_key_id'),
        ReleaseUpgradeFixtures::API_KEYS_ROLE_RESTRICT_MIGRATION => Schema::hasColumn('api_keys', 'scopes') && ! Schema::hasColumn('api_keys', 'read_only'),
    ];
    $pending = array_values(array_filter(
        array_diff($availableMigrations, $ranMigrations),
        fn (string $migration): bool => $prerequisites[$migration] ?? true,
    ));
    $snapshot = ReleaseUpgradeFixtures::seed($pending);
    // The UTC normalization is only valid when the target converts the group tables'
    // TIMESTAMP columns to DATETIME (2026_12_03_114004_enforce_access_group_boundaries).
    // On a target that keeps TIMESTAMP, the after-read stays in the session time zone and
    // the raw snapshot comparison is already frame-consistent.
    if (DB::getDriverName() === 'mysql'
        && in_array('2026_12_03_114004_enforce_access_group_boundaries', $availableMigrations, true)) {
        $snapshot['mysqlGroupTimestampsUtc'] = snapshotGateGroupTimestampsUtc($snapshot['tables']);
    }

    writeGateJson($evidence.'/rows-before.json', $snapshot);
    writeGateJson($evidence.'/fixture.json', $fixture);
    printf("Seeded %d users, %d editorial desks, %d tracked files and %d bearer credentials.\n",
        count($fixture['users']), count($fixture['collections']), count($fixture['files']), count($fixture['keys']));
    exit(0);
}

$fixture = readGateJson($evidence.'/fixture.json');
Http::preventStrayRequests();
Queue::fake();

if ($phase === 'ui') {
    config(['inertia.testing.ensure_pages_exist' => false]);
    $kernel = $application->make(HttpKernel::class);
    $errors = [];

    foreach (['/login' => null, '/dashboard' => $fixture['users']['admin'], '/collections' => $fixture['users']['admin']] as $path => $userId) {
        $response = gateRequest($kernel, 'GET', $path, '127.20.0.1', null, $userId, ['HTTP_X_INERTIA' => 'true']);
        printf("%s %d\n", $path, $response['status']);

        if ($response['status'] !== 200 || ! isset($response['body']['component'])) {
            $errors[] = "{$path} did not return an Inertia page.";
        }
    }

    exit(reportGateViolations($errors));
}

if (! in_array($phase, ['before', 'after'], true)) {
    throw new InvalidArgumentException("Unknown probe phase {$phase}.");
}

$inventory = gateInventory();
$files = gateFiles($installation.'/storage/app');
writeGateJson("{$evidence}/inventory-{$phase}.json", $inventory);
writeGateJson("{$evidence}/files-{$phase}.json", $files);
$violations = [];

if ($phase === 'after') {
    $snapshot = readGateJson($evidence.'/rows-before.json');
    foreach ($snapshot['mysqlGroupTimestampsUtc'] ?? [] as $table => $rows) {
        foreach ($rows as $rowKey => $columns) {
            $snapshot['tables'][$table]['rows'][$rowKey] = array_replace($snapshot['tables'][$table]['rows'][$rowKey], $columns);
        }
    }
    $violations = ReleaseUpgradeFixtures::violations($snapshot, shouldCheckUpgradeWrittenColumns: true);
    array_push($violations, ...verifyGateLegacyTransforms($snapshot['tables']));
    array_push($violations, ...compareGateInventory(readGateJson($evidence.'/inventory-before.json'), $inventory));
    array_push($violations, ...verifyGatePasswordSignIn($fixture));
    array_push($violations, ...verifyGateEmailOwnership($application->make(HttpKernel::class), $fixture));

    foreach (readGateJson($evidence.'/files-before.json') as $path => $hash) {
        if (($files[$path] ?? null) !== $hash) {
            $violations[] = "Stored file {$path} disappeared or changed bytes.";
        }
    }
}

[$responses, $permissions] = captureGateResponses($application->make(HttpKernel::class), $fixture, basename($evidence));
writeGateJson("{$evidence}/responses-{$phase}.json", $responses);
writeGateJson("{$evidence}/permissions-{$phase}.json", $permissions);

if (! ($permissions['anonymous']['graphql:collections'] ?? false)
    || ! ($permissions['anonymous']['rest:newsroom:list:en'] ?? false)
    || ! ($permissions['key:owned']['rest:content:private'] ?? false)
    || ($permissions['key:revoked']['rest:newsroom:list:en'] ?? true)
    || ($permissions['anonymous']['rest:content:private'] ?? true)) {
    $violations[] = 'Fixture controls: expected anonymous and owned reads, private denial and revoked credential rejection.';
}

foreach (['en' => 'Editorial ', 'it' => 'Redazione ', 'de-DE' => 'Redaktion '] as $locale => $prefix) {
    $title = $responses['anonymous']["rest:newsroom:list:{$locale}"]['body']['data'][0]['data']['title'] ?? null;

    if (! is_string($title) || ! str_starts_with($title, $prefix)) {
        $violations[] = "Fixture controls: {$locale} did not return its stored translation.";
    }
}

$webhookSecret = DB::table('settings')->where('scope', 'project')->where('group', 'project')
    ->where('key', 'webhook_secret')->value('value');

if (! is_string($webhookSecret)
    || Crypt::decryptString(json_decode($webhookSecret, true, flags: JSON_THROW_ON_ERROR)) !== 'fixture-signing-value') {
    $violations[] = 'Fixture webhook signing secret is no longer decryptable with the installation key.';
}

if ($phase === 'after') {
    array_push($violations, ...compareGateResponses(
        readGateJson($evidence.'/responses-before.json'), $responses,
        readGateJson($evidence.'/permissions-before.json'), $permissions,
        basename($evidence),
    ));
}

printf("Captured %d tables, %d persisted files, %d actor response sets.\n", count($inventory), count($files), count($responses));
exit(reportGateViolations($violations));

/** @param array<mixed> $value JSON-serializable evidence from the disposable installation. */
function writeGateJson(string $path, array $value): void
{
    $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
    throw_if(file_put_contents($path, $json."\n") === false, RuntimeException::class, "Cannot write {$path}.");
}

/** @return array<mixed> */
function readGateJson(string $path): array
{
    return json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
}

/** @return array<string, array{columns: list<string>, rows: int, checksum: string}> */
function gateInventory(): array
{
    $inventory = [];

    foreach (Schema::getTableListing(Schema::getCurrentSchemaListing(), schemaQualified: false) as $table) {
        $columns = Schema::getColumnListing($table);
        $hashes = [];

        foreach (DB::table($table)->get() as $row) {
            $values = (array) $row;
            ksort($values);
            $hashes[] = hash('sha256', serialize($values));
        }

        sort($columns);
        sort($hashes);
        $inventory[$table] = ['columns' => $columns, 'rows' => count($hashes), 'checksum' => hash('sha256', implode('', $hashes))];
    }

    ksort($inventory);

    return $inventory;
}

/** @return array<string, string> */
function gateFiles(string $root): array
{
    $hashes = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        if ($file->isFile() && ! $file->isLink() && $file->getFilename() !== '.gitignore') {
            $hashes[substr($file->getPathname(), strlen($root) + 1)] = hash_file('sha256', $file->getPathname());
        }
    }

    ksort($hashes);

    return $hashes;
}

/**
 * The detailed shared rehearsal accounts for individual legacy rows, including
 * archived assignments. The independent inventory also catches removed columns
 * on empty tables and lost multiplicity in tables without an ID.
 *
 * @param  array<string, array{columns: list<string>, rows: int, checksum: string}>  $before
 * @param  array<string, array{columns: list<string>, rows: int, checksum: string}>  $after
 * @return list<string>
 */
function compareGateInventory(array $before, array $after): array
{
    $violations = [];
    // Both replacements are checked by value against the original rows below.
    $removedColumns = [
        'api_keys' => ['read_only', 'files_scope'],
        'agent_conversations' => ['user_id'],
        'agent_conversation_messages' => ['user_id', 'tool_calls', 'tool_results'],
    ];
    $archivedTables = ['settings', 'model_has_roles', 'user_group_role'];
    $disposableTables = ['cache', 'cache_locks'];

    foreach ($before as $table => $original) {
        if (! isset($after[$table])) {
            $violations[] = "Schema lost table {$table}.";

            continue;
        }

        $missingColumns = array_diff($original['columns'], $after[$table]['columns'], $removedColumns[$table] ?? []);

        foreach ($missingColumns as $column) {
            $violations[] = "Schema lost column {$table}.{$column}.";
        }

        if ($original['rows'] > $after[$table]['rows'] && ! in_array($table, [...$archivedTables, ...$disposableTables], true)) {
            $violations[] = "Row count decreased for {$table} from {$original['rows']} to {$after[$table]['rows']}.";
        }
    }

    return $violations;
}

/**
 * The group-boundary migration converts MySQL TIMESTAMP to UTC DATETIME.
 * Capture the source instant before losing the timezone conversion implicit
 * in TIMESTAMP. Compare its UTC representation field by field after upgrade.
 *
 * @param  array<string, array{rows: array<string, array<string, string|null>>}>  $tables
 * @return array<string, array<string, array<string, string|null>>>
 */
function snapshotGateGroupTimestampsUtc(array $tables): array
{
    $snapshot = [];
    $identities = [
        'user_groups' => ['id'],
        'user_group_user' => ['user_group_id', 'user_id'],
        'user_group_role' => ['user_group_id', 'role_id'],
    ];

    foreach ($identities as $table => $keys) {
        $columns = array_intersect(['created_at', 'updated_at', 'deleted_at'], array_keys(array_filter(
            array_column(Schema::getColumns($table), 'type_name', 'name'),
            fn (string $type): bool => $type === 'timestamp',
        )));

        foreach ($tables[$table]['rows'] as $rowKey => $original) {
            $query = DB::table($table)->where(array_intersect_key($original, array_flip($keys)));

            foreach ($columns as $column) {
                $query->selectRaw("UNIX_TIMESTAMP({$column}) AS {$column}");
            }

            if ($columns === []) {
                continue;
            }

            $instants = (array) $query->first();
            $snapshot[$table][$rowKey] = array_map(fn (mixed $timestamp): ?string => $timestamp === null
                ? null
                : gmdate('Y-m-d H:i:s', (int) $timestamp), $instants);
        }
    }

    return $snapshot;
}

/**
 * Validate the historical AI participant conversion and the key-scope and
 * email transformations against every seeded row, including those outside
 * the shared rehearsal's migration-specific fixtures.
 *
 * @param  array<string, array{rows: array<string, array<string, string|null>>}>  $tables
 * @return list<string>
 */
function verifyGateLegacyTransforms(array $tables): array
{
    $violations = [];

    foreach ($tables['users']['rows'] as $userId => $original) {
        $email = DB::table('users')->where('id', $userId)->value('email');

        if ($email !== mb_strtolower(trim((string) $original['email']))) {
            $violations[] = "User {$userId} lost the canonical form of its existing email.";
        }
    }

    foreach ($tables['api_keys']['rows'] as $keyId => $original) {
        if (array_key_exists('scopes', $original) && ! array_key_exists('read_only', $original)) {
            continue;
        }

        $isReadOnly = ($original['read_only'] ?? '0') === '1';
        $expected = [$isReadOnly ? 'collections:read' : 'collections:write'];
        $filesScope = $original['files_scope'] ?? 'all';
        $legacy = json_decode($original['scopes'] ?? '[]', true, flags: JSON_THROW_ON_ERROR);

        if (in_array($filesScope, ['all', 'read'], true)) {
            $expected[] = $isReadOnly || $filesScope === 'read' ? 'files:read' : 'files:write';
        }

        if (is_array($legacy) && array_is_list($legacy) && in_array('mcp:read', $legacy, true)) {
            $expected[] = ! $isReadOnly && in_array('mcp:write', $legacy, true) ? 'mcp:write' : 'mcp:read';
        }

        $scopes = DB::table('api_keys')->where('id', $keyId)->value('scopes');

        if (! is_string($scopes) || json_decode($scopes, true, flags: JSON_THROW_ON_ERROR) !== $expected) {
            $violations[] = "API key {$keyId} did not retain the legacy permissions under the scope conversion.";
        }
    }

    foreach (['agent_conversations', 'agent_conversation_messages'] as $table) {
        foreach ($tables[$table]['rows'] as $rowId => $original) {
            if (! array_key_exists('user_id', $original)) {
                continue;
            }

            $row = DB::table($table)->where('id', $rowId)->first();

            if ($row === null || (string) $row->participant_id !== $original['user_id']
                || $row->participant_type !== (new User)->getMorphClass()) {
                $violations[] = "{$table} row {$rowId} lost its original user participant.";
            }

            if ($table === 'agent_conversation_messages' && $row !== null) {
                $steps = json_decode($row->steps, true, flags: JSON_THROW_ON_ERROR);
                $content = implode('', array_column($steps, 'content'));

                if ($row->status !== 'completed' || ($row->role === 'assistant' && $content !== $row->content)) {
                    $violations[] = "AI message {$rowId} lost its completed step content.";
                }
            }
        }
    }

    return $violations;
}

/** @param list<string> $violations */
/**
 * Release users keep signing in with their bcrypt passwords through the Fortify
 * login callback, and the first sign-in moves the stored hash to Argon2id. The
 * legacy password of 72 bytes or more is refused and its hash is left alone: the
 * user resets it through Forgot password.
 *
 * @param  array{users: array<string, int>}  $fixture
 * @return list<string>
 */
function verifyGatePasswordSignIn(array $fixture): array
{
    $violations = [];
    $accounts = ['admin' => UPGRADE_GATE_PASSWORD, 'reader' => UPGRADE_GATE_PASSWORD, 'long-password' => UPGRADE_GATE_LONG_PASSWORD];

    foreach ($accounts as $name => $password) {
        $isLong = $name === 'long-password';
        $user = User::query()->findOrFail($fixture['users'][$name]);
        $hash = $user->password;
        $request = Request::create('http://localhost/login', 'POST', ['email' => $user->email, 'password' => $password]);
        $signedIn = (Fortify::$authenticateUsingCallback)($request);

        if ($isLong) {
            if ($signedIn !== null) {
                $violations[] = "Release user {$name} signed in with a bcrypt password of 72 bytes or more.";
            }

            if (User::query()->whereKey($user->getKey())->value('password') !== $hash) {
                $violations[] = "A refused sign-in rewrote the stored password hash of release user {$name}.";
            }

            continue;
        }

        if (! $signedIn instanceof User || ! $signedIn->is($user)) {
            $violations[] = "Release user {$name} can no longer sign in with the bcrypt password.";
        }

        $stored = (string) User::query()->whereKey($user->getKey())->value('password');

        if (password_get_info($stored)['algoName'] !== 'argon2id') {
            $violations[] = "Signing in left the password hash of release user {$name} as ".password_get_info($stored)['algoName'].'.';
        }

        $wrong = Request::create('http://localhost/login', 'POST', ['email' => $user->email, 'password' => $password.'x']);
        if ((Fortify::$authenticateUsingCallback)($wrong) !== null) {
            $violations[] = "Release user {$name} signed in with a wrong password.";
        }
    }

    return $violations;
}

function reportGateViolations(array $violations): int
{
    foreach ($violations as $violation) {
        fwrite(STDERR, "VIOLATION {$violation}\n");
    }

    printf("%d violation(s).\n", count($violations));

    return (int) ($violations !== []);
}

/**
 * Exercise the verification link separately from the permission parity probes.
 * The temporary credential changes roll back before the upgraded users are compared.
 *
 * @param  array{users: array<string, int>}  $fixture
 * @return list<string>
 */
function verifyGateEmailOwnership(HttpKernel $kernel, array $fixture): array
{
    $admin = User::query()->findOrFail($fixture['users']['admin']);
    Session::flush();
    $before = gateRequest($kernel, 'GET', '/dashboard', '127.24.0.1', null, $admin->id, ['HTTP_X_INERTIA' => 'true']);

    if ($before['status'] !== 200 || $admin->hasVerifiedEmail()) {
        return ['A historical administrator should retain local access without acquiring verified ownership.'];
    }

    $verificationLink = URL::temporarySignedRoute('verification.verify', now()->addMinutes(10), [
        'id' => $admin->id,
        'hash' => sha1($admin->getEmailForVerification()),
    ]);
    $verificationPath = substr($verificationLink, strlen('http://localhost'));
    $level = DB::transactionLevel();
    DB::beginTransaction();

    try {
        $response = gateRequest($kernel, 'GET', $verificationPath, '127.24.0.1', null, $admin->id, shouldPersist: true);

        return $admin->refresh()->hasVerifiedEmail()
            ? []
            : ['The historical administrator could not complete email verification (HTTP '.$response['status'].').'];
    } finally {
        DB::rollBack($level);
        Session::flush();
    }
}
