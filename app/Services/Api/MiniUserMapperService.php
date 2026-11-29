<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Data\Api\ApiAccessData;
use App\Enums\PermissionEnum;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use Illuminate\Http\Request;

/**
 * Compact public-API user payload shared by item resources and relation hydration.
 *
 * The e-mail address is personal data: it is only returned to a caller allowed to
 * list users (the API key's role, or the signed-in user), never to the public role.
 */
final class MiniUserMapperService
{
    /**
     * @return array{id: int, name: string, email: string|null}|null
     */
    public function toArray(?User $user, Request $request): ?array
    {
        if ($user === null) {
            return null;
        }

        $email = $this->canSeeEmails($request) ? $user->email : null;

        return [
            'id' => (int) $user->id,
            'name' => $user->name !== '' ? $user->name : ($email ?? ('#'.$user->id)),
            'email' => $email,
        ];
    }

    private function canSeeEmails(Request $request): bool
    {
        $access = $request->attributes->get('apiAccess');

        if ($access instanceof ApiAccessData) {
            return $access->role->checkPermissionTo(PermissionEnum::CanShowUsers->value)
                && $this->ownerCanSeeEmails($access);
        }

        return $request->user()?->can(PermissionEnum::CanShowUsers->value) ?? false;
    }

    /**
     * Owner ceiling: an owned API key never sees more than its (active) owner may.
     */
    private function ownerCanSeeEmails(ApiAccessData $access): bool
    {
        $apiKey = $access->apiKey;
        if ($apiKey === null || $apiKey->owner_id === null) {
            return true;
        }

        $owner = $apiKey->relationLoaded('owner') ? $apiKey->owner : $apiKey->owner()->first();

        return $owner instanceof User
            && $owner->is_active
            && ! $owner->trashed()
            && app(EffectivePermissionResolverService::class)->hasPermission($owner, PermissionEnum::CanShowUsers->value);
    }
}
