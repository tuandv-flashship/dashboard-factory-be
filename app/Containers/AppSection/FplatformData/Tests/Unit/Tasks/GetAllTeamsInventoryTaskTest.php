<?php

namespace App\Containers\AppSection\FplatformData\Tests\Unit\Tasks;

use App\Containers\AppSection\FplatformData\Jobs\FetchTeamInventoryJob;
use App\Containers\AppSection\FplatformData\Tasks\GetAllTeamsInventoryTask;
use App\Containers\AppSection\FplatformData\Tests\UnitTestCase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * assembleFromCache(): strict vs allowStale mode.
 *
 * allowStale keeps the sync pipeline alive when a single FPlatform inventory
 * query times out (incident 2026-12-05).
 */
#[CoversClass(GetAllTeamsInventoryTask::class)]
final class GetAllTeamsInventoryTaskTest extends UnitTestCase
{
    private const DATE = '2026-12-05';

    protected function setUp(): void
    {
        parent::setUp();

        config(['factory.current' => 'PD']);
        Cache::flush();
    }

    private function task(): GetAllTeamsInventoryTask
    {
        return app(GetAllTeamsInventoryTask::class);
    }

    /** Cache a fresh fetch result for every team except $skip. */
    private function cacheAllTeamsExcept(array $skip = []): void
    {
        foreach ($this->task()->resolveTeams() as $team) {
            if (in_array($team->value, $skip, true)) {
                continue;
            }

            Cache::put(
                FetchTeamInventoryJob::cacheKey($team->value, self::DATE),
                ['estimate_date' => self::DATE, 'tong_viec' => 100, 'da_lam' => 10],
                300,
            );
        }
    }

    public function testStrictModeReturnsNullWhenATeamIsMissing(): void
    {
        $this->cacheAllTeamsExcept(['pick']);

        $this->assertNull($this->task()->assembleFromCache(self::DATE));
    }

    public function testCompleteCacheBuildsCompositeWithoutStaleMarkers(): void
    {
        $this->cacheAllTeamsExcept();

        $result = $this->task()->assembleFromCache(self::DATE, allowStale: true);

        $this->assertSame(100, $result['teams']['pick']['tong_viec']);
        $this->assertArrayNotHasKey('stale_teams', $result);
        $this->assertArrayNotHasKey('unavailable_teams', $result);
        $this->assertNotNull(Cache::get('fplatform:all-inventory:' . self::DATE));
    }

    public function testAllowStaleFallsBackToLastGoodValue(): void
    {
        $this->cacheAllTeamsExcept(['pick']);
        Cache::put(
            FetchTeamInventoryJob::lastGoodCacheKey('pick', self::DATE),
            ['estimate_date' => self::DATE, 'tong_viec' => 777],
            3600,
        );

        $result = $this->task()->assembleFromCache(self::DATE, allowStale: true);

        $this->assertSame(777, $result['teams']['pick']['tong_viec']);
        $this->assertSame(['pick'], $result['stale_teams']);
        $this->assertSame([], $result['unavailable_teams']);
        // Partial data must not be cached as the composite used by API / order sync.
        $this->assertNull(Cache::get('fplatform:all-inventory:' . self::DATE));
    }

    public function testAllowStaleMarksTeamUnavailableWithoutLastGoodValue(): void
    {
        $this->cacheAllTeamsExcept(['print', 'hotshot_print']);

        $result = $this->task()->assembleFromCache(self::DATE, allowStale: true);

        $this->assertNotNull($result);
        $this->assertSame(0, $result['teams']['print']['tong_viec']);
        $this->assertSame(['print', 'hotshot_print'], $result['unavailable_teams']);
        $this->assertSame([], $result['stale_teams']);
    }
}
