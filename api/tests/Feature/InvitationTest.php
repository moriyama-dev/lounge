<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Invitation;
use App\Models\Notification;
use App\Models\Passkey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SoftwareAuthenticator;
use Tests\TestCase;

/**
 * 招待リンクからパスキーで参加する（パスワードは使わない）。
 * 仕様は /home/yoshi/CLAUDE.md の「ログイン（パスキー＋生体認証）の仕様」。
 */
class InvitationTest extends TestCase
{
    use RefreshDatabase;

    private SoftwareAuthenticator $device;

    private User $developer;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'webauthn.rp_id' => 'lounge.test',
            'webauthn.origins' => ['https://lounge.test'],
        ]);

        $this->device = new SoftwareAuthenticator;
        $this->developer = User::factory()->developer()->create();
        $this->company = Company::factory()->create(['name' => 'Acme']);
    }

    private function invite(?string $email = null): string
    {
        Sanctum::actingAs($this->developer);

        $token = $this->postJson("/companies/{$this->company->id}/invitations", ['email' => $email])
            ->assertCreated()
            ->json('token');

        // 以降は未ログインの訪問者として（Sanctum::actingAs が既定のガードを切り替えるので戻す）。
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->defaultHeaders = [];

        return $token;
    }

    private function startPasskey(string $token, string $email = 'new@client.test', string $name = 'New Client'): TestResponse
    {
        return $this->postJson("/invitations/{$token}/passkey/options", ['name' => $name, 'email' => $email]);
    }

    private function accept(string $token, array $options, array $override = []): TestResponse
    {
        return $this->postJson("/invitations/{$token}/accept", [
            'ceremony' => $options['ceremony'],
            'credential' => $this->device->create($options['publicKey'], $override),
        ]);
    }

    private function join(string $token, string $email = 'new@client.test'): TestResponse
    {
        return $this->accept($token, $this->startPasskey($token, $email)->assertOk()->json());
    }

    // ------------------------------------------------------------ 発行

    public function test_the_link_token_is_returned_once_and_stored_only_as_a_hash(): void
    {
        $token = $this->invite();

        $invitation = Invitation::sole();
        $this->assertSame(hash('sha256', $token), $invitation->token_hash);
        $this->assertFalse(DB::table('invitations')->where('token_hash', $token)->exists());

        Sanctum::actingAs($this->developer);
        $this->getJson('/invitations')->assertOk()->assertJsonMissingPath('0.token');
        $this->getJson("/companies/{$this->company->id}/invitations")->assertJsonMissingPath('0.token');
        $this->getJson("/companies/{$this->company->id}")->assertJsonMissingPath('invitations.0.token');
    }

    public function test_an_invitation_expires_after_72_hours(): void
    {
        $token = $this->invite();

        $this->travel(71)->hours();
        $this->getJson("/invitations/{$token}")->assertOk()->assertJsonPath('company.name', 'Acme');

        $this->travel(2)->hours();
        $this->getJson("/invitations/{$token}")->assertStatus(410);
        $this->startPasskey($token)->assertStatus(410);
    }

    public function test_an_unknown_token_is_not_found(): void
    {
        $this->getJson('/invitations/'.str_repeat('x', 64))->assertNotFound();
    }

    public function test_only_developers_can_issue_invitations(): void
    {
        Sanctum::actingAs(User::factory()->client()->create());

        $this->postJson("/companies/{$this->company->id}/invitations", [])->assertForbidden();
    }

    // ------------------------------------------------------------ 参加

    public function test_a_new_client_joins_with_a_passkey_and_can_sign_in_with_it(): void
    {
        $token = $this->invite();

        $authToken = $this->join($token)
            ->assertCreated()
            ->assertJsonPath('user.email', 'new@client.test')
            ->assertJsonPath('user.role', 'client')
            ->json('token');

        $user = User::where('email', 'new@client.test')->sole();
        $this->assertTrue($user->companies->contains($this->company));
        $this->assertSame(1, $user->passkeys()->count());
        $this->assertNotNull(Invitation::sole()->accepted_at);

        // 発行されたトークンでそのまま使える。
        $this->withToken($authToken)->getJson('/auth/me')->assertOk()->assertJsonPath('data.id', $user->id);

        // 次回はパスキーでログインできる。
        $this->app['auth']->forgetGuards();
        $this->defaultHeaders = [];
        $login = $this->postJson('/auth/passkey/options')->json();
        $this->postJson('/auth/passkey', [
            'ceremony' => $login['ceremony'],
            'credential' => $this->device->get($login['publicKey']),
        ])->assertOk()->assertJsonPath('user.id', $user->id);
    }

    public function test_the_new_client_cannot_sign_in_with_a_password(): void
    {
        $this->join($this->invite())->assertCreated();

        // パスワードは誰も知らない乱数。よくある値で入れないことだけ確かめる。
        $this->postJson('/auth/login', ['email' => 'new@client.test', 'password' => ''])->assertStatus(422);
        $this->postJson('/auth/login', ['email' => 'new@client.test', 'password' => 'password'])->assertUnauthorized();
    }

    public function test_developers_are_notified_when_someone_joins(): void
    {
        $this->join($this->invite())->assertCreated();

        $notification = Notification::where('user_id', $this->developer->id)->sole();
        $this->assertSame('invitation_accepted', $notification->type);
        $this->assertSame('Acme', $notification->data['company_name']);
        $this->assertSame('new@client.test', $notification->data['email']);
    }

    public function test_an_invitation_can_be_used_only_once(): void
    {
        $token = $this->invite();
        $this->join($token)->assertCreated();

        $this->getJson("/invitations/{$token}")->assertStatus(409);
        $this->startPasskey($token, 'second@client.test')->assertStatus(409);
        $this->assertSame(0, User::where('email', 'second@client.test')->count());
    }

    public function test_two_open_ceremonies_for_one_invitation_create_only_one_user(): void
    {
        $token = $this->invite();

        // 同じリンクを2台で同時に開き、両方が options まで進んだ。
        $first = $this->startPasskey($token, 'a@client.test')->json();
        $second = $this->startPasskey($token, 'b@client.test')->json();

        $this->accept($token, $first)->assertCreated();
        $this->accept($token, $second)->assertStatus(409);

        $this->assertSame(1, User::where('role', 'client')->count());
        $this->assertSame(1, Passkey::count());
    }

    public function test_a_ceremony_is_single_use(): void
    {
        $token = $this->invite();
        $options = $this->startPasskey($token)->json();

        $this->accept($token, $options, ['origin' => 'https://evil.example'])->assertStatus(422);
        // 失敗しても同じ ceremony はもう使えない（やり直しは options から）。
        $this->accept($token, $options)->assertStatus(422);

        $this->assertNull(Invitation::sole()->accepted_at);
        $this->assertSame(0, User::where('role', 'client')->count());
    }

    public function test_a_ceremony_for_one_invitation_cannot_be_used_on_another(): void
    {
        $tokenA = $this->invite();
        $tokenB = $this->invite();

        $options = $this->startPasskey($tokenA)->json();
        $this->accept($tokenB, $options)->assertStatus(422);

        $this->assertSame(0, User::where('role', 'client')->count());
    }

    public function test_a_tampered_passkey_does_not_create_an_account(): void
    {
        $token = $this->invite();

        $this->accept($token, $this->startPasskey($token)->json(), ['rpId' => 'evil.example'])->assertStatus(422);

        $this->assertNull(Invitation::sole()->accepted_at);
        $this->assertSame(0, User::where('role', 'client')->count());
    }

    public function test_an_addressed_invitation_only_accepts_that_email(): void
    {
        $token = $this->invite('Owner@Client.test');

        $this->startPasskey($token, 'forwarded@elsewhere.test')->assertStatus(422)->assertJsonValidationErrors('email');
        $this->startPasskey($token, ' owner@client.test ')->assertOk();
    }

    public function test_an_email_that_is_already_registered_is_rejected_up_front(): void
    {
        User::factory()->client()->create(['email' => 'taken@client.test']);
        $token = $this->invite();

        $this->startPasskey($token, 'taken@client.test')->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_an_email_taken_between_the_two_steps_leaves_the_invitation_unused(): void
    {
        $token = $this->invite();
        $options = $this->startPasskey($token, 'race@client.test')->json();

        User::factory()->client()->create(['email' => 'race@client.test']);

        $this->accept($token, $options)->assertStatus(422);
        $this->assertNull(Invitation::sole()->accepted_at);
    }

    public function test_the_registration_options_require_a_discoverable_verified_key(): void
    {
        $this->startPasskey($this->invite())
            ->assertOk()
            ->assertJsonPath('publicKey.user.name', 'new@client.test')
            ->assertJsonPath('publicKey.user.displayName', 'New Client')
            ->assertJsonPath('publicKey.authenticatorSelection.residentKey', 'required')
            ->assertJsonPath('publicKey.authenticatorSelection.userVerification', 'required');
    }

    public function test_a_cancelled_invitation_can_no_longer_be_used(): void
    {
        $token = $this->invite();

        Sanctum::actingAs($this->developer);
        $this->deleteJson('/invitations/'.Invitation::sole()->id)->assertNoContent();
        $this->app['auth']->forgetGuards();

        $this->getJson("/invitations/{$token}")->assertNotFound();
    }

    // ------------------------------------------------------------ 顧客のパスキーの管理（developer）

    public function test_a_developer_sees_a_clients_passkeys_and_can_revoke_one(): void
    {
        $authToken = $this->join($this->invite())->json('token');
        $client = User::where('email', 'new@client.test')->sole();
        $passkey = $client->passkeys()->sole();

        Sanctum::actingAs($this->developer);
        $this->getJson('/clients')->assertJsonPath('0.passkeys_count', 1);
        $this->getJson("/clients/{$client->id}/passkeys")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonMissingPath('data.0.data');

        $this->deleteJson("/clients/{$client->id}/passkeys/{$passkey->id}")->assertNoContent();
        $this->assertSame(0, Passkey::count());

        // 取り消したら、そのパスキーで入っていたセッションも終わる。
        $this->app['auth']->forgetGuards();
        $this->withToken($authToken)->getJson('/auth/me')->assertUnauthorized();
    }

    public function test_a_passkey_cannot_be_revoked_through_another_client(): void
    {
        $this->join($this->invite())->assertCreated();
        $passkey = Passkey::sole();
        $other = User::factory()->client()->create();

        Sanctum::actingAs($this->developer);
        $this->deleteJson("/clients/{$other->id}/passkeys/{$passkey->id}")->assertNotFound();
        $this->assertSame(1, Passkey::count());
    }

    public function test_clients_cannot_manage_other_clients_passkeys(): void
    {
        $this->join($this->invite())->assertCreated();
        $client = User::where('email', 'new@client.test')->sole();

        Sanctum::actingAs(User::factory()->client()->create());
        $this->getJson("/clients/{$client->id}/passkeys")->assertForbidden();
        $this->deleteJson("/clients/{$client->id}/passkeys/".Passkey::sole()->id)->assertForbidden();
    }
}
