<?php

namespace App\Containers\AppSection\Production\Support;

use App\Containers\AppSection\Department\Models\Department;
use App\Containers\AppSection\Machine\Models\Machine;
use App\Containers\AppSection\Shift\Models\ShiftDetail;

/**
 * Per-machine KPI lookup for DTG (per_machine_dtg) departments.
 *
 * fplatform `printed_by` is matched to `machines.code` case-insensitively.
 *
 *   - ticked:  machines selected in the shift ("Số máy in hoạt động", shift_detail_machines)
 *              → snapshot KPI of the shift.
 *   - catalog: every machine of the department (machines table) → current KPI.
 *
 * A machine that is in the catalog but NOT ticked can still print (owner decision
 * 2026-12-21): its row uses its own catalog KPI, but its output is kept out of the
 * department totals (actual / target / efficiency / machine counters).
 * Machines outside the catalog keep the legacy fallback (no KPI, counted in actual).
 */
final class DtgMachineKpi
{
    /**
     * @param array<string, float|int> $ticked  [strtolower(code) => kpi_per_hour]
     * @param array<string, float|int> $catalog [strtolower(code) => kpi_per_hour]
     */
    public function __construct(
        private readonly array $ticked,
        private readonly array $catalog,
    ) {
    }

    /** Null when the department is not per_machine_dtg. */
    public static function for(Department $dept, ?ShiftDetail $shiftDetail): ?self
    {
        if (!($dept->productivity_type?->isPerMachineDtg() ?? false)) {
            return null;
        }

        $ticked = [];
        if ($shiftDetail) {
            $sdMachines = $shiftDetail->relationLoaded('machines')
                ? $shiftDetail->machines
                : $shiftDetail->machines()->with('machine')->get();

            foreach ($sdMachines as $sdm) {
                $code = strtolower($sdm->machine?->code ?? '');
                if ($code !== '') {
                    $ticked[$code] = $sdm->kpi_per_hour;
                }
            }
        }

        $machines = $dept->relationLoaded('machines') ? $dept->machines : $dept->machines()->get();
        $catalog = $machines
            ->mapWithKeys(fn (Machine $m) => [strtolower($m->code ?? '') => $m->kpi_per_hour ?? 0])
            ->except([''])
            ->all();

        return new self($ticked, $catalog);
    }

    /** Machines ticked in the shift: [code => shift snapshot KPI]. */
    public function tickedMap(): array
    {
        return $this->ticked;
    }

    /** Lookup used for per-item KPI: catalog KPI, overridden by the shift snapshot for ticked machines. */
    public function kpiMap(): array
    {
        return $this->ticked + $this->catalog;
    }

    /**
     * In the department catalog but not ticked in the shift.
     * When the shift has no machine ticked at all (legacy data) nothing counts as unticked.
     */
    public function isUnticked(string $code): bool
    {
        $code = strtolower($code);

        return $this->ticked !== []
            && !isset($this->ticked[$code])
            && isset($this->catalog[$code]);
    }

    /** Sum of output from unticked machines in one hour's productivity items. */
    public function untickedValue(?array $items): int
    {
        $sum = 0;
        foreach ($items ?? [] as $item) {
            if ($this->isUnticked(self::itemCode($item))) {
                $sum += (int) ($item['value'] ?? 0);
            }
        }

        return $sum;
    }

    public static function itemCode(array $item): string
    {
        return strtolower((string) ($item['printed_by'] ?? $item['machine'] ?? ''));
    }
}
