<?php

declare(strict_types=1);

use App\Models\Activity;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Authorization\OrganisationScopeService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

function createUserInOrganisation(string $organisation): User
{
    return app(OrganisationScopeService::class)->runInOrganisation($organisation, fn (): User => User::factory()->create());
}

test('a new user joins the current organisation, and one without a membership counts as default', function (): void {
    $scope = app(OrganisationScopeService::class);
    $sibling = Organisation::query()->forceCreate(['name' => 'Second']);
    $foreign = createUserInOrganisation($sibling->id);
    $local = User::factory()->create();
    $unassigned = User::factory()->create();
    DB::table('organisation_user')->where('user_id', $unassigned->id)->delete();

    expect($scope->organisation($foreign->fresh()))->toBe($sibling->id)
        ->and($scope->organisation($local->fresh()))->toBe(Organisation::DEFAULT_ID)
        ->and($scope->organisation($unassigned->fresh()))->toBe(Organisation::DEFAULT_ID)
        ->and($scope->restrict(User::query(), $local)->orderBy('id')->pluck('id')->all())->toBe([$local->id, $unassigned->id])
        ->and($scope->restrict(User::query(), $foreign)->pluck('id')->all())->toBe([$foreign->id])
        ->and($scope->restrict(User::query(), null)->count())->toBe(0);

    $accepts = fn (User $user, string $organisation): bool => Validator::make(
        ['id' => $user->id], ['id' => $scope->userExistsInOrganisation($organisation)],
    )->passes();

    expect($accepts($unassigned, Organisation::DEFAULT_ID))->toBeTrue()
        ->and($accepts($foreign, Organisation::DEFAULT_ID))->toBeFalse()
        ->and($accepts($foreign, $sibling->id))->toBeTrue()
        ->and($accepts($local, $sibling->id))->toBeFalse()
        ->and($foreign->fresh()->load('organisations')->toArray())->not->toHaveKey('organisations');
});

test('the oldest of two memberships decides, for the user and for every list', function (): void {
    $scope = app(OrganisationScopeService::class);
    $sibling = Organisation::query()->forceCreate(['name' => 'Second']);
    $joinedDefaultFirst = User::factory()->create();
    $joinedDefaultFirst->organisations()->attach($sibling->id);
    $joinedSiblingFirst = createUserInOrganisation($sibling->id);
    $joinedSiblingFirst->organisations()->attach(Organisation::DEFAULT_ID);

    foreach ([[$joinedDefaultFirst, Organisation::DEFAULT_ID], [$joinedSiblingFirst, $sibling->id]] as [$user, $organisation]) {
        expect($scope->organisation($user->fresh()))->toBe($organisation)
            ->and($scope->restrict(User::query(), $user->fresh())->pluck('id')->all())->toBe([$user->id]);
    }
});

test('a signed-in request reads the membership of the user once', function (): void {
    $user = User::factory()->create()->fresh();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $this->withoutVite()->actingAs($user)->get(route('profile.edit'))->assertOk();

    expect(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'organisation_user')))->toHaveCount(1);
});

test('the log entries of a deleted user stay in the organisation of the user', function (): void {
    $sibling = Organisation::query()->forceCreate(['name' => 'Second']);
    $foreign = createUserInOrganisation($sibling->id)->fresh();
    $foreign->forceDelete();

    expect(DB::table('organisation_user')->where('user_id', $foreign->id)->exists())->toBeFalse()
        ->and(Activity::query()->where('subject_type', $foreign->getMorphClass())->where('subject_id', $foreign->id)
            ->pluck('organisation_id')->unique()->all())->toBe([$sibling->id]);
});

test('the migration moves the organisation of development databases into memberships', function (): void {
    $sibling = Organisation::query()->forceCreate(['name' => 'Second']);
    $foreign = User::factory()->create();
    $local = User::factory()->create();
    $userCount = User::query()->count();
    Schema::drop('organisation_user');

    if (DB::getDriverName() === 'sqlite') {
        DB::statement('ALTER TABLE users ADD COLUMN organisation_id varchar REFERENCES organisations(id) ON DELETE RESTRICT');
        DB::statement("CREATE TRIGGER users_assign_default_organisation AFTER INSERT ON users WHEN NEW.organisation_id IS NULL BEGIN UPDATE users SET organisation_id = '".Organisation::DEFAULT_ID."' WHERE id = NEW.id; END");
        DB::statement("CREATE TRIGGER users_require_organisation BEFORE UPDATE OF organisation_id ON users WHEN NEW.organisation_id IS NULL BEGIN SELECT RAISE(ABORT, 'Organisation is required'); END");
        Schema::table('users', fn (Blueprint $table) => $table->index('organisation_id'));
    } else {
        Schema::table('users', function (Blueprint $table): void {
            $table->uuid('organisation_id')->default(Organisation::DEFAULT_ID)->index();
            $table->foreign('organisation_id')->references('id')->on('organisations')->restrictOnDelete();
        });
    }

    DB::table('users')->where('id', $foreign->id)->update(['organisation_id' => $sibling->id]);
    $indexes = array_column(Schema::getIndexes('users'), 'name');

    /** @var object{up(): void} $migration */
    $migration = require database_path('migrations/2026_12_03_114014_create_organisation_user_table.php');
    $migration->up();
    $migration->up();

    expect(Schema::hasColumn('users', 'organisation_id'))->toBeFalse()
        ->and(array_values(array_diff($indexes, array_column(Schema::getIndexes('users'), 'name'))))->toBe(['users_organisation_id_index'])
        ->and(User::query()->count())->toBe($userCount)
        ->and(DB::table('organisation_user')->count())->toBe($userCount)
        ->and(DB::table('organisation_user')->where('user_id', $foreign->id)->value('organisation_id'))->toBe($sibling->id)
        ->and(DB::table('organisation_user')->where('user_id', $local->id)->value('organisation_id'))->toBe(Organisation::DEFAULT_ID)
        ->and(User::factory()->create()->organisations()->sole()->id)->toBe(Organisation::DEFAULT_ID);
});
