<?php

namespace App\Containers\AppSection\Authorization\Tests\Functional\API;

use App\Containers\AppSection\Authorization\Enums\Role as RoleEnum;
use App\Containers\AppSection\Authorization\Models\Permission;
use App\Containers\AppSection\Authorization\Models\Role;
use App\Containers\AppSection\Authorization\Tests\Functional\ApiTestCase;
use App\Containers\AppSection\Department\Models\Department;
use App\Containers\AppSection\Production\Models\ProductionLine;
use App\Containers\AppSection\User\Models\User;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;

#[CoversNothing]
final class RoleAccessLevelTest extends ApiTestCase
{
    private const OWN = ['roles.edit' => null, 'roles.create' => null, 'roles.destroy' => null, 'users.edit' => null];

    private User $manager;
    private Role $managerRole;
    /** @var int[] */
    private array $departments;

    protected function setUp(): void
    {
        parent::setUp();

        $line = ProductionLine::query()->create(['code' => 'line', 'label' => 'Line', 'color' => '#000000', 'sort_order' => 1, 'is_active' => true]);
        $this->departments = Department::factory()->count(3)->create(['production_line_id' => $line->id, 'icon' => 'Cog'])->modelKeys();
        $this->managerRole = $this->role('manager', self::OWN + ['dashboard.view' => array_slice($this->departments, 0, 2)]);
        $this->manager = User::factory()->createOne()->assignRole($this->managerRole);
        $this->actingAs($this->manager, 'api');
    }

    #[DataProvider('permissionEndpoints')]
    public function testManagerCannotChangeRolesAtOrAboveTheirLevel(string $method, string $uri): void
    {
        $roles = [
            $this->managerRole,
            $this->role('peer', self::OWN + ['dashboard.view' => array_slice($this->departments, 0, 2)]),
            $this->role('elsewhere', ['dashboard.view' => [$this->departments[2]]]),
            $this->role('other', ['media.index' => null]),
            Role::findByName(RoleEnum::SUPER_ADMIN->value, 'api'),
        ];

        foreach ($roles as $role) {
            $before = $this->access($role);

            foreach (['users.edit', 'users.create'] as $permission) {
                $this->json($method, sprintf($uri, $role->getHashedKey()), ['permission_ids' => [$this->id($permission)]])
                    ->assertForbidden();
            }

            $this->assertSame($before, $this->access($role));
        }
    }

    #[DataProvider('grantingEndpoints')]
    public function testManagerCannotAddPermissionsTheyDoNotHave(string $method, string $uri): void
    {
        $role = $this->role('lower', ['users.edit' => null]);

        // users.create is not held; dashboard.view would be given for every department.
        foreach (['users.create', 'dashboard.view'] as $permission) {
            $this->json($method, sprintf($uri, $role->getHashedKey()), ['permission_ids' => [$this->id($permission)]])
                ->assertForbidden();
        }

        $this->assertSame(['users.edit' => null], $this->access($role));
    }

    #[DataProvider('grantingEndpoints')]
    public function testManagerCanChangeLowerRoles(string $method, string $uri): void
    {
        $role = $this->role('lower', ['users.edit' => null]);

        $this->json($method, sprintf($uri, $role->getHashedKey()), ['permission_ids' => [$this->id('users.edit'), $this->id('roles.edit')]])
            ->assertOk();
        $this->assertSame(['roles.edit' => null, 'users.edit' => null], $this->access($role));

        $this->deleteJson("/v1/roles/{$role->getHashedKey()}/permissions", ['permission_ids' => [$this->id('roles.edit')]])->assertOk();
        $this->assertSame(['users.edit' => null], $this->access($role));
    }

    public function testDepartmentsOfARoleStayWithinTheManagersOwn(): void
    {
        $role = $this->role('viewer', ['dashboard.view' => [$this->departments[0]]]);
        $uri = "/v1/roles/{$role->getHashedKey()}";

        $this->patchJson($uri, $this->scoped('dashboard.view', $this->departments))->assertForbidden();
        $this->patchJson($uri, $this->scoped('dashboard.view', [$this->departments[2]]))->assertForbidden();
        $this->assertSame(['dashboard.view' => [$this->departments[0]]], $this->access($role));

        $this->patchJson($uri, $this->scoped('dashboard.view', [$this->departments[1]]))->assertOk();
        $this->assertSame(['dashboard.view' => [$this->departments[1]]], $this->access($role));
    }

    public function testDepartmentsDoNotNarrowPermissionsWithoutDepartments(): void
    {
        $role = $this->role('lower', ['users.edit' => null]);
        $all = $this->scoped('dashboard.view', array_slice($this->departments, 0, 2));

        foreach (array_keys(self::OWN) as $permission) {
            $all = array_merge_recursive($all, $this->scoped($permission, [$this->departments[0]]));
        }

        $this->patchJson("/v1/roles/{$role->getHashedKey()}", $all)->assertForbidden();
        $this->postJson('/v1/roles', ['name' => 'copy'] + $all)->assertForbidden();
        $this->assertSame(['users.edit' => null], $this->access($role));
    }

    public function testAccountsHoldingTheRoleStayBelowTheManager(): void
    {
        $viewer = $this->role('viewer', ['dashboard.view' => array_slice($this->departments, 0, 2)]);
        $shared = $this->role('shared', ['users.edit' => null]);
        $holder = User::factory()->createOne()->assignRole($viewer, $shared);
        $uri = "/v1/roles/{$shared->getHashedKey()}";
        $own = array_map($this->id(...), array_keys(self::OWN));

        // Lower as a role, but together with the other role it would equal the manager.
        $this->patchJson($uri, ['permission_ids' => $own])->assertForbidden();
        $this->patchJson($uri, ['permission_ids' => array_slice($own, 0, 2)])->assertOk();

        // The role now belongs to somebody the manager may not manage.
        $holder->assignRole($this->managerRole);
        $this->patchJson($uri, ['permission_ids' => [$own[0]]])->assertForbidden();
        $this->deleteJson("{$uri}/permissions", ['permission_ids' => [$own[0]]])->assertForbidden();
        $this->deleteJson($uri)->assertForbidden();
    }

    public function testAdminsHoldingARoleDoNotBlockIt(): void
    {
        $role = $this->role('lower', ['users.edit' => null]);
        User::factory()->superAdmin()->createOne()->assignRole($role);

        $this->patchJson("/v1/roles/{$role->getHashedKey()}", ['display_name' => 'Lower'])->assertOk();
    }

    public function testManagerCannotDescribeOrDeleteRolesAtOrAboveTheirLevel(): void
    {
        foreach ([$this->managerRole, Role::findByName(RoleEnum::SUPER_ADMIN->value, 'api')] as $role) {
            $this->patchJson("/v1/roles/{$role->getHashedKey()}", ['display_name' => 'Changed'])->assertForbidden();
            $this->deleteJson("/v1/roles/{$role->getHashedKey()}")->assertForbidden();
            $this->assertNotSame('Changed', $role->fresh()?->display_name);
        }

        $lower = $this->role('lower', ['users.edit' => null]);
        $this->deleteJson("/v1/roles/{$lower->getHashedKey()}")->assertNoContent();
        $this->assertNull($lower->fresh());
    }

    public function testNewRolesStayBelowTheManager(): void
    {
        $this->postJson('/v1/roles', ['name' => 'higher', 'permission_ids' => [$this->id('users.create')]])->assertForbidden();
        $this->postJson('/v1/roles', ['name' => 'global', 'permission_ids' => [$this->id('dashboard.view')]])->assertForbidden();
        $this->assertDatabaseMissing('roles', ['name' => 'higher']);

        $this->postJson('/v1/roles', ['name' => 'empty'])->assertCreated();
        $this->postJson('/v1/roles', ['name' => 'viewer'] + $this->scoped('dashboard.view', [$this->departments[0]]))->assertCreated();
        $this->assertSame(['dashboard.view' => [$this->departments[0]]], $this->access(Role::findByName('viewer', 'api')));
    }

    #[DataProvider('permissionEndpoints')]
    public function testAdminCanChangeAnyRole(string $method, string $uri): void
    {
        $this->actingAs(User::factory()->superAdmin()->createOne(), 'api');

        $this->json($method, sprintf($uri, $this->managerRole->getHashedKey()), ['permission_ids' => [$this->id('users.edit')]])
            ->assertOk();
    }

    public function testMalformedInputIsReportedAsAValidationError(): void
    {
        $this->actingAs($this->manager, 'api');
        $role = $this->role('lower', ['users.edit' => null]);

        $this->patchJson("/v1/roles/{$role->getHashedKey()}", [
            'permission_ids' => [$this->id('users.edit')],
            'permission_scopes' => [['permission_id' => $this->id('users.edit')]],
        ])->assertUnprocessable();
    }

    public function testPermissionsOfADepartmentGroupShareTheDepartmentsGivenForOneOfThem(): void
    {
        $this->actingAs(User::factory()->superAdmin()->createOne(), 'api');
        $role = $this->role('lower', []);
        $payload = $this->scoped('hourly-issues.edit', [$this->departments[0]]);
        $payload['permission_ids'] = [...$payload['permission_ids'], $this->id('hourly-issues.index'), $this->id('users.edit')];

        $this->patchJson("/v1/roles/{$role->getHashedKey()}", $payload)->assertOk();

        $this->assertSame([
            'hourly-issues.edit' => [$this->departments[0]],
            'hourly-issues.index' => [$this->departments[0]],
            'users.edit' => null,
        ], $this->access($role));
    }

    public static function grantingEndpoints(): array
    {
        return [
            'update role' => ['PATCH', '/v1/roles/%s'],
            'sync permissions' => ['PUT', '/v1/roles/%s/permissions'],
            'give permissions' => ['POST', '/v1/roles/%s/permissions'],
        ];
    }

    public static function permissionEndpoints(): array
    {
        return self::grantingEndpoints() + ['revoke permissions' => ['DELETE', '/v1/roles/%s/permissions']];
    }

    private function id(string $permission): string
    {
        return Permission::findOrCreate($permission, 'api')->getHashedKey();
    }

    /** @param int[] $departments */
    private function scoped(string $permission, array $departments): array
    {
        $id = $this->id($permission);
        $keys = Department::query()->findMany($departments)->map->getHashedKey()->all();

        return ['permission_ids' => [$id], 'permission_scopes' => [['permission_id' => $id, 'department_ids' => $keys]]];
    }

    /** @return array<string, int[]|null> */
    private function access(Role $role): array
    {
        return $role->permissions()->orderBy('name')->get()
            ->mapWithKeys(static fn (Permission $permission): array => [
                $permission->name => $permission->pivot->department_ids === null ? null : json_decode($permission->pivot->department_ids, true),
            ])->all();
    }

    /** @param array<string, int[]|null> $permissions name => department ids (null = every department) */
    private function role(string $name, array $permissions): Role
    {
        $role = Role::findOrCreate($name, 'api');
        $role->permissions()->sync(collect($permissions)->mapWithKeys(static fn (?array $departments, string $permission): array => [
            Permission::findOrCreate($permission, 'api')->getKey() => [
                'department_ids' => $departments === null ? null : json_encode($departments),
            ],
        ])->all());
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $role;
    }
}
