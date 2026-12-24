<?php

namespace App\Containers\AppSection\Authorization\Supports;

use App\Containers\AppSection\Authorization\Enums\Role as RoleEnum;
use App\Containers\AppSection\Authorization\Models\Permission;
use App\Containers\AppSection\Authorization\Models\Role;
use App\Containers\AppSection\User\Models\User;
use App\Ship\Supports\DepartmentScope;
use App\Ship\Supports\PermissionRegistry;
use Illuminate\Support\Collection;

/**
 * Who may hand out which access. Admins may do anything; everyone else may only
 * manage accounts and roles strictly below their own access, and never their own.
 *
 * Access is compared as "permission name => department ids" (null = every department).
 */
final class AccessLevel
{
    /** May $actor edit the account of $target (profile, status, password)? */
    public static function canManage(User $actor, User $target): bool
    {
        return $actor->isSuperAdmin()
            || (!$target->isSuperAdmin() && self::isBelow(self::ofUser($target), $actor));
    }

    /** @param int[] $roleIds */
    public static function canAssignRoles(User $actor, User $target, array $roleIds): bool
    {
        return self::canSyncRoles($actor, $target, [...$target->roles->modelKeys(), ...$roleIds]);
    }

    /** @param int[] $roleIds */
    public static function canRemoveRoles(User $actor, User $target, array $roleIds): bool
    {
        return self::canSyncRoles($actor, $target, array_diff($target->roles->modelKeys(), $roleIds));
    }

    /**
     * May $actor make $roleIds the complete set of roles of $target?
     *
     * @param int[] $roleIds
     */
    public static function canSyncRoles(User $actor, User $target, array $roleIds): bool
    {
        $current = $target->roles->modelKeys();
        $unchanged = array_diff($roleIds, $current) === [] && array_diff($current, $roleIds) === [];

        if ($unchanged || $actor->isSuperAdmin()) {
            return true;
        }

        if ($actor->is($target) || !self::canManage($actor, $target)) {
            return false;
        }

        $roles = Role::query()->with('permissions')->findMany($roleIds);

        // Compare what the account ends up with: roles that are low one by one can add up.
        return !$roles->contains('name', RoleEnum::SUPER_ADMIN->value)
            && self::isBelow(self::combine($roles, $target->permissions), $actor);
    }

    /**
     * May $actor give these direct permissions to $target?
     *
     * @param int[] $permissionIds
     */
    public static function canGivePermissions(User $actor, User $target, array $permissionIds): bool
    {
        if ($actor->isSuperAdmin()) {
            return true;
        }

        $direct = $target->permissions->concat(Permission::query()->findMany($permissionIds));

        return self::canRevokePermissions($actor, $target)
            && self::isBelow(self::combine($target->roles, $direct), $actor);
    }

    /** May $actor take direct permissions away from $target? */
    public static function canRevokePermissions(User $actor, User $target): bool
    {
        return $actor->isSuperAdmin() || (!$actor->is($target) && self::canManage($actor, $target));
    }

    /** @return array<string, int[]|null> */
    private static function ofUser(User $user): array
    {
        return self::combine($user->loadMissing('roles.permissions')->roles, $user->permissions);
    }

    /**
     * Direct permissions carry no departments, so they count as unlimited.
     *
     * @param Collection<int, Role> $roles
     * @param Collection<int, Permission> $direct
     *
     * @return array<string, int[]|null>
     */
    private static function combine(Collection $roles, Collection $direct): array
    {
        $access = array_fill_keys($direct->pluck('name')->all(), null);

        foreach ($roles as $role) {
            foreach ($role->permissions as $permission) {
                $departments = DepartmentScope::decode($permission->pivot->department_ids);
                $known = array_key_exists($permission->name, $access) ? $access[$permission->name] : [];
                $access[$permission->name] = $departments === null || $known === null
                    ? null
                    : array_values(array_unique([...$known, ...$departments]));
            }
        }

        return $access;
    }

    /**
     * What $user can hand out. A direct permission on department data opens no department
     * (see DepartmentScope), so only roles count for those.
     *
     * @return array<string, int[]|null>
     */
    private static function grantableBy(User $user): array
    {
        return self::combine(
            $user->roles,
            $user->permissions->reject(
                static fn (Permission $permission): bool => PermissionRegistry::isDepartmentScopeable($permission->name),
            ),
        );
    }

    /** @param array<string, int[]|null> $access */
    private static function isBelow(array $access, User $actor): bool
    {
        $own = self::ofUser($actor);

        return self::covers(self::grantableBy($actor), $access) && !self::covers($access, $own);
    }

    /** Does $outer include everything in $inner? */
    private static function covers(array $outer, array $inner): bool
    {
        foreach ($inner as $name => $departments) {
            if (!array_key_exists($name, $outer)) {
                return false;
            }

            if ($outer[$name] !== null && ($departments === null || array_diff($departments, $outer[$name]) !== [])) {
                return false;
            }
        }

        return true;
    }
}
