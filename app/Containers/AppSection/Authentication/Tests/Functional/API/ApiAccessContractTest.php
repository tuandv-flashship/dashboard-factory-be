<?php

namespace App\Containers\AppSection\Authentication\Tests\Functional\API;

use App\Containers\AppSection\Authentication\Tests\Functional\ApiTestCase;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversNothing]
final class ApiAccessContractTest extends ApiTestCase
{
    /** API routes that are reachable without a user token on purpose. */
    private const ANONYMOUS_ROUTES = [
        'v1',
        'v1/clients/web/login',
        'v1/clients/web/refresh',
        'v1/forgot-password',
        'v1/reset-password',
        'v1/media/files/{hash}/{id}',
    ];

    public function testEveryApiRouteRequiresLoginUnlessListed(): void
    {
        $open = collect(app('router')->getRoutes()->getRoutes())
            ->filter(static fn (Route $route): bool => str_starts_with($route->uri(), 'v1'))
            // Passport's own OAuth endpoints carry their own client/session checks.
            ->reject(static fn (Route $route): bool => str_starts_with($route->uri(), 'v1/oauth/'))
            ->reject(static fn (Route $route): bool => in_array('auth:api', $route->gatherMiddleware(), true))
            ->map(static fn (Route $route): string => $route->uri())
            ->unique()->sort()->values()->all();

        $this->assertEqualsCanonicalizing(self::ANONYMOUS_ROUTES, $open);
    }

    #[DataProvider('dashboardEndpoints')]
    public function testDashboardEndpointRejectsAnonymousRequests(string $uri): void
    {
        $this->getJson($uri)->assertUnauthorized();
    }

    public static function dashboardEndpoints(): array
    {
        return array_map(static fn (string $uri): array => [$uri], [
            'lines' => '/v1/production/lines',
            'line summary' => '/v1/production/lines/dtg',
            'department detail' => '/v1/production/lines/dtg/departments/dtg_print',
            'hourly' => '/v1/production/hourly',
            'machines' => '/v1/machines',
            'machines by line' => '/v1/machines/dtg',
            'alerts' => '/v1/alerts',
            'quality' => '/v1/quality',
            'reason codes' => '/v1/reason-codes',
            'active kpi rating' => '/v1/kpi-rating-levels/active',
            'daily inventory' => '/v1/fplatform/daily-inventory',
            'log file cut' => '/v1/fplatform/log-file-cut',
        ]);
    }

    public function testSelfRegistrationIsNotAvailable(): void
    {
        $this->postJson('/v1/register', [
            'email' => 'someone@example.com',
            'password' => 's3cr3tPa$$',
        ])->assertNotFound();

        $this->assertDatabaseMissing('users', ['email' => 'someone@example.com']);
    }
}
