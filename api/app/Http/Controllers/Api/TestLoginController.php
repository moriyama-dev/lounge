<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\TestLogin;
use Illuminate\Http\Request;

/** 確認用アカウントでのログイン（App\Services\TestLogin）。 */
class TestLoginController extends Controller
{
    /**
     * developer の「設定」の画面に出すボタンの一覧。
     * data は確認用アカウント（本人と同じように操作できるログイン）。
     * customers は本物の顧客（利用中の client）。こちらは確認用のログインの対象にせず、
     * 画面は「この顧客として見る」（閲覧専用。App\Services\ViewAs）で開く。
     */
    public function index()
    {
        $row = fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email];

        $customers = User::where('role', 'client')
            ->active()
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->reject(fn (User $u) => TestLogin::isTestAccount($u));

        return response()->json([
            'data' => TestLogin::accounts()->map($row)->values(),
            'customers' => $customers->map($row)->values(),
        ]);
    }

    /** 新しいタブに渡す券（1 分・1 回きり）。確認用アカウント以外は 404。 */
    public function ticket(Request $request, User $user)
    {
        if (! TestLogin::isTestAccount($user)) {
            return response()->json(['message' => 'Not found'], 404);
        }

        return response()->json([
            'ticket' => TestLogin::issueTicket($request->user(), $user),
            'expires_in' => TestLogin::TICKET_SECONDS,
        ], 201);
    }

    /** 新しいタブが券をログインに替える（未ログインの窓口）。 */
    public function redeem(Request $request)
    {
        $data = $request->validate(['ticket' => ['required', 'string', 'max:100']]);

        $result = TestLogin::redeem($data['ticket']);
        if (! $result) {
            return response()->json(['message' => 'This link has expired or has already been used.'], 410);
        }

        return response()->json([
            'token' => $result['token'],
            'expires_at' => $result['expires_at'],
            'user' => new UserResource($result['user']),
        ]);
    }
}
