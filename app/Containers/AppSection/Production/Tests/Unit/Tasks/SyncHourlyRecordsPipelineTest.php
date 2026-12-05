<?php

namespace App\Containers\AppSection\Production\Tests\Unit\Tasks;

use App\Containers\AppSection\Department\Enums\ProductivityType;
use App\Containers\AppSection\Department\Models\Department;
use App\Containers\AppSection\FplatformData\Jobs\FetchTeamInventoryJob;
use App\Containers\AppSection\FplatformData\Tasks\GetAllTeamsInventoryTask;
use App\Containers\AppSection\Production\Jobs\SyncDepartmentHourlyJob;
use App\Containers\AppSection\Production\Models\ProductionLine;
use App\Containers\AppSection\Production\Tasks\SyncHourlyRecordsTask;
use App\Containers\AppSection\Production\Tests\UnitTestCase;
use App\Containers\AppSection\Shift\Models\Shift;
use App\Containers\AppSection\Shift\Models\ShiftDetail;
use Carbon\CarbonImmutable;
use Illuminate\Bus\PendingBatch;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Testing\Fakes\BatchFake;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Backlog guards of the hourly sync pipeline (incident 2026-12-05):
 * a slow/failed inventory fetch must not block Stage 2 (actual sync),
 * and repeated runs must not stack Stage 1 fetch batches.
 */
#[CoversClass(SyncHourlyRecordsTask::class)]
final class SyncHourlyRecordsPipelineTest extends UnitTestCase
{
    private const DATE = '2026-04-10';

    private ShiftDetail $detail;

    protected function setUp(): void
    {
        parent::setUp();

        config(['factory.current' => 'PD']);
        Cache::flush();
        Bus::fake();
        $this->travelTo(CarbonImmutable::parse(self::DATE . ' 08:30:00'));

        $line = ProductionLine::create([
            'code' => 'dtf', 'label' => 'DTF', 'color' => '#f59e0b',
            'sort_order' => 1, 'is_active' => true,
        ]);

        $dept = Department::create([
            'production_line_id' => $line->id,
            'code' => 'cut', 'label' => 'Cut', 'label_en' => 'Cut',
            'icon' => 'Scissors', 'unit' => 'file', 'sort_order' => 1, 'is_active' => true,
            'kpi_per_hour' => 300,
            'productivity_type' => ProductivityType::PerPerson->value,
        ]);

        // Shift 2: ShiftSeeder_1 (seeded in tests) already creates shift 1 for "today".
        // Shift::current() picks the highest shift_number, i.e. this one.
        // Raw insert keeps `date` as plain Y-m-d: the immutable_date cast would store
        // "Y-m-d 00:00:00" on SQLite and Shift::current()'s where('date', ...) would miss it.
        $shiftId = DB::table('shifts')->insertGetId([
            'date' => self::DATE, 'shift_number' => 2,
            'start_time' => '06:00', 'end_time' => '20:30', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $shift = Shift::findOrFail($shiftId);

        $this->detail = ShiftDetail::create([
            'shift_id' => $shift->id, 'department_id' => $dept->id, 'shift_number' => 2,
            'headcount' => 3, 'start_time' => '07:00:00', 'work_hours' => 12,
            'prep_minutes' => 0, 'meal_break_start' => '11:00', 'meal_break_minutes' => 30,
            'break1_minutes' => 0, 'break2_minutes' => 0, 'break3_minutes' => 0,
        ]);
    }

    private function task(): SyncHourlyRecordsTask
    {
        return app(SyncHourlyRecordsTask::class);
    }

    /** @return PendingBatch[] */
    private function batchesNamed(string $stage): array
    {
        $found = [];

        Bus::assertBatched(function (PendingBatch $batch) use ($stage, &$found) {
            if (str_contains($batch->name, $stage)) {
                $found[] = $batch;
            }

            return true;
        });

        return $found;
    }

    private function cacheFreshInventoryForAllTeams(): void
    {
        foreach (app(GetAllTeamsInventoryTask::class)->resolveTeams() as $team) {
            Cache::put(
                FetchTeamInventoryJob::cacheKey($team->value, self::DATE),
                ['estimate_date' => self::DATE, 'tong_viec' => 100, 'da_lam' => 0],
                300,
            );
        }
    }

    public function testScheduledRunDispatchesStage1WithFinallyCallbackAndFlagsInFlight(): void
    {
        $this->task()->run();

        Bus::assertBatchCount(1);
        [$stage1] = $this->batchesNamed('stage-1-fetch');

        // then() only fires when every fetch succeeds — Stage 2 must hang off finally().
        $this->assertSame([], $stage1->thenCallbacks());
        $this->assertCount(1, $stage1->finallyCallbacks());
        $this->assertTrue(Cache::has(SyncHourlyRecordsTask::stage1InflightKey(self::DATE)));
    }

    public function testScheduledRunIsSkippedWhileStage1InFlight(): void
    {
        $this->task()->run();
        $result = $this->task()->run();

        Bus::assertBatchCount(1);
        $this->assertSame(0, $result['synced']);
    }

    public function testStage1FinallyDispatchesStage2EvenWhenEveryFetchFailed(): void
    {
        $this->task()->run();
        [$stage1] = $this->batchesNamed('stage-1-fetch');

        // No per-team cache at all: every FetchTeamInventoryJob timed out.
        $finally = $stage1->finallyCallbacks()[0];
        $finally(new BatchFake('id', $stage1->name, 14, 14, 14, [], [], CarbonImmutable::now()));

        $stage2 = $this->batchesNamed('stage-2-sync');
        $this->assertCount(1, $stage2);
        $this->assertCount(1, $stage2[0]->jobs);
        $this->assertInstanceOf(SyncDepartmentHourlyJob::class, $stage2[0]->jobs->first());
        $this->assertCount(1, $stage2[0]->finallyCallbacks()); // Stage 3 even if a child fails
        $this->assertFalse(Cache::has(SyncHourlyRecordsTask::stage1InflightKey(self::DATE)));
    }

    public function testTargetedResyncReusesFreshInventoryWithoutStage1(): void
    {
        $this->cacheFreshInventoryForAllTeams();

        $this->task()->run(self::DATE, 2, $this->detail->id);

        Bus::assertBatchCount(1);
        $this->assertCount(1, $this->batchesNamed('stage-2-sync'));
        $this->assertFalse(Cache::has(SyncHourlyRecordsTask::stage1InflightKey(self::DATE)));
    }

    public function testTargetedResyncWhileStage1InFlightGoesStraightToStage2(): void
    {
        $this->task()->run();                               // scheduled: Stage 1 in flight
        $this->task()->run(self::DATE, 2, $this->detail->id); // admin edit meanwhile

        $this->assertCount(1, $this->batchesNamed('stage-1-fetch'));
        $this->assertCount(1, $this->batchesNamed('stage-2-sync'));
    }
}
