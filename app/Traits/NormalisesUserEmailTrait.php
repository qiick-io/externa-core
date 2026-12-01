<?php

declare(strict_types=1);

namespace App\Traits;

/**
 * Stores `users.email` lower-cased and trimmed whatever path sets it: a
 * FormRequest, an SSO or LDAP sync, a seeder, a console command. FormRequest
 * rules alone are one guard among many writers; the model is the one place
 * every write passes through.
 *
 * Fortify (`lowercase_usernames`) and laravel-oidc look accounts up by the
 * lower-case address, and the case-insensitive unique index of the users
 * standard rejects a second account that differs only by case, so the stored
 * value must be the canonical form. Conformance C78 proves both.
 *
 * Managed by the qiick standards sync (`.qiick/standards/users.md`): do not edit.
 */
trait NormalisesUserEmailTrait
{
    /**
     * The canonical form of an email address: trimmed, lower-cased. Code that
     * looks an account up by an email from outside (a request, a config value,
     * a tool argument) compares this form, which is the stored one.
     */
    public static function normaliseEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * Old-style mutator on purpose: Eloquent consults it before an `email()`
     * Attribute, so a product cannot shadow it by accident.
     */
    public function setEmailAttribute(?string $email): void
    {
        $this->attributes['email'] = $email === null ? null : self::normaliseEmail($email);
    }
}
