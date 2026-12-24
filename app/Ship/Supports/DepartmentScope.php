<?php

namespace App\Ship\Supports;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;

final class DepartmentScope
{
    /**
     * Resolve department IDs mà user được phép truy cập cho 1 permission.
     *
     * Không giữ kết quả trong biến static: Octane dùng lại tiến trình cho nhiều request.
     * roles.permissions đã nạp sẵn trên $user nên gọi lại không tốn thêm query.
     *
     * @return int[]|null  null = global, [] = denied, [1,2,3] = scoped
     */
    public static function resolve(?Authenticatable $user, string $permissionFlag): ?array
    {
        if ($user === null) {
            return [];
        }

        // SuperAdmin → luôn global
        if (method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) {
            return null;
        }

        // Eager-load roles + permissions in 1 shot (no-op if already loaded)
        if (method_exists($user, 'loadMissing')) {
            $user->loadMissing('roles.permissions');
        }

        $allDeptIds = [];

        foreach ($user->roles as $role) {
            $rolePerm = $role->permissions->firstWhere('name', $permissionFlag);
            if (!$rolePerm) {
                continue;
            }

            $ids = self::decode($rolePerm->pivot->department_ids);

            // NULL = role này cho global access → user global
            if ($ids === null) {
                return null;
            }

            $allDeptIds = array_merge($allDeptIds, $ids);
        }

        return array_values(array_unique($allDeptIds));
    }

    /**
     * Đọc cột pivot department_ids.
     *
     * @return int[]|null  null = global
     */
    public static function decode(array|string|null $raw): ?array
    {
        if ($raw === null) {
            return null;
        }

        $ids = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($ids) ? array_map('intval', $ids) : [];
    }

    /**
     * Apply scope filter lên Eloquent query.
     *
     * Dùng trong Tasks/Actions để giới hạn dữ liệu trả về theo department scope.
     */
    public static function applyToQuery(
        Builder $query,
        ?Authenticatable $user,
        string $permissionFlag,
        string $column = 'department_id',
    ): Builder {
        $ids = self::resolve($user, $permissionFlag);

        return $ids === null ? $query : $query->whereIn($column, $ids);
    }

    /**
     * Kiểm tra user có quyền trên 1 department cụ thể.
     *
     * Dùng trong create/update/delete actions.
     */
    public static function check(
        ?Authenticatable $user,
        string $permissionFlag,
        int $departmentId,
    ): bool {
        $ids = self::resolve($user, $permissionFlag);

        return $ids === null || in_array($departmentId, $ids, true);
    }
}
