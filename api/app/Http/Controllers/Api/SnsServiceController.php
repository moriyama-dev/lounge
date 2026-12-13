<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\SnsServiceLaunch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * SNS Service への入口（App\Services\SnsServiceLaunch）。
 *
 * POST にしてあるのは、押すたびに入場券を発行する操作だから。「この顧客として見る」の間は
 * view-as ミドルウェアが POST を止めるので、developer が顧客として SNS Service に入ることはない。
 */
class SnsServiceController extends Controller
{
    public function launch(Request $request): JsonResponse
    {
        abort_unless(SnsServiceLaunch::enabled(), 404);

        $data = $request->validate([
            'locale' => ['nullable', 'string', 'in:ja,en'],
        ]);

        return response()->json([
            'url' => SnsServiceLaunch::urlFor($request->user(), $data['locale'] ?? null),
        ]);
    }
}
