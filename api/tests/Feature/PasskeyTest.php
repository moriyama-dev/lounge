<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\Passkey;
use App\Models\PasskeyLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SoftwareAuthenticator;
use Tests\TestCase;

/**
 * パスキー（WebAuthn）での登録とログイン。
 * 仕様は /home/yoshi/CLAUDE.md の「ログイン（パスキー＋生体認証）の仕様」。
 *
 * SoftwareAuthenticator は本物の鍵で署名するので、ここでの合格・不合格は
 * ライブラリの実際の検証（署名・challenge・接続元・ドメイン・生体認証の有無）を通っている。
 */
class PasskeyTest extends TestCase
{
    use RefreshDatabase;

    private SoftwareAuthenticator $device;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'webauthn.rp_id' => 'lounge.test',
            'webauthn.origins' => ['https://lounge.test'],
        ]);

        $this->device = new SoftwareAuthenticator;
    }

    /** ログイン中の本人として、この端末にパスキーを登録する。 */
    private function register(User $user, array $override = []): TestResponse
    {
        Sanctum::actingAs($user);

        $options = $this->postJson('/passkeys/options')->assertOk()->json();

        return $this->postJson('/passkeys', [
            'ceremony' => $options['ceremony'],
            'credential' => $this->device->create($options['publicKey'], $override),
        ]);
    }

    private function loginOptions(): array
    {
        $this->app['auth']->forgetGuards();

        return $this->withoutToken()->postJson('/auth/passkey/options')->assertOk()->json();
    }

    private function login(array $override = [], ?array $options = null): TestResponse
    {
        $options ??= $this->loginOptions();

        return $this->postJson('/auth/passkey', [
            'ceremony' => $options['ceremony'],
            'credential' => $this->device->get($options['publicKey'], override: $override),
        ]);
    }

    // ------------------------------------------------------------ 登録

    public function test_a_signed_in_user_can_register_a_passkey(): void
    {
        $user = User::factory()->developer()->create();

        $this->register($user)
            ->assertCreated()
            ->assertJsonPath('data.synced', true)
            ->assertJsonMissingPath('data.credential_id');

        $this->assertSame(1, $user->passkeys()->count());
        $this->assertNotNull($user->fresh()->webauthn_id);
    }

    public function test_registration_options_ask_for_a_discoverable_key_and_user_verification(): void
    {
        Sanctum::actingAs(User::factory()->client()->create(['email' => 'c@example.com']));

        $this->postJson('/passkeys/options')->assertOk()
            ->assertJsonPath('publicKey.rp.id', 'lounge.test')
            ->assertJsonPath('publicKey.authenticatorSelection.residentKey', 'required')
            ->assertJsonPath('publicKey.authenticatorSelection.userVerification', 'required')
            ->assertJsonPath('publicKey.attestation', 'none')
            ->assertJsonPath('publicKey.user.name', 'c@example.com');
    }

    public function test_the_user_handle_is_random_and_stable_for_one_user(): void
    {
        $user = User::factory()->developer()->create();
        Sanctum::actingAs($user);

        $first = $this->postJson('/passkeys/options')->json('publicKey.user.id');
        $second = $this->postJson('/passkeys/options')->json('publicKey.user.id');

        $this->assertSame($first, $second);
        // 32 バイトの乱数（メールや連番ではない）で、別のユーザーとは違う値。
        $this->assertSame(32, strlen(base64_decode(strtr($first, '-_', '+/'))));
        $this->assertStringNotContainsString($user->email, base64_decode(strtr($first, '-_', '+/')));

        Sanctum::actingAs(User::factory()->developer()->create());
        $this->assertNotSame($first, $this->postJson('/passkeys/options')->json('publicKey.user.id'));
    }

    public function test_already_registered_passkeys_are_excluded(): void
    {
        $user = User::factory()->developer()->create();
        $this->register($user)->assertCreated();

        $this->postJson('/passkeys/options')
            ->assertJsonCount(1, 'publicKey.excludeCredentials');
    }

    public function test_registration_from_another_origin_is_rejected(): void
    {
        $user = User::factory()->developer()->create();

        $this->register($user, ['origin' => 'https://evil.example'])->assertStatus(422);
        $this->assertSame(0, Passkey::count());
    }

    public function test_registration_for_another_domain_is_rejected(): void
    {
        $user = User::factory()->developer()->create();

        $this->register($user, ['rpId' => 'evil.example'])->assertStatus(422);
        $this->assertSame(0, Passkey::count());
    }

    public function test_registration_with_a_different_challenge_is_rejected(): void
    {
        $user = User::factory()->developer()->create();

        $this->register($user, ['challenge' => 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'])->assertStatus(422);
        $this->assertSame(0, Passkey::count());
    }

    public function test_a_registration_ceremony_cannot_be_used_by_another_user(): void
    {
        $alice = User::factory()->client()->create();
        $mallory = User::factory()->client()->create();

        Sanctum::actingAs($alice);
        $options = $this->postJson('/passkeys/options')->json();

        // Alice 宛ての challenge を Mallory が自分のログインで使っても登録されない。
        Sanctum::actingAs($mallory);
        $this->postJson('/passkeys', [
            'ceremony' => $options['ceremony'],
            'credential' => $this->device->create($options['publicKey']),
        ])->assertStatus(422);

        $this->assertSame(0, Passkey::count());
    }

    public function test_registration_requires_sign_in(): void
    {
        $this->postJson('/passkeys/options')->assertUnauthorized();
        $this->postJson('/passkeys', ['ceremony' => 'x', 'credential' => ['id' => 'x']])->assertUnauthorized();
    }

    public function test_the_default_name_comes_from_the_device(): void
    {
        $user = User::factory()->developer()->create();
        $this->withHeader('User-Agent', 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1');

        $this->register($user)->assertCreated()->assertJsonPath('data.name', 'iPhone (Safari)');
    }

    // ------------------------------------------------------------ ログイン

    public function test_a_registered_passkey_signs_the_user_in(): void
    {
        $user = User::factory()->client()->create();
        $this->register($user)->assertCreated();

        $token = $this->login()
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->json('token');

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/auth/me')
            ->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.has_passkey', true);

        $passkey = $user->passkeys()->first();
        $this->assertNotNull($passkey->last_used_at);
    }

    public function test_login_options_do_not_name_any_account(): void
    {
        $this->loginOptions();

        $options = $this->loginOptions();
        $this->assertSame([], $options['publicKey']['allowCredentials'] ?? []);
        $this->assertSame('required', $options['publicKey']['userVerification']);
        $this->assertSame('lounge.test', $options['publicKey']['rpId']);
    }

    public function test_a_tampered_signature_is_rejected(): void
    {
        $this->register(User::factory()->client()->create())->assertCreated();

        $this->login(['corruptSignature' => true])->assertUnauthorized()->assertJsonMissingPath('token');
    }

    public function test_a_login_ceremony_can_only_be_used_once(): void
    {
        $this->register(User::factory()->client()->create())->assertCreated();

        $options = $this->loginOptions();
        $this->login(options: $options)->assertOk();
        $this->login(options: $options)->assertUnauthorized();
    }

    public function test_a_signature_over_another_challenge_is_rejected(): void
    {
        $this->register(User::factory()->client()->create())->assertCreated();

        $this->login(['challenge' => 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'])->assertUnauthorized();
    }

    public function test_login_from_another_origin_is_rejected(): void
    {
        $this->register(User::factory()->client()->create())->assertCreated();

        $this->login(['origin' => 'https://evil.example'])->assertUnauthorized();
    }

    public function test_login_without_user_verification_is_rejected(): void
    {
        $this->register(User::factory()->client()->create())->assertCreated();

        // UP だけ（生体認証・端末のパスコードを通っていない）。
        $this->login(['flags' => 0x01 | 0x08 | 0x10])->assertUnauthorized();
    }

    public function test_a_deleted_passkey_no_longer_signs_in(): void
    {
        $user = User::factory()->client()->create();
        $this->register($user)->assertCreated();
        $passkey = $user->passkeys()->first();

        $this->deleteJson("/passkeys/{$passkey->id}")->assertNoContent();

        $this->login()->assertUnauthorized();
    }

    public function test_a_passkey_of_a_deleted_user_is_removed_with_them(): void
    {
        $user = User::factory()->client()->create();
        $this->register($user)->assertCreated();

        $user->delete();

        $this->assertSame(0, Passkey::count());
        $this->login()->assertUnauthorized();
    }

    public function test_demo_accounts_cannot_sign_in_with_a_passkey_off_the_demo_host(): void
    {
        config(['demo.enabled' => false]);
        $demo = User::factory()->developer()->create(['email' => config('demo.accounts')[0]]);
        $this->register($demo)->assertCreated();

        $this->login()->assertUnauthorized();
    }

    public function test_the_signature_counter_is_stored_after_login(): void
    {
        $user = User::factory()->client()->create();
        $this->register($user)->assertCreated();

        $this->login()->assertOk();
        $this->login()->assertOk();

        $data = json_decode($user->passkeys()->first()->data, true);
        $this->assertSame(2, $data['counter']);
    }

    // ------------------------------------------------------------ 複数のアドレス（VM）

    public function test_the_domain_follows_an_allowed_origin(): void
    {
        config(['webauthn.origins' => ['https://lounge.test', 'http://localhost']]);
        Sanctum::actingAs(User::factory()->developer()->create());

        $this->withHeader('Origin', 'http://localhost')->postJson('/passkeys/options')
            ->assertJsonPath('publicKey.rp.id', 'localhost');

        // 一覧に無いアドレスからは、設定のドメインのまま（ブラウザ側が不一致として断る）。
        $this->withHeader('Origin', 'https://evil.example')->postJson('/passkeys/options')
            ->assertJsonPath('publicKey.rp.id', 'lounge.test');
    }

    public function test_a_passkey_made_on_localhost_works_on_localhost(): void
    {
        config(['webauthn.origins' => ['https://lounge.test', 'http://localhost']]);
        $this->device = new SoftwareAuthenticator('http://localhost', 'localhost');
        $user = User::factory()->developer()->create();

        $this->withHeader('Origin', 'http://localhost');
        $this->register($user)->assertCreated();
        $this->login()->assertOk()->assertJsonPath('user.id', $user->id);
    }

    public function test_a_passkey_for_one_domain_does_not_sign_in_on_another(): void
    {
        config(['webauthn.origins' => ['https://lounge.test', 'http://localhost']]);
        $user = User::factory()->developer()->create();
        $this->register($user)->assertCreated();   // lounge.test で作成

        // localhost の options に、lounge.test の鍵で応答する。
        $this->withHeader('Origin', 'http://localhost');
        $this->login()->assertUnauthorized();
    }

    // ------------------------------------------------------------ 管理

    public function test_the_list_shows_only_my_passkeys_without_key_material(): void
    {
        $me = User::factory()->client()->create();
        $other = User::factory()->client()->create();
        $this->register($other)->assertCreated();
        $this->register($me)->assertCreated();

        Sanctum::actingAs($me);
        $this->getJson('/passkeys')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonMissingPath('data.0.data')
            ->assertJsonMissingPath('data.0.credential_id');
    }

    public function test_i_can_rename_my_passkey(): void
    {
        $user = User::factory()->client()->create();
        $this->register($user)->assertCreated();
        $passkey = $user->passkeys()->first();

        $this->patchJson("/passkeys/{$passkey->id}", ['name' => '仕事用 iPhone'])
            ->assertOk()
            ->assertJsonPath('data.name', '仕事用 iPhone');
    }

    public function test_i_cannot_touch_someone_elses_passkey(): void
    {
        $owner = User::factory()->client()->create();
        $this->register($owner)->assertCreated();
        $passkey = $owner->passkeys()->first();

        Sanctum::actingAs(User::factory()->client()->create());
        $this->patchJson("/passkeys/{$passkey->id}", ['name' => 'mine now'])->assertNotFound();
        $this->deleteJson("/passkeys/{$passkey->id}")->assertNotFound();

        $this->assertSame(1, Passkey::count());
    }

    public function test_viewing_as_a_client_cannot_add_a_passkey_to_the_customer(): void
    {
        $developer = User::factory()->developer()->create();
        $client = User::factory()->client()->create();

        $token = $this->withToken($developer->createToken('api-token')->plainTextToken)->postJson("/clients/{$client->id}/view-as")
            ->assertCreated()->json('token');

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/passkeys/options')->assertForbidden();
        $this->assertNull($client->fresh()->webauthn_id);
    }

    public function test_the_user_handle_is_never_exposed_on_the_user(): void
    {
        $user = User::factory()->developer()->create();
        $this->register($user)->assertCreated();

        $this->getJson('/auth/me')->assertJsonMissingPath('data.webauthn_id');
    }

    // ------------------------------------------------------------ 本人確認（RecentAuth）

    /** 本物のトークン（DB の行）でログインした状態にし、そのトークンを返す。 */
    private function signedInWithRealToken(User $user): string
    {
        $this->app['auth']->forgetGuards();
        $user->setRelation('tokens', collect());

        return $user->createToken('passkey')->plainTextToken;
    }

    public function test_adding_or_deleting_a_passkey_needs_a_recent_sign_in(): void
    {
        $user = User::factory()->client()->create();
        $this->register($user)->assertCreated();
        $passkey = $user->passkeys()->first();
        $token = $this->signedInWithRealToken($user);

        // ログイン直後は通る。
        $this->withToken($token)->postJson('/passkeys/options')->assertOk();

        // 11 分後（盗まれたログイン状態の想定）は、追加も削除も 403。パスキーがあるので確認方法は passkey。
        $this->travel(11)->minutes();
        $this->withToken($token)->postJson('/passkeys/options')
            ->assertForbidden()->assertJson(['reauth_required' => true, 'method' => 'passkey']);
        $this->withToken($token)->deleteJson("/passkeys/{$passkey->id}")->assertForbidden();
        $this->assertSame(1, $user->passkeys()->count());

        // 名前の変更は対象外。
        $this->withToken($token)->patchJson("/passkeys/{$passkey->id}", ['name' => 'My phone'])->assertOk();
    }

    public function test_confirming_with_my_own_passkey_opens_the_window_for_ten_minutes(): void
    {
        $user = User::factory()->client()->create();
        $this->register($user)->assertCreated();
        $token = $this->signedInWithRealToken($user);
        $this->travel(11)->minutes();

        $options = $this->withToken($token)->postJson('/auth/reauth/options')->assertOk()->json();
        $this->withToken($token)->postJson('/auth/reauth', [
            'ceremony' => $options['ceremony'],
            'credential' => $this->device->get($options['publicKey']),
        ])->assertOk();

        $this->withToken($token)->postJson('/passkeys/options')->assertOk();

        // 確認から 10 分を過ぎると、また必要になる。
        $this->travel(11)->minutes();
        $this->withToken($token)->postJson('/passkeys/options')->assertForbidden();
    }

    public function test_someone_elses_passkey_does_not_count_as_confirmation(): void
    {
        $owner = User::factory()->client()->create();
        $this->register($owner)->assertCreated();
        // この端末（$this->device）には owner のパスキーだけがある。別の人のログイン状態で確認しようとする。
        $thief = User::factory()->client()->create();
        $token = $this->signedInWithRealToken($thief);
        $this->travel(11)->minutes();

        $options = $this->withToken($token)->postJson('/auth/reauth/options')->assertOk()->json();
        $this->withToken($token)->postJson('/auth/reauth', [
            'ceremony' => $options['ceremony'],
            'credential' => $this->device->get($options['publicKey']),
        ])->assertUnprocessable();

        // パスキーが無い人は「ログインし直して」と返る。
        $this->withToken($token)->postJson('/passkeys/options')
            ->assertForbidden()->assertJson(['method' => 'login']);
    }

    public function test_issuing_a_passkey_link_for_a_client_needs_a_recent_sign_in(): void
    {
        $developer = User::factory()->developer()->create();
        $client = User::factory()->client()->create();
        $token = $this->signedInWithRealToken($developer);
        $this->travel(11)->minutes();

        $this->withToken($token)->postJson("/clients/{$client->id}/passkey-links", ['revoke_existing' => false])
            ->assertForbidden()->assertJson(['reauth_required' => true]);
        $this->assertSame(0, PasskeyLink::count());
    }

    public function test_adding_a_passkey_tells_the_owner_and_every_developer(): void
    {
        $developers = User::factory()->developer()->count(2)->create();
        $client = User::factory()->client()->create();

        $this->register($client)->assertCreated();

        $this->assertDatabaseHas('notifications', ['user_id' => $client->id, 'type' => 'own_passkey_added']);
        foreach ($developers as $developer) {
            $this->assertDatabaseHas('notifications', ['user_id' => $developer->id, 'type' => 'passkey_added']);
        }

        // developer 本人が足したときは、本人あての1通だけ（自分に「誰かが足した」は届かない）。
        $this->register($developers[0])->assertCreated();
        $this->assertSame(0, Notification::where('user_id', $developers[0]->id)
            ->where('type', 'passkey_added')->where('data->actor_name', $developers[0]->name)->count());
        $this->assertDatabaseHas('notifications', ['user_id' => $developers[1]->id, 'type' => 'passkey_added']);
    }
}
