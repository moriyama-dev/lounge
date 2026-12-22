<?php

namespace Tests\Feature;

use App\Models\Call;
use App\Models\Company;
use App\Models\Message;
use App\Models\Project;
use App\Models\User;
use App\Services\PushNotifier;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * デモのサイトだけの、ミーティングの歯止め（§32-9）。
 *
 * デモは公開のアカウントに誰でも入れる。守りたいこと:
 *   1. 見知らぬ訪問者どうしを、映像・音声・チャットでつながない（着信も出さない）。
 *   2. 1 人が 2 つのブラウザで試す分には、そのまま動く（見せるための機能なので）。
 *   3. アカウントは共有なので、「作った本人のアカウント」でも、別のネットワークからは入れない。
 *   4. 誰でも書ける予約の題名を、次の日に残さない。
 *   5. 本番（デモでない環境）の動きは変えない。
 */
class DemoMeetingTest extends TestCase
{
    use RefreshDatabase;

    private const HOME = '203.0.113.10';

    private const ELSEWHERE = '198.51.100.20';

    /** @return array{0: User, 1: User} developer と、その相談の相手の顧客 */
    private function people(): array
    {
        $developer = User::factory()->developer()->create();
        $client = User::factory()->client()->create();
        $client->companies()->attach(Company::factory()->create()->id);

        return [$developer, $client];
    }

    private function visitor(string $ip, User $user): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->actingAs($user, 'sanctum');
    }

    private function signal(User $to): array
    {
        return ['signals' => [
            ['to_user_id' => $to->id, 'type' => 'offer', 'payload' => ['type' => 'offer', 'sdp' => "v=0\r\n"]],
        ]];
    }

    public function test_a_second_browser_on_the_same_network_can_join(): void
    {
        config(['app.demo_mode' => true]);
        [$developer, $client] = $this->people();

        $this->visitor(self::HOME, $developer)->postJson("/dm/{$client->id}/calls")->assertCreated();
        $call = Call::sole();
        $this->visitor(self::HOME, $developer)->postJson("/calls/{$call->id}/join")->assertOk();

        // 同じ人の、もう 1 つのブラウザ（顧客のアカウント）。着信が出て、入れて、接続の情報も受け渡せる。
        $this->visitor(self::HOME, $client)->getJson('/calls/ringing')->assertOk()->assertJsonCount(1, 'data');
        $this->visitor(self::HOME, $client)->postJson("/calls/{$call->id}/join")->assertOk();
        $this->visitor(self::HOME, $client)->postJson("/calls/{$call->id}/heartbeat")->assertOk()
            ->assertJsonCount(2, 'participants');
        $this->visitor(self::HOME, $client)->postJson("/calls/{$call->id}/signals", $this->signal($developer))
            ->assertOk()->assertJsonPath('accepted', 1);
    }

    public function test_a_visitor_on_another_network_is_not_rung_and_cannot_enter(): void
    {
        config(['app.demo_mode' => true]);
        [$developer, $client] = $this->people();

        $this->visitor(self::HOME, $developer)->postJson("/dm/{$client->id}/calls")->assertCreated();
        $call = Call::sole();
        $this->visitor(self::HOME, $developer)->postJson("/calls/{$call->id}/join")->assertOk();

        // 別の訪問者（顧客のアカウント）。着信は出ない。
        $this->visitor(self::ELSEWHERE, $client)->getJson('/calls/ringing')->assertOk()->assertJsonCount(0, 'data');

        // 「参加」を押しても入れない。画面が理由を出せるように、目印が付く。
        $this->visitor(self::ELSEWHERE, $client)->postJson("/calls/{$call->id}/join")
            ->assertForbidden()->assertJsonPath('demo_network', true);

        // 入室を飛ばして、部屋の中の操作を直接たたいても通らない。
        $this->visitor(self::ELSEWHERE, $client)->postJson("/calls/{$call->id}/heartbeat")->assertForbidden();
        $this->visitor(self::ELSEWHERE, $client)->postJson("/calls/{$call->id}/signals", $this->signal($developer))
            ->assertForbidden();

        $this->assertDatabaseCount('call_signals', 0);
        $this->assertSame('invited', $call->participants()->where('user_id', $client->id)->value('state'));
    }

    public function test_the_shared_host_account_from_another_network_cannot_take_over(): void
    {
        config(['app.demo_mode' => true]);
        [$developer, $client] = $this->people();

        $this->visitor(self::HOME, $developer)->postJson("/dm/{$client->id}/calls")->assertCreated();
        $call = Call::sole();
        $this->visitor(self::HOME, $developer)->postJson("/calls/{$call->id}/join")->assertOk();
        $this->visitor(self::HOME, $client)->postJson("/calls/{$call->id}/join")->assertOk();

        // 別の訪問者が、作った人と同じ公開アカウントで来る。アカウントでは見分けられないので、ネットワークで断る。
        $this->visitor(self::ELSEWHERE, $developer)->postJson("/calls/{$call->id}/join")->assertForbidden();
        $this->visitor(self::ELSEWHERE, $developer)->postJson("/calls/{$call->id}/heartbeat")->assertForbidden();
        $this->visitor(self::ELSEWHERE, $developer)->postJson("/calls/{$call->id}/signals", $this->signal($client))
            ->assertForbidden();

        // 元の 2 人は、そのまま続けられる。
        $this->visitor(self::HOME, $developer)->postJson("/calls/{$call->id}/heartbeat")->assertOk();
        $this->visitor(self::HOME, $client)->postJson("/calls/{$call->id}/heartbeat")->assertOk();
    }

    public function test_an_empty_room_belongs_to_whoever_enters_first(): void
    {
        config(['app.demo_mode' => true]);
        [$developer, $client] = $this->people();

        // 予約だけして帰った訪問者の部屋。
        $this->visitor(self::HOME, $developer)
            ->postJson("/dm/{$client->id}/calls", ['scheduled_at' => now()->addMinutes(5)->toIso8601String()])
            ->assertCreated();
        $call = Call::sole();

        // 次に来た人が入れる（誰もいない部屋は、最初に入った人のネットワークに結び付く）。
        $this->visitor(self::ELSEWHERE, $client)->postJson("/calls/{$call->id}/join")->assertOk();

        // その後は、予約した側のネットワークからでも入れない。
        $this->visitor(self::HOME, $developer)->postJson("/calls/{$call->id}/join")
            ->assertForbidden()->assertJsonPath('demo_network', true);
    }

    public function test_devices_on_the_same_ipv6_line_count_as_one_network(): void
    {
        config(['app.demo_mode' => true]);
        [$developer, $client] = $this->people();

        $this->visitor('2001:db8:10:20::1', $developer)->postJson("/dm/{$client->id}/calls")->assertCreated();
        $call = Call::sole();
        $this->visitor('2001:db8:10:20::1', $developer)->postJson("/calls/{$call->id}/join")->assertOk();

        // 同じ回線（先頭の 64 ビットが同じ）の別の端末は入れる。別の回線は入れない。
        $this->visitor('2001:db8:10:21:aaaa:bbbb:cccc:1', $client)->postJson("/calls/{$call->id}/join")->assertForbidden();
        $this->visitor('2001:db8:10:20:aaaa:bbbb:cccc:1', $client)->postJson("/calls/{$call->id}/join")->assertOk();
    }

    public function test_the_demo_does_not_ring_devices(): void
    {
        config(['app.demo_mode' => true]);
        [$developer, $client] = $this->people();

        // 相手の端末が同じネットワークにいるかを確かめられないので、プッシュは送らない（作成・鳴らし直しとも）。
        $this->mock(PushNotifier::class, fn ($mock) => $mock->shouldNotReceive('send'));

        $this->visitor(self::HOME, $developer)->postJson("/dm/{$client->id}/calls")->assertCreated();
        $call = Call::sole();
        $this->visitor(self::HOME, $developer)->postJson("/calls/{$call->id}/join")->assertOk();
        $this->visitor(self::HOME, $developer)->postJson("/calls/{$call->id}/ring")->assertOk()->assertJsonPath('rung', 1);
    }

    public function test_the_switch_can_be_turned_off_for_the_demo(): void
    {
        config(['app.demo_mode' => true, 'webrtc.demo_same_network_only' => false]);
        [$developer, $client] = $this->people();

        $this->visitor(self::HOME, $developer)->postJson("/dm/{$client->id}/calls")->assertCreated();
        $call = Call::sole();
        $this->visitor(self::ELSEWHERE, $client)->postJson("/calls/{$call->id}/join")->assertOk();
    }

    public function test_outside_the_demo_the_network_does_not_matter(): void
    {
        [$developer, $client] = $this->people();

        $this->visitor(self::HOME, $developer)->postJson("/dm/{$client->id}/calls")->assertCreated();
        $call = Call::sole();
        $this->visitor(self::HOME, $developer)->postJson("/calls/{$call->id}/join")->assertOk();

        // 本番では、顧客は自分の回線から入る。着信も出る。
        $this->visitor(self::ELSEWHERE, $client)->getJson('/calls/ringing')->assertOk()->assertJsonCount(1, 'data');
        $this->visitor(self::ELSEWHERE, $client)->postJson("/calls/{$call->id}/join")->assertOk();
        $this->visitor(self::ELSEWHERE, $client)->postJson("/calls/{$call->id}/heartbeat")->assertOk();
        $this->visitor(self::ELSEWHERE, $client)->postJson("/calls/{$call->id}/signals", $this->signal($developer))
            ->assertOk()->assertJsonPath('accepted', 1);
    }

    public function test_the_daily_reset_clears_meetings(): void
    {
        config(['app.demo_mode' => true]);
        $this->seed(DemoSeeder::class);

        $developer = User::where('email', DemoSeeder::DEV_EMAIL)->firstOrFail();
        $client = User::where('email', DemoSeeder::CLIENT_EMAIL)->firstOrFail();
        $project = Project::where('title', 'Corporate Website Renewal')->firstOrFail();

        // 訪問者が残していったもの。予約の題名は誰でも書ける。
        $this->visitor(self::HOME, $client)
            ->postJson("/dm/{$client->id}/calls", ['title' => 'left by a visitor', 'scheduled_at' => now()->addDays(3)->toIso8601String()])
            ->assertCreated();
        $this->visitor(self::HOME, $developer)->postJson("/projects/{$project->id}/calls")->assertCreated();

        $this->assertDatabaseCount('calls', 2);
        $this->assertSame(2, Message::where('kind', 'call')->count());

        $this->seed(DemoSeeder::class);

        $this->assertDatabaseCount('calls', 0);
        $this->assertDatabaseCount('call_participants', 0);
        $this->assertSame(0, Message::where('kind', 'call')->count());
        $this->visitor(self::HOME, $client)->getJson('/meetings')->assertOk()->assertJsonCount(0, 'data');
    }
}
