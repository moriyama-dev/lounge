<?php

namespace Tests\Feature;

use App\Mail\PlainMail;
use App\Models\AccountRequest;
use App\Models\Company;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * ログイン画面の「ログインできないとき」（2026-12-09）。
 *
 * 守りたいのは: 登録されているアドレスかどうかを、応答から見分けられないこと。
 * 登録されている client なら developer に知らせ、本人に「知らせました」のメールが届くこと。
 * Cloudflare Turnstile に通らなければ受け付けないこと。
 */
class LoginHelpTest extends TestCase
{
    use RefreshDatabase;

    private User $developer;

    private User $client;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['services.turnstile.site_key' => 'site', 'services.turnstile.secret_key' => 'secret']);
        Http::fake(['challenges.cloudflare.com/*' => fn ($req) => Http::response(['success' => $req['response'] === 'good'])]);

        $this->developer = User::factory()->developer()->create(['email' => 'dev@studio.test']);
        $this->client = User::factory()->client()->create(['email' => 'amy@acme.test', 'name' => 'Amy']);
        $this->client->companies()->attach(Company::factory()->create(['name' => 'Acme'])->id);
    }

    private function ask(string $email, string $turnstile = 'good')
    {
        return $this->postJson('/auth/login-help', ['email' => $email, 'turnstile' => $turnstile, 'locale' => 'ja']);
    }

    public function test_a_registered_client_notifies_the_developer_and_gets_a_receipt(): void
    {
        $this->ask('AMY@acme.test')->assertOk()->assertExactJson(['ok' => true]);

        // 画面の応答の時点では、まだ何も送らない（送信にかかる時間で見分けられないように）。
        Mail::assertNothingSent();
        $this->assertSame(0, Notification::count());

        $this->artisan('account-requests:process')->assertSuccessful();

        $note = Notification::where('user_id', $this->developer->id)->where('type', 'login_help')->sole();
        $this->assertSame('Amy', $note->data['actor_name']);
        $this->assertSame('Acme', $note->data['company']);
        $this->assertSame($this->client->id, $note->data['client_id']);
        Mail::assertSent(PlainMail::class, fn (PlainMail $m) => $m->hasTo('amy@acme.test') && str_contains($m->body, 'Amy'));
        Mail::assertSentCount(1);

        // 2 回目の処理では何も送らない。
        $this->artisan('account-requests:process')->assertSuccessful();
        Mail::assertSentCount(1);
    }

    public function test_an_unknown_or_non_client_address_gets_the_same_answer_and_nothing_happens(): void
    {
        $known = $this->ask('amy@acme.test')->assertOk()->json();
        AccountRequest::query()->delete();

        foreach (['nobody@nowhere.test', 'dev@studio.test'] as $email) {
            $this->assertSame($known, $this->ask($email)->assertOk()->json());
        }

        $this->assertSame(0, AccountRequest::count());
        $this->artisan('account-requests:process')->assertSuccessful();
        Mail::assertNothingSent();
        $this->assertSame(0, Notification::count());
    }

    public function test_the_turnstile_check_is_required(): void
    {
        $this->ask('amy@acme.test', 'bad')->assertUnprocessable()->assertJson(['turnstile_failed' => true]);
        $this->postJson('/auth/login-help', ['email' => 'amy@acme.test'])->assertUnprocessable()->assertJson(['turnstile_failed' => true]);
        // 未登録のアドレスでも同じ断り方（ここでも見分けられない）。
        $this->ask('nobody@nowhere.test', 'bad')->assertUnprocessable()->assertJson(['turnstile_failed' => true]);
        $this->assertSame(0, AccountRequest::count());

        // パスワードを忘れた、も同じ。
        $this->postJson('/auth/forgot-password', ['email' => 'dev@studio.test', 'turnstile' => 'bad'])
            ->assertUnprocessable()->assertJson(['turnstile_failed' => true]);
    }

    public function test_without_turnstile_keys_the_check_is_skipped_and_methods_reports_no_site_key(): void
    {
        config(['services.turnstile.secret_key' => null]);
        $this->getJson('/auth/methods')->assertOk()->assertJsonPath('turnstile_site_key', null);
        $this->postJson('/auth/login-help', ['email' => 'amy@acme.test'])->assertOk();
        $this->assertSame(1, AccountRequest::count());

        config(['services.turnstile.secret_key' => 'secret']);
        $this->getJson('/auth/methods')->assertOk()->assertJsonPath('turnstile_site_key', 'site');
    }

    public function test_the_same_client_is_accepted_once_an_hour_with_the_same_answer(): void
    {
        $first = $this->ask('amy@acme.test')->assertOk()->json();
        $this->assertSame($first, $this->ask('amy@acme.test')->assertOk()->json());
        $this->assertSame(1, AccountRequest::count());

        $this->travel(61)->minutes();
        $this->ask('amy@acme.test')->assertOk();
        $this->assertSame(2, AccountRequest::count());
    }

    public function test_requests_are_rate_limited_per_address_for_everyone_alike(): void
    {
        foreach (['amy@acme.test', 'nobody@nowhere.test'] as $email) {
            for ($i = 0; $i < 5; $i++) {
                $this->ask($email)->assertOk();
            }
            $this->ask($email)->assertStatus(429);
        }
    }

    public function test_old_requests_are_closed_without_sending(): void
    {
        $this->ask('amy@acme.test')->assertOk();
        $this->travel(2)->hours();

        $this->artisan('account-requests:process')->assertSuccessful();
        Mail::assertNothingSent();
        $this->assertSame(0, Notification::count());
        $this->assertNotNull(AccountRequest::first()->processed_at);
    }

    public function test_the_demo_accepts_nothing(): void
    {
        config(['demo.enabled' => true]);
        $this->ask('amy@acme.test')->assertOk();
        $this->assertSame(0, AccountRequest::count());
    }

    public function test_it_is_scheduled_every_minute(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('account-requests:process')->assertSuccessful();
    }
}
