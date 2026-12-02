<?php

namespace App\Enums;

/**
 * Roles a user can hold. The backing values are stored in `users.role`.
 */
enum UserRole: string
{
    case Rep = 'rep';
    case Admin = 'admin';

    /**
     * Get every backing value, e.g. for database constraints.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
