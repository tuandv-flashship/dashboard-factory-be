<?php

namespace App\Containers\AppSection\Production\Tasks;

use App\Containers\AppSection\Production\Models\HourlyRecord;
use App\Containers\AppSection\Shift\Models\Shift;
use App\Containers\AppSection\Shift\Models\ShiftDetail;
use App\Ship\Parents\Tasks\Task as ParentTask;

final class GetDeptDetailTask extends ParentTask
{
    public function __construct(
        private readonly AuthorizeDeptViewTask $authorizeDeptViewTask,
    ) {
    }

    /**
     * Get hourly records with issues for a specific line+dept.
     * Supports historical queries via optional date + shift_number.
     */
    public function run(string $lineCode, string $deptCode, ?string $date = null, ?int $shiftNumber = null): array
    {
        $shift = Shift::resolve($date, $shiftNumber);
        if (!$shift) {
            return ['shift' => null, 'records' => collect(), 'summary' => null];
        }

        // Eager-load details so computeEndAt() can compare per-department end times
        $shift->load('details');

        $dept = $this->authorizeDeptViewTask->run($lineCode, $deptCode);
        $line = $dept->productionLine;

        $isPerMachineDtg = $dept->productivity_type?->isPerMachineDtg() ?? false;
        $isPerMachine = $isPerMachineDtg
            || $dept->productivity_type?->isPerMachineDtf();

        // Per-machine departments: eager load all department machines for available_machines list
        if ($isPerMachine) {
            $dept->load('machines');
        }

        $recordEagerLoad = ['issues', 'latestChange'];
        if ($isPerMachineDtg) {
            $recordEagerLoad[] = 'hourlyMachines.machine';
        }

        $records = HourlyRecord::query()
            ->where('shift_id', $shift->id)
            ->where('department_id', $dept->id)
            ->with($recordEagerLoad)
            ->orderBy('hour_index')
            ->get();

        $detailEagerLoad = ['department.productionLine', 'latestChange'];
        if ($isPerMachine) {
            $detailEagerLoad[] = 'machines.machine';
        }

        $shiftDetail = ShiftDetail::query()
            ->where('shift_id', $shift->id)
            ->where('department_id', $dept->id)
            ->with($detailEagerLoad)
            ->first();

        // Wire shiftDetail + department onto each record to avoid N+1 in transformer
        $records->each(fn ($r) => $r->setRelation('shiftDetail', $shiftDetail));
        $records->each(fn ($r) => $r->setRelation('department', $dept));

        return [
            'shift' => $shift,
            'records' => $records,
            'type' => 'department',
            'department' => $dept,
            'line' => $line,
            'shift_detail' => $shiftDetail,
        ];
    }
}

