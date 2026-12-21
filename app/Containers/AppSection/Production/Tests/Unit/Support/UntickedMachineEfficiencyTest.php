<?php

namespace App\Containers\AppSection\Production\Tests\Unit\Support;

use App\Containers\AppSection\Department\Enums\ProductivityType;
use App\Containers\AppSection\Department\Models\Department;
use App\Containers\AppSection\Machine\Models\Machine;
use App\Containers\AppSection\Production\Models\HourlyRecord;
use App\Containers\AppSection\Production\Support\DepartmentSummary;
use App\Containers\AppSection\Production\Support\DtgMachineKpi;
use App\Containers\AppSection\Production\Tests\UnitTestCase;
use App\Containers\AppSection\Shift\Models\ShiftDetail;
use App\Containers\AppSection\Shift\Models\ShiftDetailMachine;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * DTG machine that is NOT ticked in the shift ("Số máy in hoạt động") but still
 * has fplatform output (19/12/2026 shift 1: Atlas 2 = printed_by ATLAS_1).
 *
 * Owner decision 21/12/2026: its row uses the machine's own catalog KPI
 * (× kpi_hours of the slot) and is flagged in_shift = false; department totals
 * only count ticked machines.
 */
#[CoversClass(DepartmentSummary::class)]
#[CoversClass(DtgMachineKpi::class)]
final class UntickedMachineEfficiencyTest extends UnitTestCase
{
    /** kpi_hours of the 9 slots 7h..16h on 19/12 shift 1 (breaks → 0.75 / 0.5). */
    private const KPI_HOURS = [1, 1, 0.75, 1, 0.5, 0.5, 1, 0.75, 0.5];
    private const ATLAS_1 = [90, 87, 54, 77, 62, 70, 96, 41, 18]; // Σ 595
    private const ATLAS_3 = [89, 96, 64, 95, 58, 77, 73, 76, null]; // Σ 628

    private function machine(int $id, string $code, string $name, int $kpi, int $sort): Machine
    {
        $m = new Machine();
        $m->forceFill(['id' => $id, 'code' => $code, 'name' => $name, 'kpi_per_hour' => $kpi, 'sort_order' => $sort]);

        return $m;
    }

    /** @return array{Department, ShiftDetail} */
    private function dtgFixture(): array
    {
        $atlas2 = $this->machine(2, 'atlas_1', 'Atlas 2', 90, 2);
        $atlas3 = $this->machine(3, 'atlas_2', 'Atlas 3', 90, 3);

        $dept = new Department();
        $dept->forceFill(['id' => 1, 'code' => 'dtg_print', 'productivity_type' => ProductivityType::PerMachineDtg]);
        $dept->setRelation('machines', collect([$atlas2, $atlas3]));

        // Only Atlas 3 is ticked in the shift (Atlas 2 unticked).
        $sdm = new ShiftDetailMachine();
        $sdm->forceFill(['machine_id' => 3, 'kpi_per_hour' => 90]);
        $sdm->setRelation('machine', $atlas3);

        $sd = new ShiftDetail();
        $sd->forceFill(['id' => 1, 'kpi_per_hour' => 90]);
        $sd->setRelation('machines', collect([$sdm]));

        return [$dept, $sd];
    }

    private function records(): \Illuminate\Support\Collection
    {
        $records = collect();
        foreach (self::KPI_HOURS as $i => $kpiHours) {
            $items = [['printed_by' => 'ATLAS_1', 'value' => self::ATLAS_1[$i]]];
            if (self::ATLAS_3[$i] !== null) {
                $items[] = ['printed_by' => 'ATLAS_2', 'value' => self::ATLAS_3[$i]];
            }
            $r = new HourlyRecord();
            $r->forceFill(['hour_index' => $i, 'kpi_hours' => $kpiHours, 'productivity_json' => $items]);
            $records->push($r);
        }

        return $records;
    }

    public function testUntickedCatalogMachineUsesOwnKpiTimesKpiHours(): void
    {
        [$dept, $sd] = $this->dtgFixture();

        $rows = collect(DepartmentSummary::computeProductivityEfficiency($this->records(), $dept, 90, $sd))
            ->keyBy('name');

        // Before fix: total_kpi 0 → efficiency 0 (machine missing from the ticked KPI map).
        $atlas1 = $rows['ATLAS_1'];
        $this->assertSame(595, $atlas1['total_value']);
        $this->assertEqualsWithDelta(630.0, $atlas1['total_kpi'], 0.001); // 90 × Σ kpi_hours (7)
        $this->assertSame(94.4, $atlas1['efficiency']);
        $this->assertFalse($atlas1['in_shift']);

        // Ticked machine: same kpi_hours-scaled target as the FE cells (Σ kpi_hours of its 8 slots = 6.5).
        $atlas3 = $rows['ATLAS_2'];
        $this->assertSame(628, $atlas3['total_value']);
        $this->assertEqualsWithDelta(585.0, $atlas3['total_kpi'], 0.001);
        $this->assertSame(107.4, $atlas3['efficiency']);
        $this->assertTrue($atlas3['in_shift']);
    }

    public function testMachineOutsideCatalogKeepsZeroTarget(): void
    {
        [$dept, $sd] = $this->dtgFixture();
        $r = new HourlyRecord();
        $r->forceFill(['hour_index' => 0, 'kpi_hours' => 1, 'productivity_json' => [['printed_by' => 'UNKNOWN_9', 'value' => 50]]]);

        $rows = DepartmentSummary::computeProductivityEfficiency(collect([$r]), $dept, 90, $sd);

        $this->assertSame('UNKNOWN_9', $rows[0]['name']);
        $this->assertEqualsWithDelta(0.0, $rows[0]['total_kpi'], 0.001);
        $this->assertSame(0, $rows[0]['efficiency']);
    }

    public function testDepartmentActualExcludesOnlyUntickedCatalogMachines(): void
    {
        [$dept, $sd] = $this->dtgFixture();
        $kpi = DtgMachineKpi::for($dept, $sd);

        $items = [
            ['printed_by' => 'ATLAS_1', 'value' => 90],   // unticked catalog → excluded
            ['printed_by' => 'ATLAS_2', 'value' => 89],   // ticked
            ['printed_by' => 'UNKNOWN_9', 'value' => 5],  // outside catalog → kept (current fallback)
        ];

        $this->assertSame(90, $kpi->untickedValue($items));
        $this->assertTrue($kpi->isUnticked('atlas_1'));
        $this->assertFalse($kpi->isUnticked('ATLAS_2'));
        $this->assertFalse($kpi->isUnticked('unknown_9'));
        $this->assertEquals(['atlas_1' => 90, 'atlas_2' => 90], $kpi->kpiMap());
    }

    public function testUntickedMachineGetsPerHourItemEfficiency(): void
    {
        [$dept, $sd] = $this->dtgFixture();
        $kpi = DtgMachineKpi::for($dept, $sd);

        $items = HourlyRecord::injectItemEfficiency([['printed_by' => 'ATLAS_1', 'value' => 45]], 90, $kpi->kpiMap());

        $this->assertSame(50.0, $items[0]['efficiency']);
    }

    public function testNonDtgDepartmentHasNoMachineKpi(): void
    {
        $dept = new Department();
        $dept->forceFill(['productivity_type' => ProductivityType::PerPerson]);

        $this->assertNull(DtgMachineKpi::for($dept, null));
    }
}
