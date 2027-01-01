<?php

declare(strict_types=1);

namespace App\Services\Chat;

use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * How chat names a person. Email addresses belong to the user list, so they stand in for a missing
 * name, and are searched, only for a viewer who may open that list.
 */
final class ChatUserLabelService
{
    public function canSeeEmails(?User $viewer): bool
    {
        return $viewer !== null && Gate::forUser($viewer)->allows('viewAny', User::class);
    }

    /** @param  User|null  $viewer  Null when several people receive the same payload, such as a broadcast. */
    public function label(User $user, ?User $viewer): string
    {
        $name = trim($user->name);

        if ($name !== '') {
            return $name;
        }

        return $this->canSeeEmails($viewer) ? $user->email : '#'.$user->id;
    }

    /**
     * Page the merged directory with the same email visibility as the chat label.
     *
     * @return array{data: list<array<string, mixed>>, meta: array{total: int, per_page: int, current_page: int, last_page: int, has_more: bool}}
     */
    public function directory(User $user, string $q, int $page, int $perPage): array
    {
        $canSeeEmails = $this->canSeeEmails($user);
        $driver = DB::connection()->getDriverName();
        $name = match ($driver) {
            'mysql', 'mariadb' => "CONCAT(COALESCE(first_name, ''), ' ', COALESCE(last_name, ''))",
            default => "COALESCE(first_name, '') || ' ' || COALESCE(last_name, '')",
        };
        $fallback = $canSeeEmails ? 'email' : match ($driver) {
            'mysql', 'mariadb' => "CONCAT('#', id)",
            default => "'#' || CAST(id AS text)",
        };
        $users = User::query()
            ->where('is_active', true)
            ->whereKeyNot($user->id)
            ->when($q !== '', function ($query) use ($q, $canSeeEmails): void {
                $like = '%'.$q.'%';
                $query->where(function ($inner) use ($like, $canSeeEmails): void {
                    $inner->where('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->when($canSeeEmails, fn ($visible) => $visible->orWhere('email', 'like', $like));
                });
            })
            ->select(['id', 'first_name', 'last_name'])
            // raw-sql: reviewed — fixed, driver-specific projections and name fallbacks
            ->selectRaw($canSeeEmails ? 'email' : 'NULL AS email')
            ->selectRaw("'user' AS type, COALESCE(NULLIF(TRIM($name), ''), $fallback) AS name");

        $groups = UserGroup::query()
            ->when($q !== '', fn ($query) => $query->where('name', 'like', '%'.$q.'%'))
            ->select('id')
            // raw-sql: reviewed — project the same columns as the user branch
            ->selectRaw("NULL AS first_name, NULL AS last_name, NULL AS email, 'group' AS type, name");

        // Keep users before groups on matching names. IDs are unique only within each type.
        $directory = DB::query()->fromSub($users->toBase()->unionAll($groups->toBase()), 'directory');
        $total = $directory->count();
        $lastPage = max((int) ceil($total / $perPage), 1);
        $page = min($page, $lastPage);
        $rows = $directory
            // raw-sql: reviewed — fixed case-insensitive directory ordering
            ->orderByRaw('LOWER(name)')->orderByDesc('type')->orderBy('id')
            ->forPage($page, $perPage)->get()->map(static fn ($row): array => [
                'type' => $row->type,
                'id' => (int) $row->id,
                'name' => $row->name,
                ...($row->type === 'user' ? [
                    ...($canSeeEmails ? ['email' => $row->email] : []),
                    'first_name' => (string) $row->first_name,
                    'last_name' => (string) $row->last_name,
                ] : []),
            ])->all();

        return [
            'data' => array_values($rows),
            'meta' => [
                'total' => $total,
                'per_page' => $perPage,
                'current_page' => $page,
                'last_page' => $lastPage,
                'has_more' => $page < $lastPage,
            ],
        ];
    }
}
