<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\PasskeyLink;
use App\Models\User;
use App\Services\PasskeyRecovery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SoftwareAuthenticator;
use Tests\TestCase;

/**
 * パスキー追加リンク（復旧）。どの端末でも入れなくなった人の既存のアカウントにパスキーを足す。
 * 仕様は /home/yoshi/CLAUDE.md の「ログイン（パスキー＋生体認証）の仕様」の「復旧」。
 */
class PasskeyLinkTest extends TestCase
{
    use RefreshDatabase;

    private SoftwareAuthenticator $oldPhone;

    private SoftwareAuthenticator $newPhone;

    private User $developer;

    private User $client;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'webauthn.rp_id' => 'lounge.test',
            'webauthn.origins' => ['https://lounge.test'],
        ]);

        $this->oldPhone = new SoftwareAuthenticator;
        $this->newPhone = new SoftwareAuthenticator;
        $this->developer = User::factory()->developer()->create();
        $this->client = User::factory()->client()->create(['email' => 'client@acme.test']);
    }

    private function asGuest(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->defaultHeaders = [];
    }

    private function registerOn(SoftwareAuthenticator $device, User $user): void
    {
        Sanctum::actingAs($user);
        $options = $this->postJson('/passkeys/options')->assertOk()->json();
        $this->postJson('/passkeys', [
            'ceremony' => $options['ceremony'],
            'credential' => $device->create($options['publicKey']),
        ])->assertCreated();
        $this->asGuest();
    }

    private function issue(?User $for = null, bool $revoke = false): string
    {
        Sanctum::actingAs($this->developer);
        $token = $this->postJson('/clients/'.($for ?? $this->client)->id.'/passkey-links', ['revoke_existing' => $revoke])
            ->assertCreated()
            ->json('token');
        $this->asGuest();

        return $token;
    }

    private function startPasskey(string $token): array
    {
        return $this->postJson("/passkey-links/{$token}/options")->assertOk()->json();
    }

    private function redeem(string $token, ?array $options = null, ?SoftwareAuthenticator $device = null): TestResponse
    {
        $options ??= $this->startPasskey($token);

        return $this->postJson("/passkey-links/{$token}", [
            'ceremony' => $options['ceremony'],
            'credential' => ($device ?? $this->newPhone)->create($options['publicKey']),
        ]);
    }

    private function loginWith(SoftwareAuthenticator $device): TestResponse
    {
        $this->asGuest();
        $options = $this->postJson('/auth/passkey/options')->assertOk()->json();

        return $this->postJson('/auth/passkey', [
            'ceremony' => $options['ceremony'],
            'credential' => $device->get($options['publicKey']),
        ]);
    }

    // ------------------------------------------------------------ 発行

    public function test_the_link_is_shown_once_stored_as_a_hash_and_expires_in_72_hours(): void
    {
        $token = $this->issue();

        $link = PasskeyLink::sole();
        $this->assertSame(hash('sha256', $token), $link->token_hash);
        $this->assertFalse(DB::table('passkey_links')->where('token_hash', $token)->exists());
        $this->assertEqualsWithDelta(now()->addHours(72)->timestamp, $link->expires_at->timestamp, 5);

        // 一覧には期限だけが出て、リンクは出ない。
        Sanctum::actingAs($this->developer);
        $this->getJson("/clients/{$this->client->id}/passkeys")
            ->assertOk()
            ->assertJsonPath('pending_link.id', $link->id)
            ->assertJsonMissingPath('pending_link.token')
            ->assertJsonMissingPath('pending_link.token_hash');
    }

    public function test_issuing_a_new_link_invalidates_the_previous_one(): void
    {
        $first = $this->issue();
        $second = $this->issue();

        $this->getJson("/passkey-links/{$first}")->assertNotFound();
        $this->getJson("/passkey-links/{$second}")->assertOk()->assertJsonPath('email', 'client@acme.test');
    }

    public function test_the_developer_can_cancel_an_unused_link(): void
    {
        $token = $this->issue();

        Sanctum::actingAs($this->developer);
        $this->deleteJson("/clients/{$this->client->id}/passkey-links")->assertNoContent();
        $this->asGuest();

        $this->getJson("/passkey-links/{$token}")->assertNotFound();
    }

    public function test_only_developers_issue_links_and_only_for_clients(): void
    {
        Sanctum::actingAs($this->client);
        $this->postJson("/clients/{$this->client->id}/passkey-links")->assertForbidden();

        $other = User::factory()->developer()->create();
        Sanctum::actingAs($this->developer);
        // developer 本人の復旧は管理画面ではなく artisan で（乗っ取った developer が別の developer を奪えないように）。
        $this->postJson("/clients/{$other->id}/passkey-links")->assertNotFound();
        $this->assertSame(0, PasskeyLink::count());
    }

    // ------------------------------------------------------------ 使う

    public function test_the_link_adds_a_passkey_to_the_existing_account(): void
    {
        $this->registerOn($this->oldPhone, $this->client);
        $token = $this->issue();
        $usersBefore = User::count();

        $this->getJson("/passkey-links/{$token}")->assertOk()->assertJsonPath('name', $this->client->name);

        $options = $this->startPasskey($token);
        // 既に登録済みのパスキーは、同じ端末に二重に作らせない。
        $this->assertCount(1, $options['publicKey']['excludeCredentials']);
        // 端末に保存されるユーザー識別子は、今のアカウントのもの（新しいアカウントを作らない）。
        $this->assertSame($this->client->fresh()->webauthn_id, $options['publicKey']['user']['id']);

        $this->redeem($token, $options)
            ->assertCreated()
            ->assertJsonPath('user.id', $this->client->id)
            ->assertJsonPath('user.email', 'client@acme.test')
            ->assertJsonStructure(['token']);

        $this->assertSame(2, $this->client->passkeys()->count());
        $this->assertSame($usersBefore, User::count());

        // 新しい端末で、いつも通りにログインできる。
        $this->loginWith($this->newPhone)->assertOk()->assertJsonPath('user.id', $this->client->id);
    }

    public function test_the_link_works_only_once(): void
    {
        $token = $this->issue();
        $this->redeem($token)->assertCreated();

        $this->getJson("/passkey-links/{$token}")->assertStatus(409);
        $this->postJson("/passkey-links/{$token}/options")->assertStatus(409);
        $this->assertSame(1, $this->client->passkeys()->count());
    }

    public function test_two_ceremonies_on_the_same_link_add_only_one_passkey(): void
    {
        $token = $this->issue();
        $a = $this->startPasskey($token);
        $b = $this->startPasskey($token);

        $this->redeem($token, $a, $this->newPhone)->assertCreated();
        $this->redeem($token, $b, new SoftwareAuthenticator)->assertStatus(409);

        $this->assertSame(1, $this->client->passkeys()->count());
    }

    public function test_a_race_after_verification_adds_only_one_passkey(): void
    {
        $token = $this->issue();
        $options = $this->startPasskey($token);

        $link = PasskeyLink::sole();
        $credential = $this->newPhone->create($options['publicKey']);

        // 検証の後・一度きりの判定の前に、別の要求がリンクを使い切った状態（$link は古いまま）。
        PasskeyLink::query()->update(['used_at' => now()]);

        $result = app(PasskeyRecovery::class)->redeem($link, $options['ceremony'], $credential, null);

        $this->assertNull($result);
        $this->assertSame(0, $this->client->passkeys()->count());
    }

    public function test_an_expired_link_is_refused(): void
    {
        $token = $this->issue();
        $this->travel(73)->hours();

        $this->getJson("/passkey-links/{$token}")->assertStatus(410);
        $this->postJson("/passkey-links/{$token}/options")->assertStatus(410);
    }

    public function test_a_ceremony_from_another_link_or_another_flow_is_refused(): void
    {
        $other = User::factory()->client()->create();
        $mine = $this->issue();
        $theirs = $this->issue($other);

        // 別の人のリンクで作った ceremony を、自分のリンクで使う。
        $this->redeem($mine, $this->startPasskey($theirs))->assertStatus(422);

        // ログイン中の本人の「パスキーを追加」で作った ceremony を、リンクで使う。
        Sanctum::actingAs($this->client);
        $own = $this->postJson('/passkeys/options')->assertOk()->json();
        $this->asGuest();
        $this->redeem($mine, $own)->assertStatus(422);

        $this->assertSame(0, $this->client->passkeys()->count());
        $this->assertSame(0, $other->passkeys()->count());
    }

    public function test_a_tampered_registration_is_refused_and_the_link_stays_usable(): void
    {
        $token = $this->issue();
        $options = $this->startPasskey($token);

        $this->postJson("/passkey-links/{$token}", [
            'ceremony' => $options['ceremony'],
            'credential' => $this->newPhone->create($options['publicKey'], ['origin' => 'https://evil.test']),
        ])->assertStatus(422);

        $this->assertNull(PasskeyLink::sole()->used_at);
        $this->redeem($token)->assertCreated();
    }

    public function test_developers_are_notified_when_a_link_is_used(): void
    {
        $token = $this->issue();
        $this->redeem($token)->assertCreated();

        $notice = Notification::where('user_id', $this->developer->id)->where('type', 'passkey_link_used')->sole();
        $this->assertSame($this->client->id, $notice->data['client_id']);
        $this->assertSame('client@acme.test', $notice->data['email']);
    }

    // ------------------------------------------------------------ 紛失・盗難

    public function test_revoking_on_issue_removes_passkeys_and_sessions_right_away(): void
    {
        $this->registerOn($this->oldPhone, $this->client);
        $session = $this->client->createToken('passkey')->plainTextToken;

        $token = $this->issue(revoke: true);

        // リンクが使われる前から、なくした端末では入れない。
        $this->assertSame(0, $this->client->passkeys()->count());
        $this->assertSame(0, $this->client->tokens()->count());
        $this->withToken($session)->getJson('/auth/me')->assertUnauthorized();
        $this->loginWith($this->oldPhone)->assertUnauthorized();

        $this->asGuest();
        $this->redeem($token)->assertCreated();
        $this->loginWith($this->newPhone)->assertOk()->assertJsonPath('user.id', $this->client->id);
    }

    // ------------------------------------------------------------ artisan（developer の非常口）

    public function test_the_artisan_command_issues_a_short_link_for_the_developer(): void
    {
        $this->artisan('passkey:link', ['email' => strtoupper($this->developer->email)])
            ->expectsOutputToContain('/passkey-link/')
            ->assertSuccessful();

        $link = PasskeyLink::sole();
        $this->assertSame($this->developer->id, $link->user_id);
        $this->assertNull($link->created_by);
        $this->assertEqualsWithDelta(now()->addHour()->timestamp, $link->expires_at->timestamp, 5);
    }

    public function test_the_artisan_link_works_and_revoke_asks_first(): void
    {
        $this->registerOn($this->oldPhone, $this->developer);

        $this->artisan('passkey:link', ['email' => $this->developer->email, '--revoke' => true])
            ->expectsConfirmation("Remove all 1 passkey(s) of {$this->developer->email} and end their sessions?", 'no')
            ->assertFailed();
        $this->assertSame(0, PasskeyLink::count());
        $this->assertSame(1, $this->developer->passkeys()->count());

        // 発行したリンクを開いて使う（コマンドの出力から取るのは難しいので、同じ処理で作る）。
        [, $token] = app(PasskeyRecovery::class)->issue($this->developer, null, 60, true);
        $this->assertSame(0, $this->developer->passkeys()->count());

        $this->redeem($token)->assertCreated()->assertJsonPath('user.role', 'developer');
        $this->loginWith($this->newPhone)->assertOk()->assertJsonPath('user.id', $this->developer->id);
    }

    public function test_the_artisan_command_rejects_unknown_addresses(): void
    {
        $this->artisan('passkey:link', ['email' => 'nobody@nowhere.test'])->assertFailed();
        $this->assertSame(0, PasskeyLink::count());
    }

    // ------------------------------------------------------------ 本人が自分で発行（パスキー画面の「別の端末を追加」）

    private function issueOwn(User $user): TestResponse
    {
        $this->asGuest();

        return $this->withToken($user->createToken('passkey')->plainTextToken)->postJson('/passkeys/link');
    }

    public function test_a_signed_in_user_can_issue_a_ten_minute_link_for_their_own_other_device(): void
    {
        $this->registerOn($this->oldPhone, $this->client);

        $res = $this->issueOwn($this->client)->assertCreated();
        $this->assertStringContainsString('/passkey-link/', $res->json('url'));
        $this->assertArrayNotHasKey('token_hash', $res->json());

        $link = PasskeyLink::sole();
        $this->assertSame($this->client->id, $link->user_id);
        $this->assertSame($this->client->id, $link->created_by);
        $this->assertTrue($link->isSelfIssued());
        $this->assertEqualsWithDelta(now()->addMinutes(10)->timestamp, $link->expires_at->timestamp, 5);
        $this->assertSame(PasskeyLink::hashToken(basename($res->json('url'))), $link->token_hash);

        // スマホで開いて作ると、そのスマホでもログインできる。
        $token = basename($res->json('url'));
        $this->asGuest();
        $this->redeem($token)->assertCreated()->assertJsonPath('user.id', $this->client->id);
        $this->loginWith($this->newPhone)->assertOk()->assertJsonPath('user.id', $this->client->id);
        $this->assertSame(2, $this->client->passkeys()->count());

        // ふつうの追加と同じく、本人と developer に知らせる。
        $this->assertTrue(Notification::where('user_id', $this->client->id)->where('type', 'own_passkey_added')->exists());
        $this->assertTrue(Notification::where('user_id', $this->developer->id)->where('type', 'passkey_added')->exists());
        $this->assertFalse(Notification::where('type', 'passkey_link_used')->exists());
    }

    public function test_the_own_link_expires_after_ten_minutes(): void
    {
        $token = basename($this->issueOwn($this->client)->assertCreated()->json('url'));
        $this->asGuest();

        $this->travel(11)->minutes();
        $this->getJson("/passkey-links/{$token}")->assertStatus(410);
    }

    public function test_issuing_an_own_link_needs_a_recent_sign_in_or_reauth(): void
    {
        $this->registerOn($this->oldPhone, $this->client);
        $this->asGuest();
        $bearer = $this->client->createToken('passkey')->plainTextToken;

        $this->travel(11)->minutes();
        $this->withToken($bearer)->postJson('/passkeys/link')
            ->assertForbidden()->assertJson(['reauth_required' => true, 'method' => 'passkey']);
        $this->assertSame(0, PasskeyLink::count());

        $options = $this->withToken($bearer)->postJson('/auth/reauth/options')->assertOk()->json();
        $this->withToken($bearer)->postJson('/auth/reauth', [
            'ceremony' => $options['ceremony'],
            'credential' => $this->oldPhone->get($options['publicKey']),
        ])->assertOk();
        $this->withToken($bearer)->postJson('/passkeys/link')->assertCreated();
    }

    public function test_an_own_link_can_be_cancelled_and_guests_cannot_issue_one(): void
    {
        $token = basename($this->issueOwn($this->client)->assertCreated()->json('url'));

        $this->deleteJson('/passkeys/link')->assertNoContent();
        $this->asGuest();
        $this->getJson("/passkey-links/{$token}")->assertNotFound();

        $this->postJson('/passkeys/link')->assertUnauthorized();
        $this->deleteJson('/passkeys/link')->assertUnauthorized();
    }

    public function test_a_developer_can_issue_an_own_link_too(): void
    {
        $token = basename($this->issueOwn($this->developer)->assertCreated()->json('url'));
        $this->asGuest();

        $this->redeem($token)->assertCreated()->assertJsonPath('user.role', 'developer');
    }
}
