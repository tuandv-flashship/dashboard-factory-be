<?php

namespace App\Containers\AppSection\User\Tests\Unit\Models;

use App\Containers\AppSection\Authorization\Models\Role;
use App\Containers\AppSection\User\Models\User;
use App\Containers\AppSection\User\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;

#[CoversNothing]
final class AdminAccessTest extends UnitTestCase
{
    private const MIGRATION = __DIR__ . '/../../../../Authorization/Data/Migrations/2026_12_24_000001_grant_admin_role_to_existing_owners.php';

    #[TestWith(['dvt.hust@gmail.com'])]
    #[TestWith(['tuan.dang@flashtech.com'])]
    public function testAdminAccessComesFromTheRoleAndNotFromTheEmail(string $email): void
    {
        $this->assertFalse(User::factory()->createOne(['email' => $email])->isSuperAdmin());
    }

    public function testExistingOwnersKeepAdminAccess(): void
    {
        $owner = User::factory()->createOne(['email' => 'dvt.hust@gmail.com']);
        $pending = User::factory()->createOne(['email' => 'tuan.dang@flashtech.com', 'status' => 'pending']);
        $other = User::factory()->createOne();

        $migration = require self::MIGRATION;
        $migration->up();
        $migration->up(); // safe to run twice

        $this->assertTrue($owner->fresh()->isSuperAdmin());
        $this->assertTrue($owner->fresh()->roles->pluck('guard_name')->contains('web'));
        $this->assertFalse($pending->fresh()->isSuperAdmin());
        $this->assertFalse($other->fresh()->isSuperAdmin());
    }

    #[TestWith([['web']])]
    #[TestWith([['web', 'api']])]
    public function testExistingOwnersKeepAdminAccessWhenTheRoleIsMissing(array $guards): void
    {
        Role::query()->where('name', 'admin')->whereIn('guard_name', $guards)->delete();
        $owner = User::factory()->createOne(['email' => 'dvt.hust@gmail.com']);

        (require self::MIGRATION)->up();

        $this->assertTrue($owner->fresh()->isSuperAdmin());
        $this->assertEqualsCanonicalizing(['web', 'api'], $owner->fresh()->roles->pluck('guard_name')->all());
    }
}
