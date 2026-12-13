<?php

namespace Tests\Feature;

use App\Models\AccountRequest;
use App\Models\Message;
use App\Models\Notification;
use App\Models\Passkey;
use App\Models\PasskeyLink;
use App\Models\Project;
use App\Models\PushSubscription;
use App\Models\Task;
use App\Models\TaskApproval;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 担当者の交代・退職：「利用を止める」。
 *
 * アカウントは消さない（消すと、その人のメッセージ・承認の履歴まで消える）。
 * 止めた人は、どの入口からも入れず、お知らせも届かない。記録は名前つきで残る。
 */
class ClientDeactivationTest extends TestCase
{
    use RefreshDatabase;

    private User $developer;

    private Project $project;

    private User $leaver;

    private User $colleague;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.turnstile.secret_key' => null]);

        $this->developer = User::factory()->developer()->create();
        $this->project = Project::factory()->create();
        $this->leaver = $this->memberOf($this->project, ['email' => 'leaver@acme.test', 'password' => 'correct-horse-battery']);
        $this->colleague = $this->memberOf($this->project, ['email' => 'colleague@acme.test']);
    }

    private function memberOf(Project $project, array $attrs = []): User
    {
        $client = User::factory()->client()->create($attrs);
        $client->companies()->attach($project->company_id);

        return $client;
    }

    private function deactivate(User $user)
    {
        return $this->actingAs($this->developer, 'sanctum')->postJson("/clients/{$user->id}/deactivate");
    }

    private function asGuest(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->defaultHeaders = [];
    }

    public function test_deactivating_keeps_the_persons_records_and_removes_every_key(): void
    {
        $message = Message::create(['project_id' => $this->project->id, 'user_id' => $this->leaver->id, 'body' => 'Looks good']);
        $task = Task::factory()->create(['project_id' => $this->project->id, 'created_by' => $this->developer->id]);
        $approval = TaskApproval::create(['task_id' => $task->id, 'user_id' => $this->leaver->id, 'action' => 'approved']);

        Passkey::forceCreate([
            'user_id' => $this->leaver->id, 'name' => 'iPhone', 'credential_id' => 'cred-1',
            'credential_id_hash' => hash('sha256', 'cred-1'), 'data' => '{}',
        ]);
        $this->leaver->createToken('passkey');
        PushSubscription::forceCreate([
            'user_id' => $this->leaver->id, 'endpoint' => 'https://push.example.test/1',
            'endpoint_hash' => hash('sha256', 'https://push.example.test/1'),
            'public_key' => 'k', 'auth_token' => 'a',
        ]);
        PasskeyLink::forceCreate([
            'user_id' => $this->leaver->id, 'token_hash' => hash('sha256', 't'), 'expires_at' => now()->addDay(),
        ]);

        $this->deactivate($this->leaver)->assertOk()->assertJsonPath('id', $this->leaver->id);

        $leaver = $this->leaver->fresh();
        $this->assertNotNull($leaver->deactivated_at);
        // 記録は残る。
        $this->assertDatabaseHas('messages', ['id' => $message->id, 'user_id' => $leaver->id]);
        $this->assertDatabaseHas('task_approvals', ['id' => $approval->id, 'user_id' => $leaver->id]);
        $this->assertTrue($leaver->companies()->whereKey($this->project->company_id)->exists());
        // 鍵は全部消える。
        $this->assertSame(0, $leaver->passkeys()->count());
        $this->assertSame(0, $leaver->tokens()->count());
        $this->assertSame(0, $leaver->pushSubscriptions()->count());
        $this->assertSame(0, PasskeyLink::where('user_id', $leaver->id)->count());

        // 同じ会社の同僚には何も起きない。
        $this->assertNull($this->colleague->fresh()->deactivated_at);

        // 記録を読むと、止めた人の印が付いている（画面は「（退職）」と出す）。
        $this->actingAs($this->developer, 'sanctum')->getJson("/projects/{$this->project->id}/messages")
            ->assertOk()->assertJsonPath('data.0.user.name', $leaver->name)->assertJsonPath('data.0.user.deactivated', true);
        $list = collect($this->getJson('/clients')->assertOk()->json());
        $this->assertNotNull($list->firstWhere('id', $leaver->id)['deactivated_at']);
        $this->assertNull($list->firstWhere('id', $this->colleague->id)['deactivated_at']);
    }

    public function test_a_deactivated_person_cannot_get_in_by_any_door(): void
    {
        config(['auth.client_password_login' => true]);
        $this->deactivate($this->leaver)->assertOk();
        $this->asGuest();

        // パスワード（移行期間）：合っていても「違います」と同じ応答。
        $this->postJson('/auth/login', ['email' => 'leaver@acme.test', 'password' => 'correct-horse-battery'])
            ->assertStatus(401)->assertJsonMissingPath('token');
        $this->asGuest();

        // もしどこかでトークンが出てしまっても、認証の入口で止まる。
        $stray = $this->leaver->createToken('passkey')->plainTextToken;
        $this->withToken($stray)->getJson('/auth/me')->assertStatus(401);
        $this->withToken($stray)->getJson("/projects/{$this->project->id}/messages")->assertStatus(401);
        $this->asGuest();

        // 「ログインできないとき」：登録の無いアドレスと同じ応答で、受付も作らない。
        $this->postJson('/auth/login-help', ['email' => 'leaver@acme.test', 'locale' => 'ja'])->assertOk()->assertExactJson(['ok' => true]);
        $this->assertSame(0, AccountRequest::count());

        // 同僚は今までどおり入れる。
        $this->colleague->forceFill(['password' => 'another-good-password'])->save();
        $this->postJson('/auth/login', ['email' => 'colleague@acme.test', 'password' => 'another-good-password'])
            ->assertOk()->assertJsonPath('user.id', $this->colleague->id);
    }

    public function test_the_developer_cannot_hand_a_key_to_or_view_as_a_deactivated_person_until_reactivated(): void
    {
        $this->deactivate($this->leaver)->assertOk();
        $token = $this->developer->createToken('passkey');
        $token->accessToken->forceFill(['reauthenticated_at' => now()])->save();
        $this->asGuest();
        $this->withToken($token->plainTextToken);

        $this->postJson("/clients/{$this->leaver->id}/passkey-links")->assertStatus(422);
        $this->postJson("/clients/{$this->leaver->id}/view-as")->assertNotFound();
        $this->assertSame(0, PasskeyLink::count());

        // 再開すると、パスキー追加リンクを送れる（鍵は戻らないので、登録し直してもらう）。
        $this->postJson("/clients/{$this->leaver->id}/reactivate")->assertOk()->assertJsonPath('deactivated_at', null);
        $this->assertNull($this->leaver->fresh()->deactivated_at);
        $this->assertSame(0, $this->leaver->passkeys()->count());
        $this->postJson("/clients/{$this->leaver->id}/passkey-links")->assertCreated();
    }

    public function test_a_deactivated_person_gets_no_notifications_and_is_not_a_project_member(): void
    {
        $this->deactivate($this->leaver)->assertOk();

        $this->actingAs($this->developer, 'sanctum')
            ->postJson("/projects/{$this->project->id}/messages", ['body' => 'Draft is ready'])->assertCreated();

        $this->assertSame(0, Notification::where('user_id', $this->leaver->id)->count());
        $this->assertSame(1, Notification::where('user_id', $this->colleague->id)->where('type', 'message_received')->count());

        $members = $this->project->members()->pluck('id');
        $this->assertFalse($members->contains($this->leaver->id));
        $this->assertTrue($members->contains($this->colleague->id));

        // 宛先を直接指定しても作られない（宛先の集め方が違う場所でも、ここで止まる）。
        Notification::create(['user_id' => $this->leaver->id, 'type' => 'invoice_sent', 'data' => []]);
        $this->assertSame(0, Notification::where('user_id', $this->leaver->id)->count());

        // 通話の招待先にも出ない。
        $ids = collect($this->getJson("/projects/{$this->project->id}/calls/invitees")->assertOk()->json('data'))->pluck('id');
        $this->assertFalse($ids->contains($this->leaver->id));
        $this->assertTrue($ids->contains($this->colleague->id));
    }

    public function test_only_a_developer_can_deactivate_and_only_clients_can_be_deactivated(): void
    {
        $this->actingAs($this->colleague, 'sanctum')->postJson("/clients/{$this->leaver->id}/deactivate")->assertForbidden();
        $this->assertNull($this->leaver->fresh()->deactivated_at);

        $other = User::factory()->developer()->create();
        $this->deactivate($other)->assertStatus(422);
        $this->assertNull($other->fresh()->deactivated_at);

        // 顧客を消す API はもう無い。
        $this->actingAs($this->developer, 'sanctum')->deleteJson("/clients/{$this->leaver->id}")->assertStatus(405);
        $this->assertDatabaseHas('users', ['id' => $this->leaver->id]);
    }

    public function test_the_public_demo_client_cannot_be_deactivated_on_the_demo_site(): void
    {
        config(['demo.enabled' => true, 'demo.accounts' => ['demo-client@lounge.takumi.ca']]);
        $demoClient = $this->memberOf($this->project, ['email' => 'demo-client@lounge.takumi.ca']);

        $this->deactivate($demoClient)->assertStatus(422);
        $this->assertNull($demoClient->fresh()->deactivated_at);

        // デモでも、ほかの顧客は止められる。
        $this->deactivate($this->leaver)->assertOk();
    }
}
