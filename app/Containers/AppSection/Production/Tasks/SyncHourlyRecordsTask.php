<?php

namespace App\Containers\AppSection\Production\Tasks;

use App\Containers\AppSection\Department\Models\Department;
use App\Containers\AppSection\FplatformData\Enums\Team;
use App\Containers\AppSection\FplatformData\Tasks\GetAllTeamsInventoryTask;
use App\Containers\AppSection\Order\Tasks\SyncOrderInventoryTask;
use App\Containers\AppSection\Production\Jobs\AggregateParentHourlyJob;
use App\Containers\AppSection\Production\Jobs\SyncDepartmentHourlyJob;
use App\Containers\AppSection\Production\Support\ProductionCacheKeys;
use App\Containers\AppSection\Shift\Models\Shift;
use App\Containers\AppSection\Shift\Models\ShiftDetail;
use App\Ship\Parents\Tasks\Task as ParentTask;
use Illuminate\Bus\Batch;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * 2-stage parallel pipeline for syncing hourly production data.
 *
 * Stage 1: Dispatch FetchTeamInventoryJob × N via Bus::batch()
 *          → each job queries 1 FPlatform team and caches individually.
 *          → 10+ workers execute in parallel → ~2-3s vs ~15s sequential.
 *
 * Stage 2 (finally callback once every Stage 1 job ran, success or not):
 *          → Assemble allInventory from per-team caches (failed teams → last good value)
 *          → Dispatch SyncDepartmentHourlyJob × N via Bus::batch()
 *          → Run SyncOrderInventoryTask synchronously (only with complete inventory)
 *
 * Stage 3 (finally callback of Stage 2): AggregateParentHourlyJob per parent dept.
 *
 * Backlog guards (incident 2026-12-05):
 *   - Only one Stage 1 per date in flight (cache flag); scheduled runs skip while
 *     it runs, manual/targeted resyncs go straight to Stage 2 with known inventory.
 *   - Targeted resync (shiftDetailId) reuses per-team inventory cached < 5 min.
 *
 * Called by SyncHourlyRecordsJob (cron) and ResyncHourlyRecordsController/Command.
 */
final class SyncHourlyRecordsTask extends ParentTask
{
    private const DEPT_TEAM_MAP = [
        'print'     => Team::Print,
        'cut'       => Team::Cut,
        'pick'      => Team::Pick,      // FLS: pick under DTF line
        'pick_dtf'  => Team::Pick,      // PD: pick child under Pick line
        'mockup'    => Team::Mockup,
        'pack_ship' => Team::PackShip,
        'pick_dtg'  => Team::PickDtg,
        'pick_dtf2' => Team::PickDtf2,
        'dtg_print' => Team::DtgPrint,
    ];

    /**
     * Safety TTL of the Stage 1 in-flight flag (seconds). Normally cleared by the
     * batch finally() callback; the TTL only matters if that never fires
     * (e.g. the queue was cleared while the batch was pending).
     */
    private const STAGE1_INFLIGHT_TTL = 600;

    public function __construct(
        private readonly GetAllTeamsInventoryTask $allTeamsInventoryTask,
    ) {
    }

    /**
     * @param int|null $shiftDetailId  When provided, only the matching ShiftDetail is synced.
     *                                   Useful for targeted resync after a single dept's
     *                                   work_hours / break schedule is updated.
     * @param bool     $forceAll       When true AND $shiftDetailId is null, ALL departments
     *                                   are synced regardless of end-time (manual resync).
     *                                   Scheduled cron should leave this false.
     *
     * @return array{synced: int, shift: Shift|null, message: string}
     */
    public function run(?string $date = null, ?int $shiftNumber = null, ?int $shiftDetailId = null, bool $forceAll = false): array
    {
        $shift = ($date || $shiftNumber)
            ? Shift::resolve($date, $shiftNumber)
            : Shift::current();

        if (!$shift) {
            $msg = '[SyncHourlyRecords] No shift found — skipped.';
            Log::info($msg, ['date' => $date ?? now()->toDateString(), 'shift' => $shiftNumber]);

            return ['synced' => 0, 'shift' => null, 'message' => 'No shift found.'];
        }

        $shiftDate = $shift->date->toDateString();

        /** @var \Illuminate\Database\Eloquent\Collection<int, ShiftDetail> $shiftDetails */
        $shiftDetails = ShiftDetail::with('department')
            ->where('shift_id', $shift->id)
            ->get();

        if ($shiftDetails->isEmpty()) {
            return ['synced' => 0, 'shift' => $shift, 'message' => 'No shift details found.'];
        }

        // Build dept job data for Stage 2 callback (serializable)
        $deptJobData = $this->buildDeptJobData($shift, $shiftDetails, $shiftDetailId, $forceAll);
        $deptCount = count($deptJobData);

        if ($deptCount === 0) {
            return ['synced' => 0, 'shift' => $shift, 'message' => 'No departments to sync.'];
        }

        $shiftId  = $shift->id;
        $shiftNum = $shift->shift_number;
        $target   = $shiftDetailId ? "shift_detail #{$shiftDetailId}" : "{$deptCount} depts";

        // ── Targeted resync: reuse inventory fetched < 5 min ago ──
        // An admin edit only needs that department's actuals re-synced; firing
        // 14 more FPlatform inventory queries per edit is what piled up the
        // `sync` queue on 2026-12-05.
        if ($shiftDetailId !== null) {
            $cachedInventory = $this->allTeamsInventoryTask->assembleFromCache($shiftDate);

            if ($cachedInventory) {
                self::dispatchDeptSync($cachedInventory, $deptJobData, $shiftDate, $shiftNum, $shiftId, syncOrders: false);

                $msg = "Dept sync dispatched with cached inventory: {$target} for {$shiftDate} shift {$shiftNum}.";
                Log::info("[SyncHourlyRecords] {$msg}");

                return ['synced' => $deptCount, 'shift' => $shift, 'message' => $msg];
            }
        }

        // ── At most one Stage 1 (inventory fetch) per date at a time ──
        $inflightKey = self::stage1InflightKey($shiftDate);

        if (!Cache::add($inflightKey, now()->timestamp, self::STAGE1_INFLIGHT_TTL)) {
            if ($shiftDetailId === null && !$forceAll) {
                // Scheduled run: the pipeline already in flight syncs every department.
                $msg = "Skipped: inventory fetch for {$shiftDate} still in progress.";
                Log::info("[SyncHourlyRecords] {$msg}");

                return ['synced' => 0, 'shift' => $shift, 'message' => $msg];
            }

            // Manual / targeted resync: don't stack another fetch, sync actuals now
            // with the last known inventory.
            $inventory = $this->allTeamsInventoryTask->assembleFromCache($shiftDate, allowStale: true);
            self::dispatchDeptSync($inventory, $deptJobData, $shiftDate, $shiftNum, $shiftId, syncOrders: false);

            $msg = "Dept sync dispatched with last known inventory (fetch in progress): {$target} for {$shiftDate} shift {$shiftNum}.";
            Log::info("[SyncHourlyRecords] {$msg}");

            return ['synced' => $deptCount, 'shift' => $shift, 'message' => $msg];
        }

        // ── Stage 1: Parallel inventory fetch ────────────
        // finally() (not then()): then() only fires when EVERY fetch succeeded, so a
        // single FPlatform timeout used to skip Stage 2 and leave `actual` empty.
        try {
            $this->allTeamsInventoryTask
                ->dispatchParallelFetch($shiftDate)
                ->name("pipeline:{$shiftDate}:shift-{$shiftNum}:stage-1-fetch")
                ->finally(function (Batch $batch) use ($shiftDate, $shiftId, $shiftNum, $deptJobData) {
                    Cache::forget(self::stage1InflightKey($shiftDate));

                    Log::info('[SyncHourlyRecords] Stage 1 done — assembling inventory.', [
                        'date'    => $shiftDate,
                        'fetched' => $batch->totalJobs,
                        'failed'  => $batch->failedJobs,
                    ]);

                    // Failed/timed-out teams fall back to their last good value.
                    $allInventory = app(GetAllTeamsInventoryTask::class)->assembleFromCache($shiftDate, allowStale: true);

                    self::dispatchDeptSync($allInventory, $deptJobData, $shiftDate, $shiftNum, $shiftId, syncOrders: true);
                })
                ->dispatch();
        } catch (\Throwable $e) {
            Cache::forget($inflightKey);

            throw $e;
        }

        $msg = "Pipeline dispatched: {$target} for {$shiftDate} shift {$shiftNum}.";
        Log::info("[SyncHourlyRecords] {$msg}");

        return ['synced' => $deptCount, 'shift' => $shift, 'message' => $msg];
    }

    /**
     * Cache key flagging a Stage 1 inventory fetch in flight for a date.
     */
    public static function stage1InflightKey(string $date): string
    {
        return "factory:sync-pipeline:stage1-inflight:{$date}";
    }

    /**
     * Stage 2: dispatch SyncDepartmentHourlyJob × N, then Stage 3 (parent aggregation).
     *
     * @param array $allInventory  Output of GetAllTeamsInventoryTask::assembleFromCache().
     * @param bool  $syncOrders    Also run SyncOrderInventoryTask — only from the
     *                             Stage 1 callback (queue worker), never from an HTTP
     *                             request, and only when inventory is complete.
     */
    public static function dispatchDeptSync(
        array $allInventory,
        array $deptJobData,
        string $shiftDate,
        int $shiftNum,
        int $shiftId,
        bool $syncOrders,
    ): void {
        $deptJobs = array_map(
            fn (array $d) => new SyncDepartmentHourlyJob($d['shift_id'], $d['detail_id'], $allInventory),
            $deptJobData,
        );

        // finally(): aggregate parents even if one child job failed.
        Bus::batch($deptJobs)
            ->name("pipeline:{$shiftDate}:shift-{$shiftNum}:stage-2-sync")
            ->onQueue('sync')
            ->allowFailures()
            ->finally(function (Batch $b) use ($shiftDate, $shiftNum, $shiftId) {
                Log::info("[SyncHourlyRecords] Stage 2 dept sync done for {$shiftDate} shift {$shiftNum}.", [
                    'total'  => $b->totalJobs,
                    'failed' => $b->failedJobs,
                ]);

                // ── Stage 3: Aggregate parent departments ──
                self::dispatchParentAggregation($shiftId);
            })
            ->dispatch();

        if (!$syncOrders) {
            return;
        }

        if (!empty($allInventory['stale_teams']) || !empty($allInventory['unavailable_teams'])) {
            // SyncOrderInventoryTask re-reads inventory and would fall back to a
            // sequential 14-query fetch — skip; the next pipeline run will catch up.
            Log::warning('[SyncHourlyRecords] Order inventory sync skipped — inventory incomplete.', [
                'date'        => $shiftDate,
                'stale'       => $allInventory['stale_teams'] ?? [],
                'unavailable' => $allInventory['unavailable_teams'] ?? [],
            ]);

            return;
        }

        // Order sync (uses cached allInventory — fast)
        try {
            app(SyncOrderInventoryTask::class)->run($shiftDate);

            // Invalidate order-summary API cache so next request gets fresh data
            Cache::forget(ProductionCacheKeys::orderSummary($shiftDate, $shiftNum));
        } catch (\Throwable $e) {
            Log::warning('[SyncHourlyRecords] Order inventory sync failed', [
                'date'  => $shiftDate,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Build serializable dept job data (shift_id + detail_id arrays).
     * Used in the then() callback to create SyncDepartmentHourlyJob instances.
     *
     * During scheduled sync ($shiftDetailId is null AND $forceAll is false),
     * departments whose working hours have already ended are skipped to avoid
     * unnecessary FPlatform API calls. Manual/targeted resync always processes.
     *
     * @param int|null $shiftDetailId  When set, only that ShiftDetail is included.
     * @param bool     $forceAll       When true, skip the end-time guard.
     * @return array<int, array{shift_id: int, detail_id: int}>
     */
    private function buildDeptJobData(Shift $shift, $shiftDetails, ?int $shiftDetailId = null, bool $forceAll = false): array
    {
        $data = [];
        $now  = now();
        $shiftDate = $shift->date->toDateString();

        // Preload parent department IDs to avoid N+1 in the loop
        $parentDeptIds = Department::whereNull('parent_id')
            ->whereHas('children')
            ->pluck('id')
            ->toArray();

        foreach ($shiftDetails as $detail) {
            // ── Targeted resync: skip all other departments ──
            if ($shiftDetailId !== null && $detail->id !== $shiftDetailId) {
                continue;
            }

            $dept = $detail->department;
            if (!$dept) {
                continue;
            }

            $team = self::DEPT_TEAM_MAP[$dept->code] ?? null;
            if (!$team) {
                continue;
            }

            // ── Skip parent departments: they are aggregated, not synced from FPlatform ──
            if (in_array($dept->id, $parentDeptIds, true)) {
                continue;
            }

            // ── Scheduled sync: skip departments whose last slot has ended ──
            // Manual/targeted resync ($shiftDetailId !== null OR $forceAll) always processes.
            // Compute from start_time + work_hours + meal_break, ceiled to the
            // next hour boundary = end of the last hourly slot (e.g. 14:30 → 15:00).
            // NOTE: $detail->end_time is reserved for Shift::computeEndAt() only.
            if ($shiftDetailId === null && !$forceAll && $detail->start_time !== null && $detail->work_hours !== null) {
                $deptStartAt = \Illuminate\Support\Carbon::createFromFormat(
                    'Y-m-d H:i:s',
                    "{$shiftDate} {$detail->start_time}",
                );
                $totalMinutes = (int) ($detail->work_hours * 60) + ($detail->meal_break_minutes ?? 0);
                $deptEndAt = $deptStartAt->copy()->addMinutes($totalMinutes);

                // Ceil to end of last hour slot (14:30 → 15:00, 14:00 stays 14:00)
                if ($deptEndAt->minute > 0) {
                    $deptEndAt->startOfHour()->addHour();
                }

                // Handle overnight departments (end wraps past midnight)
                if ($deptEndAt->lt($deptStartAt)) {
                    $deptEndAt->addDay();
                }

                if ($now->gte($deptEndAt)) {
                    Log::debug("[SyncHourlyRecords] Skipping {$dept->code} — last slot ended at {$deptEndAt->format('H:i')}.");
                    continue;
                }
            }

            $data[] = [
                'shift_id'  => $shift->id,
                'detail_id' => $detail->id,
            ];
        }

        return $data;
    }

    /**
     * Dispatch aggregation jobs for parent departments (e.g. Pick parent).
     *
     * Finds all parent departments that have children with shift_details
     * for the given shift, then dispatches AggregateParentHourlyJob for each.
     */
    private static function dispatchParentAggregation(int $shiftId): void
    {
        // Find parent departments (parent_id IS NULL + has children) that have shift_details
        $parentDepts = Department::whereNull('parent_id')
            ->whereHas('children')
            ->whereHas('hourlyRecords', fn ($q) => $q->where('shift_id', $shiftId))
            ->get();

        if ($parentDepts->isEmpty()) {
            return;
        }

        $jobs = $parentDepts->map(
            fn (Department $d) => new AggregateParentHourlyJob($shiftId, $d->id)
        )->all();

        Bus::batch($jobs)
            ->name("pipeline:shift-{$shiftId}:stage-3-aggregate")
            ->onQueue('sync')
            ->allowFailures()
            ->dispatch();

        Log::info('[SyncHourlyRecords] Stage 3 dispatched — aggregating ' . count($jobs) . ' parent dept(s).');
    }
}
