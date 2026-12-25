<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Concerns\PasswordValidationRules;
use App\Data\FirstOwnerData;
use App\Models\User;
use App\Services\SetupTokenService;
use Illuminate\Contracts\Validation\Rule;

/** Validates the installation organisation and first-owner credentials. */
class StoreFirstOwnerRequest extends ValidateSetupLinkRequest
{
    use PasswordValidationRules;

    /** @return array<string, array<int, Rule|array<mixed>|string>> */
    public function rules(): array
    {
        return [
            'setup_token' => ['required', 'string', 'size:48'],
            'organisation_name' => ['nullable', 'string', 'max:255'],
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => $this->passwordRules($this->all()),
        ];
    }

    public function owner(): FirstOwnerData
    {
        /** @var array{organisation_name?: string|null, first_name: string, last_name?: string|null, email: string, password: string} $owner */
        $owner = $this->validated();

        return new FirstOwnerData(
            organisationName: $owner['organisation_name'] ?? app(SetupTokenService::class)->defaultOrganisationName(),
            firstName: $owner['first_name'],
            lastName: $owner['last_name'] ?? null,
            email: User::normaliseEmail($owner['email']),
            password: $owner['password'],
        );
    }
}
