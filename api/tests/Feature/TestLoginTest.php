<?php

namespace Tests\Feature;

use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Services\TestLogin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 確認用アカウントでのログイン（App\Services\TestLogin）。developer が「設定」の画面から、
 * .env に書いた確認用の client として新しいタブでログインする。要点は、本物の顧客には使えないこと、
 * 券が 1 分・1 回きりであること、developer のログインに触らないこと。
 */
class TestLoginTest extends TestCase
{
    use RefreshDatabase;

    private User $developer;

    private User $tester;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->developer = User::factory()->developer()->create();
        $this->tester = User::factory()->client()->create(['name' => 'test1', 'email' => 'Tester@example.test']);
        $this->customer = User::factory()->client()->create(['email' => 'customer@example.test']);
        config(['auth.test_accounts' => ['tester@example.test'], 'demo.enabled' => false]);
    }

    private function as(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    private function developerToken(): string
    {
        return $this->developer->createToken('api-token')->plainTextToken;
    }

    private function ticketFor(User $user, ?string $token = null): string
    {
        return $this->as($token ?? $this->developerToken())
            ->postJson("/test-accounts/{$user->id}/ticket")
            ->assertCreated()
            ->json('ticket');
    }

    private function redeem(string $ticket)
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => ''])->postJson('/auth/test-login', ['ticket' => $ticket]);
    }

    public function test_the_developer_sees_only_the_configured_client_accounts(): void
    {
        // 設定に developer のアドレスを書いても出さない（client だけ）。
        config(['auth.test_accounts' => ['tester@example.test', mb_strtolower($this->developer->email)]]);

        $this->as($this->developerToken())->getJson('/test-accounts')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->tester->id);
    }

    public function test_clients_cannot_list_or_issue(): void
    {
        $token = $this->customer->createToken('api-token')->plainTextToken;

        $this->as($token)->getJson('/test-accounts')->assertForbidden();
        $this->as($token)->postJson("/test-accounts/{$this->tester->id}/ticket")->assertForbidden();
        $this->assertSame(0, DB::table('test_login_tickets')->count());
    }

    public function test_a_real_customer_or_developer_cannot_be_signed_into(): void
    {
        $token = $this->developerToken();

        $this->as($token)->postJson("/test-accounts/{$this->customer->id}/ticket")->assertNotFound();
        $this->as($token)->postJson("/test-accounts/{$this->developer->id}/ticket")->assertNotFound();
    }

    public function test_the_ticket_signs_in_as_the_test_account_and_keeps_the_developer_signed_in(): void
    {
        $devToken = $this->developerToken();
        $ticket = $this->ticketFor($this->tester, $devToken);

        $res = $this->redeem($ticket)->assertOk()->assertJsonPath('user.id', $this->tester->id);

        $this->as($res->json('token'))->getJson('/auth/me')->assertOk()->assertJsonPath('data.id', $this->tester->id);
        $this->as($devToken)->getJson('/auth/me')->assertOk()->assertJsonPath('data.id', $this->developer->id);
    }

    public function test_the_ticket_works_once(): void
    {
        $ticket = $this->ticketFor($this->tester);

        $this->redeem($ticket)->assertOk();
        $this->redeem($ticket)->assertStatus(410);
        $this->assertSame(1, PersonalAccessToken::where('name', TestLogin::TOKEN_NAME)->count());
    }

    public function test_the_ticket_expires_after_a_minute(): void
    {
        $ticket = $this->ticketFor($this->tester);

        $this->travel(TestLogin::TICKET_SECONDS + 1)->seconds();

        $this->redeem($ticket)->assertStatus(410);
        $this->assertSame(0, PersonalAccessToken::where('name', TestLogin::TOKEN_NAME)->count());
    }

    public function test_the_ticket_is_stored_only_as_a_hash(): void
    {
        $ticket = $this->ticketFor($this->tester);

        $row = DB::table('test_login_tickets')->first();
        $this->assertNotSame($ticket, $row->token_hash);
        $this->assertSame(hash('sha256', $ticket), $row->token_hash);
    }

    public function test_an_unknown_ticket_is_refused(): void
    {
        $this->redeem('not-a-ticket')->assertStatus(410);
    }

    public function test_removing_the_account_from_the_setting_stops_an_issued_ticket(): void
    {
        $ticket = $this->ticketFor($this->tester);
        config(['auth.test_accounts' => []]);

        $this->redeem($ticket)->assertStatus(410);
    }

    public function test_it_is_off_on_the_demo(): void
    {
        config(['demo.enabled' => true]);
        $token = $this->developerToken();

        $this->as($token)->getJson('/test-accounts')->assertOk()->assertJsonCount(0, 'data');
        $this->as($token)->postJson("/test-accounts/{$this->tester->id}/ticket")->assertNotFound();
    }

    public function test_the_sign_in_lasts_twelve_hours_and_is_not_extended(): void
    {
        $token = $this->redeem($this->ticketFor($this->tester))->json('token');

        $this->travel(TestLogin::HOURS * 60 - 1)->minutes();
        $this->as($token)->getJson('/auth/me')->assertOk();

        $this->travel(2)->minutes();
        $this->as($token)->getJson('/auth/me')->assertUnauthorized();
    }

    public function test_the_test_tab_cannot_take_over_the_browsers_push_subscription(): void
    {
        $token = $this->redeem($this->ticketFor($this->tester))->json('token');
        $body = ['endpoint' => 'https://fcm.googleapis.com/fcm/send/dev', 'keys' => ['p256dh' => 'BPk3-abc_def=', 'auth' => 'xyz-123']];

        $this->as($this->developerToken())->postJson('/push/subscriptions', $body)->assertCreated();
        $this->as($token)->postJson('/push/subscriptions', $body)->assertForbidden()->assertJsonPath('test_login', true);

        $this->assertSame($this->developer->id, DB::table('push_subscriptions')->value('user_id'));
    }

    public function test_view_as_cannot_issue_a_ticket(): void
    {
        $viewAs = $this->as($this->developerToken())->postJson("/clients/{$this->customer->id}/view-as")->json('token');

        $this->as($viewAs)->postJson("/test-accounts/{$this->tester->id}/ticket")->assertForbidden();
    }
}
