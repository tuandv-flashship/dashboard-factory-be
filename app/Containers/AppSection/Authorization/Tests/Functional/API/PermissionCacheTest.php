<?php

namespace App\Containers\AppSection\Authorization\Tests\Functional\API;

use App\Containers\AppSection\Authorization\Data\Seeders\RolePermissionSeeder_2;
use App\Containers\AppSection\Authorization\Enums\Role as RoleEnum;
use App\Containers\AppSection\Authorization\Models\Permission;
use App\Containers\AppSection\Authorization\Models\Role;
use App\Containers\AppSection\Authorization\Tests\Functional\ApiTestCase;
use App\Containers\AppSection\User\Models\User;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;

/** Changes to roles and permissions apply to the very next permission check. */
#[CoversNothing]
final class PermissionCacheTest extends ApiTestCase
{
    private Role $role;
    private User $holder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->role = Role::findOrCreate('staff', 'api')->givePermissionTo(
            Permission::findOrCreate('users.edit', 'api'),
            Permission::findOrCreate('users.create', 'api'),
        );
        Permission::findOrCreate('roles.edit', 'api');
        $this->holder = User::factory()->createOne()->assignRole($this->role);
        $this->actingAs(User::factory()->superAdmin()->createOne(), 'api');
        $this->assertHolderCan(['users.edit', 'users.create']);
    }

    /** @param string[] $sent */
    #[DataProvider('roleChanges')]
    public function testChangingARoleAppliesAtOnce(string $method, string $uri, array $sent, array $expected): void
    {
        $this->json($method, sprintf($uri, $this->role->getHashedKey()), ['permission_ids' => $this->ids($sent)])
            ->assertSuccessful();

        $this->assertHolderCan($expected);
    }

    public static function roleChanges(): array
    {
        return [
            'update removes' => ['PATCH', '/v1/roles/%s', ['users.edit'], ['users.edit']],
            'update adds' => ['PATCH', '/v1/roles/%s', ['users.edit', 'users.create', 'roles.edit'], ['users.edit', 'users.create', 'roles.edit']],
            'update empties' => ['PATCH', '/v1/roles/%s', [], []],
            'sync' => ['PUT', '/v1/roles/%s/permissions', ['roles.edit'], ['roles.edit']],
            'give' => ['POST', '/v1/roles/%s/permissions', ['roles.edit'], ['users.edit', 'users.create', 'roles.edit']],
            'revoke' => ['DELETE', '/v1/roles/%s/permissions', ['users.create'], ['users.edit']],
            'delete' => ['DELETE', '/v1/roles/%s', [], []],
        ];
    }

    public function testANewRoleAppliesAtOnce(): void
    {
        $this->postJson('/v1/roles', ['name' => 'editors', 'permission_ids' => $this->ids(['roles.edit'])])->assertCreated();
        $this->holder->assignRole('editors');

        $this->assertHolderCan(['users.edit', 'users.create', 'roles.edit']);
    }

    public function testChangingAnAccountAppliesAtOnce(): void
    {
        $uri = "/v1/users/{$this->holder->getHashedKey()}";

        $this->postJson("{$uri}/permissions", ['permission_ids' => $this->ids(['roles.edit'])])->assertOk();
        $this->assertHolderCan(['users.edit', 'users.create', 'roles.edit']);

        $this->deleteJson("{$uri}/permissions", ['permission_ids' => $this->ids(['roles.edit'])])->assertOk();
        $this->assertHolderCan(['users.edit', 'users.create']);

        $this->deleteJson("{$uri}/roles", ['role_ids' => [$this->role->getHashedKey()]])->assertOk();
        $this->assertHolderCan([]);

        $this->patchJson("{$uri}/roles", ['role_ids' => [$this->role->getHashedKey()]])->assertOk();
        $this->assertHolderCan(['users.edit', 'users.create']);
    }

    public function testSeedingTheDefaultRolesAppliesAtOnce(): void
    {
        $this->seed(RolePermissionSeeder_2::class);
        $assistant = Role::findByName(RoleEnum::ASSISTANT->value, 'api')->givePermissionTo('roles.edit');
        $this->holder->syncRoles($assistant);
        $this->assertHolderCan(['roles.edit']);

        $this->seed(RolePermissionSeeder_2::class);

        $this->assertHolderCan([]);
    }

    /** @param string[] $expected */
    private function assertHolderCan(array $expected): void
    {
        $holder = $this->holder->fresh();

        $this->assertSame($expected, array_values(array_filter(
            ['users.edit', 'users.create', 'roles.edit'],
            static fn (string $permission): bool => $holder->can($permission),
        )));
    }

    /**
     * @param string[] $permissions
     *
     * @return string[]
     */
    private function ids(array $permissions): array
    {
        return array_map(static fn (string $name): string => Permission::findByName($name, 'api')->getHashedKey(), $permissions);
    }
}
