<?php

declare(strict_types=1);

namespace App\Policies;

use App\Data\Api\ApiAccessData;
use App\Enums\FilePermissionActionEnum;
use App\Enums\PermissionEnum;
use App\Http\Middleware\EnsureCanManageFilesMiddleware;
use App\Models\File;
use App\Models\User;
use App\Services\Api\FileAccessEnforcerService;
use App\Services\Api\FilePermissionGuardService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\FileReadPerimeterService;
use App\Services\Authorization\RequestActorResolverService;
use App\Services\Authorization\ResourceGrantRollbackService;
use Illuminate\Auth\Access\Response;

/**
 * File abilities for both kinds of actor.
 *
 * API actors (public API, API keys, MCP bearer requests: the request carries an {@see ApiAccessData})
 * are judged by {@see FileAccessEnforcerService}: role file ACL, API key `files:read` /
 * `files:write` scope, owner ceiling and `read_private`. The request's API actor is judged whoever the
 * gate user is, as the Files API trait did before this policy.
 *
 * Session users keep the Spatie file permissions the admin file manager routes require
 * ({@see EnsureCanManageFilesMiddleware}); super-admins are granted by
 * {@see EffectivePermissionResolverService::hasPermission()}. Session users see private files too.
 */
final class FilePolicy
{
    public function __construct(
        private FileAccessEnforcerService $enforcer,
        private EffectivePermissionResolverService $permissionResolver,
        private RequestActorResolverService $actorResolver,
        private FileReadPerimeterService $readPerimeter,
        private ResourceGrantRollbackService $rollback,
    ) {}

    /**
     * List files. The listing hides private rows separately ({@see FilePermissionGuardService::constrainReadable()}).
     */
    public function viewAny(?User $user): Response
    {
        return $this->decideAction($user, FilePermissionActionEnum::Read, PermissionEnum::CanShowFiles);
    }

    /**
     * Read one file's metadata, content or transforms.
     */
    public function view(?User $user, File $file): Response
    {
        return $this->read($user, $file, 'read');
    }

    public function viewContent(?User $user, File $file): Response
    {
        return $this->read($user, $file, 'content');
    }

    public function viewTransform(?User $user, File $file): Response
    {
        return $this->read($user, $file, 'transform');
    }

    private function read(?User $user, File $file, string $action): Response
    {
        if (! $this->readPerimeter->allows($file, $action)) {
            return $this->apiDecision(false);
        }

        $access = $this->actorResolver->apiAccess();
        if ($access !== null) {
            return $this->apiDecision($this->enforcer->allowsFileRead($access, $file));
        }

        return $this->sessionDecision($user, PermissionEnum::CanShowFiles);
    }

    public function create(?User $user): Response
    {
        return $this->decideAction($user, FilePermissionActionEnum::Create, PermissionEnum::CanCreateFiles);
    }

    /**
     * Without a file: the class-level check the Files API runs before it loads `{id}` (403 before 404).
     * With a file: an API actor must also be allowed to see it when it is private.
     */
    public function update(?User $user, ?File $file = null): Response
    {
        return $this->decideAction($user, FilePermissionActionEnum::Update, PermissionEnum::CanEditFiles, $file);
    }

    /**
     * Without a file: the class-level check the Files API runs before it loads `{id}` (403 before 404).
     * With a file: an API actor must also be allowed to see it when it is private.
     */
    public function delete(?User $user, ?File $file = null): Response
    {
        return $this->decideAction($user, FilePermissionActionEnum::Delete, PermissionEnum::CanDeleteFiles, $file);
    }

    private function decideAction(
        ?User $user,
        FilePermissionActionEnum $apiAction,
        PermissionEnum $sessionPermission,
        ?File $file = null,
    ): Response {
        if ($apiAction !== FilePermissionActionEnum::Read && $this->rollback->requiresHttpIntersection()) {
            return $this->apiDecision(false);
        }

        $access = $this->actorResolver->apiAccess();
        if ($access !== null) {
            return $this->apiDecision(
                $this->enforcer->allowsFileAction($access, $apiAction)
                && ($file === null || $this->enforcer->allowsPrivateFile($access, $file)),
            );
        }

        return $this->sessionDecision($user, $sessionPermission);
    }

    /**
     * Denies with the message the Files API has always answered 403 with.
     */
    private function apiDecision(bool $isAllowed): Response
    {
        return $isAllowed
            ? Response::allow()
            : Response::deny(__('This action is unauthorized for files.'));
    }

    private function sessionDecision(?User $user, PermissionEnum $permission): Response
    {
        return $user !== null && $this->permissionResolver->hasPermission($user, $permission->value)
            ? Response::allow()
            : Response::deny();
    }
}
