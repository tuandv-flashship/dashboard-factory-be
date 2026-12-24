<?php

namespace App\Containers\AppSection\Authorization\Supports;

use App\Containers\AppSection\Authorization\Enums\Role as RoleEnum;
use App\Containers\AppSection\Authorization\Models\Permission;
use App\Containers\AppSection\Authorization\Models\Role;
use App\Containers\AppSection\User\Models\User;
use App\Ship\Supports\DepartmentScope;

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
            || (!$target->isSuperAdmin() && self::isBelow(self::ofUser($target), self::ofUser($actor)));
    }

    /**
     * May $actor give these roles to $target, or take them away?
     *
     * @param int[] $roleIds only the roles that change
     */
    public static function canChangeRoles(User $actor, User $target, array $roleIds): bool
    {
        if ($roleIds === [] || $actor->isSuperAdmin()) {
            return true;
        }

        if ($actor->is($target) || !self::canManage($actor, $target)) {
            return false;
        }

        $own = self::ofUser($actor);

        return Role::query()->with('permissions')->findMany($roleIds)->every(
            static fn (Role $role): bool => $role->name !== RoleEnum::SUPER_ADMIN->value
                && self::isBelow(self::ofRole($role), $own),
        );
    }

    /**
     * May $actor make $roleIds the complete set of roles of $target?
     *
     * @param int[] $roleIds
     */
    public static function canSyncRoles(User $actor, User $target, array $roleIds): bool
    {
        $current = $target->roles->modelKeys();

        return self::canChangeRoles($actor, $target, [
            ...array_diff($roleIds, $current),
            ...array_diff($current, $roleIds),
        ]);
    }

    /**
     * May $actor give these direct permissions to $target, or take them away?
     *
     * @param int[] $permissionIds
     */
    public static function canChangePermissions(User $actor, User $target, array $permissionIds): bool
    {
        if ($actor->isSuperAdmin()) {
            return true;
        }

        $own = self::ofUser($actor);

        return !$actor->is($target)
            && self::canManage($actor, $target)
            && Permission::query()->findMany($permissionIds)->every(
                static fn (Permission $permission): bool => array_key_exists($permission->name, $own),
            );
    }

    /** @return array<string, int[]|null> */
    private static function ofUser(User $user): array
    {
        return $user->getAllPermissions()->pluck('name')->unique()
            ->mapWithKeys(static fn (string $name): array => [$name => DepartmentScope::resolve($user, $name)])
            ->all();
    }

    /** @return array<string, int[]|null> */
    private static function ofRole(Role $role): array
    {
        return $role->permissions
            ->mapWithKeys(static fn (Permission $permission): array => [
                $permission->name => DepartmentScope::decode($permission->pivot->department_ids),
            ])
            ->all();
    }

    private static function isBelow(array $access, array $limit): bool
    {
        return self::covers($limit, $access) && !self::covers($access, $limit);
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
