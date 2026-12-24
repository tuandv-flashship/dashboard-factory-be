<?php

namespace App\Containers\AppSection\Production\UI\API\Controllers;

use App\Containers\AppSection\Department\Enums\ProductivityType;
use App\Containers\AppSection\Production\Actions\GetDeptDetailAction;
use App\Containers\AppSection\Production\Support\DepartmentSummary;
use App\Containers\AppSection\Production\Tasks\AuthorizeDeptViewTask;
use App\Containers\AppSection\Production\UI\API\Transformers\HourlyIssueTransformer;
use App\Containers\AppSection\Production\UI\API\Transformers\HourlyRecordTransformer;
use App\Containers\AppSection\Production\UI\API\Transformers\ShiftTransformer;
use App\Containers\AppSection\Shift\UI\API\Transformers\ShiftDetailTransformer;
use App\Ship\Parents\Controllers\ApiController;
use App\Ship\Requests\ShiftFilterRequest;
use App\Ship\Supports\DepartmentScope;
use App\Containers\AppSection\Production\Support\ProductionCacheKeys;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

final class GetDeptDetailController extends ApiController
{
    public function __construct(
        private readonly GetDeptDetailAction $action,
        private readonly AuthorizeDeptViewTask $authorizeDeptViewTask,
    ) {
    }

    public function __invoke(string $line, string $dept, ShiftFilterRequest $request): JsonResponse
    {
        $date  = $request->filterDate();
        $shift = $request->filterShift();

        // Before the cache: a cached answer must not reach someone without access.
        $this->authorizeDeptViewTask->run($line, $dept);

        $scopedDeptIds = DepartmentScope::resolve(auth()->user(), 'dashboard.view');
        $cacheKey = $shift !== null && ProductionCacheKeys::isHistorical($date)
            ? ProductionCacheKeys::deptDetail($line, $dept, $date, $shift, $scopedDeptIds)
            : null;

        if ($cacheKey && Cache::has($cacheKey)) {
            return response()->json(Cache::get($cacheKey));
        }

        $data = $this->action->run($line, $dept, $date, $shift);

        if ($data['shift'] === null) {
            return response()->json(['message' => 'No active shift found'], 404);
        }

        // ── Shift context for same-day-ended status override ──
        $shift      = $data['shift'];
        $shiftDate  = $shift->date;
        $shiftEndAt = $shift->computeEndAt();

        $hourlyTransformer      = (new HourlyRecordTransformer())
            ->setShiftDate($shiftDate)
            ->setShiftEndAt($shiftEndAt);
        $issueTransformer       = new HourlyIssueTransformer();
        $shiftDetailTransformer = new ShiftDetailTransformer();

        $recordsData = $data['records']->map(
            fn ($r) => array_merge(
                $hourlyTransformer->transform($r),
                ['issues' => $r->issues->map(
                    fn ($i) => $issueTransformer->transform($i)
                )->values()],
            )
        );

        $records     = $data['records'];
        $shiftDetail = $data['shift_detail'];
        $dept        = $data['department'];

        $summary = DepartmentSummary::build($records, $dept, $shiftDetail, $shiftDate, $shiftEndAt);

        $response = [
            'data' => [
                'shift'        => (new ShiftTransformer())->transform($data['shift']),
                'type'         => $data['type'],
                'line'         => [
                    'code'  => $data['line']->code,
                    'label' => $data['line']->label,
                ],
                'department'   => $dept
                    ? $this->transformDepartment($dept, $shiftDetail)
                    : null,
                'shift_detail' => $shiftDetailTransformer->transform($shiftDetail),
                'hours'        => $recordsData->values(),
                'summary'      => $summary,
            ],
        ];

        if ($cacheKey) {
            Cache::put($cacheKey, $response, ProductionCacheKeys::TTL_HISTORICAL);
        }

        return response()->json($response);
    }

    private function transformDepartment(mixed $dept, mixed $shiftDetail): array
    {
        // Always use shift_detail snapshot KPI for historical accuracy
        $kpiPerHour = $shiftDetail?->kpi_per_hour ?? $dept->kpi_per_hour;

        $data = [
            'id'               => $dept->getHashedKey(),
            'code'             => $dept->code,
            'label'            => $dept->label,
            'label_en'         => $dept->label_en,
            'description'      => $dept->description,
            'icon'             => $dept->icon,
            'unit'             => $dept->unit,
            'kpi_per_hour'     => $kpiPerHour,
            'factory'          => $dept->factory,
            'sort_order'       => $dept->sort_order,
            'is_active'        => $dept->is_active,
            'productivity_type'=> $dept->productivity_type,
        ];

        $data['available_machines'] = $dept->toAvailableMachines();

        return $data;
    }

}
