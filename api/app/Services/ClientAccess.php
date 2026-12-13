<?php

namespace App\Services;

use App\Models\AccountRequest;
use App\Models\EmailChange;
use App\Models\PasskeyLink;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * 顧客の担当者の「利用を止める」「利用を再開する」（担当者の交代・退職）。
 *
 * 行は消さない。消すと、その人のメッセージ・タスクの承認の履歴・イメージ・通話の記録まで
 * 外部キーの cascade で消えてしまい、「誰がやったか」が残らない。
 * 代わりに users.deactivated_at を入れ、入口をすべて閉じる：
 *   - パスキー・ログイン中のトークン・未使用のパスキー追加リンク・端末の通知の登録を消す
 *   - トークンの認証（AppServiceProvider）・パスワード・パスキー・追加リンク・
 *     「この顧客として見る」・「ログインできないとき」が、止めた人を通さない
 *   - お知らせは作らない（Notification::creating）。案件のメンバー（Project::members）にも数えない
 * 再開しても鍵は戻らない。developer がパスキー追加リンクを送って、登録し直してもらう。
 */
class ClientAccess
{
    public function deactivate(User $user): void
    {
        DB::transaction(function () use ($user) {
            $user->forceFill(['deactivated_at' => now()])->save();

            $user->passkeys()->delete();
            $user->tokens()->delete();
            $user->pushSubscriptions()->delete();
            PasskeyLink::where('user_id', $user->id)->whereNull('used_at')->delete();
            EmailChange::where('user_id', $user->id)->delete();
            AccountRequest::where('user_id', $user->id)->whereNull('processed_at')->delete();
        });
    }

    public function reactivate(User $user): void
    {
        $user->forceFill(['deactivated_at' => null])->save();
    }
}
