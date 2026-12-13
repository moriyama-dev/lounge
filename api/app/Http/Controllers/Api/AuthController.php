<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\LoginLockout;
use App\Services\Turnstile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthController extends Controller
{
    public function login(Request $request, LoginLockout $lockout)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        $bucket = $lockout->bucketFor($credentials['email']);
        $counted = ! $lockout->exempt($request);

        if ($counted && $wait = $lockout->lockedFor($bucket)) {
            return response()->json(['message' => 'Too many failed login attempts.', 'locked' => true], 429)
                ->header('Retry-After', (string) $wait);
        }

        $user = $this->attempt($credentials);

        if (! $user) {
            if ($counted) {
                $lockout->recordFailure($bucket);
            }

            return response()->json(['message' => 'Invalid credentials'], 401);
        }

        $lockout->clear($bucket);

        // client はパスキーだけでログインする（移行期間とデモを除く）。パスワードが合っていることは
        // 伝わってしまうが、このアカウントではもう使えない上、推測の試行はロックで抑えている。
        // 理由を出さずに「違います」と返すと、本人が正しいパスワードを打ち続けて迷うので、案内を優先する。
        if ($user->role === 'client' && ! self::clientPasswordLoginAllowed()) {
            return response()->json([
                'message' => 'Password sign-in has ended. Please sign in with your passkey.',
                'passkey_required' => true,
            ], 403);
        }

        return response()->json([
            'token' => $user->createToken('api-token')->plainTextToken,
            'user' => new UserResource($user),
        ]);
    }

    public static function clientPasswordLoginAllowed(): bool
    {
        return (bool) config('demo.enabled') || (bool) config('auth.client_password_login');
    }

    /** ログイン画面の出し分け用（未ログインで呼ぶ）。client がパスワードで入れるかどうかだけを返す。 */
    public function methods()
    {
        return response()->json([
            'client_password' => self::clientPasswordLoginAllowed(),
            // Cloudflare Turnstile の公開の鍵（「ログインできないとき」などのフォーム用）。無い環境は null。
            'turnstile_site_key' => app(Turnstile::class)->siteKey(),
        ]);
    }

    private function attempt(array $credentials): ?User
    {
        // デモ用アカウントの資格情報は公開されている（DemoSeeder と web/src/demo.js に
        // 平文で入っており、GitHub にも載っている）。デモホスト以外でこれを通すと、
        // 匿名の 1 リクエストで developer 権限を渡すことになる。過去にシードされた行が
        // 残っている環境もあるので、行の有無ではなくログインの時点で塞ぐ。
        if (! config('demo.enabled')
            && in_array(mb_strtolower($credentials['email']), config('demo.accounts', []), true)) {
            return null;
        }

        if (! Auth::attempt($credentials)) {
            return null;
        }

        // 利用を止めた担当者（交代・退職）は、パスワードが合っていても通さない。
        // 応答は「違います」と同じにして、止めたアカウントがあることも伝えない。
        if (Auth::user()->isDeactivated()) {
            // attempt はログイン状態も作るので、取り消しておく。
            Auth::logout();

            return null;
        }

        return Auth::user();
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->noContent();
    }

    public function me(Request $request)
    {
        return new UserResource($request->user());
    }
}
