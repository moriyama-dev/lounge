<?php

namespace App\Http\Middleware;

use App\Services\ViewAs;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * 「この顧客として見る」トークン（App\Services\ViewAs）のリクエストを、顧客本人として
 * 処理し、閲覧専用にする。それ以外のトークンには何もしない。
 *
 * - 認証済みユーザーを顧客に差し替えるので、以降のコントローラ・ロール判定・
 *   案件の権限は本人と全く同じに動く（データを複製しないので表示がずれない）。
 * - GET 以外は 403。承認・メッセージ・支払い登録などで本人の実データが変わり、
 *   お知らせ・Web Push・Stripe が本人に飛ぶのを防ぐ。ログアウト（＝見るのをやめる）だけは通す。
 * - GET にも副作用がある（スレッドを開くとお知らせが既読になる等）。個別に塞ぐと
 *   新しい GET を足したときに漏れるので、トランザクションごと巻き戻す。
 *
 * auth:sanctum の直後に置くこと。ログインが要るルートには必ず付ける
 * （付け忘れると、このトークンが developer として書き込めてしまう。ViewAsTest が全ルートを確かめる）。
 */
class ViewAsClient
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();
        if (! ViewAs::isViewAsToken($token)) {
            return $next($request);
        }

        $client = ViewAs::clientFor($token);
        // 見ている途中で利用を止めた顧客は、そこで終わる。
        if (! $client || $client->isDeactivated()) {
            $token->delete();

            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        // ログアウトでこのトークン自身が消えるよう、トークンは引き継ぐ。
        $client->withAccessToken($token);
        Auth::setUser($client);
        $request->setUserResolver(fn () => $client);

        if ($request->routeIs('auth.logout')) {
            return $next($request);
        }

        if (! $request->isMethodSafe()) {
            return response()->json(['message' => 'Viewing as a client is read-only.', 'view_as' => true], 403);
        }

        DB::beginTransaction();
        try {
            return $next($request);
        } finally {
            DB::rollBack();
        }
    }
}
