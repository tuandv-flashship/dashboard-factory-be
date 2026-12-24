<?php

namespace App\Containers\AppSection\Production\Tasks;

use App\Containers\AppSection\Department\Models\Department;
use App\Containers\AppSection\Production\Models\ProductionLine;
use App\Ship\Parents\Tasks\Task as ParentTask;
use App\Ship\Supports\DepartmentScope;
use Illuminate\Auth\Access\AuthorizationException;

/** Find a department by line and code, and make sure the current user may view it. */
final class AuthorizeDeptViewTask extends ParentTask
{
    public function run(string $lineCode, string $deptCode): Department
    {
        $line = ProductionLine::query()->where('code', $lineCode)->firstOrFail();

        $dept = Department::query()
            ->where('production_line_id', $line->id)
            ->where('code', $deptCode)
            ->firstOrFail();

        if (!DepartmentScope::check(auth()->user(), 'dashboard.view', $dept->id)) {
            throw new AuthorizationException('You do not have access to this department.');
        }

        return $dept->setRelation('productionLine', $line);
    }
}
