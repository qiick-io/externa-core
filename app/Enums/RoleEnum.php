<?php

namespace App\Enums;

use Illuminate\Support\Str;

/**
 * Built-in application roles.
 */
enum RoleEnum: string
{
    case SuperAdmin = 'super-admin';
    case Admin = 'admin';
    case Reader = 'reader';
    case Public = 'public';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Whether a name belongs to a built-in role. The application finds these roles by name, and a
     * database can compare names without case, accents, invisible characters or surrounding space, so
     * such variants count too.
     */
    public static function isReservedName(string $name): bool
    {
        $visibleName = (string) preg_replace('/\p{C}+/u', '', $name);

        return in_array(Str::lower(trim(Str::ascii($visibleName))), self::values(), true);
    }

    /**
     * Roles that must never be assigned to users or deleted.
     */
    public function isSystem(): bool
    {
        return $this === self::Public;
    }

    /**
     * Whether the role may be attached to users/groups.
     */
    public function isAssignable(): bool
    {
        return $this !== self::Public;
    }
}
