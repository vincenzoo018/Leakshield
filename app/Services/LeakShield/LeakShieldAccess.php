<?php

namespace App\Services\LeakShield;

use App\Models\User;

/**
 * Role-based access control for LeakShield (config/leakshield.php "permissions"): Administrator, Data Protection
 * Officer and Security Analyst. Every LeakShield route is guarded by the leakshield:<permission> middleware.
 */
class LeakShieldAccess
{
    public static function can(?User $user, string $permission): bool
    {
        $role = $user?->role?->role_name;
        if (!$role || !$user->is_active) {
            return false;
        }

        // Permission names contain dots ("reports.export"), so they are looked up in the array, not with config()'s
        // dot notation (which would read them as nested keys)
        $roles = ((array) config('leakshield.permissions', []))[$permission] ?? [];

        return in_array($role, (array) $roles, true);
    }

    /** Whether the user can open LeakShield at all */
    public static function canView(?User $user): bool
    {
        return self::can($user, 'view');
    }

    /** @return array<string, bool> every permission for the current user, shared with the pages */
    public static function permissionsFor(?User $user): array
    {
        $out = [];
        foreach (array_keys((array) config('leakshield.permissions', [])) as $permission) {
            $out[$permission] = self::can($user, $permission);
        }

        return $out;
    }

    /** The two roles that exist only for LeakShield (they have no document workflow) */
    public static function isLeakShieldRole(?User $user): bool
    {
        return in_array($user?->role?->role_name, [config('leakshield.roles.dpo'), config('leakshield.roles.analyst')], true);
    }

    /** Frontend role key for the LeakShield roles (dpo / analyst), null for everyone else */
    public static function roleKey(?string $roleName): ?string
    {
        return match ($roleName) {
            config('leakshield.roles.dpo')     => 'dpo',
            config('leakshield.roles.analyst') => 'analyst',
            default                            => null,
        };
    }
}
