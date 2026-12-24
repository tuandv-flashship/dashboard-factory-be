<?php

namespace App\Containers\AppSection\Authentication\Providers;

use App\Ship\Parents\Providers\ServiceProvider as ParentServiceProvider;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Auth;
use Laravel\Passport\Guards\TokenGuard;
use App\Containers\AppSection\User\Enums\UserStatus;
use App\Containers\AppSection\User\Models\User;

final class AuthServiceProvider extends ParentServiceProvider
{
    public function boot(): void
    {
        Gate::before(static function ($user): bool|null {
            if ($user instanceof User && $user->isSuperAdmin()) {
                return true;
            }

            return null;
        });

        // Every guard and the password broker load users through this provider, so an account
        // that is not active can neither log in nor keep using a session or token it already has.
        // The driver keeps the name "eloquent" because Passport looks for that name.
        Auth::provider('eloquent', static function (Application $app, array $config): EloquentUserProvider {
            $provider = new EloquentUserProvider($app->make('hash'), $config['model']);

            return is_a($config['model'], User::class, true)
                ? $provider->withQuery(static fn (Builder $query): Builder => $query->where('status', UserStatus::ACTIVE->value))
                : $provider;
        });

        $method = function () {
            foreach (array_keys(config('auth.guards')) as $guard) {
                if (Auth::guard($guard)->check()) {
                    return $guard;
                }
            }

            return null;
        };
        /*
         * Get the current logged-in user guard.
         *
         * @return string|null
         */
        SessionGuard::macro('activeGuard', $method);
        TokenGuard::macro('activeGuard', $method);
    }
}
