<?php

namespace App\Http\Middleware;

use App\Services\RecentAuth;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** ログインまたは本人確認から 10 分以内でなければ 403（reauth_required）。App\Services\RecentAuth。 */
class EnsureRecentAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! RecentAuth::isRecent($request)) {
            return response()->json([
                'message' => 'Please confirm it is you first.',
                'reauth_required' => true,
                'method' => RecentAuth::method($request->user()),
            ], 403);
        }

        return $next($request);
    }
}
