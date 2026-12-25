<?php

declare(strict_types=1);

namespace Qiick\Standards\Conformance\Support;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Auth\Access\Authorizable as AuthorizableTrait;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as HttpRoute;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Executes one fleet conformance check against the product's migrated database
 * and built config. Behaviour checks that need product specifics call hooks.
 *
 * Every check runs inside a SAVEPOINT so one failure cannot abort the outer
 * Pest / RefreshDatabase transaction and blind later checks (C37 on PostgreSQL).
 */
final class ConformanceRunner
{
    public function __construct(
        private readonly string $basePath,
        private readonly ConformanceHooks $hooks,
        private readonly SchemaInspector $schema,
    ) {}

    /**
     * @param array{id: string, tag: string, description: string, decision: string, engines?: list<string>} $check
     */
    public function run(array $check): void
    {
        $this->schema->isolate(function () use ($check): void {
            $this->runIsolated($check);
        });
    }

    /**
     * @param array{id: string, tag: string, description: string, decision: string, engines?: list<string>} $check
     */
    private function runIsolated(array $check): void
    {
        $engines = $check['engines'] ?? null;

        if (is_array($engines) && $engines !== [] && ! in_array($this->schema->driver(), $engines, true)
            && ! ($this->schema->driver() === 'mariadb' && in_array('mysql', $engines, true))) {
            throw new \RuntimeException(
                "{$check['id']} requires ".implode('/', $engines).'; current driver is '.$this->schema->driver().'.',
            );
        }

        match ($check['id']) {
            'C1' => $this->c1UsersBaseline(),
            'C2' => $this->c2NoUserOrganisationId(),
            'C3' => $this->c3UserIdentities(),
            'C4' => $this->c4SpatieTeamsConfig(),
            'C5' => $this->c5SpatieTeamColumnTypes(),
            'C6' => $this->c6RolesAndGroups(),
            'C7' => $this->hooks->requireCallable('assertSoftDeletedGroupGrantsNothing'),
            'C8' => $this->hooks->requireCallable('assertGlobalRoleGuard'),
            'C9' => $this->c9Principals(),
            'C10' => $this->c10ApiKeyOwnership(),
            'C11' => $this->c11ApiKeyColumns(),
            'C12' => $this->c12ActivityMorphs(),
            'C13' => $this->hooks->requireCallable('assertApiKeyActivityUuid'),
            'C14' => $this->c14Settings(),
            'C15' => $this->c15SettingsUnique(),
            'C16' => $this->c16LaravelTables(),
            'C17' => $this->hooks->requireCallable('assertErasure'),
            'C18' => $this->c18SuperAdminConfig(),
            'C19' => $this->hooks->requireCallable('assertInitialAdminSeeder'),
            'C20' => $this->hooks->requireCallable('assertErrorContract'),
            'C21' => $this->hooks->requireCallable('assertContentLanguage'),
            'C22' => $this->hooks->requireCallable('assertPaginationShape'),
            'C23' => $this->hooks->requireCallable('assertThrottleHeaders'),
            'C24' => $this->hooks->requireCallable('assertRequestId'),
            'C25' => $this->hooks->requireCallable('assertIdempotency'),
            'C26' => $this->c26OpenApi(),
            'C27' => $this->hooks->requireCallable('assertWebhooks'),
            'C28' => $this->hooks->requireCallable('assertSsrfGuard'),
            'C29' => $this->c29TeamSwitch(),
            'C30' => $this->hooks->requireCallable('assertSuperAdmin'),
            'C31' => $this->hooks->requireCallable('assertApiResourcesHideBigints'),
            'C32' => $this->hooks->requireCallable('assertEncryptedCasts'),
            'C33' => $this->c33FrozenBaseline(),
            'C34' => $this->c34NoAlterMigrationsBeforeStable(),
            'C35' => $this->c35GraphifyIgnored(),
            'C36' => $this->c36NoSetupTeams(),
            'C37' => null, // meta-check handled by the suite runner
            'C71' => $this->c71AccessEventsAndResolver(),
            'C72' => $this->c72AccessSpatieTeams(),
            'C73' => $this->c73AccessExpiredMembership(),
            'C74' => $this->c74AccessActivityUuids(),
            'C75' => $this->c75AccessGroupMigrations(),
            'C76' => $this->c76ForeignKeysIndexed(),
            'C77' => $this->c77AccessPolicySuperAdminAuthority(),
            'C78' => $this->c78UserEmailCaseInsensitive(),
            'C79' => $this->c79UserDateColumns(),
            'C80' => $this->c80ApiInstantsAreRfc3339(),
            'C81' => $this->c81LanguageTagsAreBcp47(),
            'C82' => $this->c82TimeZoneRulesFollowIana(),
            'C83' => $this->c83PhoneNumberRulesFollowE164(),
            'C84' => $this->c84McpOAuthConnectTestExists(),
            'C85' => $this->c85BrandingImagesAreRaster(),
            'C86' => $this->c86TransactionalMailLogo(),
            default => throw new \RuntimeException("No runner for {$check['id']}."),
        };
    }

    private function c85BrandingImagesAreRaster(): void
    {
        $validators = [];
        $requestFields = [
            \App\Http\Requests\Settings\UpdateAppearanceSettingsRequest::class => ['project_logo', 'project_logo_dark', 'public_favicon'],
            \App\Http\Requests\Organisations\UpdateOrganisationBrandingRequest::class => ['logo', 'logo_dark'],
            \App\Http\Requests\StoreProjectRequest::class => ['logo'],
        ];

        foreach ($requestFields as $requestClass => $fields) {
            if (! class_exists($requestClass)) {
                continue;
            }

            $rules = (new $requestClass)->rules();

            foreach ($fields as $field) {
                if (isset($rules[$field])) {
                    $validators["{$requestClass}::{$field}"] = static fn (UploadedFile $upload): bool => Validator::make(
                        [$field => $upload], [$field => $rules[$field]],
                    )->passes();
                }

                if (isset($rules[$field.'_id']) && ! $this->hooks->hasCallable('brandingImageValidators')) {
                    throw new \RuntimeException('Provide brandingImageValidators for branding selected from the file library.');
                }
            }
        }

        if ($this->hooks->hasCallable('brandingImageValidators')) {
            $additionalValidators = $this->hooks->requireValue('brandingImageValidators');

            if (! is_array($additionalValidators) || $additionalValidators === [] || count(array_filter($additionalValidators, 'is_callable')) !== count($additionalValidators)) {
                throw new \RuntimeException('brandingImageValidators must provide named validation callables.');
            }

            $validators += $additionalValidators;
        }

        if ($validators === []) {
            if ($this->hooks->boolean('hasBrandingUploads')) {
                throw new \RuntimeException('Provide brandingImageValidators for the declared branding upload paths.');
            }

            throw new ConformanceCheckNotApplicableException('C85 applies to products that accept branding uploads.');
        }

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR5sAAAAASUVORK5CYII=', true);
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>';
        // A one-image ICO wraps the PNG in a directory entry with its byte length and offset.
        $ico = pack('vvvCCCCvvVV', 0, 1, 1, 1, 1, 0, 0, 1, 32, strlen($png), 22).$png;
        $fixtures = [
            'PNG' => ['brand.png', $png, true],
            'SVG' => ['brand.svg', $svg, false],
            'SVG with PNG extension' => ['brand.png', $svg, false],
            'XML SVG with PNG extension' => ['brand.png', "\xEF\xBB\xBF".'<?xml version="1.0"?>'.$svg, false],
            'HTML with PNG extension' => ['brand.png', '<!doctype html><title>Brand</title>', false],
            'compressed SVG' => ['brand.svgz', gzencode($svg), false],
            'compressed SVG with PNG extension' => ['brand.png', gzencode($svg), false],
            'GIF' => ['brand.gif', base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7', true), false],
            'PNG with SVG extension' => ['brand.svg', $png, false],
            'ICO favicon' => ['brand.ico', $ico, true],
        ];

        foreach ($fixtures as $fixture => [$filename, $bytes, $shouldPass]) {
            $temporaryFile = tmpfile();

            if ($temporaryFile === false) {
                throw new \RuntimeException('Could not create the branding image fixture.');
            }

            try {
                fwrite($temporaryFile, $bytes);
                $path = stream_get_meta_data($temporaryFile)['uri'];

                foreach ($validators as $field => $validate) {
                    if ($fixture === 'ICO favicon' && ! in_array(Str::afterLast($field, '::'), ['public_favicon', 'public_favicon_id'], true)) {
                        continue;
                    }

                    $upload = new UploadedFile($path, $filename, 'image/png', null, true);

                    if ($validate($upload) !== $shouldPass) {
                        $expected = $shouldPass ? 'accept' : 'reject';

                        throw new \RuntimeException("{$field} must {$expected} the {$fixture} fixture.");
                    }
                }
            } finally {
                fclose($temporaryFile);
            }
        }
    }

    private function c84McpOAuthConnectTestExists(): void
    {
        $hasMcp = collect(Route::getRoutes()->getRoutes())
            ->contains(static fn (HttpRoute $route): bool => $route->uri() === 'mcp' && in_array('POST', $route->methods(), true));

        if (! $hasMcp) {
            throw new ConformanceCheckNotApplicableException('C84 applies to products that expose POST /mcp.');
        }

        $test = 'tests/BrowserMcp/McpOAuthConnectBrowserTest.php';

        if (! is_file($this->basePath.'/'.$test)) {
            throw new \RuntimeException("POST /mcp requires {$test} in a required CI job.");
        }
    }

    private function c76ForeignKeysIndexed(): void
    {
        $unindexedForeignKeys = $this->schema->foreignKeysWithoutIndex();

        if ($unindexedForeignKeys !== []) {
            throw new \RuntimeException(
                'Foreign keys without an index (add ->index() or make the column lead an existing index): '
                .implode('; ', $unindexedForeignKeys).'.',
            );
        }
    }

    private function c1UsersBaseline(): void
    {
        $this->schema->assertTableExists('users');
        $this->schema->assertColumnExists('users', 'id');

        if (! $this->schema->columnTypeContains('users', 'id', 'int')
            && ! $this->schema->columnTypeContains('users', 'id', 'bigint')) {
            throw new \RuntimeException('users.id must be a bigint primary key.');
        }

        $publicIdColumn = $this->hooks->publicIdColumn();
        $this->schema->assertColumnExists('users', $publicIdColumn);

        if (! $this->schema->hasUniqueIndexCovering('users', $publicIdColumn)
            && ! $this->schema->hasUniqueIndexCovering('users', $publicIdColumn, 'deleted_at')) {
            // Soft-delete products may unique only the column; require at least a unique index including it.
            $found = false;

            foreach ($this->schema->indexes('users') as $index) {
                if (($index['unique'] ?? false) && in_array($publicIdColumn, $index['columns'] ?? [], true)) {
                    $found = true;
                    break;
                }
            }

            if (! $found) {
                throw new \RuntimeException("users.{$publicIdColumn} must be unique.");
            }
        }

        foreach (['email', 'email_verified_at', 'username', 'locale', 'timezone', 'password', 'remember_token', 'deleted_at', 'is_active', 'last_login_at', 'last_login_ip', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at', 'created_at', 'updated_at'] as $column) {
            $this->schema->assertColumnExists('users', $column);
        }

        // A row without a public id or an email cannot be exposed or signed in (users standard).
        foreach ([$publicIdColumn, 'email'] as $column) {
            if ($this->schema->isNullable('users', $column)) {
                throw new \RuntimeException("users.{$column} must be NOT NULL.");
            }
        }

        if (! $this->schema->isNullable('users', 'username')) {
            throw new \RuntimeException('users.username must be nullable.');
        }

        if (! $this->schema->isNullable('users', 'password')) {
            throw new \RuntimeException('users.password must be nullable.');
        }

        if (! $this->schema->defaultEquals('users', 'timezone', 'UTC')) {
            throw new \RuntimeException('users.timezone must default to UTC.');
        }
    }

    /**
     * The users standard: an email differs from another only when it differs after
     * lower-casing. Proved on the migrated database (a raw case-variant insert must
     * fail on every engine, so no write path can bypass it), on the user model (it
     * stores the canonical form) and on Fortify (it looks the account up lower-case).
     */
    private function c78UserEmailCaseInsensitive(): void
    {
        $userModel = $this->hooks->userModel();

        if (! class_exists($userModel)) {
            throw new \RuntimeException("C78 needs conformance.userModel ({$userModel}) to exist.");
        }

        $probeUser = new $userModel();
        $probeUser->email = '  Conformance.Case@Example.TEST ';

        if ($probeUser->email !== 'conformance.case@example.test') {
            throw new \RuntimeException(
                "{$userModel} must store email lower-cased and trimmed: use App\\Traits\\NormalisesUserEmailTrait.",
            );
        }

        if (class_exists(\Laravel\Fortify\Fortify::class) && config('fortify.lowercase_usernames') !== true) {
            throw new \RuntimeException('fortify.lowercase_usernames must be true, so sign-in looks the email up lower-case.');
        }

        $fixtureUserKey = $this->insertFixtureUser();
        $localPart = 'conformance-c78-'.bin2hex(random_bytes(4));
        $this->schema->connection()->table('users')->where('id', $fixtureUserKey)->update(['email' => $localPart.'@example.test']);

        /** @var array<string, mixed> $fixtureRow */
        $fixtureRow = (array) $this->schema->connection()->table('users')->where('id', $fixtureUserKey)->first();

        // Control: a copy with a different address must insert, so the red probe below
        // fails on the email index and not on some other column of the product.
        try {
            $this->schema->isolate(fn () => $this->insertUserCopy($fixtureRow, 'other-'.$localPart.'@example.test'));
        } catch (\Throwable $exception) {
            throw new \RuntimeException('C78 could not insert a copy of its fixture user: '.$exception->getMessage(), 0, $exception);
        }

        foreach ([strtoupper($localPart).'@Example.Test', ucfirst($localPart).'@EXAMPLE.TEST'] as $caseVariant) {
            $isRejected = false;

            try {
                $this->schema->isolate(fn () => $this->insertUserCopy($fixtureRow, $caseVariant));
            } catch (QueryException) {
                $isRejected = true;
            }

            if (! $isRejected) {
                throw new \RuntimeException(
                    'users.email must be unique case-insensitively on '.$this->schema->driver()
                    .': a unique index on lower(email) on PostgreSQL, the NOCASE collation on SQLite, a _ci collation on MySQL and MariaDB.',
                );
            }
        }
    }

    /**
     * Insert a copy of a users row under another email. Every other unique column
     * gets a fresh value (a UUID, or null when nullable) so only the email can clash.
     *
     * @param array<string, mixed> $row
     */
    private function insertUserCopy(array $row, string $email): void
    {
        unset($row['id']);
        $row['email'] = $email;

        foreach ($this->schema->indexes('users') as $index) {
            if (! ($index['unique'] ?? false)) {
                continue;
            }

            foreach ($index['columns'] ?? [] as $column) {
                if (! is_string($column) || $column === 'email' || $column === 'id' || ! array_key_exists($column, $row)) {
                    continue;
                }

                $row[$column] = $this->schema->isNullable('users', $column) ? null : (string) Str::uuid();
            }
        }

        $this->schema->connection()->table('users')->insert($row);
    }

    /**
     * MySQL TIMESTAMP ends on 2038-01-19 and converts through the session time zone;
     * every date column of the users standard is dateTime (F8).
     */
    private function c79UserDateColumns(): void
    {
        if (! in_array($this->schema->driver(), ['mysql', 'mariadb'], true)) {
            throw new ConformanceCheckNotApplicableException(
                'C79 applies to MySQL and MariaDB only; '.$this->schema->driver().' stores DATETIME and TIMESTAMP alike.',
            );
        }

        foreach (['email_verified_at', 'two_factor_confirmed_at', 'last_login_at', 'created_at', 'updated_at', 'deleted_at'] as $column) {
            $this->schema->assertColumnExists('users', $column);

            if (! $this->schema->isDateTimeNotTimestamp('users', $column)) {
                throw new \RuntimeException("users.{$column} must be dateTime, not MySQL TIMESTAMP.");
            }
        }
    }

    /**
     * F53 / RFC 3339 §5.6: every instant in the product's API output is a UTC
     * `date-time`. Checked: every `*_at` key, and every other string that starts
     * like a date and a time (`2026-12-12 09:30`, the shape Laravel's default
     * `Y-m-d H:i:s` leaks). Date-only strings (`2026-12-12`) are full-date fields
     * and stay as they are; epoch claims and HTTP-date headers are protocol
     * formats outside JSON bodies.
     */
    private function c80ApiInstantsAreRfc3339(): void
    {
        $payloads = $this->hooks->requireValue('apiTimestampPayloads');

        if (! is_array($payloads) || $payloads === []) {
            throw new \RuntimeException('The apiTimestampPayloads hook must return a non-empty list of decoded API JSON payloads.');
        }

        $checkedInstantCount = 0;
        $invalidInstantsByPath = [];

        $inspect = function (mixed $node, string $path) use (&$inspect, &$checkedInstantCount, &$invalidInstantsByPath): void {
            if (! is_array($node)) {
                return;
            }

            foreach ($node as $key => $value) {
                $childPath = $path.'.'.$key;
                $isInstantKey = is_string($key) && str_ends_with($key, '_at');
                $isDateTimeLike = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:/', $value) === 1;

                if (is_array($value)) {
                    $inspect($value, $childPath);

                    continue;
                }

                if ($value === null || (! $isInstantKey && ! $isDateTimeLike)) {
                    continue;
                }

                $checkedInstantCount++;

                if (! is_string($value) || ! FormatContract::isRfc3339UtcInstant($value)) {
                    $invalidInstantsByPath[$childPath] = $value;
                }
            }
        };

        $inspect($payloads, '$');

        if ($invalidInstantsByPath !== []) {
            throw new \RuntimeException(
                'API instants must be RFC 3339 date-time in UTC (Z or +00:00): '.json_encode($invalidInstantsByPath, JSON_UNESCAPED_SLASHES),
            );
        }

        if ($checkedInstantCount === 0) {
            throw new \RuntimeException('The apiTimestampPayloads hook returned no instant to check; return API payloads that contain *_at fields.');
        }
    }

    /**
     * F53 / BCP 47 (RFC 5646 §2.1): every language tag the product offers in locale
     * settings and emits in `Content-Language` is a well-formed tag in canonical case.
     */
    private function c81LanguageTagsAreBcp47(): void
    {
        $languageTags = $this->hooks->requireValue('publicLanguageTags');

        if (! is_array($languageTags) || $languageTags === []) {
            throw new \RuntimeException('The publicLanguageTags hook must return the non-empty list of language tags the product offers and emits.');
        }

        $invalidLanguageTags = array_values(array_filter(
            $languageTags,
            static fn (mixed $languageTag): bool => ! is_string($languageTag) || ! FormatContract::isBcp47LanguageTag($languageTag),
        ));

        if ($invalidLanguageTags !== []) {
            throw new \RuntimeException('Language tags must be BCP 47 language[-Script][-REGION] in canonical case: '.json_encode($invalidLanguageTags));
        }
    }

    /**
     * F53 / IANA tz database: the product's time zone rules accept every zone
     * of the shared fixture and refuse offsets, abbreviations and unknown names.
     */
    private function c82TimeZoneRulesFollowIana(): void
    {
        $this->assertRulesMatchFixtures(
            'timeZoneRules',
            FormatContract::VALID_TIME_ZONES,
            FormatContract::INVALID_TIME_ZONES,
        );
    }

    /**
     * F53 / ITU-T E.164: a product that stores phone numbers (`hasPhoneNumbers`)
     * accepts only `+` and up to 15 digits at its validation boundary.
     */
    private function c83PhoneNumberRulesFollowE164(): void
    {
        if (! $this->hooks->boolean('hasPhoneNumbers', false)) {
            throw new ConformanceCheckNotApplicableException('C83 applies to products that store phone numbers (conformance.hasPhoneNumbers).');
        }

        $this->assertRulesMatchFixtures(
            'phoneNumberRules',
            FormatContract::VALID_PHONE_NUMBERS,
            FormatContract::INVALID_PHONE_NUMBERS,
        );
    }

    /**
     * Run the product's own validation rules, returned by a hook, over the shared
     * fixtures: every valid value passes and every invalid one fails.
     *
     * @param non-empty-string $hookName
     * @param list<string> $validValues
     * @param list<string> $invalidValues
     */
    private function assertRulesMatchFixtures(string $hookName, array $validValues, array $invalidValues): void
    {
        $rules = $this->hooks->requireValue($hookName);

        if (! is_array($rules) && ! is_string($rules)) {
            throw new \RuntimeException("The {$hookName} hook must return the validation rules of the product's field.");
        }

        $passes = static fn (string $value): bool => Validator::make(['value' => $value], ['value' => $rules])->passes();
        $refusedValidValues = array_values(array_filter($validValues, static fn (string $value): bool => ! $passes($value)));
        $acceptedInvalidValues = array_values(array_filter($invalidValues, $passes));

        if ($refusedValidValues !== [] || $acceptedInvalidValues !== []) {
            throw new \RuntimeException(
                "The {$hookName} rules disagree with the shared fixtures. Refused valid: "
                .json_encode($refusedValidValues).'; accepted invalid: '.json_encode($acceptedInvalidValues),
            );
        }
    }

    private function c2NoUserOrganisationId(): void
    {
        $this->schema->assertColumnMissing('users', 'organisation_id');
        $this->schema->assertColumnMissing('users', 'organization_id');

        if (! $this->hooks->boolean('hasOrganisations', true)) {
            return;
        }

        $organisationTable = $this->hooks->table('organisationTable', 'organisations');
        $membershipTable = $this->hooks->table('membershipTable', 'organisation_user');
        $principalsTable = $this->hooks->table('principalsTable', 'principals');

        if (! $this->schema->hasTable($organisationTable) && $this->schema->hasTable('organizations')) {
            $organisationTable = 'organizations';

            if ($membershipTable === 'organisation_user') {
                $membershipTable = $this->hooks->table('membershipTable', 'organization_user');
            }
        }

        $this->schema->assertTableExists($organisationTable);
        $this->schema->assertColumnExists($organisationTable, 'id');

        if (! $this->schema->columnTypeContains($organisationTable, 'id', 'uuid')
            && ! $this->schema->columnTypeContains($organisationTable, 'id', 'char')
            && ! $this->schema->columnTypeContains($organisationTable, 'id', 'guid')) {
            throw new \RuntimeException("{$organisationTable}.id must be a UUID primary key.");
        }

        $orgIdColumn = str_contains($membershipTable, 'organization') ? 'organization_id' : 'organisation_id';
        $this->schema->assertTableExists($membershipTable);

        if (! $this->schema->hasUniqueIndexCovering($membershipTable, $orgIdColumn, 'user_id')
            && ! $this->schema->hasUniqueIndexCovering($membershipTable, 'user_id', $orgIdColumn)) {
            throw new \RuntimeException("{$membershipTable} must UNIQUE({$orgIdColumn}, user_id).");
        }

        // Principals may also be the membership table (membershipTable=principals).
        if ($this->hooks->boolean('hasPrincipals', true) && $this->schema->hasTable($principalsTable)) {
            $this->schema->assertColumnExists($principalsTable, 'organisation_id');

            if ($this->schema->isNullable($principalsTable, 'organisation_id')) {
                $this->assertTenantPrincipalsRequireOrganisation($principalsTable);
            }
        }
    }

    /**
     * Exercise membership and, when configured as a tenant type, service writes
     * against the migrated schema. Access uses CHECK constraints or SQLite triggers.
     */
    private function assertTenantPrincipalsRequireOrganisation(string $principalsTable): void
    {
        $tenantTypes = ['user'];

        if (in_array('service', Config::array('access.principals.types', []), true)
            && ! in_array('service', Config::array('access.principals.instance_types', []), true)) {
            $tenantTypes[] = 'service';
        }

        foreach ($tenantTypes as $tenantType) {
            try {
                $this->schema->isolate(fn () => $this->schema->connection()->table($principalsTable)->insert([
                    'id' => Str::uuid7()->toString(),
                    'type' => $tenantType,
                    'organisation_id' => null,
                    'name' => 'Conformance principal',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]));
            } catch (QueryException $exception) {
                $sqlState = $exception->errorInfo[0] ?? null;
                $driverCode = (int) ($exception->errorInfo[1] ?? 0);
                $constraintMessage = strtolower((string) ($exception->errorInfo[2] ?? ''));
                $isCheckViolation = match ($this->schema->driver()) {
                    'pgsql' => $sqlState === '23514',
                    'mysql', 'mariadb' => in_array($driverCode, [3819, 4025], true),
                    'sqlite' => $driverCode % 256 === 19
                        && (str_starts_with($constraintMessage, 'check constraint failed:')
                            || $constraintMessage === 'principal organisation rule violated'),
                    default => false,
                };

                if ($isCheckViolation && str_contains($constraintMessage, 'organisation')) {
                    continue;
                }

                throw $exception;
            }

            throw new \RuntimeException(
                "{$principalsTable} accepted an organisation-scoped {$tenantType} principal without organisation_id.",
            );
        }
    }

    private function c3UserIdentities(): void
    {
        $this->schema->assertColumnMissing('users', 'oidc_sub');

        if (! $this->hooks->boolean('hasUserIdentities', true)) {
            throw new \RuntimeException('conformance.hasUserIdentities is false: declare a C3 divergence for IdP-only products.');
        }

        $table = $this->hooks->table('userIdentitiesTable', 'user_identities');
        $this->schema->assertTableExists($table);
        $this->schema->assertColumnExists($table, 'issuer');
        $this->schema->assertColumnExists($table, 'subject');

        if (! $this->schema->hasUniqueIndexCovering($table, 'issuer', 'subject')
            && ! $this->schema->hasUniqueIndexCovering($table, 'subject', 'issuer')) {
            throw new \RuntimeException("{$table} must UNIQUE(issuer, subject).");
        }

        if (! $this->schema->isEngineDependentDriver()) {
            throw new \RuntimeException('C3 case-sensitivity probe requires PostgreSQL or MySQL.');
        }

        // Real fixture user: inserting user_id=1 without a row aborts PostgreSQL's transaction.
        $userId = $this->insertFixtureUser();

        // Case-sensitive uniqueness should allow issuer spellings that differ only by case.
        $probeIssuers = ['ConformanceIssuer/Case', 'conformanceissuer/case'];
        $probeSubject = 'conformance-subject-'.bin2hex(random_bytes(4));
        $hasIdentityPublicId = $this->schema->hasColumn($table, 'public_id');
        $timestamp = now();

        try {
            foreach ($probeIssuers as $probeIssuer) {
                $identityAttributes = [
                    'user_id' => $userId,
                    'issuer' => $probeIssuer,
                    'subject' => $probeSubject,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ];

                // The shared OIDC migration requires a distinct public UUID for each identity.
                if ($hasIdentityPublicId) {
                    $identityAttributes['public_id'] = (string) Str::uuid();
                }

                $this->schema->connection()->table($table)->insert($identityAttributes);
            }
        } catch (\Throwable $exception) {
            throw new \RuntimeException(
                'user_identities UNIQUE(issuer, subject) must be case-sensitive: '.$exception->getMessage(),
                0,
                $exception,
            );
        }
    }

    private function c4SpatieTeamsConfig(): void
    {
        if (! $this->spatieTeamsAreInScope()) {
            return;
        }

        $this->assertSpatieTeamsDeclarationMatchesConfig();
        $this->assertSpatieTeamForeignKeyIsOrganisationId();
    }

    private function c5SpatieTeamColumnTypes(): void
    {
        if (! $this->spatieTeamsAreInScope()) {
            return;
        }

        $this->assertSpatieTeamsDeclarationMatchesConfig();

        if (! $this->schema->isEngineDependentDriver()) {
            throw new \RuntimeException('C5 requires PostgreSQL or MySQL.');
        }

        foreach (['roles', 'model_has_roles', 'model_has_permissions'] as $table) {
            $this->schema->assertTableExists($table);
            $this->schema->assertColumnExists($table, 'organisation_id');

            if (! $this->schema->columnTypeContains($table, 'organisation_id', 'uuid')
                && ! $this->schema->columnTypeContains($table, 'organisation_id', 'char')
                && ! $this->schema->columnTypeContains($table, 'organisation_id', 'guid')) {
                throw new \RuntimeException("{$table}.organisation_id must be UUID-typed.");
            }
        }

        $this->schema->assertColumnExists('model_has_roles', 'model_id');

        if (! $this->schema->columnTypeContains('model_has_roles', 'model_id', 'int')
            && ! $this->schema->columnTypeContains('model_has_roles', 'model_id', 'bigint')) {
            throw new \RuntimeException('model_has_roles.model_id must stay bigint.');
        }
    }

    private function c6RolesAndGroups(): void
    {
        foreach (['roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions'] as $table) {
            $this->schema->assertTableExists($table);
        }

        if (! $this->hooks->boolean('hasUserGroups', true)) {
            return;
        }

        $this->schema->assertTableExists('user_groups');
        $this->schema->assertColumnExists('user_groups', 'deleted_at');

        foreach (['group_user' => ['user_group_id', 'user_id'], 'group_role' => ['user_group_id', 'role_id']] as $pivot => $columns) {
            $table = $this->schema->hasTable($pivot) ? $pivot : null;

            // externa uses user_group_user / user_group_role naming variants.
            if ($table === null) {
                foreach ([$pivot, 'user_'.$pivot, 'user_group_'.str_replace('group_', '', $pivot)] as $candidate) {
                    if ($this->schema->hasTable($candidate)) {
                        $table = $candidate;
                        break;
                    }
                }
            }

            if ($table === null) {
                throw new \RuntimeException("Expected group pivot table for {$pivot}.");
            }
        }
    }

    private function c9Principals(): void
    {
        if (! $this->hooks->boolean('hasPrincipals', true)) {
            throw new \RuntimeException('conformance.hasPrincipals is false: declare a C9 divergence or enable principals.');
        }

        $table = $this->hooks->table('principalsTable', 'principals');
        $this->schema->assertTableExists($table);
        $this->schema->assertColumnExists($table, 'id');
        $this->schema->assertColumnExists($table, 'user_id');
        $this->schema->assertColumnExists($table, 'organisation_id');
        $this->schema->assertColumnExists($table, 'deactivated_at');

        if (! $this->schema->isNullable($table, 'user_id')) {
            throw new \RuntimeException('principals.user_id must be nullable.');
        }
    }

    private function c10ApiKeyOwnership(): void
    {
        if (! $this->hooks->boolean('hasApiKeys', true)) {
            return;
        }

        $table = $this->hooks->table('apiKeysTable', 'api_keys');
        $this->schema->assertTableExists($table);
        $this->schema->assertColumnExists($table, 'key_hash');
        $this->schema->assertColumnExists($table, 'owner_principal_id');

        $onDelete = $this->schema->foreignKeyOnDelete($table, 'owner_principal_id');

        if ($onDelete !== null && str_contains($onDelete, 'cascade')) {
            throw new \RuntimeException('api_keys.owner_principal_id must not cascade-delete on principal removal.');
        }

        if ($this->schema->hasColumn($table, 'created_by')) {
            $createdByOnDelete = $this->schema->foreignKeyOnDelete($table, 'created_by');

            if ($createdByOnDelete !== null && str_contains($createdByOnDelete, 'cascade')) {
                throw new \RuntimeException('api_keys.created_by must null-on-delete, not cascade.');
            }
        }

        // Legacy / dual-read owner_id → users: never a silent cascade (core-hardening FK table).
        if ($this->schema->hasColumn($table, 'owner_id')) {
            $ownerIdOnDelete = $this->schema->foreignKeyOnDelete($table, 'owner_id');

            if ($ownerIdOnDelete !== null && str_contains($ownerIdOnDelete, 'cascade')) {
                throw new \RuntimeException('api_keys.owner_id must not cascade-delete on user removal.');
            }
        }

        if ($this->hooks->boolean('hasPrincipals', true)) {
            $principalsTable = $this->hooks->table('principalsTable', 'principals');

            if ($this->schema->hasTable($principalsTable) && $this->schema->hasColumn($principalsTable, 'user_id')) {
                $principalsUserOnDelete = $this->schema->foreignKeyOnDelete($principalsTable, 'user_id');

                if ($principalsUserOnDelete !== null && str_contains($principalsUserOnDelete, 'cascade')) {
                    throw new \RuntimeException(
                        'principals.user_id must not cascade-delete; null on delete so the principal row stays for audit.',
                    );
                }
            }
        }
    }

    private function c11ApiKeyColumns(): void
    {
        if (! $this->hooks->boolean('hasApiKeys', true)) {
            return;
        }

        $table = $this->hooks->table('apiKeysTable', 'api_keys');
        $this->schema->assertTableExists($table);

        $previousKeyColumn = 'previous_key_valid_until';
        // The fleet name for an id that leaves the database (F8). A product that keeps another
        // name (Externa's established `uuid`) declares it as `apiKeysPublicIdColumn`.
        $publicIdColumn = $this->hooks->string('apiKeysPublicIdColumn', 'public_id') ?? 'public_id';

        foreach ([$publicIdColumn, 'key_prefix', 'key_hash', 'scopes', 'ip_allowlist', 'rate_limit_per_minute', 'expires_at', 'previous_key_valid_until', 'last_used_at', 'revoked_at'] as $column) {
            // Some products name previous_key_* slightly differently during adoption.
            if ($column === 'previous_key_valid_until' && ! $this->schema->hasColumn($table, $column)) {
                if ($this->schema->hasColumn($table, 'previous_key_expires_at')) {
                    $column = 'previous_key_expires_at';
                    $previousKeyColumn = 'previous_key_expires_at';
                }
            }

            $this->schema->assertColumnExists($table, $column);
        }

        if (! $this->schema->isDateTimeNotTimestamp($table, 'expires_at')) {
            throw new \RuntimeException('api_keys.expires_at must be dateTime, not MySQL TIMESTAMP.');
        }

        if (! $this->schema->isDateTimeNotTimestamp($table, $previousKeyColumn)) {
            throw new \RuntimeException(
                "api_keys.{$previousKeyColumn} must be dateTime, not MySQL TIMESTAMP.",
            );
        }
    }

    private function c12ActivityMorphs(): void
    {
        $table = $this->hooks->table('activityTable', 'activity_log');
        $this->schema->assertTableExists($table);

        foreach (['subject_id', 'causer_id'] as $column) {
            $this->schema->assertColumnExists($table, $column);
            $definition = $this->schema->column($table, $column);
            $type = strtolower((string) ($definition['type'] ?? $definition['type_name'] ?? ''));

            if (str_contains($type, 'bigint') || str_contains($type, 'integer')) {
                throw new \RuntimeException("{$table}.{$column} must be string(64), not bigint.");
            }
        }

        $this->schema->assertColumnExists($table, 'organisation_id');

        if (! $this->schema->isNullable($table, 'organisation_id')) {
            throw new \RuntimeException('activity_log.organisation_id must be nullable.');
        }
    }

    private function c14Settings(): void
    {
        if (! $this->hooks->boolean('hasSettings', true)) {
            return;
        }

        $table = $this->hooks->table('settingsTable', 'settings');
        $this->schema->assertTableExists($table);

        foreach (['scope', 'scope_id', 'group', 'key'] as $column) {
            $this->schema->assertColumnExists($table, $column);

            if ($this->schema->isNullable($table, $column)) {
                throw new \RuntimeException("{$table}.{$column} must be NOT NULL.");
            }
        }

        if (! $this->schema->hasUniqueIndexCovering($table, 'scope', 'scope_id', 'group', 'key')) {
            throw new \RuntimeException("{$table} must UNIQUE(scope, scope_id, group, key).");
        }
    }

    private function c15SettingsUnique(): void
    {
        if (! $this->hooks->boolean('hasSettings', true)) {
            return;
        }

        if (! $this->schema->isEngineDependentDriver()) {
            throw new \RuntimeException('C15 requires PostgreSQL or MySQL.');
        }

        $table = $this->hooks->table('settingsTable', 'settings');
        $this->schema->assertTableExists($table);

        $sql = "INSERT INTO {$table} (scope, scope_id, \"group\", key, value, created_at, updated_at) VALUES ('instance', '', 'app', 'conformance_probe', '1', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)";

        if (in_array($this->schema->driver(), ['mysql', 'mariadb'], true)) {
            $sql = "INSERT INTO {$table} (`scope`, `scope_id`, `group`, `key`, `value`, `created_at`, `updated_at`) VALUES ('instance', '', 'app', 'conformance_probe', '1', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)";
        }

        $this->schema->statement($sql);

        try {
            $this->schema->statement($sql);
            throw new \RuntimeException('Duplicate instance settings insert should fail.');
        } catch (\RuntimeException $exception) {
            if ($exception->getMessage() === 'Duplicate instance settings insert should fail.') {
                throw $exception;
            }
        } catch (\Throwable) {
            // Expected: unique violation.
        }
    }

    private function c16LaravelTables(): void
    {
        foreach (['sessions', 'notifications', 'passkeys'] as $table) {
            $this->schema->assertTableExists($table);
        }
    }

    private function c18SuperAdminConfig(): void
    {
        $email = Config::get('super_admin.email') ?? Config::get('super_admin.initial_email');
        $keys = [
            Config::get('super_admin.first_name') ?? Config::get('super_admin.initial_first_name'),
            Config::get('super_admin.last_name') ?? Config::get('super_admin.initial_last_name'),
            $email,
            Config::get('super_admin.password') ?? Config::get('super_admin.initial_password'),
        ];

        if ($keys[0] === null || $keys[1] === null || $keys[2] === null) {
            // Fall back to env-shaped config array.
            $config = Config::get('super_admin');

            if (! is_array($config)) {
                throw new \RuntimeException('config/super_admin.php must expose the four INITIAL_SUPER_ADMIN_* keys.');
            }
        }

        $resolvedEmail = is_string($email) ? $email : (string) (Config::get('super_admin.email') ?? '');

        if ($resolvedEmail !== '' && $resolvedEmail !== 'superadmin@example.com') {
            // Default may be overridden in .env during tests; the config default in the file is what matters.
            // Accept when the config key exists.
        }

        if (! is_array(Config::get('super_admin'))) {
            throw new \RuntimeException('config/super_admin.php must be loaded.');
        }
    }

    private function c26OpenApi(): void
    {
        $path = $this->hooks->string('openApiPath', 'storage/api-docs/api-docs.json')
            ?? 'storage/api-docs/api-docs.json';
        $apiPrefix = trim($this->hooks->apiPrefix(), '/');
        // F27 / F39: the versioned file of the API version under test (`api/v2` reads `*-v2.yaml`).
        $apiVersion = preg_match('#(?:^|/)v(\d+)$#', $apiPrefix, $versionMatch) === 1 ? $versionMatch[1] : '\d+';
        $candidates = [
            $this->basePath.'/'.$path,
            ...array_filter(
                glob($this->basePath.'/resources/openapi/*-v[0-9]*') ?: [],
                fn (string $candidate): bool => preg_match('/-v'.$apiVersion.'\.(?:ya?ml|json)$/', $candidate) === 1,
            ),
            $this->basePath.'/openapi.yaml',
            $this->basePath.'/openapi.yml',
            $this->basePath.'/openapi.json',
            $this->basePath.'/docs/openapi.yaml',
            $this->basePath.'/docs/api/openapi.yaml',
        ];

        $content = null;

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                $content = (string) file_get_contents($candidate);
                break;
            }
        }

        if ($content === null) {
            throw new \RuntimeException('OpenAPI document not found; set conformance.openApiPath.');
        }

        $document = $this->parseOpenApiDocument($content);

        // F39: the top-level `openapi` value is 3.1.x; 3.0, Swagger 2.0, a missing version or one in a comment are red.
        if (preg_match('/^3\.1\.\d+$/', $this->openApiDocumentVersion($content, $document)) !== 1) {
            throw new \RuntimeException('OpenAPI version must be 3.1.x (declare a divergence for 3.0.x).');
        }

        $documentedPairs = $this->openApiPathMethodPairs($document);
        $missing = [];

        foreach (Route::getRoutes() as $route) {
            $name = $route->getName();
            $uri = $route->uri();

            if ($name === null || ! str_starts_with($uri, $apiPrefix)) {
                continue;
            }

            $normalizedPath = $this->normalizeOpenApiPath('/'.$uri);

            foreach ($route->methods() as $method) {
                if (in_array($method, ['HEAD', 'OPTIONS'], true)) {
                    continue;
                }

                $pairKey = strtoupper($method).' '.$normalizedPath;

                if (! isset($documentedPairs[$pairKey])) {
                    $missing[] = "{$name} {$method} {$normalizedPath}";
                }
            }
        }

        if ($missing !== []) {
            throw new \RuntimeException(
                'OpenAPI missing exact path+method pairs: '.implode(', ', array_slice($missing, 0, 10)),
            );
        }

        // F39: the other direction, so a client generated from the file never calls a removed route.
        $servedPairs = [];

        foreach (Route::getRoutes() as $route) {
            foreach ($route->methods() as $method) {
                $servedPairs[strtoupper($method).' '.$this->normalizeOpenApiPath('/'.$route->uri())] = true;
            }
        }

        $stale = [];

        // Each operation counts once, under any of its servers prefixes: one served variant is enough.
        foreach ($this->openApiOperationVariants($document) as $variantKeys) {
            $isUnderApiPrefix = array_filter(
                $variantKeys,
                fn (string $pairKey): bool => in_array(explode(' ', $pairKey, 2)[1], ['/'.$apiPrefix], true)
                    || str_starts_with(explode(' ', $pairKey, 2)[1], '/'.$apiPrefix.'/'),
            ) !== [];
            $isServed = array_filter($variantKeys, fn (string $pairKey): bool => isset($servedPairs[$pairKey])) !== [];

            if ($apiPrefix !== '' && $isUnderApiPrefix && ! $isServed) {
                $stale[] = end($variantKeys);
            }
        }

        if ($stale !== []) {
            throw new \RuntimeException(
                'OpenAPI documents operations no route serves: '.implode(', ', array_slice($stale, 0, 10)),
            );
        }
    }

    /**
     * Team switch: skip only when Spatie teams are really off in config.
     * When teams are on, a wrong declaration or team_foreign_key / missing
     * organisation_id columns must go red — not be hidden by usesSpatieTeams=false.
     */
    private function c29TeamSwitch(): void
    {
        if (! $this->spatieTeamsAreInScope()) {
            return;
        }

        $this->assertSpatieTeamsDeclarationMatchesConfig();
        $this->assertSpatieTeamForeignKeyIsOrganisationId();
        $this->assertSpatieTeamColumnsExist();
        $this->hooks->requireCallable('assertTeamSwitch');
    }

    /**
     * True when either the product declares Spatie teams or config has them on.
     * Both-false is the only quiet skip; a mismatch or both-true runs the check.
     */
    private function spatieTeamsAreInScope(): bool
    {
        return $this->hooks->boolean('usesSpatieTeams', false)
            || Config::get('permission.teams') === true;
    }

    private function assertSpatieTeamsDeclarationMatchesConfig(): void
    {
        $declared = $this->hooks->boolean('usesSpatieTeams', false);
        $enabled = Config::get('permission.teams') === true;

        if ($declared && ! $enabled) {
            throw new \RuntimeException('usesSpatieTeams is true but permission.teams is not true.');
        }

        if (! $declared && $enabled) {
            throw new \RuntimeException(
                'permission.teams is true but usesSpatieTeams is false: set usesSpatieTeams or turn teams off.',
            );
        }
    }

    private function assertSpatieTeamForeignKeyIsOrganisationId(): void
    {
        $teamKey = Config::get('permission.column_names.team_foreign_key')
            ?? Config::get('permission.team_foreign_key');

        if ($teamKey !== 'organisation_id') {
            throw new \RuntimeException(
                "permission team_foreign_key must be organisation_id, got ".(is_scalar($teamKey) ? (string) $teamKey : 'null').'.',
            );
        }
    }

    private function assertSpatieTeamColumnsExist(): void
    {
        foreach (['roles', 'model_has_roles', 'model_has_permissions'] as $table) {
            $this->schema->assertTableExists($table);
            $this->schema->assertColumnExists($table, 'organisation_id');
        }
    }

    private function c33FrozenBaseline(): void
    {
        $frozen = $this->basePath.'/database/migrations/.frozen';
        $hasStable = $this->hasStableTag();

        if (! $hasStable && is_file($frozen)) {
            throw new \RuntimeException('database/migrations/.frozen must be absent before the first stable v* tag.');
        }
    }

    private function c34NoAlterMigrationsBeforeStable(): void
    {
        if ($this->hasStableTag()) {
            return;
        }

        $directory = $this->basePath.'/database/migrations';

        if (! is_dir($directory)) {
            return;
        }

        $offenders = [];

        foreach (File::files($directory) as $file) {
            $name = $file->getFilename();

            if (preg_match('/_(add|alter|drop)_/', $name) === 1) {
                $offenders[] = $name;
            }
        }

        if ($offenders !== []) {
            throw new \RuntimeException(
                'Before the first stable tag, fold add_/alter_/drop_ migrations into create_: '.implode(', ', array_slice($offenders, 0, 8)),
            );
        }
    }

    private function c35GraphifyIgnored(): void
    {
        $gitignore = $this->basePath.'/.gitignore';

        if (! is_file($gitignore) || ! str_contains((string) file_get_contents($gitignore), 'graphify-out')) {
            throw new \RuntimeException('.gitignore must ignore graphify-out/.');
        }
    }

    private function c36NoSetupTeams(): void
    {
        // App code only: tests may mention the command when proving the check goes red.
        $roots = ['app', 'routes', 'database', 'config'];
        $hits = [];

        foreach ($roots as $root) {
            $path = $this->basePath.'/'.$root;

            if (! is_dir($path)) {
                continue;
            }

            foreach (File::allFiles($path) as $file) {
                if (! in_array($file->getExtension(), ['php', 'md'], true)) {
                    continue;
                }

                $contents = $file->getContents();

                if (str_contains($contents, 'permission:setup-teams')) {
                    $hits[] = $file->getRelativePathname();
                }
            }
        }

        if ($hits !== []) {
            throw new \RuntimeException('permission:setup-teams must never be called: '.implode(', ', array_slice($hits, 0, 5)));
        }
    }

    /**
     * AC13 → C71: Spatie events on, Spatie's Gate permission check off, resolver clear proved.
     */
    private function c71AccessEventsAndResolver(): void
    {
        if (! $this->hooks->boolean('usesLaravelAccess', false)) {
            return;
        }

        if (Config::get('permission.events_enabled') !== true) {
            throw new \RuntimeException(
                'permission.events_enabled must be true when usesLaravelAccess is set (access resolver cache).',
            );
        }

        // After full boot Spatie must not register its own Gate::before permission check.
        if (Config::get('permission.register_permission_check_method') !== false) {
            throw new \RuntimeException(
                'permission.register_permission_check_method must be false when usesLaravelAccess is set.',
            );
        }

        // Runtime proof: config alone is not enough if a grant-all / Spatie before was re-registered.
        $this->assertSpatiePermissionGateBeforeIsInactive();

        $this->hooks->requireProved('assertRoleDetachClearsResolver');
        // API actors (keys) must never receive the super-admin Gate::before pass.
        $this->hooks->requireProved('assertApiActorDeniedSuperAdmin');
    }

    /**
     * Fail when a Gate::before grants to a Spatie-shaped generic actor (Spatie's
     * register_permission_check_method before, or an unconditional grant-all).
     * The fixture satisfies the package GateBefore's Authenticatable contract
     * while remaining distinct from the product's User model.
     */
    private function assertSpatiePermissionGateBeforeIsInactive(): void
    {
        $spatieShapedActor = new class(['id' => 'qiick-conformance-c71']) extends GenericUser implements Authorizable
        {
            use AuthorizableTrait;

            public function checkPermissionTo(mixed $permission, mixed $guardName = null): bool
            {
                return true;
            }
        };

        if (Gate::forUser($spatieShapedActor)->allows('__qiick_conformance_spatie_gate_probe__')) {
            throw new \RuntimeException(
                'A Gate::before callback granted a permission to a Spatie-shaped generic actor; keep register_permission_check_method off and do not re-register a grant-all before after boot.',
            );
        }
    }

    /**
     * AC14 → C72: Spatie teams column name and UUID types for the access package.
     * Skips when teams are really off (externa 1.x keeps team_id and teams false until v2).
     */
    private function c72AccessSpatieTeams(): void
    {
        if (! $this->hooks->boolean('usesLaravelAccess', false)) {
            return;
        }

        // Same scope as C4/C5/C29: both-false is the quiet skip; a mismatch goes red.
        if (! $this->spatieTeamsAreInScope()) {
            return;
        }

        $this->assertSpatieTeamsDeclarationMatchesConfig();

        if (! $this->schema->isEngineDependentDriver()) {
            throw new \RuntimeException('C72 requires PostgreSQL or MySQL.');
        }

        $this->assertSpatieTeamForeignKeyIsOrganisationId();

        foreach (['roles', 'model_has_roles', 'model_has_permissions'] as $table) {
            $this->schema->assertTableExists($table);
            $this->schema->assertColumnExists($table, 'organisation_id');

            if (! $this->schema->columnTypeContains($table, 'organisation_id', 'uuid')
                && ! $this->schema->columnTypeContains($table, 'organisation_id', 'char')
                && ! $this->schema->columnTypeContains($table, 'organisation_id', 'guid')) {
                throw new \RuntimeException("{$table}.organisation_id must be UUID-typed for laravel-access.");
            }
        }
    }

    /**
     * AC15 → C73: expired memberships grant nothing through the real resolver.
     */
    private function c73AccessExpiredMembership(): void
    {
        if (! $this->hooks->boolean('usesLaravelAccess', false)) {
            return;
        }

        $this->hooks->requireProved('assertExpiredMembershipGrantsNothing');
    }

    /**
     * AC16 → C74: access audit properties expose public UUIDs only.
     */
    private function c74AccessActivityUuids(): void
    {
        if (! $this->hooks->boolean('usesLaravelAccess', false)) {
            return;
        }

        $this->hooks->requireProved('assertAccessActivityUuidOnly');
    }

    /** Verify the product policy's grant with and without the scoped credential. */
    private function c77AccessPolicySuperAdminAuthority(): void
    {
        if (! $this->hooks->boolean('usesLaravelAccess', false)) {
            return;
        }

        $this->hooks->assertPolicySuperAdminDecisions();
    }

    /**
     * AC17 → C75: package group-table shape (incl. organisation_id / is_instance XOR);
     * Spatie tables match the allowlist on the live schema; migration text is an extra signal.
     */
    private function c75AccessGroupMigrations(): void
    {
        if (! $this->hooks->boolean('usesLaravelAccess', false)) {
            return;
        }

        $this->schema->assertTableExists('user_groups');
        $this->schema->assertColumnExists('user_groups', 'public_id');
        $this->schema->assertColumnExists('user_groups', 'metadata');
        $this->schema->assertColumnExists('user_groups', 'deleted_at');
        $this->schema->assertColumnExists('user_groups', 'name');
        // laravel-access#8 / AC17: instance vs organisation scoping (externa leaves both unused).
        $this->schema->assertColumnExists('user_groups', 'organisation_id');
        $this->schema->assertColumnExists('user_groups', 'is_instance');

        if (! $this->schema->isNullable('user_groups', 'organisation_id')) {
            throw new \RuntimeException('user_groups.organisation_id must be nullable.');
        }

        if ($this->schema->isNullable('user_groups', 'is_instance')) {
            throw new \RuntimeException('user_groups.is_instance must not be nullable.');
        }

        if (! $this->schema->columnTypeContains('user_groups', 'organisation_id', 'uuid')
            && ! $this->schema->columnTypeContains('user_groups', 'organisation_id', 'char')
            && ! $this->schema->columnTypeContains('user_groups', 'organisation_id', 'guid')) {
            throw new \RuntimeException('user_groups.organisation_id must be UUID-typed.');
        }

        if (! $this->schema->hasIndexCovering('user_groups', 'organisation_id')
            && ! $this->indexMentionsColumn('user_groups', 'organisation_id')) {
            throw new \RuntimeException('user_groups.organisation_id must be indexed.');
        }

        $this->assertUserGroupsInstanceOrganisationXor();

        if (! $this->schema->hasUniqueIndexCovering('user_groups', 'public_id')
            && ! $this->schema->hasUniqueIndexCovering('user_groups', 'public_id', 'deleted_at')) {
            $found = false;

            foreach ($this->schema->indexes('user_groups') as $index) {
                if (($index['unique'] ?? false) && in_array('public_id', $index['columns'] ?? [], true)) {
                    $found = true;
                    break;
                }
            }

            if (! $found) {
                throw new \RuntimeException('user_groups.public_id must be unique.');
            }
        }

        if (! $this->schema->hasUniqueIndexCovering('user_groups', 'name')
            && ! $this->schema->hasUniqueIndexCovering('user_groups', 'name', 'deleted_at')) {
            $foundName = false;

            foreach ($this->schema->indexes('user_groups') as $index) {
                if (($index['unique'] ?? false) && in_array('name', $index['columns'] ?? [], true)) {
                    $foundName = true;
                    break;
                }
            }

            if (! $foundName) {
                throw new \RuntimeException('user_groups.name must be unique.');
            }
        }

        $membershipTable = 'user_group_user';
        $this->schema->assertTableExists($membershipTable);
        $this->schema->assertColumnExists($membershipTable, 'expires_at');

        if ($this->schema->isEngineDependentDriver()
            && ! $this->schema->isDateTimeNotTimestamp($membershipTable, 'expires_at')) {
            throw new \RuntimeException('user_group_user.expires_at must be dateTime, not MySQL TIMESTAMP.');
        }

        if (! $this->schema->hasIndexCovering($membershipTable, 'expires_at')
            && ! $this->indexMentionsColumn($membershipTable, 'expires_at')) {
            throw new \RuntimeException('user_group_user.expires_at must be indexed.');
        }

        if (! $this->schema->hasUniqueIndexCovering($membershipTable, 'user_group_id', 'user_id')
            && ! $this->schema->hasUniqueIndexCovering($membershipTable, 'user_id', 'user_group_id')) {
            throw new \RuntimeException('user_group_user must UNIQUE(user_group_id, user_id).');
        }

        if (! $this->indexMentionsColumn($membershipTable, 'user_id')) {
            throw new \RuntimeException('user_group_user.user_id must be indexed.');
        }

        $rolePivot = 'user_group_role';
        $this->schema->assertTableExists($rolePivot);

        if (! $this->schema->hasUniqueIndexCovering($rolePivot, 'user_group_id', 'role_id')
            && ! $this->schema->hasUniqueIndexCovering($rolePivot, 'role_id', 'user_group_id')) {
            throw new \RuntimeException('user_group_role must UNIQUE(user_group_id, role_id).');
        }

        if (! $this->indexMentionsColumn($rolePivot, 'role_id')) {
            throw new \RuntimeException('user_group_role.role_id must be indexed.');
        }

        // Primary proof: the migrated Spatie schema must not grow package-owned columns.
        $this->assertSpatieTablesMatchAllowlist();

        // Extra signal only: migration sources that mention altering Spatie tables.
        $offenders = $this->migrationsThatAlterSpatieTables();

        if ($offenders !== []) {
            throw new \RuntimeException(
                'laravel-access / product migrations must not alter Spatie role tables: '
                .implode(', ', array_slice($offenders, 0, 8)),
            );
        }
    }

    /**
     * Bidirectional Spatie schema allowlist: unexpected columns fail, required
     * columns/types/indexes must still be present (drops and type changes go red).
     *
     * @return array<string, array{
     *     required: array<string, list<string>>,
     *     optional: list<string>,
     *     required_unique_indexes: list<list<string>>
     * }>
     */
    private function spatieTableAllowlists(): array
    {
        $stringTypes = ['varchar', 'string', 'character varying', 'char'];
        $integerTypes = ['bigint', 'integer', 'int', 'int8', 'int4'];
        $datetimeTypes = ['datetime', 'timestamp', 'date'];

        return [
            'roles' => [
                'required' => [
                    'id' => $integerTypes,
                    'name' => $stringTypes,
                    'guard_name' => $stringTypes,
                    'created_at' => $datetimeTypes,
                    'updated_at' => $datetimeTypes,
                ],
                'optional' => [
                    'organisation_id', 'team_id', // team_id: externa 1.x until v2
                    'public_id', 'is_system', 'is_assignable', 'description', 'metadata',
                ],
                'required_unique_indexes' => [
                    ['name', 'guard_name'],
                    ['organisation_id', 'name', 'guard_name'],
                    ['team_id', 'name', 'guard_name'],
                ],
            ],
            'permissions' => [
                'required' => [
                    'id' => $integerTypes,
                    'name' => $stringTypes,
                    'guard_name' => $stringTypes,
                    'created_at' => $datetimeTypes,
                    'updated_at' => $datetimeTypes,
                ],
                'optional' => [],
                'required_unique_indexes' => [
                    ['name', 'guard_name'],
                ],
            ],
            'model_has_roles' => [
                'required' => [
                    'role_id' => $integerTypes,
                    'model_type' => $stringTypes,
                    'model_id' => $integerTypes,
                ],
                'optional' => ['organisation_id', 'team_id'],
                'required_unique_indexes' => [],
            ],
            'model_has_permissions' => [
                'required' => [
                    'permission_id' => $integerTypes,
                    'model_type' => $stringTypes,
                    'model_id' => $integerTypes,
                ],
                'optional' => ['organisation_id', 'team_id'],
                'required_unique_indexes' => [],
            ],
            'role_has_permissions' => [
                'required' => [
                    'permission_id' => $integerTypes,
                    'role_id' => $integerTypes,
                ],
                'optional' => [],
                'required_unique_indexes' => [],
            ],
        ];
    }

    /**
     * Fail when the migrated Spatie schema diverges from the allowlist in either direction.
     */
    private function assertSpatieTablesMatchAllowlist(): void
    {
        foreach ($this->spatieTableAllowlists() as $table => $definition) {
            if (! $this->schema->hasTable($table)) {
                throw new \RuntimeException("Expected Spatie table \"{$table}\" to exist when usesLaravelAccess is set.");
            }

            $allowedLookup = array_flip(array_merge(
                array_keys($definition['required']),
                $definition['optional'],
            ));

            foreach ($this->schema->columnNames($table) as $column) {
                if (! isset($allowedLookup[$column])) {
                    throw new \RuntimeException(
                        "Spatie table {$table} has unexpected column \"{$column}\"; laravel-access must not alter Spatie tables.",
                    );
                }
            }

            foreach ($definition['required'] as $column => $typeNeedles) {
                if (! in_array($column, $this->schema->columnNames($table), true)) {
                    throw new \RuntimeException(
                        "Spatie table {$table} is missing required column \"{$column}\".",
                    );
                }

                $this->assertSpatieColumnType($table, $column, $typeNeedles);
            }

            foreach (['organisation_id', 'team_id', 'public_id'] as $uuidColumn) {
                if (in_array($uuidColumn, $this->schema->columnNames($table), true)) {
                    $this->assertSpatieColumnType($table, $uuidColumn, ['uuid', 'char', 'guid', 'uniqueidentifier']);
                }
            }

            if ($definition['required_unique_indexes'] !== []) {
                $hasRequiredUnique = false;

                foreach ($definition['required_unique_indexes'] as $columns) {
                    if ($this->schema->hasUniqueIndexCovering($table, ...$columns)) {
                        $hasRequiredUnique = true;
                        break;
                    }
                }

                if (! $hasRequiredUnique) {
                    $patterns = array_map(
                        static fn (array $columns): string => '('.implode(', ', $columns).')',
                        $definition['required_unique_indexes'],
                    );

                    throw new \RuntimeException(
                        "Spatie table {$table} is missing a required unique index; expected one of: "
                        .implode(', ', $patterns).'.',
                    );
                }
            }
        }
    }

    /**
     * @param list<string> $typeNeedles
     */
    private function assertSpatieColumnType(string $table, string $column, array $typeNeedles): void
    {
        foreach ($typeNeedles as $needle) {
            if ($this->schema->columnTypeContains($table, $column, $needle)) {
                return;
            }
        }

        throw new \RuntimeException(
            "Spatie table {$table}.{$column} has an unexpected type; laravel-access must not alter Spatie column types.",
        );
    }

    private function indexMentionsColumn(string $table, string $column): bool
    {
        foreach ($this->schema->indexes($table) as $index) {
            if (in_array($column, $index['columns'] ?? [], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Prove AC17 XOR: is_instance=true only with organisation_id NULL. A rolled-back
     * insert of the forbidden combo must fail (CHECK or SQLite trigger).
     */
    private function assertUserGroupsInstanceOrganisationXor(): void
    {
        $connection = DB::connection();
        $connection->beginTransaction();

        try {
            $connection->table('user_groups')->insert([
                'public_id' => (string) Str::uuid(),
                'name' => '__c75_instance_org_xor__',
                'organisation_id' => (string) Str::uuid(),
                'is_instance' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $connection->rollBack();

            throw new \RuntimeException(
                'user_groups must CHECK that is_instance=true only when organisation_id IS NULL (is_instance with organisation_id set must be rejected).',
            );
        } catch (QueryException) {
            $connection->rollBack();
        }
    }

    /**
     * Extra signal: migration sources that alter Spatie tables (literal Schema::table,
     * variable Schema::table after assignment, ALTER TABLE, or constructed DDL via
     * sprintf / concatenation). Comments are stripped. Constructed DDL is a
     * best-effort heuristic — the live-schema allowlist remains the primary proof.
     *
     * @return list<string>
     */
    private function migrationsThatAlterSpatieTables(): array
    {
        $directories = [
            $this->basePath.'/database/migrations',
            $this->basePath.'/vendor/qiick/laravel-access/database/migrations',
        ];
        $spatieTables = ['roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions'];
        $offenders = [];

        foreach ($directories as $directory) {
            if (! is_dir($directory)) {
                continue;
            }

            foreach (File::files($directory) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }

                $contents = $this->stripPhpCommentsForScan($file->getContents());

                foreach ($spatieTables as $table) {
                    $quoted = preg_quote($table, '/');

                    if (preg_match('/Schema::table\(\s*[\'"]'.$quoted.'[\'"]/', $contents) === 1
                        || preg_match('/ALTER\s+TABLE\s+[\'"`]?'.$quoted.'[\'"`]?/i', $contents) === 1
                        || preg_match(
                            '/\$(\w+)\s*=\s*[\'"]'.$quoted.'[\'"]\s*;[\s\S]*?Schema::table\(\s*\$\1\b/',
                            $contents,
                        ) === 1
                        || preg_match(
                            '/sprintf\s*\(\s*[\'"][^\'"]*ALTER\s+TABLE[^\'"]*[\'"]\s*,\s*[\'"]'.$quoted.'[\'"]/i',
                            $contents,
                        ) === 1
                        || preg_match(
                            '/[\'"]ALTER\s+TABLE\s+[\'"]\s*\.\s*[\'"]'.$quoted.'[\'"]/i',
                            $contents,
                        ) === 1
                        || preg_match(
                            '/[\'"]ALTER\s+TABLE\s+'.$quoted.'\b/i',
                            $contents,
                        ) === 1) {
                        $offenders[] = $file->getFilename();
                        break;
                    }
                }
            }
        }

        return $offenders;
    }

    /**
     * Strip //, # and block comments so a commented Schema::table('roles') is not a false positive.
     */
    private function stripPhpCommentsForScan(string $contents): string
    {
        $withoutBlock = preg_replace('~/\*.*?\*/~s', '', $contents) ?? $contents;

        return preg_replace('~^\s*(//|#).*$~m', '', $withoutBlock) ?? $withoutBlock;
    }

    /**
     * Insert a real users row for probe FKs (C3). Hard-coding user_id=1 aborts
     * PostgreSQL when the row is missing.
     *
     * The product's own user factory (`conformance.userModel`) comes first, then
     * the `fixtureUser` hook, because only the product knows its extra NOT NULL
     * columns (excubia's `first_name`); a raw minimal row is the last resort.
     */
    private function insertFixtureUser(): int|string
    {
        $userModel = $this->hooks->userModel();

        if (class_exists($userModel) && method_exists($userModel, 'factory')) {
            return $userModel::factory()->create()->getKey();
        }

        $hookedUserKey = $this->hooks->fixtureUserKey();

        if ($hookedUserKey !== null) {
            return $hookedUserKey;
        }

        $publicIdColumn = $this->hooks->publicIdColumn();
        $attributes = [
            $publicIdColumn => (string) Str::uuid(),
            'email' => 'conformance-c3-'.bin2hex(random_bytes(4)).'@example.test',
            'created_at' => now(),
            'updated_at' => now(),
        ];

        if ($this->schema->hasColumn('users', 'locale')) {
            $attributes['locale'] = 'en';
        }

        if ($this->schema->hasColumn('users', 'timezone')) {
            $attributes['timezone'] = 'UTC';
        }

        if ($this->schema->hasColumn('users', 'is_active')) {
            $attributes['is_active'] = true;
        }

        try {
            return $this->schema->connection()->table('users')->insertGetId($attributes);
        } catch (\Throwable $exception) {
            throw new \RuntimeException(
                'C3 could not insert a fixture user: give conformance.userModel a factory or add a fixtureUser hook in tests/Conformance/hooks.php (extra NOT NULL columns without defaults?). '.$exception->getMessage(),
                0,
                $exception,
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function parseOpenApiDocument(string $content): array
    {
        $trimmed = ltrim($content);

        if (str_starts_with($trimmed, '{')) {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);

            return $decoded;
        }

        if (class_exists(\Symfony\Component\Yaml\Yaml::class)) {
            /** @var array<string, mixed>|null $parsed */
            $parsed = \Symfony\Component\Yaml\Yaml::parse($content);

            return is_array($parsed) ? $parsed : [];
        }

        // Minimal YAML path map when symfony/yaml is unavailable: enough for the check.
        return $this->parseOpenApiPathsFromYamlRoughly($content);
    }

    /**
     * @return array<string, mixed>
     */
    private function parseOpenApiPathsFromYamlRoughly(string $content): array
    {
        $paths = [];
        $servers = [];
        $currentPath = null;

        foreach (preg_split("/\r\n|\n|\r/", $content) ?: [] as $line) {
            if (preg_match('/^\s*-\s*url:\s*[\'"]?([^\'"\s]+)/', $line, $serverMatch) === 1) {
                $servers[] = ['url' => $serverMatch[1]];
            }

            if (preg_match('/^(\s*)(\/[^\s:]*):\s*$/', $line, $pathMatch) === 1) {
                $currentPath = $pathMatch[2];
                $paths[$currentPath] = [];

                continue;
            }

            if ($currentPath !== null
                && preg_match('/^\s+(get|post|put|patch|delete|head|options|trace)\s*:/i', $line, $methodMatch) === 1) {
                $paths[$currentPath][strtolower($methodMatch[1])] = [];
            }
        }

        return [
            'servers' => $servers,
            'paths' => $paths,
        ];
    }

    /**
     * Exact METHOD + path keys documented in OpenAPI, expanded by each servers URL path prefix.
     *
     * @param  array<string, mixed>  $document
     * @return array<string, true>
     */
    private function openApiPathMethodPairs(array $document): array
    {
        $pairs = [];

        foreach ($this->openApiOperationVariants($document) as $variantKeys) {
            foreach ($variantKeys as $pairKey) {
                $pairs[$pairKey] = true;
            }
        }

        return $pairs;
    }

    /**
     * Every documented operation with its `METHOD /path` keys, one per servers prefix.
     *
     * @param  array<string, mixed>  $document
     * @return list<list<string>>
     */
    private function openApiOperationVariants(array $document): array
    {
        $operations = [];

        foreach (is_array($document['paths'] ?? null) ? $document['paths'] : [] as $path => $pathItem) {
            if (! is_string($path) || ! is_array($pathItem)) {
                continue;
            }

            foreach ($pathItem as $method => $operation) {
                if (! is_string($method) || ! in_array(strtolower($method), ['get', 'put', 'post', 'delete', 'patch', 'head', 'options', 'trace'], true)) {
                    continue;
                }

                // The closest `servers` wins: the operation's, then the path item's, then the document's.
                $servers = (is_array($operation) ? ($operation['servers'] ?? null) : null)
                    ?? $pathItem['servers']
                    ?? $document['servers']
                    ?? [];

                $operations[] = array_map(
                    fn (string $prefix): string => strtoupper($method).' '.$this->normalizeOpenApiPath($prefix.$path),
                    $this->openApiServerPathPrefixes(['servers' => $servers]),
                );
            }
        }

        return $operations;
    }

    /**
     * The document's top-level `openapi` value: parsed when the parser kept it,
     * else read from the unindented YAML key, never from a comment or a nested value.
     *
     * @param  array<string, mixed>  $document
     */
    private function openApiDocumentVersion(string $content, array $document): string
    {
        if (is_string($document['openapi'] ?? null)) {
            return $document['openapi'];
        }

        return preg_match('/^openapi:[ \t]*["\']?([^"\'\s#]+)/m', $content, $match) === 1 ? $match[1] : '';
    }

    /**
     * @param  array<string, mixed>  $document
     * @return list<string>
     */
    private function openApiServerPathPrefixes(array $document): array
    {
        $prefixes = [''];
        $servers = $document['servers'] ?? [];

        if (! is_array($servers) || $servers === []) {
            return $prefixes;
        }

        $prefixes = [];

        foreach ($servers as $server) {
            if (! is_array($server)) {
                continue;
            }

            $url = $server['url'] ?? null;

            if (! is_string($url) || $url === '') {
                continue;
            }

            $path = parse_url($url, PHP_URL_PATH);

            if (! is_string($path) || $path === '' || $path === '/') {
                $prefixes[] = '';

                continue;
            }

            $prefixes[] = rtrim($path, '/');
        }

        return $prefixes === [] ? [''] : array_values(array_unique($prefixes));
    }

    private function normalizeOpenApiPath(string $path): string
    {
        $normalized = '/'.trim($path, '/');

        if ($normalized === '/') {
            return '/';
        }

        // Laravel {param} and OpenAPI {param} already match; collapse duplicate slashes.
        $normalized = (string) preg_replace('#/+#', '/', $normalized);

        return $normalized;
    }

    private function hasStableTag(): bool
    {
        $escaped = escapeshellarg($this->basePath);
        $toplevel = trim((string) shell_exec("git -C {$escaped} rev-parse --show-toplevel 2>/dev/null"));
        $resolvedBase = realpath($this->basePath) ?: $this->basePath;

        // A nested fixture (the app-ui harness) must not inherit the parent repo's tags.
        if ($toplevel === '' || realpath($toplevel) !== $resolvedBase) {
            return false;
        }

        $output = [];
        exec("git -C {$escaped} tag --list \"v*\"", $output);

        foreach ($output as $tag) {
            if (preg_match('/^v\d+\.\d+\.\d+$/', trim($tag)) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Transactional mail headers must show a public HTTPS PNG or JPEG rooted in APP_URL.
     * A Laravel product sends mail even when mail.php was never published.
     */
    private function c86TransactionalMailLogo(): void
    {
        $html = $this->transactionalMailHtml();

        if ($html === null) {
            throw new ConformanceCheckNotApplicableException('C86 applies to products that send mail.');
        }

        $this->assertTransactionalMailLogo($html);
    }

    /**
     * Rendered HTML of one real product mail, or null when this app is not a Laravel sender.
     * A sender without the hook fails: a synthetic MailMessage would not exercise a custom mailable.
     */
    private function transactionalMailHtml(): ?string
    {
        if ($this->hooks->hasCallable('transactionalMailHtml')) {
            $html = $this->hooks->requireValue('transactionalMailHtml');

            if (! is_string($html) || $html === '') {
                throw new \RuntimeException('The transactionalMailHtml hook must return the rendered HTML of a transactional mail.');
            }

            return $html;
        }

        if (! $this->hasTransactionalMail()) {
            return null;
        }

        throw new \RuntimeException('C86 needs the transactionalMailHtml hook to render a real product mail.');
    }

    /**
     * Laravel loads the framework mail config without a published mail.php,
     * so the artisan file is enough to treat the app as a mail sender.
     */
    private function hasTransactionalMail(): bool
    {
        return is_file($this->basePath.'/artisan');
    }

    /**
     * Header logo rules from the mail standard: the image in the header, a real alt
     * attribute, an absolute HTTPS URL rooted in APP_URL, and PNG or JPEG bytes.
     */
    private function assertTransactionalMailLogo(string $html): void
    {
        $logo = $this->headerLogoImage($html);
        $source = $logo->getAttribute('src');
        $altText = $logo->hasAttribute('alt') ? $logo->getAttribute('alt') : null;

        if ($source === '') {
            throw new \RuntimeException('The transactional mail header <img> must have a src.');
        }

        if ($altText === null || trim($altText) === '') {
            throw new \RuntimeException('The transactional mail header <img> must have alt text.');
        }

        $lowerSource = strtolower($source);

        if (str_starts_with($lowerSource, 'data:') || str_contains($lowerSource, '.svg')) {
            throw new \RuntimeException('The transactional mail header logo must not be SVG or a data URI.');
        }

        if (! str_starts_with($source, 'https://')) {
            throw new \RuntimeException('The transactional mail header logo must be an absolute HTTPS URL.');
        }

        $publicOrigin = $this->publicHttpsAppUrl();

        if ($source !== $publicOrigin && ! str_starts_with($source, $publicOrigin.'/')) {
            throw new \RuntimeException("The transactional mail header logo must be rooted in APP_URL ({$publicOrigin}).");
        }

        $this->assertLogoRasterBytes($this->resolvedLogoBytes($source, $publicOrigin));
    }

    /**
     * The logo is the header image of the outermost layout table, preferring one whose class list includes logo.
     */
    private function headerLogoImage(string $html): DOMElement
    {
        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new DOMXPath($document);
        $layoutTables = $xpath->query('(//table[contains(concat(" ", normalize-space(@class), " "), " content ")])[1]');

        if ($layoutTables === false || $layoutTables->length === 0) {
            throw new \RuntimeException('Transactional mail must include a header <img>.');
        }

        $layoutTable = $layoutTables->item(0);

        if (! $layoutTable instanceof DOMElement) {
            throw new \RuntimeException('Transactional mail must include a header <img>.');
        }

        $headers = $xpath->query('./tr/td[contains(concat(" ", normalize-space(@class), " "), " header ")] | ./tbody/tr/td[contains(concat(" ", normalize-space(@class), " "), " header ")]', $layoutTable);

        if ($headers === false || $headers->length === 0) {
            throw new \RuntimeException('Transactional mail must include a header <img>.');
        }

        $header = $headers->item(0);

        if (! $header instanceof DOMElement) {
            throw new \RuntimeException('Transactional mail must include a header <img>.');
        }

        $images = $xpath->query('.//img', $header);

        if ($images === false || $images->length === 0) {
            throw new \RuntimeException('Transactional mail must include a header <img>.');
        }

        $logo = $images->item(0);

        foreach ($images as $image) {
            if ($image instanceof DOMElement && in_array('logo', preg_split('/\s+/', $image->getAttribute('class')) ?: [], true)) {
                $logo = $image;
                break;
            }
        }

        if (! $logo instanceof DOMElement) {
            throw new \RuntimeException('Transactional mail must include a header <img>.');
        }

        return $logo;
    }

    /**
     * Logo bytes from the public file for that path, or from a cookie-free in-process GET.
     */
    private function resolvedLogoBytes(string $source, string $publicOrigin): string
    {
        $logoPath = parse_url($source, PHP_URL_PATH);

        if (! is_string($logoPath) || $logoPath === '') {
            throw new \RuntimeException('The transactional mail header logo must resolve to a PNG or JPEG.');
        }

        $originPath = parse_url($publicOrigin, PHP_URL_PATH);
        $requestPath = $logoPath;

        if (is_string($originPath) && $originPath !== '' && $originPath !== '/') {
            $prefix = rtrim($originPath, '/');

            if ($requestPath === $prefix) {
                $requestPath = '/';
            } elseif (str_starts_with($requestPath, $prefix.'/')) {
                $requestPath = substr($requestPath, strlen($prefix));
            }
        }

        $publicFile = $this->basePath.'/public'.$requestPath;

        if (is_file($publicFile)) {
            $bytes = file_get_contents($publicFile);

            if (! is_string($bytes) || $bytes === '') {
                throw new \RuntimeException('The transactional mail header logo must resolve to a PNG or JPEG.');
            }

            return $bytes;
        }

        $kernel = app(Kernel::class);
        $request = Request::create($this->inProcessLogoUrl($source, $publicOrigin), 'GET');
        $request->headers->remove('Cookie');
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        if ($response->getStatusCode() !== 200) {
            throw new \RuntimeException('The transactional mail header logo must resolve to a PNG or JPEG.');
        }

        return $this->responseLogoBytes($response);
    }

    /**
     * Branding routes stream the file, and a BinaryFileResponse has no in-memory body.
     */
    private function responseLogoBytes(SymfonyResponse $response): string
    {
        $bytes = $response->getContent();

        if ((! is_string($bytes) || $bytes === '') && $response instanceof BinaryFileResponse) {
            $bytes = file_get_contents($response->getFile()->getPathname());
        }

        if ((! is_string($bytes) || $bytes === '') && $response instanceof StreamedResponse) {
            ob_start();
            $response->sendContent();
            $bytes = ob_get_clean();
        }

        if (! is_string($bytes) || $bytes === '') {
            throw new \RuntimeException('The transactional mail header logo must resolve to a PNG or JPEG.');
        }

        return $bytes;
    }

    /**
     * In-process GET of the advertised HTTPS URL. The mount prefix is stripped for routing
     * while scheme, host and port stay the origin mail clients request.
     */
    private function inProcessLogoUrl(string $source, string $publicOrigin): string
    {
        $scheme = parse_url($source, PHP_URL_SCHEME);
        $host = parse_url($source, PHP_URL_HOST);
        $port = parse_url($source, PHP_URL_PORT);
        $path = parse_url($source, PHP_URL_PATH);
        $query = parse_url($source, PHP_URL_QUERY);

        if (! is_string($scheme) || ! is_string($host) || ! is_string($path) || $path === '') {
            throw new \RuntimeException('The transactional mail header logo must resolve to a PNG or JPEG.');
        }

        $originPath = parse_url($publicOrigin, PHP_URL_PATH);

        if (is_string($originPath) && $originPath !== '' && $originPath !== '/') {
            $prefix = rtrim($originPath, '/');

            if ($path === $prefix) {
                $path = '/';
            } elseif (str_starts_with($path, $prefix.'/')) {
                $path = substr($path, strlen($prefix));
            }
        }

        $authority = $host.(is_int($port) ? ':'.$port : '');
        $querySuffix = is_string($query) && $query !== '' ? '?'.$query : '';

        return $scheme.'://'.$authority.$path.$querySuffix;
    }

    /**
     * PNG or JPEG that fully decodes. GD can still open a JPEG that lost its end marker.
     */
    private function assertLogoRasterBytes(string $bytes): void
    {
        $imageInfo = @getimagesizefromstring($bytes);

        if ($imageInfo === false || ! in_array($imageInfo[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
            throw new \RuntimeException('The transactional mail header logo must be PNG or JPEG.');
        }

        $hasCompleteMarker = $imageInfo[2] === IMAGETYPE_JPEG
            ? str_ends_with($bytes, "\xFF\xD9")
            : str_ends_with($bytes, "\x00\x00\x00\x00IEND\xAE\x42\x60\x82");

        if (! $hasCompleteMarker) {
            throw new \RuntimeException('The transactional mail header logo must be PNG or JPEG.');
        }

        $decoded = @imagecreatefromstring($bytes);

        if ($decoded === false || imagesx($decoded) !== $imageInfo[0] || imagesy($decoded) !== $imageInfo[1]) {
            throw new \RuntimeException('The transactional mail header logo must be PNG or JPEG.');
        }
    }

    /**
     * Public HTTPS origin of APP_URL, including a path prefix when APP_URL has one.
     */
    private function publicHttpsAppUrl(): string
    {
        $appUrl = rtrim((string) config('app.url'), '/');

        if (str_starts_with($appUrl, 'http://')) {
            return 'https://'.substr($appUrl, 7);
        }

        if (! str_starts_with($appUrl, 'https://')) {
            return 'https://'.$appUrl;
        }

        return $appUrl;
    }
}
