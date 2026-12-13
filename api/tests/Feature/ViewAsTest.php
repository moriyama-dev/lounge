<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\Notification;
use App\Models\PersonalAccessToken;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * 「この顧客として見る」（App\Services\ViewAs）。ログイン中の developer が顧客と全く同じ画面を
 * 閲覧専用で見る。顧客の実データを変えないこと、本人と同じ範囲しか見えないこと、
 * developer のログインより長く生きないことが要点。
 */
class ViewAsTest extends TestCase
{
    use RefreshDatabase;

    private function clientOf(Project $project): User
    {
        $client = User::factory()->client()->create();
        $client->companies()->attach($project->company_id);

        return $client;
    }

    /** ログインしたときと同じトークン（view-as はトークンのログインから出す）。 */
    private function login(User $user): string
    {
        return $user->createToken('api-token')->plainTextToken;
    }

    private function startViewing(string $developerToken, User $client): TestResponse
    {
        return $this->as($developerToken)->postJson("/clients/{$client->id}/view-as");
    }

    private function viewAs(User $client, ?User $developer = null): string
    {
        $developer ??= User::factory()->developer()->create();

        return $this->startViewing($this->login($developer), $client)->assertCreated()->json('token');
    }

    /**
     * 本番では1リクエスト＝1プロセスだが、テストではアプリが使い回され、ガードが
     * 前のリクエストの利用者（差し替え後の顧客）を覚えている。毎回忘れさせる。
     */
    private function as(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    // ------------------------------------------------------------ 見え方

    public function test_a_developer_sees_the_client_s_own_screen(): void
    {
        $project = Project::factory()->create();
        $client = $this->clientOf($project);
        $developer = User::factory()->developer()->create();

        $response = $this->startViewing($this->login($developer), $client)
            ->assertCreated()
            ->assertJsonPath('user.id', $client->id)
            ->assertJsonPath('user.role', 'client');

        $this->as($response->json('token'))->getJson('/auth/me')
            ->assertOk()
            ->assertJsonPath('data.id', $client->id)
            ->assertJsonPath('data.email', $client->email);

        // トークンは developer の行に残る（誰が見たかが分かる）。
        $token = PersonalAccessToken::where('name', 'view-as')->sole();
        $this->assertSame($developer->id, (int) $token->tokenable_id);
    }

    public function test_it_sees_exactly_what_the_client_sees(): void
    {
        $project = Project::factory()->create();
        $client = $this->clientOf($project);
        $otherProject = Project::factory()->create();
        $token = $this->viewAs($client);

        $this->as($token)->getJson("/projects/{$project->id}")->assertOk();
        // 本人が入れない他社の案件は入れない（developer の権限は使えない）。
        $this->as($token)->getJson("/projects/{$otherProject->id}")->assertStatus(403);
        // 本人が client なので、developer 専用の画面も開けない。
        $this->as($token)->getJson('/clients')->assertStatus(403);
    }

    // ------------------------------------------------------------ 閲覧専用

    public function test_it_cannot_write_anything(): void
    {
        $project = Project::factory()->create();
        $client = $this->clientOf($project);
        $token = $this->viewAs($client);

        $this->as($token)->postJson("/projects/{$project->id}/messages", ['body' => 'hello'])
            ->assertStatus(403)
            ->assertJsonPath('view_as', true);
        $this->as($token)->postJson('/requests', ['company_id' => $project->company_id, 'title' => 'x'])
            ->assertStatus(403);
        $this->as($token)->postJson('/push/subscriptions', [])->assertStatus(403);
        // 見ている最中に、別の顧客として見るトークンを出すこともできない。
        $this->as($token)->postJson("/clients/{$client->id}/view-as")->assertStatus(403);

        $this->assertSame(0, Message::count());
        $this->assertSame(1, PersonalAccessToken::where('name', 'view-as')->count());
    }

    public function test_side_effects_of_reads_are_rolled_back(): void
    {
        $project = Project::factory()->create();
        $client = $this->clientOf($project);
        $notification = Notification::create([
            'user_id' => $client->id,
            'type' => 'message_received',
            'data' => ['project_id' => $project->id],
        ]);
        $token = $this->viewAs($client);

        // スレッドを開く＝本人のお知らせを既読にする GET。見ても本人の未読は残る。
        $this->as($token)->getJson("/projects/{$project->id}/messages")->assertOk();

        $this->assertNull($notification->fresh()->read_at);
    }

    // ------------------------------------------------------------ 誰が・誰を

    public function test_only_developers_can_start_and_only_clients_can_be_viewed(): void
    {
        $developer = User::factory()->developer()->create();
        $otherDeveloper = User::factory()->developer()->create();
        $client = User::factory()->client()->create();
        $otherClient = User::factory()->client()->create();

        $this->startViewing($this->login($client), $otherClient)->assertStatus(403);

        $devToken = $this->login($developer);
        $this->startViewing($devToken, $otherDeveloper)->assertNotFound();
        $this->as($devToken)->postJson('/clients/999999/view-as')->assertNotFound();

        $this->assertSame(0, PersonalAccessToken::where('name', 'view-as')->count());
    }

    // ------------------------------------------------------------ 終わり方

    public function test_stopping_ends_only_the_view_and_the_developer_stays_signed_in(): void
    {
        $developer = User::factory()->developer()->create();
        $client = User::factory()->client()->create();
        $devToken = $this->login($developer);
        $token = $this->startViewing($devToken, $client)->assertCreated()->json('token');

        $this->as($token)->postJson('/auth/logout')->assertNoContent();

        $this->as($token)->getJson('/auth/me')->assertStatus(401);
        $this->as($devToken)->getJson('/auth/me')->assertOk()->assertJsonPath('data.id', $developer->id);
    }

    public function test_it_expires_after_two_hours_even_while_in_use(): void
    {
        $client = User::factory()->client()->create();
        $token = $this->viewAs($client);
        $expiresAt = PersonalAccessToken::where('name', 'view-as')->sole()->expires_at;

        $this->travel(119)->minutes();
        $this->as($token)->getJson('/auth/me')->assertOk();
        // 使っても延びない（普通のログインは使うたびに 30 日延びる）。
        $this->assertEquals($expiresAt, PersonalAccessToken::where('name', 'view-as')->sole()->expires_at);

        $this->travel(2)->minutes();
        $this->as($token)->getJson('/auth/me')->assertStatus(401);
    }

    public function test_it_ends_when_the_developer_signs_out(): void
    {
        $developer = User::factory()->developer()->create();
        $client = User::factory()->client()->create();
        $devToken = $this->login($developer);
        $token = $this->startViewing($devToken, $client)->assertCreated()->json('token');

        $this->as($devToken)->postJson('/auth/logout')->assertNoContent();

        $this->as($token)->getJson('/auth/me')->assertStatus(401);
        $this->assertSame(0, PersonalAccessToken::where('name', 'view-as')->count());
    }

    public function test_it_ends_when_the_client_is_deactivated_or_the_viewer_is_no_longer_a_developer(): void
    {
        $developer = User::factory()->developer()->create();
        $client = User::factory()->client()->create();
        $other = User::factory()->client()->create();
        $devToken = $this->login($developer);
        $first = $this->startViewing($devToken, $client)->assertCreated()->json('token');
        $second = $this->startViewing($devToken, $other)->assertCreated()->json('token');

        // 見ている途中で、その顧客の利用を止めた（担当者の交代・退職）。
        $this->as($devToken)->postJson("/clients/{$client->id}/deactivate")->assertOk();
        $this->as($first)->getJson('/auth/me')->assertStatus(401);

        $developer->update(['role' => 'client']);
        $this->as($second)->getJson('/auth/me')->assertStatus(401);
    }

    // ------------------------------------------------------------ 付け忘れの防止

    public function test_every_signed_in_route_goes_through_the_view_as_middleware(): void
    {
        $missing = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => in_array('auth:sanctum', $route->gatherMiddleware(), true))
            ->reject(fn ($route) => in_array('view-as', $route->gatherMiddleware(), true))
            ->map(fn ($route) => implode('|', $route->methods()).' '.$route->uri())
            ->values()
            ->all();

        $this->assertSame([], $missing, 'Routes that a view-as token could use as the developer');
    }

    public function test_the_old_shared_shadow_password_login_is_gone(): void
    {
        $client = User::factory()->client()->create();

        $this->postJson('/auth/login', ['email' => 'shadow+'.$client->id.'@takumi.ca', 'password' => 'anything'])
            ->assertStatus(401);
    }
}
