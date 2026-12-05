<?php

declare(strict_types=1);

namespace App\Actions;

use App\Actions\Roles\SyncPermissionsAction;
use App\Data\FirstOwnerData;
use App\Data\InitialSuperAdminData;
use App\Models\Organisation;
use App\Models\User;
use App\Services\SetupTokenService;
use Database\Seeders\RoleSeeder;
use LogicException;
use Qiick\Access\Principals\PrincipalDirectory;

/** Provisions the first owner and their access principal in the installation organisation. */
final readonly class CreateFirstOwnerAction
{
    public function __construct(
        private SetupTokenService $setupTokens,
        private SyncPermissionsAction $syncPermissions,
        private RoleSeeder $seedRoles,
        private CreateInitialSuperAdminAction $createSuperAdmin,
        private PrincipalDirectory $principals,
    ) {}

    /** Returns null if the link expired, was replaced or was claimed by another request. */
    public function execute(#[\SensitiveParameter] FirstOwnerData $owner, #[\SensitiveParameter] string $token): ?User
    {
        return $this->setupTokens->claim($token, function () use ($owner): User {
            // The migrations assign the installation's resources to this stable organisation.
            $organisation = Organisation::query()->findOrFail(Organisation::DEFAULT_ID);
            $organisation->forceFill(['name' => $owner->organisationName])->save();

            $this->syncPermissions->execute();
            $this->seedRoles->run();

            $user = $this->createSuperAdmin->execute(new InitialSuperAdminData(
                firstName: $owner->firstName,
                lastName: $owner->lastName,
                email: $owner->email,
                password: $owner->password,
            )) ?? throw new LogicException('The first owner could not be created.');

            $this->principals->forMember($user, Organisation::DEFAULT_ID, isProvisioning: true);

            return $user;
        });
    }
}
