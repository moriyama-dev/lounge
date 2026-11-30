<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\Passkey;
use App\Models\PasskeyLink;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Services\ViewAs;
use Illuminate\Http\Request;

class ClientController extends Controller
{
    public function index()
    {
        $clients = User::where('role', 'client')
            ->with(['companies' => fn ($q) => $q->withCount('projects')])
            ->withCount(['companies', 'passkeys'])
            ->get()
            ->map(fn ($u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'avatar_path' => $u->avatar_path,
                'companies' => $u->companies->map(fn ($c) => [
                    'id' => $c->id,
                    'name' => $c->name,
                    'projects_count' => $c->projects_count,
                    'is_primary' => (bool) $c->pivot->is_primary,
                ]),
                'passkeys_count' => $u->passkeys_count,
                'created_at' => $u->created_at,
            ]);

        return response()->json($clients);
    }

    /**
     * この顧客として見る（閲覧専用）。今のログインから、短い期限のトークンを出す。
     * 画面はこのトークンを使っている間だけ顧客本人の表示になり、見るのをやめると元のログインに戻る。
     */
    public function viewAs(Request $request, User $user)
    {
        if ($user->role !== 'client') {
            return response()->json(['message' => 'Not found'], 404);
        }

        $from = $request->user()->currentAccessToken();
        if (! $from instanceof PersonalAccessToken) {
            return response()->json(['message' => 'Sign in with a token first.'], 422);
        }

        ['token' => $token, 'expires_at' => $expiresAt] = ViewAs::issue($request->user(), $from, $user);

        return response()->json([
            'token' => $token,
            'expires_at' => $expiresAt,
            'user' => new UserResource($user),
        ], 201);
    }

    public function update(Request $request, User $user)
    {
        if ($user->role !== 'client') {
            return response()->json(['message' => 'Not a client'], 422);
        }

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => ['required', 'email', 'unique:users,email,'.$user->id],
        ]);

        $user->update($data);

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
        ]);
    }

    public function destroy(Request $request, User $user)
    {
        if ($user->role !== 'client') {
            return response()->json(['message' => 'Not a client'], 422);
        }
        $user->delete();

        return response()->noContent();
    }

    /** 顧客が登録したパスキー（端末名・登録日・最終利用日）。鍵そのものは返さない。 */
    public function passkeys(User $user)
    {
        if ($user->role !== 'client') {
            return response()->json(['message' => 'Not a client'], 422);
        }

        return response()->json([
            'data' => $user->passkeys()->latest()->get()->map(fn (Passkey $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'synced' => $p->backed_up,
                'created_at' => $p->created_at,
                'last_used_at' => $p->last_used_at,
            ]),
            // 未使用のパスキー追加リンク（あれば期限だけ。リンク自体は発行時にしか出せない）。
            'pending_link' => PasskeyLink::where('user_id', $user->id)->whereNull('used_at')
                ->where('expires_at', '>', now())->latest()->first(['id', 'expires_at', 'revoked_existing']),
        ]);
    }

    /**
     * 顧客のパスキーを取り消す（紛失・盗難・退職など）。
     * そのパスキーで入っていた端末を締め出すため、その顧客のログイン中のセッションもすべて終わらせる
     * （どのセッションがどのパスキーから来たかは記録していないので、全部）。
     * 残りのパスキーがある端末では、ワンタップで入り直せる。
     */
    public function revokePasskey(User $user, Passkey $passkey)
    {
        if ($user->role !== 'client' || $passkey->user_id !== $user->id) {
            return response()->json(['message' => 'Not found'], 404);
        }

        $passkey->delete();
        $user->tokens()->delete();

        return response()->noContent();
    }
}
