<?php

namespace App\Services;

use App\Models\AccountRequest;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;

/**
 * ログイン画面からの受付（AccountRequest）を、画面への応答とは別に処理する。
 * スケジューラーが毎分 `account-requests:process` で呼ぶ。
 *
 * 画面の応答を「登録されているアドレスか」に関係なく同じ速さにするため、
 * メールと通知（どちらも 1〜2 秒かかる）はここでだけ送る。
 */
class AccountRequests
{
    /** これより古い受付は送らずに閉じる（スケジューラーが止まっていた後に、古い知らせをまとめて送らない）。 */
    public const MAX_AGE_MINUTES = 60;

    public function __construct(private AccountMailer $mailer) {}

    /** 処理した件数を返す。 */
    public function process(): int
    {
        $done = 0;
        $ids = AccountRequest::whereNull('processed_at')->orderBy('id')->limit(50)->pluck('id');

        foreach ($ids as $id) {
            // 先に「処理済み」にしてから送る。2 つのスケジューラーが重なっても二重に送らない。
            $claimed = AccountRequest::whereKey($id)->whereNull('processed_at')->update(['processed_at' => now()]);
            if (! $claimed) {
                continue;
            }
            $request = AccountRequest::with('user')->find($id);
            if (! $request?->user || $request->user->isDeactivated()
                || $request->created_at->lt(now()->subMinutes(self::MAX_AGE_MINUTES))) {
                continue;
            }

            match ($request->kind) {
                AccountRequest::LOGIN_HELP => $this->loginHelp($request),
                AccountRequest::PASSWORD_RESET => $this->passwordReset($request),
                default => null,
            };
            $done++;
        }

        // 30 日より古い受付の記録は消す。
        AccountRequest::where('created_at', '<', now()->subDays(30))->delete();

        return $done;
    }

    /** 「ログインできない」: developer に知らせ（ベル＋Web Push）、本人には「知らせました」のメール。 */
    private function loginHelp(AccountRequest $request): void
    {
        $user = $request->user;
        $company = $user->companies()->orderBy('name')->value('name');
        $data = [
            'actor_name' => $user->name,
            'email' => $user->email,
            'company' => $company,
            'client_id' => $user->id,
        ];
        DB::transaction(function () use ($data) {
            foreach (User::where('role', 'developer')->pluck('id') as $developerId) {
                Notification::create(['user_id' => $developerId, 'type' => 'login_help', 'data' => $data]);
            }
        });

        $this->mailer->send($user->email, 'login_help', [
            'name' => $user->name,
            'time' => $request->created_at->timezone('America/Toronto')->format('Y-m-d H:i T'),
        ], $request->locale);
    }

    /** パスワードを忘れた（developer だけ）: 再設定のリンクを送る。 */
    private function passwordReset(AccountRequest $request): void
    {
        $user = $request->user;
        $token = Password::broker()->getRepository()->create($user);
        $url = rtrim((string) config('app.url'), '/').'/reset-password/'.$token.'?email='.rawurlencode($user->email);
        $this->mailer->send($user->email, 'password_reset', [
            'name' => $user->name,
            'url' => $url,
            'minutes' => (int) config('auth.passwords.users.expire'),
        ], $request->locale);
    }
}
