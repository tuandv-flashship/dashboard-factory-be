<?php

namespace App\Containers\AppSection\Authentication\Supports;

use App\Containers\AppSection\User\Enums\UserStatus;
use App\Containers\AppSection\User\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Passport\Bridge\RefreshTokenRepository;
use Laravel\Passport\Passport;

/** Passport does not look at the user when it refreshes a token: treat tokens of non-active users as revoked. */
final class ActiveUserRefreshTokenRepository extends RefreshTokenRepository
{
    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        return parent::isRefreshTokenRevoked($tokenId)
            || Passport::refreshToken()->newQuery()
                ->whereKey($tokenId)
                ->whereHas('accessToken', static fn (Builder $token): Builder => $token->whereNotIn(
                    'user_id',
                    User::query()->where('status', UserStatus::ACTIVE->value)->select('id'),
                ))
                ->exists();
    }
}
