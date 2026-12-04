<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Data\Api\ApiAccessData;
use App\Enums\PermissionEnum;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\OrganisationScopeService;
use Illuminate\Http\Request;

/**
 * Compact public-API user payload shared by item resources and relation hydration.
 *
 * `public_id` is the stable external id. The bigint `id` stays for one deprecation window
 * (OpenAPI `deprecated: true`) where CMS clients already key on it (#827).
 *
 * The e-mail address is personal data: it is only returned to a caller allowed to
 * list users (the API key's role, or the signed-in user), never to the public role.
 */
final class MiniUserMapperService
{
    /**
     * @return array{id: int, public_id: string, name: string, email: string|null}|null
     */
    public function toArray(?User $user, Request $request): ?array
    {
        if ($user === null) {
            return null;
        }

        $organisations = app(OrganisationScopeService::class);
        $access = $request->attributes->get('apiAccess');
        $actor = $request->user();
        $targetOrganisation = $organisations->organisation($user);
        $canSeeUser = match (true) {
            $access instanceof ApiAccessData => $targetOrganisation === ($access->apiKey->organisation_id ?? Organisation::DEFAULT_ID),
            $actor instanceof User => $organisations->canAccess($actor, $targetOrganisation),
            default => $targetOrganisation === Organisation::DEFAULT_ID,
        };

        if (! $canSeeUser) {
            return null;
        }

        $attributes = $user->getAttributes();

        // Soft-deleted users stay off MiniUser (1.5 behaviour) so include=users never
        // leaks their email; flat user_*_public_id still resolves via withTrashed relations.
        if (array_key_exists('deleted_at', $attributes) && $attributes['deleted_at'] !== null) {
            return null;
        }

        $email = $this->canSeeEmails($request) ? $user->email : null;

        return [
            'id' => (int) $user->id,
            // Empty when the column is not selected yet during the deploy window.
            'public_id' => array_key_exists('public_id', $attributes) ? (string) $attributes['public_id'] : '',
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
        if (! $access->hasResourceOwner()) {
            return true;
        }

        $owner = $access->resourceOwner();

        return $owner instanceof User
            && $owner->is_active
            && ! $owner->trashed()
            && app(EffectivePermissionResolverService::class)->hasPermission($owner, PermissionEnum::CanShowUsers->value);
    }
}
