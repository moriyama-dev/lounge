<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Message;
use App\Models\Notification;
use App\Models\Project;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\PushNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * メッセージ（§31）：「なんでも相談」（顧客 1 人と developer の 1 対 1）・未読・添付・編集・リアクション・プロジェクトへ移す。
 *
 * 守りたいこと
 *   1. 相談は本人と developer にしか見えない（同じ会社の担当者にも見えない。他人の相談は 404）。
 *   2. プロジェクトが無い顧客でも、相談には書ける（行き止まりにしない）。
 *   3. 添付は画像と PDF だけ・大きさと合計に上限・見られる人だけが受け取れる。
 *   4. 編集は自分のものを 24 時間まで。移すのは developer だけ、相手の会社のプロジェクトへだけ。
 */
class MessageTest extends TestCase
{
    use RefreshDatabase;

    private FakePushNotifier $push;

    protected function setUp(): void
    {
        parent::setUp();
        config(['webpush.public_key' => 'test-public', 'webpush.private_key' => 'test-private']);
        $this->push = new FakePushNotifier;
        $this->app->instance(PushNotifier::class, $this->push);
        $this->withoutDefer();
        Storage::fake(Attachment::DISK);
    }

    private function clientOf(Project $project): User
    {
        $client = User::factory()->client()->create();
        $client->companies()->attach($project->company_id);

        return $client;
    }

    private function subscribe(User $user): void
    {
        $endpoint = 'https://fcm.googleapis.com/fcm/send/'.uniqid();
        PushSubscription::create([
            'user_id' => $user->id,
            'endpoint' => $endpoint,
            'endpoint_hash' => PushSubscription::hashEndpoint($endpoint),
            'public_key' => 'p256dh',
            'auth_token' => 'auth',
            'locale' => 'ja',
        ]);
    }

    public function test_a_client_without_projects_can_ask_in_the_direct_chat_and_the_studio_is_told(): void
    {
        $dev = User::factory()->developer()->create();
        $client = User::factory()->client()->create();
        $this->subscribe($dev);

        $list = $this->actingAs($client)->getJson('/conversations')->assertOk();
        $this->assertSame("dm:{$client->id}", $list->json('data.0.key'));
        $this->assertCount(1, $list->json('data'));

        $this->actingAs($client)->postJson("/dm/{$client->id}/messages", ['body' => "Quick\nquestion"])
            ->assertCreated()
            ->assertJsonPath('data.dm_user_id', $client->id)
            ->assertJsonPath('data.project_id', null);

        $this->assertSame([$dev->id], $this->push->recipients());
        $sent = $this->push->sent[0];
        $this->assertSame("/messages?dm={$client->id}", strtok($sent['url'], '&'));
        $this->assertStringContainsString('なんでも相談', $sent['body']);
        $this->assertStringContainsString('Quick question', $sent['body']);
        $this->assertSame(1, Notification::where('user_id', $dev->id)->where('type', 'dm_received')->count());

        // developer の返事は本人にだけ届く。
        $this->push->sent = [];
        $this->subscribe($client);
        $this->actingAs($dev)->postJson("/dm/{$client->id}/messages", ['body' => 'Sure!'])->assertCreated();
        $this->assertSame([$client->id], $this->push->recipients());
    }

    public function test_the_direct_chat_is_private_even_from_colleagues_at_the_same_company(): void
    {
        $dev = User::factory()->developer()->create();
        $project = Project::factory()->create();
        $client = $this->clientOf($project);
        $colleague = $this->clientOf($project);
        $this->subscribe($colleague);

        $this->actingAs($client)->postJson("/dm/{$client->id}/messages", ['body' => 'Just between us'])->assertCreated();

        $this->assertSame([], array_values(array_intersect([$colleague->id], $this->push->recipients())));
        $this->actingAs($colleague)->getJson("/dm/{$client->id}/messages")->assertNotFound();
        $this->actingAs($colleague)->postJson("/dm/{$client->id}/messages", ['body' => 'Hi'])->assertNotFound();
        // developer 宛ての「相談」は無い（相手は顧客だけ）。
        $this->actingAs($client)->getJson("/dm/{$dev->id}/messages")->assertNotFound();
        $this->actingAs($dev)->getJson("/dm/{$dev->id}/messages")->assertNotFound();
        // developer は読める。
        $this->actingAs($dev)->getJson("/dm/{$client->id}/messages")->assertOk()->assertJsonCount(1, 'data');

        // 同僚の一覧に、ほかの人の相談は出ない。
        $keys = collect($this->actingAs($colleague)->getJson('/conversations')->json('data'))->pluck('key');
        $this->assertSame(["dm:{$colleague->id}", "project:{$project->id}"], $keys->all());
    }

    public function test_unread_counts_and_the_read_marker(): void
    {
        $dev = User::factory()->developer()->create();
        $client = User::factory()->client()->create();

        $first = Message::create(['dm_user_id' => $client->id, 'user_id' => $dev->id, 'body' => 'one']);
        Message::create(['dm_user_id' => $client->id, 'user_id' => $dev->id, 'body' => 'two']);
        Message::create(['dm_user_id' => $client->id, 'user_id' => $client->id, 'body' => 'mine']);

        $this->actingAs($client)->getJson('/conversations')->assertJsonPath('data.0.unread', 2);

        // 件数だけ見る（?peek=1）ときは読んだことにしない。
        $this->actingAs($client)->getJson("/dm/{$client->id}/messages?peek=1")->assertJsonPath('meta.last_read_id', 0);
        $this->actingAs($client)->getJson('/conversations')->assertJsonPath('data.0.unread', 2);

        // 開く → そのときの線は「前に読んだところ」。次からは 0。
        $this->actingAs($client)->getJson("/dm/{$client->id}/messages")->assertJsonPath('meta.last_read_id', 0);
        $this->actingAs($client)->getJson('/conversations')->assertJsonPath('data.0.unread', 0);
        $this->assertGreaterThan($first->id, $this->actingAs($client)->getJson("/dm/{$client->id}/messages")->json('meta.last_read_id'));
    }

    public function test_opening_the_direct_chat_marks_its_bell_notifications_read(): void
    {
        $dev = User::factory()->developer()->create();
        $client = User::factory()->client()->create();
        $this->actingAs($client)->postJson("/dm/{$client->id}/messages", ['body' => 'hi'])->assertCreated();
        $this->assertSame(1, $dev->notifications()->whereNull('read_at')->count());

        $this->actingAs($dev)->getJson("/dm/{$client->id}/messages")->assertOk();

        $this->assertSame(0, $dev->notifications()->whereNull('read_at')->count());
    }

    public function test_attachments_are_images_or_pdfs_and_only_people_in_the_conversation_can_fetch_them(): void
    {
        $dev = User::factory()->developer()->create();
        $project = Project::factory()->create();
        $client = $this->clientOf($project);
        $colleague = $this->clientOf($project);

        $res = $this->actingAs($client)->post("/dm/{$client->id}/messages", [
            'body' => '',
            'files' => [
                UploadedFile::fake()->image('screen shot.png', 40, 40),
                UploadedFile::fake()->create('quote.pdf', 20, 'application/pdf'),
            ],
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->assertCount(2, $res->json('data.attachments'));
        $this->assertTrue($res->json('data.attachments.0.is_image'));
        $this->assertSame('screen shot.png', $res->json('data.attachments.0.filename'));
        $id = $res->json('data.attachments.0.id');
        $path = Attachment::find($id)->path;
        $this->assertStringStartsWith('attachments/', $path);
        $this->assertStringNotContainsString('screen', $path);
        Storage::disk(Attachment::DISK)->assertExists($path);

        $this->actingAs($client)->get("/attachments/{$id}")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($dev)->get("/attachments/{$id}")->assertOk();
        $this->actingAs($colleague)->getJson("/attachments/{$id}")->assertNotFound();

        // ベルの抜粋は、本文が無ければファイル名。
        $this->assertStringContainsString('screen shot.png', Notification::where('user_id', $dev->id)->first()->data['excerpt']);
    }

    public function test_unsafe_or_oversized_files_are_rejected(): void
    {
        $client = User::factory()->client()->create();
        $post = fn (array $files) => $this->actingAs($client)
            ->post("/dm/{$client->id}/messages", ['body' => 'x', 'files' => $files], ['Accept' => 'application/json']);

        $post([UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')])
            ->assertUnprocessable();
        $post([UploadedFile::fake()->createWithContent('page.html', '<html><script>alert(1)</script></html>')])
            ->assertUnprocessable();
        // 拡張子だけ png にした HTML も通さない（中身で判定する）。
        // （偽のファイルは拡張子で種類を決めてしまうので、本物の一時ファイルで確かめる）
        $tmp = tempnam(sys_get_temp_dir(), 'att');
        file_put_contents($tmp, '<html><body><script>alert(1)</script></body></html>');
        $post([new UploadedFile($tmp, 'fake.png', 'image/png', null, true)])
            ->assertUnprocessable();
        $post([UploadedFile::fake()->create('huge.pdf', config('messages.attachments.max_file_kb') + 1, 'application/pdf')])
            ->assertUnprocessable();
        $post(array_fill(0, config('messages.attachments.max_files') + 1, UploadedFile::fake()->image('a.png')))
            ->assertUnprocessable();

        $this->assertSame(0, Message::count());
        $this->assertSame(0, Attachment::count());
    }

    public function test_each_person_has_an_attachment_storage_limit(): void
    {
        config(['messages.attachments.quota_mb' => 1]);
        $client = User::factory()->client()->create();
        $send = fn () => $this->actingAs($client)->post("/dm/{$client->id}/messages", [
            'files' => [UploadedFile::fake()->create('a.pdf', 600, 'application/pdf')],
        ], ['Accept' => 'application/json']);

        $send()->assertCreated();
        $send()->assertUnprocessable()->assertJsonPath('attachment_quota', true);
    }

    public function test_an_empty_or_overlong_message_is_rejected(): void
    {
        $client = User::factory()->client()->create();
        $this->actingAs($client)->postJson("/dm/{$client->id}/messages", ['body' => '   '])->assertUnprocessable();
        $this->actingAs($client)->postJson("/dm/{$client->id}/messages", ['body' => str_repeat('a', 10001)])->assertUnprocessable();
    }

    public function test_people_can_edit_their_own_message_for_a_day(): void
    {
        $dev = User::factory()->developer()->create();
        $client = User::factory()->client()->create();
        $mine = Message::create(['dm_user_id' => $client->id, 'user_id' => $client->id, 'body' => 'Helo']);
        $theirs = Message::create(['dm_user_id' => $client->id, 'user_id' => $dev->id, 'body' => 'Hi']);

        $this->actingAs($client)->patchJson("/messages/{$mine->id}", ['body' => 'Hello'])
            ->assertOk()
            ->assertJsonPath('data.body', 'Hello')
            ->assertJsonPath('data.can_edit', true);
        $this->assertNotNull($mine->fresh()->edited_at);

        $this->actingAs($client)->patchJson("/messages/{$theirs->id}", ['body' => 'changed'])->assertForbidden();

        $this->travel(25)->hours();
        $this->actingAs($client)->patchJson("/messages/{$mine->id}", ['body' => 'late'])
            ->assertUnprocessable()->assertJsonPath('edit_expired', true);
        $this->assertSame('Hello', $mine->fresh()->body);
    }

    public function test_reactions_toggle_and_outsiders_cannot_react(): void
    {
        $dev = User::factory()->developer()->create();
        $client = User::factory()->client()->create();
        $other = User::factory()->client()->create();
        $msg = Message::create(['dm_user_id' => $client->id, 'user_id' => $client->id, 'body' => 'Can you check?']);

        $this->actingAs($dev)->postJson("/messages/{$msg->id}/reactions", ['emoji' => 'eyes'])
            ->assertOk()
            ->assertJsonPath('data.reactions.0.emoji', '👀')
            ->assertJsonPath('data.reactions.0.count', 1)
            ->assertJsonPath('data.reactions.0.mine', true);
        $this->actingAs($dev)->postJson("/messages/{$msg->id}/reactions", ['emoji' => 'eyes'])
            ->assertOk()->assertJsonCount(0, 'data.reactions');

        $this->actingAs($dev)->postJson("/messages/{$msg->id}/reactions", ['emoji' => 'heart'])->assertUnprocessable();
        $this->actingAs($other)->postJson("/messages/{$msg->id}/reactions", ['emoji' => 'eyes'])->assertNotFound();
        // リアクションではお知らせを作らない（静かに「見ました」を伝えるため）。
        $this->assertSame(0, Notification::count());
    }

    public function test_the_studio_can_move_a_direct_chat_thread_into_the_clients_project(): void
    {
        $dev = User::factory()->developer()->create();
        $project = Project::factory()->create();
        $client = $this->clientOf($project);
        $foreign = Project::factory()->create();

        $root = Message::create(['dm_user_id' => $client->id, 'user_id' => $client->id, 'body' => 'The logo looks blurry']);
        $reply = Message::create(['dm_user_id' => $client->id, 'user_id' => $dev->id, 'parent_id' => $root->id, 'body' => 'Checking']);
        $deep = Message::create(['dm_user_id' => $client->id, 'user_id' => $client->id, 'parent_id' => $reply->id, 'body' => 'Thanks']);

        $this->actingAs($client)->postJson("/messages/{$root->id}/move", ['project_id' => $project->id])->assertForbidden();
        $this->actingAs($dev)->postJson("/messages/{$root->id}/move", ['project_id' => $foreign->id])->assertUnprocessable();
        $this->actingAs($dev)->postJson("/messages/{$reply->id}/move", ['project_id' => $project->id])->assertUnprocessable();

        $this->actingAs($dev)->postJson("/messages/{$root->id}/move", ['project_id' => $project->id])
            ->assertOk()->assertJsonPath('moved', 3);

        foreach ([$root, $reply, $deep] as $m) {
            $this->assertSame($project->id, $m->fresh()->project_id);
            $this->assertNull($m->fresh()->dm_user_id);
        }
        $marker = Message::where('dm_user_id', $client->id)->sole();
        $this->assertSame('moved', $marker->kind);
        $this->assertSame($project->id, $marker->meta['project_id']);

        $dm = $this->actingAs($client)->getJson("/dm/{$client->id}/messages")->assertOk();
        $this->assertSame('moved', $dm->json('data.0.kind'));
        $this->assertSame($project->title, $dm->json('data.0.meta.project_title'));
        $this->actingAs($client)->getJson("/projects/{$project->id}/messages")->assertOk()
            ->assertJsonPath('data.0.replies.0.replies.0.body', 'Thanks');
    }

    public function test_a_stopped_clients_chat_stays_readable_but_closed(): void
    {
        $dev = User::factory()->developer()->create();
        $client = User::factory()->client()->create();
        Message::create(['dm_user_id' => $client->id, 'user_id' => $client->id, 'body' => 'Old note']);
        $client->forceFill(['deactivated_at' => now()])->save();

        $this->actingAs($dev)->getJson("/dm/{$client->id}/messages")->assertOk()->assertJsonPath('meta.can_post', false);
        $this->actingAs($dev)->postJson("/dm/{$client->id}/messages", ['body' => 'Hello?'])->assertUnprocessable();

        $row = collect($this->actingAs($dev)->getJson('/conversations')->json('data'))->firstWhere('key', "dm:{$client->id}");
        $this->assertTrue($row['deactivated']);
    }

    public function test_replies_must_stay_in_the_same_conversation(): void
    {
        $project = Project::factory()->create();
        $client = $this->clientOf($project);
        $projectMessage = Message::create(['project_id' => $project->id, 'user_id' => $client->id, 'body' => 'In the project']);

        $this->actingAs($client)->postJson("/dm/{$client->id}/messages", ['body' => 'x', 'parent_id' => $projectMessage->id])
            ->assertNotFound();
    }
}
