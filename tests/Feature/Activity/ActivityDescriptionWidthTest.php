<?php

declare(strict_types=1);

use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** @return array{type_name: string, nullable: bool, collation: ?string, comment: ?string} */
function activityDescription(): array
{
    return array_column(Schema::getColumns('activity_log'), null, 'name')['description'];
}

function widenActivityDescription(): void
{
    (require database_path('migrations/2026_12_25_000000_widen_activity_log_description.php'))->up();
}

it('keeps a description longer than 65,535 bytes', function (): void {
    activity()->log(str_repeat('é', 40_000));

    expect(DB::table('activity_log')->latest('id')->value('description'))->toBe(str_repeat('é', 40_000));
});

it('widens the column without changing its other attributes and never shrinks it', function (string $type, string $widened): void {
    if (! DB::connection() instanceof MySqlConnection) {
        $this->markTestSkipped('Only MySQL and MariaDB limit a TEXT column to 65,535 bytes.');
    }

    $original = activityDescription();
    DB::statement("alter table activity_log modify description {$type} character set utf8mb4 collate utf8mb4_bin null comment 'the operator''s own'");

    try {
        widenActivityDescription();
        widenActivityDescription();

        expect(activityDescription())->toMatchArray(['type_name' => $widened, 'nullable' => true, 'collation' => 'utf8mb4_bin', 'comment' => "the operator's own"]);
    } finally {
        DB::statement("alter table activity_log modify description mediumtext character set utf8mb4 collate {$original['collation']} not null comment ''");
    }
})->with([['text', 'mediumtext'], ['longtext', 'longtext']]);
