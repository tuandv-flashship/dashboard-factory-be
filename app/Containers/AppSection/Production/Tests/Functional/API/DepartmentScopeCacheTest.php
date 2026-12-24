<?php

namespace App\Containers\AppSection\Production\Tests\Functional\API;

use App\Containers\AppSection\Authorization\Models\Permission;
use App\Containers\AppSection\Authorization\Models\Role;
use App\Containers\AppSection\Production\Support\ProductionCacheKeys;
use App\Containers\AppSection\Production\Tests\ContainerTestCase;
use App\Containers\AppSection\Shift\Models\Shift;
use App\Containers\AppSection\User\Models\User;
use App\Ship\Supports\DepartmentScope;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversNothing;

/** Past-day responses are cached: the cache must never widen or narrow what a user may see. */
#[CoversNothing]
final class DepartmentScopeCacheTest extends ContainerTestCase
{
    private string $date;
    private int $shiftId;
    /** @var array<string, int> */
    private array $departments = [];
    private User $admin;
    private User $cutter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->date = now()->subDays(3)->toDateString();
        $lineId = DB::table('production_lines')->insertGetId(['code' => 'demo', 'label' => 'Demo', 'color' => '#fff']);
        $this->shiftId = DB::table('shifts')->insertGetId([
            'date' => $this->date, 'shift_number' => 1, 'start_time' => '06:00:00', 'end_time' => '14:00:00',
        ]);

        foreach (['demo_cut', 'demo_pick'] as $code) {
            $id = DB::table('departments')->insertGetId([
                'production_line_id' => $lineId, 'code' => $code, 'label' => $code, 'label_en' => $code, 'icon' => 'Box',
            ]);
            DB::table('shift_details')->insert([
                'shift_id' => $this->shiftId, 'department_id' => $id, 'shift_number' => 1,
                'start_time' => '06:00:00', 'work_hours' => 8, 'kpi_per_hour' => 10,
            ]);
            $this->departments[$code] = $id;
        }

        $this->admin = User::factory()->superAdmin()->createOne();
        $this->cutter = $this->viewer('cutter', [$this->departments['demo_cut']]);
    }

    public function testLineSummaryCacheIsNotSharedBetweenScopes(): void
    {
        $this->assertSame(['demo_cut'], $this->summaryOf($this->cutter));
        $this->assertSame(['demo_cut', 'demo_pick'], $this->summaryOf($this->admin));
        $this->assertSame(['demo_cut'], $this->summaryOf($this->cutter));
    }

    public function testDepartmentDetailChecksAccessBeforeReadingTheCache(): void
    {
        $uri = "/v1/production/lines/demo/departments/demo_pick?date={$this->date}&shift=1";

        $this->actingAs($this->admin, 'api')->getJson($uri)->assertOk();
        $this->actingAs($this->cutter, 'api')->getJson($uri)->assertForbidden();
    }

    public function testDatesWithoutAShiftNumberAreServedToo(): void
    {
        $this->actingAs($this->admin, 'api');

        $this->getJson("/v1/production/lines/demo?date={$this->date}")->assertOk();
        $this->getJson("/v1/production/lines/demo/departments/demo_cut?date={$this->date}")->assertOk();
    }

    public function testFlushingADepartmentRefreshesEveryScope(): void
    {
        $uri = "/v1/production/lines/demo/departments/demo_cut?date={$this->date}&shift=1";
        $line = "/v1/production/lines/demo?date={$this->date}&shift=1";
        $users = [$this->admin, $this->cutter];
        foreach ($users as $user) {
            $this->actingAs($user, 'api')->getJson($uri)->assertJsonPath('data.department.kpi_per_hour', 10);
            $this->actingAs($user, 'api')->getJson($line)->assertJsonPath('data.departments.0.shift_detail.kpi_per_hour', 10);
        }

        $flushes = [
            20 => fn () => ProductionCacheKeys::flushForDepartment($this->shiftId, $this->departments['demo_cut']),
            30 => fn () => ProductionCacheKeys::flushForShift(Shift::query()->findOrFail($this->shiftId)),
        ];
        foreach ($flushes as $kpi => $flush) {
            DB::table('shift_details')->update(['kpi_per_hour' => $kpi]);
            $flush();

            foreach ($users as $user) {
                $this->actingAs($user, 'api')->getJson($uri)->assertJsonPath('data.department.kpi_per_hour', $kpi);
                $this->actingAs($user, 'api')->getJson($line)->assertJsonPath('data.departments.0.shift_detail.kpi_per_hour', $kpi);
            }
        }
    }

    public function testScopeChangesApplyToTheNextRequestOfALongLivedWorker(): void
    {
        $resolve = fn (): ?array => DepartmentScope::resolve(User::query()->findOrFail($this->cutter->id), 'dashboard.view');
        $this->assertSame([$this->departments['demo_cut']], $resolve());

        $this->viewer('cutter', [$this->departments['demo_pick']]);

        $this->assertSame([$this->departments['demo_pick']], $resolve());
    }

    public function testNoUserMeansNoDepartments(): void
    {
        $this->assertSame([], DepartmentScope::resolve(null, 'dashboard.view'));
    }

    /** @return string[] */
    private function summaryOf(User $user): array
    {
        return $this->actingAs($user, 'api')
            ->getJson("/v1/production/lines/demo?date={$this->date}&shift=1")
            ->assertOk()
            ->collect('data.departments')->pluck('department.code')->sort()->values()->all();
    }

    private function viewer(string $role, array $departmentIds): User
    {
        $role = Role::findOrCreate($role, 'api');
        $role->permissions()->sync([
            Permission::findOrCreate('dashboard.view', 'api')->getKey() => ['department_ids' => json_encode($departmentIds)],
        ]);

        return tap(User::factory()->createOne())->assignRole($role);
    }
}
