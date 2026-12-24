<?php

namespace App\Containers\AppSection\Authorization\Supports;

use App\Containers\AppSection\Authorization\Models\Permission;
use App\Ship\Supports\PermissionRegistry;

/**
 * Turns the permission_ids and permission_scopes of a role request into
 * "permission id => department ids" (null = every department).
 */
final class RoleDepartments
{
    /**
     * Only the departments given for the permission itself.
     *
     * @param int[] $permissionIds
     * @param array<int, array{permission_id: int, department_ids: int[]}> $scopes
     *
     * @return array<int, int[]|null>
     */
    public static function explicit(array $permissionIds, array $scopes): array
    {
        $given = [];

        foreach ($scopes as $scope) {
            // Requests also ask before validation, so the input may still be incomplete.
            if (is_array($scope) && isset($scope['permission_id']) && is_array($scope['department_ids'] ?? null)) {
                $given[(int) $scope['permission_id']] = array_map(intval(...), $scope['department_ids']);
            }
        }

        $departments = [];

        foreach ($permissionIds as $id) {
            $departments[(int) $id] = $given[(int) $id] ?? null;
        }

        return $departments;
    }

    /**
     * As explicit(), but a permission without departments takes over those given to the rest of
     * its group: the client may send them for children (create/edit) and not for parents (index).
     *
     * @param int[] $permissionIds
     * @param array<int, array{permission_id: int, department_ids: int[]}> $scopes
     *
     * @return array<int, int[]|null>
     */
    public static function inherited(array $permissionIds, array $scopes): array
    {
        $departments = self::explicit($permissionIds, $scopes);
        $groups = Permission::query()->findMany(array_keys($departments))
            ->mapWithKeys(static fn (Permission $permission): array => [
                $permission->getKey() => PermissionRegistry::departmentGroup($permission->name),
            ])->filter()->all();
        $ofGroup = [];

        foreach ($departments as $id => $ids) {
            if ($ids !== null && isset($groups[$id])) {
                $ofGroup[$groups[$id]] = array_values(array_unique([...$ofGroup[$groups[$id]] ?? [], ...$ids]));
            }
        }

        foreach ($departments as $id => $ids) {
            $departments[$id] = $ids ?? $ofGroup[$groups[$id] ?? ''] ?? null;
        }

        return $departments;
    }

    /**
     * @param array<int, int[]|null> $departments
     *
     * @return array<int, array{department_ids: string|null}>
     */
    public static function toPivot(array $departments): array
    {
        return array_map(
            static fn (?array $ids): array => ['department_ids' => $ids === null ? null : json_encode($ids)],
            $departments,
        );
    }
}
