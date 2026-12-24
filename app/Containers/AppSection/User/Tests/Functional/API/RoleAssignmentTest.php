<?php

namespace App\Containers\AppSection\User\Tests\Functional\API;

use App\Containers\AppSection\Authorization\Enums\Role as RoleEnum;
use App\Containers\AppSection\Authorization\Models\Permission;
use App\Containers\AppSection\Authorization\Models\Role;
use App\Containers\AppSection\User\Models\User;
use App\Containers\AppSection\User\Tests\Functional\ApiTestCase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;

#[CoversNothing]
final class RoleAssignmentTest extends ApiTestCase
{
    private User $manager;
    private Role $managerRole;

    protected function setUp(): void
    {
        parent::setUp();

        $this->managerRole = $this->role('manager', ['users.edit' => null, 'users.create' => null, 'dashboard.view' => [1, 2]]);
        $this->manager = User::factory()->createOne(['password' => 'Av@dakedavra1']);
        $this->manager->assignRole($this->managerRole);
        $this->actingAs($this->manager, 'api');
    }

    #[DataProvider('grantingEndpoints')]
    public function testManagerCannotGrantTheAdminRole(string $method, string $uri): void
    {
        $admin = Role::findByName(RoleEnum::SUPER_ADMIN->value, 'api');

        foreach ([$this->manager, User::factory()->createOne()] as $target) {
            $this->json($method, sprintf($uri, $target->getHashedKey()), ['role_ids' => [$admin->getHashedKey()]])
                ->assertForbidden();

            $this->assertFalse($target->fresh()->isSuperAdmin());
        }
    }

    #[DataProvider('grantingEndpoints')]
    public function testManagerCannotGrantARoleEqualToOrAboveTheirOwn(string $method, string $uri): void
    {
        $target = User::factory()->createOne();
        $roles = [
            $this->managerRole,
            $this->role('extra', ['roles.edit' => null]),
            $this->role('wider', ['dashboard.view' => null]),
            $this->role('elsewhere', ['dashboard.view' => [2, 3]]),
        ];

        foreach ($roles as $role) {
            $this->json($method, sprintf($uri, $target->getHashedKey()), ['role_ids' => [$role->getHashedKey()]])
                ->assertForbidden();
        }

        $this->assertCount(0, $target->fresh()->roles);
    }

    #[DataProvider('grantingEndpoints')]
    public function testManagerCanGrantALowerRoleToOthersButNotToThemselves(string $method, string $uri): void
    {
        $lower = $this->role('lower', ['dashboard.view' => [1]]);
        $target = User::factory()->createOne();

        $this->json($method, sprintf($uri, $target->getHashedKey()), ['role_ids' => [$lower->getHashedKey()]])
            ->assertOk();
        $this->json($method, sprintf($uri, $this->manager->getHashedKey()), ['role_ids' => [$lower->getHashedKey()]])
            ->assertForbidden();

        $this->assertTrue($target->fresh()->hasRole($lower));
        $this->assertFalse($this->manager->fresh()->hasRole($lower));
    }

    #[DataProvider('grantingEndpoints')]
    public function testAdminCanGrantTheAdminRole(string $method, string $uri): void
    {
        $this->actingAs(User::factory()->superAdmin()->createOne(), 'api');
        $target = User::factory()->createOne();
        $admin = Role::findByName(RoleEnum::SUPER_ADMIN->value, 'api');

        $this->json($method, sprintf($uri, $target->getHashedKey()), ['role_ids' => [$admin->getHashedKey()]])
            ->assertOk();

        $this->assertTrue($target->fresh()->isSuperAdmin());
    }

    public static function grantingEndpoints(): array
    {
        return [
            'update user' => ['PATCH', '/v1/users/%s'],
            'sync roles' => ['PUT', '/v1/users/%s/roles'],
            'assign roles' => ['PATCH', '/v1/users/%s/roles'],
        ];
    }

    public function testManagerCanResubmitTheirUnchangedRoles(): void
    {
        $this->patchJson("/v1/users/{$this->manager->getHashedKey()}", [
            'name' => 'New Name',
            'role_ids' => [(string) $this->managerRole->getHashedKey()],
        ])->assertOk();

        $this->assertSame('New Name', $this->manager->fresh()->name);
        $this->assertTrue($this->manager->fresh()->hasRole($this->managerRole));
    }

    public function testManagerCannotTakeOverAccountsAtOrAboveTheirLevel(): void
    {
        $peer = User::factory()->createOne();
        $peer->assignRole($this->managerRole);
        $admin = User::factory()->superAdmin()->createOne();

        foreach ([$peer, $admin] as $target) {
            $hash = $target->fresh()->password;
            $password = [
                'current_password' => 'Av@dakedavra1',
                'new_password' => 'updated#Password111',
                'new_password_confirmation' => 'updated#Password111',
            ];
            $id = $target->getHashedKey();

            $this->patchJson("/v1/users/{$id}", $password)->assertForbidden();
            $this->patchJson("/v1/users/{$id}/password", $password)->assertForbidden();
            $this->patchJson("/v1/users/{$id}", ['status' => 'inactive'])->assertForbidden();
            $this->deleteJson("/v1/users/{$id}/roles", [
                'role_ids' => $target->roles()->where('guard_name', 'api')->get()->map->getHashedKey()->all(),
            ])->assertForbidden();

            $this->assertSame($hash, $target->fresh()->password);
        }
    }

    public function testManagerCanStillResetThePasswordOfALowerAccount(): void
    {
        $target = User::factory()->createOne();

        $this->patchJson("/v1/users/{$target->getHashedKey()}/password", [
            'current_password' => 'Av@dakedavra1',
            'new_password' => 'updated#Password111',
            'new_password_confirmation' => 'updated#Password111',
        ])->assertOk();

        $this->assertTrue(Hash::check('updated#Password111', $target->fresh()->password));
    }

    public function testManagerCannotGrantDirectPermissionsBeyondTheirOwnOrToThemselves(): void
    {
        $target = User::factory()->createOne();
        $held = Permission::findByName('users.edit', 'api')->getHashedKey();
        $missing = Permission::findOrCreate('roles.edit', 'api')->getHashedKey();

        $this->postJson("/v1/users/{$target->getHashedKey()}/permissions", ['permission_ids' => [$missing]])->assertForbidden();
        $this->postJson("/v1/users/{$this->manager->getHashedKey()}/permissions", ['permission_ids' => [$missing]])->assertForbidden();
        $this->postJson("/v1/users/{$target->getHashedKey()}/permissions", ['permission_ids' => [$held]])->assertOk();

        $this->assertFalse($this->manager->fresh()->can('roles.edit'));
        $this->assertFalse($target->fresh()->can('roles.edit'));
    }

    public function testDirectPermissionsCountWhenComparingAccounts(): void
    {
        $editor = $this->actAsHolderOf('editor', ['users.edit' => null]);
        $peer = User::factory()->createOne(['password' => 'Av@dakedavra1']);
        $peer->givePermissionTo('users.edit');

        foreach ([[$editor, $peer], [$peer, $editor]] as [$actor, $target]) {
            $this->actingAs($actor->fresh(), 'api');
            $this->patchJson("/v1/users/{$target->getHashedKey()}", ['status' => 'inactive'])->assertForbidden();
            $this->patchJson("/v1/users/{$target->getHashedKey()}/password", [
                'current_password' => 'Av@dakedavra1',
                'new_password' => 'updated#Password111',
                'new_password_confirmation' => 'updated#Password111',
            ])->assertForbidden();
            $this->deleteJson("/v1/users/{$target->getHashedKey()}/permissions", [
                'permission_ids' => [Permission::findByName('users.edit', 'api')->getHashedKey()],
            ])->assertForbidden();
        }
    }

    public function testDepartmentScopedPermissionCannotBeHandedOutWithoutTheScope(): void
    {
        $target = User::factory()->createOne();

        $this->postJson("/v1/users/{$target->getHashedKey()}/permissions", [
            'permission_ids' => [Permission::findByName('dashboard.view', 'api')->getHashedKey()],
        ])->assertForbidden();

        $this->assertFalse($target->fresh()->can('dashboard.view'));
    }

    public function testDirectPermissionsCannotAddUpToTheManagersOwnLevel(): void
    {
        $this->actAsHolderOf('small-manager', ['users.edit' => null, 'users.create' => null]);
        $target = User::factory()->createOne();
        $edit = Permission::findByName('users.edit', 'api')->getHashedKey();
        $create = Permission::findByName('users.create', 'api')->getHashedKey();
        $uri = "/v1/users/{$target->getHashedKey()}/permissions";

        $this->postJson($uri, ['permission_ids' => [$edit, $create]])->assertForbidden();
        $this->postJson($uri, ['permission_ids' => [$edit]])->assertOk();
        $this->postJson($uri, ['permission_ids' => [$create]])->assertForbidden();

        // What was handed out can be taken back.
        $this->deleteJson($uri, ['permission_ids' => [$edit]])->assertOk();
        $this->assertFalse($target->fresh()->can('users.edit'));
    }

    public function testDirectDataPermissionDoesNotAllowGrantingDepartments(): void
    {
        // A direct dashboard.view opens no department, so its holder has none to hand out.
        $this->actAsHolderOf('small-manager', ['users.edit' => null, 'users.create' => null])->givePermissionTo('dashboard.view');
        $target = User::factory()->createOne();
        $viewer = $this->role('viewer', ['dashboard.view' => null]);

        $this->patchJson("/v1/users/{$target->getHashedKey()}/roles", ['role_ids' => [$viewer->getHashedKey()]])
            ->assertForbidden();
    }

    #[DataProvider('grantingEndpoints')]
    public function testLowerRolesCannotAddUpToTheManagersOwnLevel(string $method, string $uri): void
    {
        $accounts = $this->role('accounts', ['users.edit' => null, 'users.create' => null])->getHashedKey();
        $viewer = $this->role('viewer', ['dashboard.view' => [1, 2]])->getHashedKey();
        $target = User::factory()->createOne();
        $uri = sprintf($uri, $target->getHashedKey());

        $this->json($method, $uri, ['role_ids' => [$accounts, $viewer]])->assertForbidden();
        $this->json($method, $uri, ['role_ids' => [$accounts]])->assertOk();
        // One at a time is no way around it.
        $this->patchJson("/v1/users/{$target->getHashedKey()}/roles", ['role_ids' => [$viewer]])->assertForbidden();

        $this->assertSame(['accounts'], $target->fresh()->roles->pluck('name')->all());
    }

    public function testRolesAndDirectPermissionsCannotAddUpToTheManagersOwnLevel(): void
    {
        $target = User::factory()->createOne();
        $target->givePermissionTo('users.edit', 'users.create');
        $viewer = $this->role('viewer', ['dashboard.view' => [1, 2]])->getHashedKey();

        $this->patchJson("/v1/users/{$target->getHashedKey()}/roles", ['role_ids' => [$viewer]])->assertForbidden();
    }

    public function testManagerCanSwapAndRemoveLowerRoles(): void
    {
        $first = $this->role('first', ['dashboard.view' => [1]]);
        $second = $this->role('second', ['dashboard.view' => [2]]);
        $target = User::factory()->createOne()->assignRole($first);
        $uri = "/v1/users/{$target->getHashedKey()}/roles";

        $this->putJson($uri, ['role_ids' => [$second->getHashedKey()]])->assertOk();
        $this->assertSame(['second'], $target->fresh()->roles->pluck('name')->all());

        $this->deleteJson($uri, ['role_ids' => [$second->getHashedKey()]])->assertOk();
        $this->assertCount(0, $target->fresh()->roles);
    }

    public function testOnlyAdminsCreateAccounts(): void
    {
        $payload = [
            'name' => 'New User',
            'email' => 'new-user@example.com',
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ];

        $this->postJson('/v1/users', $payload)->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => $payload['email']]);

        $this->actingAs(User::factory()->superAdmin()->createOne(), 'api');
        $this->postJson('/v1/users', $payload)->assertCreated();
    }

    /** @param array<string, int[]|null> $permissions */
    private function actAsHolderOf(string $role, array $permissions): User
    {
        $user = User::factory()->createOne(['password' => 'Av@dakedavra1'])->assignRole($this->role($role, $permissions));
        $this->actingAs($user, 'api');

        return $user;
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
