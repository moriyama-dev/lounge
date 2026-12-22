<?php

namespace App\Services;

use App\Models\Call;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * デモのサイトだけの歯止め（§32-9）。本番では何もしない。
 *
 * デモは、公開しているアカウントに誰でも入れる。そのままミーティングを動かすと、
 * 見知らぬ訪問者どうしが、映像・音声・チャット・ファイルでつながってしまう
 * （「Demo の developer から着信」に見えるので、なりすましにも使える）。
 *
 * そこでデモでは、部屋を「最初に入った人のネットワーク」に結び付け、
 * 同じネットワーク（同じ公開アドレス）から来た端末だけを通す。
 * 1 人が 2 つのブラウザで試す分にはそのまま動き、ほかの訪問者は入れない・鳴らない。
 *
 * アカウントを共有しているので、「誰か」を user id では見分けられない。
 * だから作った本人の id も特別扱いしない（判定はネットワークだけ）。
 */
class DemoMeetingGuard
{
    /** 結び付けを覚えておく長さ。入り直すたびに延びる。 */
    private const TTL_HOURS = 24;

    public static function enabled(): bool
    {
        return (bool) config('app.demo_mode') && (bool) config('webrtc.demo_same_network_only');
    }

    /** 部屋を作ったとき。作った人のネットワークに結び付ける。 */
    public static function claim(Call $call, Request $request): void
    {
        if (! self::enabled()) {
            return;
        }

        Cache::put(self::key($call), self::network($request), now()->addHours(self::TTL_HOURS));
    }

    /**
     * 入室のとき。部屋に誰もいなければ、入る人のネットワークに結び付け直す
     * （予約した部屋に、別の日・別の場所から入る人のため）。
     * 誰かがいる間は、その部屋のネットワークと同じ人だけを通す。
     */
    public static function admit(Call $call, Request $request): bool
    {
        if (! self::enabled()) {
            return true;
        }

        if (! $call->liveParticipants()->exists()) {
            self::claim($call, $request);

            return true;
        }

        if (! self::allows($call, $request)) {
            return false;
        }

        self::claim($call, $request);

        return true;
    }

    /**
     * 部屋の中の操作（heartbeat・シグナル）と着信。結び付けたネットワークと同じ人だけ。
     * 結び付けが見つからないときは通さない（分からないときは閉じる側に倒す）。
     */
    public static function allows(Call $call, Request $request): bool
    {
        if (! self::enabled()) {
            return true;
        }

        $bound = Cache::get(self::key($call));

        return is_string($bound) && hash_equals($bound, self::network($request));
    }

    /** 断るときの応答。画面が理由を出せるように、目印を付ける。 */
    public static function refusal()
    {
        return response()->json([
            'message' => 'On the demo, a meeting only connects devices on the same network.',
            'demo_network' => true,
        ], 403);
    }

    private static function key(Call $call): string
    {
        return 'demo:meeting-net:'.$call->id;
    }

    /**
     * 来た人のネットワークの目印。アドレスそのものは残さない（鍵つきのハッシュにする）。
     * IPv6 は先頭の 64 ビットで見る（同じ回線の端末は、後ろ半分だけが違う）。IPv4 はそのまま。
     */
    private static function network(Request $request): string
    {
        $ip = (string) $request->ip();
        $packed = @inet_pton($ip);

        if ($packed !== false && strlen($packed) === 16) {
            $packed = substr($packed, 0, 8);
        }

        return hash_hmac('sha256', $packed === false ? $ip : $packed, (string) config('app.key'));
    }
}
