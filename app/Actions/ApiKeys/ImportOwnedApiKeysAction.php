<?php

declare(strict_types=1);

namespace App\Actions\ApiKeys;

use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Qiick\Access\Resources\WriteResourceGrantAction;

/** Backfills existing active API keys with their unchanged human owners and ceilings. */
final readonly class ImportOwnedApiKeysAction
{
    public function __construct(
        private BindHumanApiKeyAction $bind,
        private WriteResourceGrantAction $grants,
    ) {}

    /** Each committed key is skipped on retry. Revoked and expired records stay intact. */
    public function execute(): int
    {
        $imported = 0;
        ApiKey::query()->whereNotNull('owner_id')->whereNull('owner_principal_id')->whereNull('revoked_at')
            ->where(fn (Builder $window) => $window->whereNull('expires_at')->orWhere('expires_at', '>=', now()))
            ->whereHas('owner', fn (Builder $owner) => $owner->where('is_active', true))
            ->whereHas('role', fn (Builder $role) => $role->where('name', '!=', RoleEnum::SuperAdmin->value))
            ->lazyById(250)->each(function (ApiKey $record) use (&$imported): void {
                $imported += $this->grants->withinTransaction(function () use ($record): int {
                    $key = ApiKey::query()->lockForUpdate()->findOrFail($record->id);

                    if ($key->owner_principal_id !== null || ! $key->isActive()) {
                        return 0;
                    }

                    $owner = User::query()->where('is_active', true)->lockForUpdate()->find($key->owner_id);

                    if ($owner === null) {
                        return 0;
                    }

                    $this->bind->execute($key, $owner, isLegacyImport: true);

                    return 1;
                });
            });

        return $imported;
    }
}
