<?php

namespace App\Containers\AppSection\Authentication\Tests\Functional\API;

use App\Containers\AppSection\Authentication\Data\Factories\ClientFactory;
use App\Containers\AppSection\Authentication\Tests\Functional\ApiTestCase;
use App\Containers\AppSection\User\Enums\UserStatus;
use App\Containers\AppSection\User\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;

#[CoversNothing]
final class AccountStatusTest extends ApiTestCase
{
    private const PASSWORD = 'youShallNotPass1!';

    protected function setUp(): void
    {
        parent::setUp();

        ClientFactory::webClient();
    }

    #[TestWith([UserStatus::PENDING])]
    #[TestWith([UserStatus::INACTIVE])]
    public function testOnlyActiveAccountsCanLogIn(UserStatus $status): void
    {
        $user = $this->makeUser(['status' => $status->value]);

        $response = $this->login($user);

        $this->assertContains($response->getStatusCode(), [400, 401]);
        $this->assertDatabaseCount('oauth_access_tokens', 0);
    }

    #[TestWith([UserStatus::PENDING])]
    #[TestWith([UserStatus::INACTIVE])]
    public function testOnlyActiveAccountsCanOpenAWebSession(UserStatus $status): void
    {
        $user = $this->makeUser(['status' => $status->value]);

        $this->post('/login', ['username' => $user->email, 'password' => self::PASSWORD]);
        $this->assertGuest('web');

        DB::table('users')->update(['status' => UserStatus::ACTIVE->value]);
        $this->post('/login', ['username' => $user->email, 'password' => self::PASSWORD]);
        $this->assertAuthenticatedAs($user, 'web');
    }

    #[TestWith([UserStatus::PENDING])]
    #[TestWith([UserStatus::INACTIVE])]
    public function testExistingTokensStopWorkingOnceTheAccountIsNotActive(UserStatus $status): void
    {
        $user = $this->makeUser();
        $tokens = $this->login($user)->assertOk()->json('data');
        $this->profile($tokens)->assertOk();

        // Written straight to the table: no model event helps here.
        DB::table('users')->where('id', $user->id)->update(['status' => $status->value]);

        $this->profile($tokens)->assertUnauthorized();
        $this->assertContains($this->refreshToken($tokens)->getStatusCode(), [400, 401]);
    }

    public function testDeactivatingAnAccountRevokesItsTokensForGood(): void
    {
        $user = $this->makeUser();
        $tokens = $this->login($user)->assertOk()->json('data');
        $admin = User::factory()->superAdmin()->createOne();

        $this->setStatus($admin, $user, UserStatus::INACTIVE);
        $this->setStatus($admin, $user, UserStatus::ACTIVE);

        $this->profile($tokens)->assertUnauthorized();
        $this->assertContains($this->refreshToken($tokens)->getStatusCode(), [400, 401]);
        $this->login($user)->assertOk();
    }

    #[TestWith(['PATCH', '/v1/users/%s'])]
    #[TestWith(['PATCH', '/v1/users/%s/password'])]
    public function testChangingOwnPasswordKeepsOnlyTheCurrentSession(string $method, string $uri): void
    {
        $user = $this->makeUser();
        $other = $this->login($user)->assertOk()->json('data');
        $current = $this->login($user)->assertOk()->json('data');

        app('auth')->forgetGuards();
        $this->withToken($current['access_token'])->json($method, sprintf($uri, $user->getHashedKey()), [
            'current_password' => self::PASSWORD,
            'new_password' => 'aBetterPassword2@',
            'new_password_confirmation' => 'aBetterPassword2@',
        ])->assertOk();

        $this->profile($other)->assertUnauthorized();
        $this->assertContains($this->refreshToken($other)->getStatusCode(), [400, 401]);
        $this->profile($current)->assertOk();
        $this->refreshToken($current)->assertOk();
    }

    public function testResettingThePasswordRevokesEveryToken(): void
    {
        $user = $this->makeUser();
        $tokens = $this->login($user)->assertOk()->json('data');

        $this->flushSessionState();
        $this->postJson('/v1/reset-password', [
            'email' => $user->email,
            'password' => 'aBetterPassword2@',
            'password_confirmation' => 'aBetterPassword2@',
            'token' => Password::createToken($user),
        ])->assertOk();

        $this->profile($tokens)->assertUnauthorized();
        $this->assertContains($this->refreshToken($tokens)->getStatusCode(), [400, 401]);
    }

    public function testUpdatingTheProfileKeepsTokens(): void
    {
        $user = $this->makeUser();
        $tokens = $this->login($user)->assertOk()->json('data');

        User::query()->findOrFail($user->id)->update(['name' => 'Another Name']);

        $this->profile($tokens)->assertOk();
        $this->refreshToken($tokens)->assertOk();
    }

    private function makeUser(array $attributes = []): User
    {
        return User::factory()->createOne(['password' => self::PASSWORD, ...$attributes]);
    }

    private function login(User $user): TestResponse
    {
        $this->flushSessionState();

        return $this->postJson('/v1/clients/web/login', [
            'username' => $user->email,
            'password' => self::PASSWORD,
        ]);
    }

    private function profile(array $tokens): TestResponse
    {
        $this->flushSessionState();

        return $this->withToken($tokens['access_token'])->getJson('/v1/profile');
    }

    private function refreshToken(array $tokens): TestResponse
    {
        $this->flushSessionState();

        return $this->postJson('/v1/clients/web/refresh', ['refresh_token' => $tokens['refresh_token']]);
    }

    private function setStatus(User $admin, User $user, UserStatus $status): void
    {
        $this->flushSessionState();
        $this->actingAs($admin, 'api')
            ->patchJson("/v1/users/{$user->getHashedKey()}", ['status' => $status->value])
            ->assertOk();
    }

    /** Every request must authenticate from scratch, as it does in production. */
    private function flushSessionState(): void
    {
        app('auth')->forgetGuards();
        $this->flushHeaders();
    }
}
