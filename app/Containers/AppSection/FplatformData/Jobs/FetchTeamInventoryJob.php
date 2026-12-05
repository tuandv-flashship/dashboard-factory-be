<?php

namespace App\Containers\AppSection\FplatformData\Jobs;

use App\Containers\AppSection\FplatformData\Actions\GetDailyInventoryAction;
use App\Containers\AppSection\FplatformData\Enums\Team;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Fetch inventory for a single team and cache the result.
 *
 * Dispatched in parallel via Bus::batch() from GetAllTeamsInventoryTask.
 * Each job runs 1 FPlatform query and caches the result individually.
 *
 * Cache key: fplatform:team-inventory:{team}:{date}
 */
final class FetchTeamInventoryJob implements ShouldQueue
{
    use Batchable;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** Cache TTL for historical dates (seconds) */
    private const CACHE_TTL_HISTORICAL = 3600;

    /** Cache TTL for today's date (seconds) */
    private const CACHE_TTL_TODAY = 300;

    /**
     * TTL of the "last good" copy (seconds). Used by assembleFromCache(allowStale: true)
     * when a later fetch for the same team fails or times out.
     */
    private const LAST_GOOD_TTL = 43200; // 12h

    /**
     * Single attempt: the sync pipeline re-runs every few minutes, so retrying a slow
     * FPlatform query only stacks more load (incident 2026-12-05: 200 queued fetches).
     */
    public int $tries = 1;

    /** Must stay below queue.connections.redis.retry_after (180s). */
    public int $timeout = 150;

    public bool $failOnTimeout = true;

    public function __construct(
        private readonly string $teamValue,
        private readonly string $date,
    ) {
    }

    public function handle(): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $team = Team::from($this->teamValue);

        try {
            $result = app(GetDailyInventoryAction::class)->run($this->date, $team);
        } catch (\Throwable $e) {
            Log::warning('[FetchTeamInventory] Query failed', [
                'team'  => $this->teamValue,
                'date'  => $this->date,
                'error' => $e->getMessage(),
            ]);

            // Leave the per-team key unwritten: the pipeline then falls back to the
            // last good value instead of treating a failed query as "0 inventory".
            return;
        }

        if ($result !== null) {
            Cache::put(self::lastGoodCacheKey($this->teamValue, $this->date), $result, self::LAST_GOOD_TTL);
        }

        // Laravel's Redis driver silently drops Cache::put(key, null) — the key is never written.
        // Store false as a safe sentinel for "fetched but no data returned",
        // so assembleFromCache() can distinguish this from "job hasn't run yet" (key missing).
        Cache::put(
            self::cacheKey($this->teamValue, $this->date),
            $result ?? false,
            $this->cacheTtl(),
        );
    }

    /**
     * Build the per-team cache key.
     */
    public static function cacheKey(string $team, string $date): string
    {
        return "fplatform:team-inventory:{$team}:{$date}";
    }

    /**
     * Longer-lived copy of the last successful (non-empty) fetch for a team.
     */
    public static function lastGoodCacheKey(string $team, string $date): string
    {
        return "fplatform:team-inventory-last-good:{$team}:{$date}";
    }

    private function cacheTtl(): int
    {
        return $this->date === now()->toDateString()
            ? self::CACHE_TTL_TODAY
            : self::CACHE_TTL_HISTORICAL;
    }
}
