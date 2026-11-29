<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ログイン状態は使うたびに延び、使われないまま 30 日で切れる。使い続けても発行から 365 日が上限。
 */
class SessionTokenTest extends TestCase
{
    use RefreshDatabase;

    private function me(string $token)
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->getJson('/auth/me');
    }

    public function test_a_new_token_expires_after_30_idle_days(): void
    {
        $user = User::factory()->client()->create();
        $token = $user->createToken('passkey')->plainTextToken;

        $this->assertEqualsWithDelta(now()->addDays(30)->timestamp, $user->tokens()->sole()->expires_at->timestamp, 5);

        $this->travel(31)->days();
        $this->me($token)->assertUnauthorized();
    }

    public function test_each_use_pushes_the_deadline_forward(): void
    {
        $user = User::factory()->client()->create();
        $token = $user->createToken('passkey')->plainTextToken;

        // 20 日ごとに使えば、30 日を過ぎても入ったまま。
        foreach (range(1, 4) as $_) {
            $this->travel(20)->days();
            $this->me($token)->assertOk();
        }

        $this->assertEqualsWithDelta(now()->addDays(30)->timestamp, $user->tokens()->sole()->expires_at->timestamp, 5);
    }

    public function test_an_expired_token_is_not_revived(): void
    {
        $user = User::factory()->client()->create();
        $token = $user->createToken('passkey')->plainTextToken;

        $this->travel(31)->days();
        $this->me($token)->assertUnauthorized();
        $this->travelBack();
        $this->travel(31)->days();
        $this->me($token)->assertUnauthorized();
    }

    public function test_even_a_token_in_daily_use_ends_after_365_days(): void
    {
        $user = User::factory()->client()->create();
        $token = $user->createToken('passkey')->plainTextToken;

        foreach (range(1, 18) as $_) {
            $this->travel(20)->days();
            $this->me($token)->assertOk();
        }

        $this->travel(6)->days(); // 発行から 366 日
        $this->me($token)->assertUnauthorized();
    }
}
