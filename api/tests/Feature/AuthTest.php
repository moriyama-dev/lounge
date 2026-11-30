<?php

namespace Tests\Feature;

use App\Models\PersonalAccessToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_returns_a_token_and_the_user(): void
    {
        config(['auth.client_password_login' => true]);
        $user = User::factory()->client()->create([
            'email' => 'client@example.com',
            'password' => 'password',
        ]);

        $response = $this->postJson('/auth/login', [
            'email' => 'client@example.com',
            'password' => 'password',
        ]);

        $response->assertOk()
            ->assertJsonStructure(['token', 'user' => ['id', 'name', 'email', 'role']])
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.role', 'client');

        $this->assertNotEmpty($response->json('token'));
    }

    public function test_login_fails_with_a_wrong_password(): void
    {
        User::factory()->create([
            'email' => 'client@example.com',
            'password' => 'password',
        ]);

        $this->postJson('/auth/login', [
            'email' => 'client@example.com',
            'password' => 'not-the-password',
        ])->assertStatus(401)
            ->assertJsonPath('message', 'Invalid credentials');
    }

    public function test_login_validates_its_input(): void
    {
        $this->postJson('/auth/login', ['email' => 'not-an-email'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_the_password_is_never_returned(): void
    {
        User::factory()->developer()->create([
            'email' => 'client@example.com',
            'password' => 'password',
        ]);

        $response = $this->postJson('/auth/login', [
            'email' => 'client@example.com',
            'password' => 'password',
        ]);

        $this->assertArrayNotHasKey('password', $response->json('user'));
    }

    // ------------------------------------------------------------ client はパスキーだけ（ログイン仕様）

    public function test_a_client_cannot_sign_in_with_a_password_by_default(): void
    {
        User::factory()->client()->create(['email' => 'client@example.com', 'password' => 'password']);

        $this->postJson('/auth/login', ['email' => 'client@example.com', 'password' => 'password'])
            ->assertStatus(403)
            ->assertJsonPath('passkey_required', true)
            ->assertJsonMissingPath('token');

        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_a_wrong_password_for_a_client_is_still_just_wrong(): void
    {
        User::factory()->client()->create(['email' => 'client@example.com', 'password' => 'password']);

        $this->postJson('/auth/login', ['email' => 'client@example.com', 'password' => 'nope'])
            ->assertStatus(401)
            ->assertJsonMissingPath('passkey_required');
    }

    public function test_the_demo_keeps_client_password_login(): void
    {
        config(['demo.enabled' => true]);
        User::factory()->client()->create(['email' => 'client@example.com', 'password' => 'password']);

        $this->postJson('/auth/login', ['email' => 'client@example.com', 'password' => 'password'])
            ->assertOk()
            ->assertJsonStructure(['token']);
    }

    public function test_developers_keep_password_login(): void
    {
        User::factory()->developer()->create(['email' => 'dev@example.com', 'password' => 'password']);

        $this->postJson('/auth/login', ['email' => 'dev@example.com', 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('user.role', 'developer');
    }

    public function test_the_login_screen_can_ask_whether_clients_may_use_a_password(): void
    {
        $this->getJson('/auth/methods')->assertOk()->assertExactJson(['client_password' => false]);

        config(['auth.client_password_login' => true]);
        $this->getJson('/auth/methods')->assertOk()->assertExactJson(['client_password' => true]);

        config(['auth.client_password_login' => false, 'demo.enabled' => true]);
        $this->getJson('/auth/methods')->assertOk()->assertExactJson(['client_password' => true]);
    }

    public function test_me_requires_authentication(): void
    {
        $this->getJson('/auth/me')->assertStatus(401);
    }

    public function test_me_returns_the_authenticated_user(): void
    {
        $user = User::factory()->developer()->create();

        $this->actingAs($user, 'sanctum')
            ->getJson('/auth/me')
            ->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.role', 'developer');
    }
}
