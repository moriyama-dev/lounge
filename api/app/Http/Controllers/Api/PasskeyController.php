<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\Passkey;
use App\Services\PasskeyException;
use App\Services\Passkeys;
use App\Services\RecentAuth;
use Illuminate\Http\Request;

/**
 * パスキー（WebAuthn）でのログインと、本人のパスキーの管理。
 * 仕様は /home/yoshi/CLAUDE.md の「ログイン（パスキー＋生体認証）の仕様」。
 */
class PasskeyController extends Controller
{
    public function __construct(private Passkeys $passkeys) {}

    // --- ログイン（未認証） -------------------------------------------------

    public function loginOptions()
    {
        return response()->json($this->passkeys->requestOptions());
    }

    public function login(Request $request)
    {
        $data = $request->validate([
            'ceremony' => ['required', 'string', 'max:64'],
            'credential' => ['required', 'array'],
        ]);

        try {
            $user = $this->passkeys->authenticate($data['ceremony'], $data['credential']);
        } catch (PasskeyException) {
            return response()->json(['message' => 'The passkey could not be verified.'], 401);
        }

        // パスワードのログインと同じ関門（AuthController::attempt）。
        // デモ用アカウントはデモホストでだけ。利用を止めた担当者も通さない。
        if ($user->isDeactivated() || ! config('demo.enabled')
            && in_array(mb_strtolower($user->email), config('demo.accounts', []), true)) {
            return response()->json(['message' => 'The passkey could not be verified.'], 401);
        }

        return response()->json([
            'token' => $user->createToken('passkey')->plainTextToken,
            'user' => new UserResource($user),
        ]);
    }

    // --- 本人確認（認証済み。App\Services\RecentAuth） ---------------------

    public function reauthOptions()
    {
        return response()->json($this->passkeys->requestOptions());
    }

    /**
     * ログイン中の本人のパスキーで確認できたら、このログイン状態を 10 分間「最近」にする。
     * 失敗は 401 ではなく 422（画面は 401 をログアウト扱いにするため）。
     */
    public function reauth(Request $request)
    {
        $data = $request->validate([
            'ceremony' => ['required', 'string', 'max:64'],
            'credential' => ['required', 'array'],
        ]);

        try {
            $user = $this->passkeys->authenticate($data['ceremony'], $data['credential']);
        } catch (PasskeyException) {
            return response()->json(['message' => 'The passkey could not be verified.'], 422);
        }

        // 別の人のパスキーでは確認にならない。
        if ($user->id !== $request->user()->id) {
            return response()->json(['message' => 'The passkey could not be verified.'], 422);
        }

        RecentAuth::mark($request);

        return response()->json(['ok' => true, 'minutes' => RecentAuth::WINDOW_MINUTES]);
    }

    // --- 本人のパスキーの管理（認証済み） -----------------------------------

    public function index(Request $request)
    {
        return response()->json([
            'data' => $request->user()->passkeys()->latest()->get()
                ->map(fn (Passkey $p) => $this->present($p)),
        ]);
    }

    public function registerOptions(Request $request)
    {
        return response()->json($this->passkeys->creationOptions($request->user()));
    }

    public function register(Request $request)
    {
        $data = $request->validate([
            'ceremony' => ['required', 'string', 'max:64'],
            'credential' => ['required', 'array'],
            'name' => ['nullable', 'string', 'max:60'],
        ]);

        try {
            $passkey = $this->passkeys->register(
                $request->user(),
                $data['ceremony'],
                $data['credential'],
                $data['name'] ?? Passkeys::guessDeviceName($request->userAgent()),
            );
        } catch (PasskeyException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $this->passkeys->notifyAdded($request->user(), $passkey);

        return response()->json(['data' => $this->present($passkey)], 201);
    }

    public function update(Request $request, Passkey $passkey)
    {
        $this->authorizeOwner($request, $passkey);

        $data = $request->validate(['name' => ['required', 'string', 'max:60']]);
        $passkey->update(['name' => $data['name']]);

        return response()->json(['data' => $this->present($passkey)]);
    }

    public function destroy(Request $request, Passkey $passkey)
    {
        $this->authorizeOwner($request, $passkey);

        $passkey->delete();

        return response()->noContent();
    }

    // ---------------------------------------------------------------------

    /** 他人のパスキーは「存在しない」扱い（ID の推測で中身を探れないように 404）。 */
    private function authorizeOwner(Request $request, Passkey $passkey): void
    {
        abort_unless($passkey->user_id === $request->user()->id, 404);
    }

    private function present(Passkey $p): array
    {
        return [
            'id' => $p->id,
            'name' => $p->name,
            'synced' => $p->backed_up,
            'created_at' => $p->created_at,
            'last_used_at' => $p->last_used_at,
        ];
    }
}
