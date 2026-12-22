<?php

namespace Tests\Feature;

use App\Models\Call;
use App\Models\Company;
use App\Models\Message;
use App\Models\Project;
use App\Models\User;
use App\Services\PushNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ミーティング（§32）。メッセージの 2 つの置き場所（プロジェクト・「なんでも相談」）から始められ、
 * 作った後の操作は /calls/{call}/… の 1 組にまとまっている。
 *
 * 守りたいこと:
 *   1. 「なんでも相談」のミーティングは、その顧客と developer だけのもの。同じ会社のほかの担当者も入れない。
 *   2. /calls/{call}/… は project.access を通らない。呼ばれていない人・置き場所を見られなくなった人・
 *      ホストに外された人は、番号を当てても入れない。
 *   3. やり取りに残る目印は、未読の数に数えない（知らせるのは着信の役目）。
 */
class MeetingTest extends TestCase
{
    use RefreshDatabase;

    private function developer(): User
    {
        return User::factory()->developer()->create();
    }

    private function clientOf(?Company $company = null): User
    {
        $client = User::factory()->client()->create();
        $client->companies()->attach(($company ?? Company::factory()->create())->id);

        return $client;
    }

    public function test_a_client_can_start_a_meeting_from_the_one_to_one_chat(): void
    {
        $developer = $this->developer();
        $client = $this->clientOf();

        $this->actingAs($client, 'sanctum')
            ->postJson("/dm/{$client->id}/calls")
            ->assertCreated()
            ->assertJsonPath('data.status', 'live')
            ->assertJsonPath('data.project_id', null)
            ->assertJsonPath('data.dm_user_id', $client->id)
            ->assertJsonPath('data.channel.kind', 'dm')
            ->assertJsonPath('data.is_host', true);

        $call = Call::sole();

        $this->assertEqualsCanonicalizing(
            [$developer->id, $client->id],
            $call->participants()->pluck('user_id')->all()
        );

        // developer の画面で鳴る。置き場所は「なんでも相談」。
        $this->actingAs($developer, 'sanctum')
            ->getJson('/calls/ringing')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.channel.kind', 'dm')
            ->assertJsonPath('data.0.channel.id', $client->id);
    }

    public function test_a_developer_can_call_a_client_from_their_chat(): void
    {
        $developer = $this->developer();
        $company = Company::factory()->create();
        $client = $this->clientOf($company);
        $colleague = $this->clientOf($company);

        $this->actingAs($developer, 'sanctum')
            ->postJson("/dm/{$client->id}/calls")
            ->assertCreated();

        $this->actingAs($client, 'sanctum')->getJson('/calls/ringing')->assertJsonCount(1, 'data');
        // 同じ会社のほかの担当者は、1 対 1 の相談には呼ばれない。
        $this->actingAs($colleague, 'sanctum')->getJson('/calls/ringing')->assertJsonCount(0, 'data');
    }

    public function test_nobody_else_can_reach_a_chat_meeting(): void
    {
        $developer = $this->developer();
        $company = Company::factory()->create();
        $client = $this->clientOf($company);
        $colleague = $this->clientOf($company);

        $this->actingAs($developer, 'sanctum')->postJson("/dm/{$client->id}/calls")->assertCreated();
        $call = Call::sole();

        // 他人の相談からは始められない。その人がいるかどうかも分からないように 404。
        $this->actingAs($colleague, 'sanctum')->postJson("/dm/{$client->id}/calls")->assertNotFound();
        $this->actingAs($colleague, 'sanctum')->getJson("/dm/{$client->id}/calls/invitees")->assertNotFound();

        // 番号を当てても、呼ばれていない人は入れない。
        $this->actingAs($colleague, 'sanctum')->getJson("/calls/{$call->id}")->assertStatus(403);
        $this->actingAs($colleague, 'sanctum')->postJson("/calls/{$call->id}/join")->assertStatus(403);
        $this->actingAs($colleague, 'sanctum')->postJson("/calls/{$call->id}/heartbeat")->assertStatus(403);
        $this->actingAs($colleague, 'sanctum')
            ->postJson("/calls/{$call->id}/signals", ['signals' => [
                ['to_user_id' => $client->id, 'type' => 'offer', 'payload' => ['sdp' => 'v=0']],
            ]])
            ->assertStatus(403);

        $this->assertDatabaseCount('call_signals', 0);
    }

    public function test_the_room_works_without_a_project(): void
    {
        $developer = $this->developer();
        $client = $this->clientOf();

        $this->actingAs($developer, 'sanctum')->postJson("/dm/{$client->id}/calls")->assertCreated();
        $call = Call::sole();
        $base = "/calls/{$call->id}";

        $this->actingAs($developer, 'sanctum')->getJson($base)
            ->assertOk()
            ->assertJsonPath('data.channel.title', $client->name);

        $this->actingAs($developer, 'sanctum')->postJson("{$base}/join")->assertOk();
        $this->actingAs($client, 'sanctum')->postJson("{$base}/join")->assertOk();

        $this->actingAs($developer, 'sanctum')
            ->postJson("{$base}/signals", ['signals' => [
                ['to_user_id' => $client->id, 'type' => 'offer', 'payload' => ['sdp' => 'v=0']],
            ]])
            ->assertOk()
            ->assertJsonPath('accepted', 1);

        $this->actingAs($client, 'sanctum')
            ->postJson("{$base}/heartbeat", ['after' => 0])
            ->assertOk()
            ->assertJsonCount(1, 'signals')
            ->assertJsonCount(2, 'participants');

        // ホスト（始めた人）だけが全員を切れる。
        $this->actingAs($client, 'sanctum')->postJson("{$base}/end")->assertStatus(403);
        $this->actingAs($client, 'sanctum')->postJson("{$base}/leave")->assertOk();
        $this->assertSame('live', $call->fresh()->status);

        $this->actingAs($developer, 'sanctum')->postJson("{$base}/end")->assertOk();
        $this->assertSame('ended', $call->fresh()->status);
        $this->assertDatabaseCount('call_signals', 0);
    }

    /**
     * シグナルの中身は、1 文字も変えずに相手へ渡す。
     *
     * Laravel の標準の整形（前後の空白を落とす・空文字を null にする）が掛かると、SDP の最後の改行が消える。
     * Chrome は最後の行が改行で終わっていない SDP を「Invalid SDP line」で受け付けないので、
     * 誰ともつながらなくなる（2026-12-22 に、2 つのブラウザで実際につないで見つけた）。
     */
    public function test_signals_reach_the_other_side_byte_for_byte(): void
    {
        $developer = $this->developer();
        $project = Project::factory()->create();
        $client = $this->clientOf($project->company);

        $this->actingAs($developer, 'sanctum')->postJson("/projects/{$project->id}/calls")->assertCreated();
        $call = Call::sole();
        $this->actingAs($client, 'sanctum')->postJson("/calls/{$call->id}/join")->assertOk();

        $sdp = "v=0\r\nm=application 9 UDP/DTLS/SCTP webrtc-datachannel\r\na=max-message-size:262144\r\n";
        $after = 0;

        // 共通の入口と、前からあるプロジェクトの入口の両方。
        foreach (["/calls/{$call->id}/signals", "/projects/{$project->id}/calls/{$call->id}/signals"] as $url) {
            $this->actingAs($developer, 'sanctum')
                ->postJson($url, ['signals' => [
                    ['to_user_id' => $client->id, 'type' => 'offer', 'payload' => ['type' => 'offer', 'sdp' => $sdp]],
                    ['to_user_id' => $client->id, 'type' => 'candidate', 'payload' => ['candidate' => '', 'sdpMid' => '0']],
                ]])
                ->assertOk()
                ->assertJsonPath('accepted', 2);

            $room = $this->actingAs($client, 'sanctum')
                ->postJson("/calls/{$call->id}/heartbeat", ['after' => $after])
                ->assertOk()
                ->assertJsonCount(2, 'signals')
                ->json();

            $this->assertSame($sdp, $room['signals'][0]['payload']['sdp']);
            $this->assertSame('', $room['signals'][1]['payload']['candidate']);
            $after = $room['last_signal_id'];
        }
    }

    public function test_a_project_meeting_uses_the_same_room_and_stays_closed_to_other_companies(): void
    {
        $project = Project::factory()->create();
        $developer = $this->developer();
        $client = $this->clientOf($project->company);
        $outsider = $this->clientOf();

        $this->actingAs($developer, 'sanctum')->postJson("/projects/{$project->id}/calls")->assertCreated();
        $call = Call::sole();

        $this->actingAs($client, 'sanctum')->getJson("/calls/{$call->id}")
            ->assertOk()
            ->assertJsonPath('data.channel.kind', 'project')
            ->assertJsonPath('data.channel.title', $project->title);
        $this->actingAs($client, 'sanctum')->postJson("/calls/{$call->id}/join")->assertOk();

        $this->actingAs($outsider, 'sanctum')->getJson("/calls/{$call->id}")->assertStatus(403);
        $this->actingAs($outsider, 'sanctum')->postJson("/calls/{$call->id}/join")->assertStatus(403);
    }

    public function test_someone_who_left_the_company_cannot_enter_with_an_old_invitation(): void
    {
        $project = Project::factory()->create();
        $developer = $this->developer();
        $client = $this->clientOf($project->company);

        $this->actingAs($developer, 'sanctum')
            ->postJson("/projects/{$project->id}/calls", ['scheduled_at' => now()->addDay()->toIso8601String()])
            ->assertCreated();
        $call = Call::sole();

        // 参加者の行は残っているが、もうその会社の担当者ではない。
        $client->companies()->detach();

        $this->actingAs($client, 'sanctum')->getJson("/calls/{$call->id}")->assertStatus(403);
        $this->actingAs($client, 'sanctum')->postJson("/calls/{$call->id}/join")->assertStatus(403);
        $this->assertSame('scheduled', $call->fresh()->status);
    }

    public function test_the_host_can_remove_a_participant_who_then_cannot_return(): void
    {
        $developer = $this->developer();
        $client = $this->clientOf();

        $this->actingAs($developer, 'sanctum')->postJson("/dm/{$client->id}/calls")->assertCreated();
        $call = Call::sole();
        $base = "/calls/{$call->id}";

        $this->actingAs($developer, 'sanctum')->postJson("{$base}/join")->assertOk();
        $this->actingAs($client, 'sanctum')->postJson("{$base}/join")->assertOk();

        // ホストではない人は外せない。ホストも自分は外せない。
        $this->actingAs($client, 'sanctum')
            ->postJson("{$base}/participants/{$developer->id}/remove")->assertStatus(403);
        $this->actingAs($developer, 'sanctum')
            ->postJson("{$base}/participants/{$developer->id}/remove")->assertStatus(422);

        $this->actingAs($developer, 'sanctum')
            ->postJson("{$base}/participants/{$client->id}/remove")->assertOk();

        // 相手のブラウザは、次の heartbeat で理由つきの 403 を受け取る。
        $this->actingAs($client, 'sanctum')
            ->postJson("{$base}/heartbeat")
            ->assertStatus(403)
            ->assertJsonPath('removed', true);
        $this->actingAs($client, 'sanctum')->postJson("{$base}/join")->assertStatus(403);
        $this->actingAs($client, 'sanctum')
            ->postJson("{$base}/signals", ['signals' => [
                ['to_user_id' => $developer->id, 'type' => 'offer', 'payload' => ['sdp' => 'v=0']],
            ]])
            ->assertStatus(403);

        // 外された人は、鳴らし直しても鳴らない。名簿には「外した」と出る。
        $this->actingAs($developer, 'sanctum')->postJson("{$base}/ring")->assertOk()->assertJsonPath('rung', 0);
        $this->actingAs($client, 'sanctum')->getJson('/calls/ringing')->assertJsonCount(0, 'data');

        $roster = collect($this->actingAs($developer, 'sanctum')->postJson("{$base}/heartbeat")->json('participants'));
        $this->assertTrue($roster->firstWhere('user_id', $client->id)['removed']);
        $this->assertFalse($roster->firstWhere('user_id', $client->id)['is_live']);
    }

    public function test_ringing_again_reaches_someone_who_missed_the_first_ring(): void
    {
        $developer = $this->developer();
        $client = $this->clientOf();

        $this->actingAs($developer, 'sanctum')->postJson("/dm/{$client->id}/calls")->assertCreated();
        $call = Call::sole();
        $this->actingAs($developer, 'sanctum')->postJson("/calls/{$call->id}/join")->assertOk();

        // 鳴らすのは始まった直後だけ。5 分たつと、相手の画面ではもう鳴っていない。
        $call->update(['started_at' => now()->subMinutes(5)]);
        $this->actingAs($client, 'sanctum')->getJson('/calls/ringing')->assertJsonCount(0, 'data');

        // 入っていない人は鳴らし直せない。
        $this->actingAs($client, 'sanctum')->postJson("/calls/{$call->id}/ring")->assertStatus(409);

        $this->actingAs($developer, 'sanctum')
            ->postJson("/calls/{$call->id}/ring")
            ->assertOk()
            ->assertJsonPath('rung', 1);

        $this->actingAs($client, 'sanctum')->getJson('/calls/ringing')->assertJsonCount(1, 'data');

        // 断った人も、もう一度呼べる。
        $this->actingAs($client, 'sanctum')->postJson("/calls/{$call->id}/decline")->assertOk();
        $this->actingAs($client, 'sanctum')->getJson('/calls/ringing')->assertJsonCount(0, 'data');
        $this->actingAs($developer, 'sanctum')->postJson("/calls/{$call->id}/ring")->assertJsonPath('rung', 1);
        $this->actingAs($client, 'sanctum')->getJson('/calls/ringing')->assertJsonCount(1, 'data');
    }

    public function test_ringing_again_only_reaches_people_of_that_conversation(): void
    {
        $developer = $this->developer();
        $client = $this->clientOf();
        $stranger = $this->clientOf();

        $this->actingAs($developer, 'sanctum')->postJson("/dm/{$client->id}/calls")->assertCreated();
        $call = Call::sole();
        $this->actingAs($developer, 'sanctum')->postJson("/calls/{$call->id}/join")->assertOk();

        $this->actingAs($developer, 'sanctum')
            ->postJson("/calls/{$call->id}/ring", ['user_ids' => [$stranger->id]])
            ->assertOk()
            ->assertJsonPath('rung', 0);

        $this->assertDatabaseMissing('call_participants', ['call_id' => $call->id, 'user_id' => $stranger->id]);
        $this->actingAs($stranger, 'sanctum')->getJson('/calls/ringing')->assertJsonCount(0, 'data');
    }

    public function test_starting_again_in_the_same_conversation_joins_the_meeting_in_progress(): void
    {
        $developer = $this->developer();
        $client = $this->clientOf();

        $first = $this->actingAs($developer, 'sanctum')
            ->postJson("/dm/{$client->id}/calls")->assertCreated()->json('data.id');

        // 相手が同時に「開始」を押しても、部屋は 2 つにならない。
        $second = $this->actingAs($client, 'sanctum')
            ->postJson("/dm/{$client->id}/calls")->assertOk()->json('data.id');

        $this->assertSame($first, $second);
        $this->assertDatabaseCount('calls', 1);
        $this->assertSame(1, Message::where('kind', 'call')->count());
    }

    public function test_my_meetings_lists_only_the_ones_i_am_invited_to(): void
    {
        $developer = $this->developer();
        $project = Project::factory()->create();
        $client = $this->clientOf($project->company);
        $other = $this->clientOf();

        $this->actingAs($developer, 'sanctum')->postJson("/dm/{$client->id}/calls")->assertCreated();
        $this->actingAs($developer, 'sanctum')
            ->postJson("/projects/{$project->id}/calls", [
                'title' => '定例',
                'scheduled_at' => now()->addDay()->toIso8601String(),
            ])
            ->assertCreated();
        $this->actingAs($developer, 'sanctum')->postJson("/dm/{$other->id}/calls")->assertCreated();

        $this->actingAs($developer, 'sanctum')->getJson('/meetings')->assertOk()->assertJsonCount(3, 'data');

        $mine = $this->actingAs($client, 'sanctum')->getJson('/meetings')->assertOk()->assertJsonCount(2, 'data');
        // 進行中が先、予定が後。
        $mine->assertJsonPath('data.0.status', 'live')
            ->assertJsonPath('data.0.channel.kind', 'dm')
            ->assertJsonPath('data.1.status', 'scheduled')
            ->assertJsonPath('data.1.channel.title', $project->title);

        $this->actingAs($other, 'sanctum')->getJson('/meetings')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_the_meeting_leaves_a_mark_in_the_conversation_without_counting_as_unread(): void
    {
        $project = Project::factory()->create();
        $developer = $this->developer();
        $client = $this->clientOf($project->company);
        $colleague = $this->clientOf($project->company);

        $this->actingAs($developer, 'sanctum')
            ->postJson("/projects/{$project->id}/calls", ['user_ids' => [$client->id]])
            ->assertCreated();
        $call = Call::sole();

        $unread = collect($this->actingAs($client, 'sanctum')->getJson('/conversations')->json('data'))
            ->firstWhere('key', "project:{$project->id}");
        $this->assertSame(0, $unread['unread']);
        $this->assertSame('call', $unread['last']['kind']);
        $this->assertSame('', $unread['last']['excerpt']);

        $this->actingAs($client, 'sanctum')
            ->getJson("/projects/{$project->id}/messages")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.kind', 'call')
            ->assertJsonPath('data.0.call.id', $call->id)
            ->assertJsonPath('data.0.call.status', 'live')
            ->assertJsonPath('data.0.call.can_join', true)
            ->assertJsonPath('data.0.call.is_host', false)
            ->assertJsonPath('data.0.can_edit', false);

        // 呼ばれていない担当者にも目印は見えるが、「参加」は出ない。
        $this->actingAs($colleague, 'sanctum')
            ->getJson("/projects/{$project->id}/messages")
            ->assertJsonPath('data.0.call.can_join', false);

        // 目印には、返信もリアクションも付けられない。
        $mark = Message::where('kind', 'call')->sole();
        $this->actingAs($client, 'sanctum')
            ->postJson("/projects/{$project->id}/messages", ['body' => 'x', 'parent_id' => $mark->id])
            ->assertNotFound();
        $this->actingAs($client, 'sanctum')
            ->postJson("/messages/{$mark->id}/reactions", ['emoji' => 'thumbsup'])
            ->assertStatus(422);

        // 誰も出ないまま終わった。
        $this->actingAs($developer, 'sanctum')->postJson("/calls/{$call->id}/end")->assertOk();

        $this->actingAs($client, 'sanctum')
            ->getJson("/projects/{$project->id}/messages")
            ->assertJsonPath('data.0.call.status', 'ended')
            ->assertJsonPath('data.0.call.answered', false)
            ->assertJsonPath('data.0.call.can_join', false);
    }

    public function test_a_scheduled_chat_meeting_notifies_and_opens_the_chat(): void
    {
        $developer = $this->developer();
        $client = $this->clientOf();

        $this->actingAs($developer, 'sanctum')
            ->postJson("/dm/{$client->id}/calls", [
                'title' => '打ち合わせ',
                'scheduled_at' => now()->addDay()->toIso8601String(),
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'scheduled');

        $call = Call::sole();
        $notification = $client->notifications()->where('type', 'call_scheduled')->sole();

        $this->assertSame($call->id, $notification->data['call_id']);
        $this->assertSame($client->id, $notification->data['dm_user_id']);
        $this->assertArrayNotHasKey('project_id', $notification->data);

        $push = app(PushNotifier::class);
        $this->assertSame("/messages?dm={$client->id}", $push->url($client, 'call_scheduled', $notification->data));
        $this->assertSame("/meetings/{$call->id}", $push->url($client, 'call_incoming', $notification->data));

        // プロジェクト名が無いので、名前を入れない文面になる（「:project_title」が残らない）。
        $payload = $push->payload($client, 'call_incoming', $notification->data, null, 'en');
        $this->assertSame('Tap to join', $payload['body']);
        $this->assertStringContainsString($developer->name, $payload['title']);

        $project = Project::factory()->create(['title' => 'New Website']);
        $payload = $push->payload($client, 'call_incoming', [
            'call_id' => 1, 'host_name' => 'A', 'project_id' => $project->id, 'project_title' => $project->title,
        ], null, 'en');
        $this->assertSame('New Website — tap to join', $payload['body']);
    }

    public function test_a_closed_chat_cannot_start_a_meeting(): void
    {
        $developer = $this->developer();
        $client = $this->clientOf();
        $client->forceFill(['deactivated_at' => now()])->save();

        // 利用を止めた顧客の相談は、記録として読めるだけ。
        $this->actingAs($developer, 'sanctum')
            ->postJson("/dm/{$client->id}/calls")
            ->assertStatus(422);

        $this->assertDatabaseCount('calls', 0);
    }

    public function test_the_old_project_routes_still_run_the_room(): void
    {
        $project = Project::factory()->create();
        $developer = $this->developer();
        $client = $this->clientOf($project->company);

        $this->actingAs($developer, 'sanctum')->postJson("/projects/{$project->id}/calls")->assertCreated();
        $call = Call::sole();
        $old = "/projects/{$project->id}/calls/{$call->id}";

        // 端末に残っている前の画面は、こちらの入口を使い続ける。どちらから入っても同じ部屋。
        $this->actingAs($developer, 'sanctum')->postJson("{$old}/join")->assertOk();
        $this->actingAs($client, 'sanctum')->postJson("/calls/{$call->id}/join")->assertOk();

        $this->actingAs($developer, 'sanctum')
            ->postJson("{$old}/heartbeat")
            ->assertOk()
            ->assertJsonCount(2, 'participants');
    }
}
