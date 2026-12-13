<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PasskeyLink;
use App\Models\User;
use App\Services\PasskeyException;
use App\Services\PasskeyRecovery;
use App\Services\Passkeys;
use Illuminate\Http\Request;

/**
 * パスキー追加リンク（/home/yoshi/CLAUDE.md のログイン仕様「復旧」）。
 * 「パスワードを忘れた」の代わり。どの端末でも入れなくなった顧客に developer が送り、
 * 顧客はリンクを開いて、既存のアカウントにパスキーを1つ足す。
 * developer 本人の締め出しは管理画面からは扱わず、artisan の passkey:link で発行する。
 */
class PasskeyLinkController extends Controller
{
    public function __construct(private Passkeys $passkeys, private PasskeyRecovery $recovery) {}

    // --- developer -----------------------------------------------------------

    public function store(Request $request, User $user)
    {
        if ($user->role !== 'client') {
            return response()->json(['message' => 'Not found'], 404);
        }
        // 利用を止めた担当者には鍵を渡さない。先に「利用を再開」する。
        if ($user->isDeactivated()) {
            return response()->json(['message' => 'This client has been deactivated. Reactivate them first.'], 422);
        }

        $data = $request->validate(['revoke_existing' => ['sometimes', 'boolean']]);
        $revoke = (bool) ($data['revoke_existing'] ?? false);

        [$link, $token] = $this->recovery->issue($user, $request->user()->id, PasskeyLink::TTL_HOURS * 60, $revoke);

        return response()->json([
            'id' => $link->id,
            'token' => $token,
            'expires_at' => $link->expires_at,
            'revoked_existing' => $revoke,
        ], 201);
    }

    /** 未使用のリンクを取り消す（送り先を間違えた、など）。 */
    public function destroy(User $user)
    {
        if ($user->role !== 'client') {
            return response()->json(['message' => 'Not found'], 404);
        }

        PasskeyLink::where('user_id', $user->id)->whereNull('used_at')->delete();

        return response()->noContent();
    }

    // --- 本人（パスキー画面の「別の端末を追加」） -----------------------------

    /**
     * 自分のアカウントに、別の端末（スマホなど）のパスキーを足すリンクを発行する。
     * パソコンの画面に QR コードで出し、その場でスマホで読んでもらう。有効期間は短く（10 分）、1回きり。
     * リンクはアカウントの鍵になるので、ルート側で recent-auth（ログインか本人確認から 10 分以内）を求める。
     */
    public function storeOwn(Request $request)
    {
        $user = $request->user();

        [$link, $token] = $this->recovery->issue($user, $user->id, PasskeyLink::SELF_TTL_MINUTES, false);

        return response()->json([
            'id' => $link->id,
            'url' => PasskeyLink::url($token),
            'expires_at' => $link->expires_at,
        ], 201);
    }

    /** 自分のアカウントの未使用のリンクを取り消す。 */
    public function destroyOwn(Request $request)
    {
        PasskeyLink::where('user_id', $request->user()->id)->whereNull('used_at')->delete();

        return response()->noContent();
    }

    // --- リンクを開いた人（未認証） ---------------------------------------------

    public function show(string $token)
    {
        $link = PasskeyLink::findByToken($token);

        if ($response = $this->unusable($link)) {
            return $response;
        }

        // リンクを持っている人は、そのアカウントの本人として扱う（リンクが鍵）。
        // 誰のアカウントに足すのかを確かめてもらうため、名前とメールを返す。
        return response()->json([
            'name' => $link->user->name,
            'email' => $link->user->email,
            'expires_at' => $link->expires_at,
        ]);
    }

    public function options(string $token)
    {
        $link = PasskeyLink::findByToken($token);

        if ($response = $this->unusable($link)) {
            return $response;
        }

        return response()->json($this->passkeys->creationOptionsForLink($link));
    }

    public function redeem(Request $request, string $token)
    {
        $link = PasskeyLink::findByToken($token);

        if ($response = $this->unusable($link)) {
            return $response;
        }

        $data = $request->validate([
            'ceremony' => ['required', 'string', 'max:64'],
            'credential' => ['required', 'array'],
        ]);

        try {
            $user = $this->recovery->redeem($link, $data['ceremony'], $data['credential'], $request->userAgent());
        } catch (PasskeyException) {
            return response()->json(['message' => 'The passkey could not be verified. Please try again.'], 422);
        }

        if (! $user) {
            return response()->json(['message' => 'This link has already been used.'], 409);
        }

        return response()->json([
            'token' => $user->createToken('passkey')->plainTextToken,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'avatar_path' => $user->avatar_path,
                'has_passkey' => true,
            ],
        ], 201);
    }

    /** 存在しない・使用済み・期限切れのリンクへの応答。使えるなら null。 */
    private function unusable(?PasskeyLink $link)
    {
        if (! $link || ! $link->user || $link->user->isDeactivated()) {
            return response()->json(['message' => 'Not found.'], 404);
        }
        if ($link->isUsed()) {
            return response()->json(['message' => 'This link has already been used.'], 409);
        }
        if ($link->isExpired()) {
            return response()->json(['message' => 'This link has expired.'], 410);
        }

        return null;
    }
}
