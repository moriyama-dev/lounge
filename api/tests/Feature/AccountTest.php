<?php

namespace Tests\Feature;

use App\Mail\PlainMail;
use App\Models\EmailChange;
use App\Models\Notification;
use App\Models\User;
use App\Services\AccountMailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * ログイン用メールアドレス（全員）とパスワード（developer だけ）。/var/www/CLAUDE.md §21。
 * メールアドレスの変更は「新しいアドレスに届くリンク」＋「本人の画面に出る 6 桁のコード」の両方で確かめる。
 */
class AccountTest extends TestCase
{
    use RefreshDatabase;

    private const GOOD_PASSWORD = 'correct horse battery staple 42';

    private User $developer;

    private User $client;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        // パスワードの漏えいチェック（Have I Been Pwned）には外へ出さない。
        Http::fake(['api.pwnedpasswords.com/*' => Http::response('', 200)]);

        $this->developer = User::factory()->developer()->create(['email' => 'dev@studio.test']);
        $this->client = User::factory()->client()->create(['email' => 'old@acme.test']);
    }

    private function asGuest(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->defaultHeaders = [];
    }

    /** 確認メールの本文からリンクのトークンを取り出す。 */
    private function tokenFromMail(string $to, string $path): string
    {
        $token = null;
        Mail::assertSent(PlainMail::class, function (PlainMail $m) use ($to, $path, &$token) {
            if ($m->hasTo($to) && preg_match('#/'.$path.'/([A-Za-z0-9]+)#', $m->body, $mm)) {
                $token = $mm[1];

                return true;
            }

            return false;
        });

        return $token;
    }

    private function requestChange(User $user, string $email = 'new@acme.test'): array
    {
        Sanctum::actingAs($user);
        $res = $this->postJson('/account/email-change', ['email' => $email])->assertCreated();
        $token = $this->tokenFromMail($email, 'email-change');
        $this->asGuest();

        return [$res->json('data.code'), $token];
    }

    // ------------------------------------------------------------ メールアドレスの変更

    public function test_the_email_changes_after_the_link_and_the_code_shown_on_screen(): void
    {
        Sanctum::actingAs($this->client);
        $res = $this->postJson('/account/email-change', ['email' => ' New@Acme.test '])->assertCreated();
        $code = $res->json('data.code');
        $this->assertMatchesRegularExpression('/^\d{3} \d{3}$/', $code);
        $this->assertSame('new@acme.test', $res->json('data.new_email'));

        // 画面を開き直しても、同じコードが出る。
        $this->getJson('/account/email-change')->assertOk()->assertJsonPath('data.code', $code);

        // リンクは新しいアドレスにだけ届き、コードはメールに書かない。
        $token = $this->tokenFromMail('new@acme.test', 'email-change');
        Mail::assertSent(PlainMail::class, fn (PlainMail $m) => $m->hasTo('new@acme.test') && ! str_contains($m->body, str_replace(' ', '', $code)));

        // DB にはトークンはハッシュ、コードは暗号化で入る。
        $row = DB::table('email_changes')->first();
        $this->assertSame(EmailChange::hashToken($token), $row->token_hash);
        $this->assertStringNotContainsString(str_replace(' ', '', $code), $row->code);

        $this->asGuest();
        $this->getJson("/email-changes/{$token}")->assertOk()->assertJsonPath('new_email', 'new@acme.test')->assertJsonMissingPath('code');

        $wrong = $code === '000 000' ? '111111' : '000000';
        $this->postJson("/email-changes/{$token}", ['code' => $wrong])->assertUnprocessable()->assertJsonPath('attempts_left', 4);
        $this->assertSame('old@acme.test', $this->client->fresh()->email);

        $this->postJson("/email-changes/{$token}", ['code' => $code])->assertOk()->assertJsonPath('email', 'new@acme.test');
        $this->assertSame('new@acme.test', $this->client->fresh()->email);
        $this->assertNotNull($this->client->fresh()->email_verified_at);

        // 古いアドレスにお知らせ。本人と developer にもお知らせ。
        Mail::assertSent(PlainMail::class, fn (PlainMail $m) => $m->hasTo('old@acme.test') && str_contains($m->body, 'new@acme.test'));
        $this->assertTrue(Notification::where('user_id', $this->client->id)->where('type', 'own_email_changed')->exists());
        $this->assertTrue(Notification::where('user_id', $this->developer->id)->where('type', 'email_changed')->exists());

        // リンクは 1 回だけ。
        $this->postJson("/email-changes/{$token}", ['code' => $code])->assertStatus(409);
    }

    public function test_too_many_wrong_codes_kill_the_link(): void
    {
        [$code, $token] = $this->requestChange($this->client);
        $wrong = $code === '000 000' ? '111111' : '000000';

        for ($i = 1; $i < EmailChange::MAX_ATTEMPTS; $i++) {
            $this->postJson("/email-changes/{$token}", ['code' => $wrong])->assertUnprocessable();
        }
        $this->postJson("/email-changes/{$token}", ['code' => $wrong])->assertStatus(410)->assertJsonPath('locked', true);

        // 正しいコードでも、もう使えない。
        $this->postJson("/email-changes/{$token}", ['code' => $code])->assertStatus(410);
        $this->getJson("/email-changes/{$token}")->assertStatus(410);
        $this->assertSame('old@acme.test', $this->client->fresh()->email);

        // 本人の画面からも消える。
        Sanctum::actingAs($this->client);
        $this->getJson('/account/email-change')->assertOk()->assertJsonPath('data', null);
    }

    public function test_the_link_expires_after_thirty_minutes(): void
    {
        [$code, $token] = $this->requestChange($this->client);

        $this->travel(EmailChange::TTL_MINUTES + 1)->minutes();
        $this->postJson("/email-changes/{$token}", ['code' => $code])->assertStatus(410);
        $this->assertSame('old@acme.test', $this->client->fresh()->email);
    }

    public function test_a_new_request_replaces_the_old_one_and_cancel_removes_it(): void
    {
        [, $first] = $this->requestChange($this->client, 'a@acme.test');
        [, $second] = $this->requestChange($this->client, 'b@acme.test');

        $this->getJson("/email-changes/{$first}")->assertNotFound();
        $this->getJson("/email-changes/{$second}")->assertOk();

        Sanctum::actingAs($this->client);
        $this->deleteJson('/account/email-change')->assertNoContent();
        $this->asGuest();
        $this->getJson("/email-changes/{$second}")->assertNotFound();
    }

    public function test_an_address_in_use_or_the_same_address_is_refused(): void
    {
        Sanctum::actingAs($this->client);
        $this->postJson('/account/email-change', ['email' => 'DEV@studio.test'])->assertUnprocessable()->assertJsonPath('email_taken', true);
        $this->postJson('/account/email-change', ['email' => 'old@acme.test'])->assertUnprocessable()->assertJsonPath('same_email', true);
        $this->postJson('/account/email-change', ['email' => 'not an email'])->assertUnprocessable();
        Mail::assertNothingSent();
    }

    public function test_the_address_taken_meanwhile_is_not_applied(): void
    {
        [$code, $token] = $this->requestChange($this->client);
        User::factory()->client()->create(['email' => 'new@acme.test']);

        $this->postJson("/email-changes/{$token}", ['code' => $code])->assertStatus(409)->assertJsonPath('email_taken', true);
        $this->assertSame('old@acme.test', $this->client->fresh()->email);
    }

    public function test_requesting_a_change_needs_a_recent_sign_in(): void
    {
        $bearer = $this->client->createToken('passkey')->plainTextToken;
        $this->travel(11)->minutes();

        $this->withToken($bearer)->postJson('/account/email-change', ['email' => 'new@acme.test'])
            ->assertForbidden()->assertJson(['reauth_required' => true]);
        Mail::assertNothingSent();
    }

    public function test_nothing_is_kept_when_the_mail_cannot_be_sent(): void
    {
        $this->mock(AccountMailer::class, fn ($m) => $m->shouldReceive('send')->andReturn(false));

        Sanctum::actingAs($this->client);
        $this->postJson('/account/email-change', ['email' => 'new@acme.test'])->assertStatus(503)->assertJsonPath('mail_failed', true);
        $this->assertSame(0, EmailChange::count());
    }

    public function test_viewing_as_a_client_cannot_see_the_code_or_request_a_change(): void
    {
        [$code] = $this->requestChange($this->client);

        $viewAs = $this->withToken($this->developer->createToken('api-token')->plainTextToken)
            ->postJson("/clients/{$this->client->id}/view-as")->assertCreated()->json('token');
        $this->app['auth']->forgetGuards();

        $this->withToken($viewAs)->getJson('/account/email-change')->assertOk()
            ->assertJsonPath('data.new_email', 'new@acme.test')->assertJsonPath('data.code', null);
        $this->withToken($viewAs)->postJson('/account/email-change', ['email' => 'x@acme.test'])->assertForbidden();
        $this->assertNotNull($code);
    }

    public function test_the_demo_does_not_allow_changes(): void
    {
        config(['demo.enabled' => true]);
        Sanctum::actingAs($this->developer);

        $this->postJson('/account/email-change', ['email' => 'new@acme.test'])->assertForbidden()->assertJsonPath('demo_locked', true);
        $this->putJson('/account/password', ['password' => self::GOOD_PASSWORD, 'password_confirmation' => self::GOOD_PASSWORD])
            ->assertForbidden()->assertJsonPath('demo_locked', true);
    }

    // ------------------------------------------------------------ パスワード（developer だけ）

    public function test_a_developer_can_set_a_new_password(): void
    {
        Sanctum::actingAs($this->developer);
        $this->putJson('/account/password', ['password' => 'short', 'password_confirmation' => 'short'])->assertUnprocessable();
        $this->putJson('/account/password', ['password' => self::GOOD_PASSWORD, 'password_confirmation' => 'different one 123'])->assertUnprocessable();
        $this->putJson('/account/password', ['password' => self::GOOD_PASSWORD, 'password_confirmation' => self::GOOD_PASSWORD])->assertOk();

        $this->assertTrue(Hash::check(self::GOOD_PASSWORD, $this->developer->fresh()->password));
        Mail::assertSent(PlainMail::class, fn (PlainMail $m) => $m->hasTo('dev@studio.test'));
        $this->assertTrue(Notification::where('user_id', $this->developer->id)->where('type', 'own_password_changed')->exists());

        $this->asGuest();
        $this->postJson('/auth/login', ['email' => 'dev@studio.test', 'password' => self::GOOD_PASSWORD])->assertOk();
    }

    public function test_a_client_cannot_set_a_password(): void
    {
        Sanctum::actingAs($this->client);
        $this->putJson('/account/password', ['password' => self::GOOD_PASSWORD, 'password_confirmation' => self::GOOD_PASSWORD])->assertForbidden();
    }

    public function test_setting_a_password_needs_a_recent_sign_in(): void
    {
        $bearer = $this->developer->createToken('passkey')->plainTextToken;
        $this->travel(11)->minutes();

        $this->withToken($bearer)->putJson('/account/password', ['password' => self::GOOD_PASSWORD, 'password_confirmation' => self::GOOD_PASSWORD])
            ->assertForbidden()->assertJson(['reauth_required' => true]);
    }

    // ------------------------------------------------------------ パスワードを忘れた

    public function test_a_developer_can_reset_a_forgotten_password_by_email(): void
    {
        $other = $this->developer->createToken('phone')->plainTextToken;

        $this->postJson('/auth/forgot-password', ['email' => 'DEV@studio.test'])->assertOk();
        // メールは画面の応答では送らず、毎分の処理で送る。
        Mail::assertNothingSent();
        $this->artisan('account-requests:process')->assertSuccessful();
        $token = $this->tokenFromMail('dev@studio.test', 'reset-password');

        $this->postJson('/auth/reset-password', [
            'token' => $token, 'email' => 'dev@studio.test',
            'password' => self::GOOD_PASSWORD, 'password_confirmation' => self::GOOD_PASSWORD,
        ])->assertOk();

        // 再設定すると、ほかの端末のログイン状態は終わる。
        $this->assertNull(PersonalAccessToken::findToken($other));
        $this->postJson('/auth/login', ['email' => 'dev@studio.test', 'password' => self::GOOD_PASSWORD])->assertOk();

        // リンクは 1 回だけ。
        $this->asGuest();
        $this->postJson('/auth/reset-password', [
            'token' => $token, 'email' => 'dev@studio.test',
            'password' => self::GOOD_PASSWORD.'x', 'password_confirmation' => self::GOOD_PASSWORD.'x',
        ])->assertUnprocessable()->assertJsonPath('invalid_link', true);
    }

    public function test_forgot_password_answers_the_same_and_mails_only_developers(): void
    {
        $a = $this->postJson('/auth/forgot-password', ['email' => 'old@acme.test'])->assertOk()->json();
        $b = $this->postJson('/auth/forgot-password', ['email' => 'nobody@nowhere.test'])->assertOk()->json();
        $this->assertSame($a, $b);
        $this->artisan('account-requests:process')->assertSuccessful();
        Mail::assertNothingSent();
    }

    public function test_the_reset_link_expires(): void
    {
        $this->postJson('/auth/forgot-password', ['email' => 'dev@studio.test'])->assertOk();
        $this->artisan('account-requests:process')->assertSuccessful();
        $token = $this->tokenFromMail('dev@studio.test', 'reset-password');

        $this->travel(31)->minutes();
        $this->postJson('/auth/reset-password', [
            'token' => $token, 'email' => 'dev@studio.test',
            'password' => self::GOOD_PASSWORD, 'password_confirmation' => self::GOOD_PASSWORD,
        ])->assertUnprocessable();
        $this->assertFalse(Hash::check(self::GOOD_PASSWORD, $this->developer->fresh()->password));
    }
}
