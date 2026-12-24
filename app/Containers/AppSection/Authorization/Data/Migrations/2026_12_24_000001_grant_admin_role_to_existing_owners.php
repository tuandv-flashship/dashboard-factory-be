<?php

use App\Containers\AppSection\Authorization\Data\Repositories\RoleRepository;
use App\Containers\AppSection\User\Enums\UserStatus;
use App\Containers\AppSection\User\Models\User;
use Illuminate\Database\Migrations\Migration;

/**
 * Admin access now comes only from the admin role. These two accounts used to get it
 * from a config list, so give them the real role. Accounts that are not active are left out.
 */
return new class extends Migration {
    public function up(): void
    {
        User::query()
            ->whereIn('email', ['dvt.hust@gmail.com', 'tuan.dang@flashtech.com'])
            ->where('status', UserStatus::ACTIVE->value)
            ->get()
            ->each(static fn (User $user): User => app(RoleRepository::class)->makeSuperAdmin($user));
    }

    public function down(): void
    {
        // Kept on purpose: we cannot tell these grants from the ones made by an admin.
    }
};
