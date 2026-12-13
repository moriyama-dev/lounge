<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccountRequest;
use App\Models\EmailChange;
use App\Models\Notification;
use App\Models\User;
use App\Services\AccountMailer;
use App\Services\Turnstile;
use App\Services\ViewAs;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rules\Password as PasswordRule;

/**
 * ログイン用メールアドレスとパスワード（/var/www/CLAUDE.md §21）。画面はパスキーの設定画面（/settings/passkeys）。
 *
 * - メールアドレスの変更は全員。新しいアドレスに届くリンク＋本人の画面に出る 6 桁のコードの両方で確かめる。
 * - パスワードは developer だけ（client はパスキーだけでログインする方針。/home/yoshi/CLAUDE.md）。
 *   忘れたときは、ログイン画面の「パスワードを忘れた」から、登録したメールアドレスに再設定のリンクを送る。
 * - デモ（DEMO_MODE）では変更できない（公開しているデモ用アカウントで入れなくなるため）。
 */
class AccountController extends Controller
{
    public function __construct(private AccountMailer $mailer, private Turnstile $turnstile) {}

    // ------------------------------------------------------------ メールアドレスの変更（本人）

    /** 確認待ちの変更（無ければ null）。コードは本人の画面にだけ出す（「この顧客として見る」には出さない）。 */
    public function emailChange(Request $request)
    {
        $change = $this->pending($request->user());

        return response()->json(['data' => $change ? $this->present($change, ! $this->viewingAs($request)) : null]);
    }

    public function requestEmailChange(Request $request)
    {
        if (config('demo.enabled')) {
            return response()->json(['message' => 'Not available in the demo.', 'demo_locked' => true], 403);
        }

        $user = $request->user();
        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            'locale' => ['sometimes', 'string', 'in:ja,en'],
        ]);
        $email = mb_strtolower(trim($data['email']));

        if ($email === mb_strtolower($user->email)) {
            return response()->json(['message' => 'This is already your email address.', 'same_email' => true], 422);
        }
        if ($this->emailTaken($email, $user)) {
            return response()->json(['message' => 'This email address is already in use.', 'email_taken' => true], 422);
        }

        $locale = $data['locale'] ?? 'ja';
        [$change, $token] = EmailChange::issue($user, $email, $locale);

        $sent = $this->mailer->send($email, 'email_change', [
            'name' => $user->name,
            'email' => $email,
            'url' => EmailChange::url($token),
            'minutes' => EmailChange::TTL_MINUTES,
            'attempts' => EmailChange::MAX_ATTEMPTS,
        ], $locale);

        if (! $sent) {
            $change->delete();

            return response()->json(['message' => 'The email could not be sent.', 'mail_failed' => true], 503);
        }

        return response()->json(['data' => $this->present($change, true)], 201);
    }

    public function cancelEmailChange(Request $request)
    {
        EmailChange::where('user_id', $request->user()->id)->whereNull('used_at')->delete();

        return response()->noContent();
    }

    // ------------------------------------------------------------ メールアドレスの変更（リンクを開いた人。未ログイン）

    public function showEmailChange(string $token)
    {
        $change = EmailChange::findByToken($token);

        if ($response = $this->unusable($change)) {
            return $response;
        }

        return response()->json([
            'new_email' => $change->new_email,
            'expires_at' => $change->expires_at,
            'attempts_left' => $change->attemptsLeft(),
        ]);
    }

    public function confirmEmailChange(Request $request, string $token)
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);
        $code = preg_replace('/\D/', '', $data['code']);

        $result = DB::transaction(function () use ($token, $code) {
            $change = EmailChange::where('token_hash', EmailChange::hashToken($token))->lockForUpdate()->first();

            if ($response = $this->unusable($change)) {
                return $response;
            }

            if (! hash_equals($change->code, $code)) {
                $change->increment('attempts');

                return $change->isLocked()
                    ? response()->json(['message' => 'Too many wrong codes. This link no longer works.', 'locked' => true], 410)
                    : response()->json(['message' => 'The code is not correct.', 'attempts_left' => $change->attemptsLeft()], 422);
            }

            $change->update(['used_at' => now()]);
            $user = $change->user;

            if ($this->emailTaken($change->new_email, $user)) {
                return response()->json(['message' => 'This email address is already in use.', 'email_taken' => true], 409);
            }

            $old = $user->email;
            try {
                $user->forceFill(['email' => $change->new_email, 'email_verified_at' => now()])->save();
            } catch (QueryException) {
                return response()->json(['message' => 'This email address is already in use.', 'email_taken' => true], 409);
            }

            return [$change, $user, $old];
        });

        if (! is_array($result)) {
            return $result;
        }

        [$change, $user, $old] = $result;
        $this->afterEmailChanged($user, $old, $change->locale);

        return response()->json(['ok' => true, 'email' => $user->email]);
    }

    // ------------------------------------------------------------ パスワード（developer だけ）

    /** パスワードを設定・変更する。今のパスワードは聞かず、ルートの recent-auth（パスキーでの本人確認）で確かめる。 */
    public function updatePassword(Request $request)
    {
        if (config('demo.enabled')) {
            return response()->json(['message' => 'Not available in the demo.', 'demo_locked' => true], 403);
        }

        $data = $request->validate([
            'password' => ['required', 'string', 'confirmed', 'max:200', PasswordRule::min(12)->uncompromised()],
            'locale' => ['sometimes', 'string', 'in:ja,en'],
        ]);

        $user = $request->user();
        $user->forceFill(['password' => $data['password']])->save();
        $this->afterPasswordChanged($user, $data['locale'] ?? 'ja');

        return response()->json(['ok' => true]);
    }

    /**
     * 「パスワードを忘れた」。登録しているメールアドレスに再設定のリンクを送る（developer だけ）。
     * アドレスが登録されているかどうかは答えない（いつも同じ応答・同じ速さ。送信は毎分の処理で）。
     */
    public function forgotPassword(Request $request)
    {
        $data = $this->publicFormInput($request);
        if ($data instanceof JsonResponse) {
            return $data;
        }

        if ($user = $this->resettableUser($data['email'])) {
            AccountRequest::create([
                'user_id' => $user->id,
                'kind' => AccountRequest::PASSWORD_RESET,
                'locale' => $data['locale'] ?? 'ja',
            ]);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * ログイン画面の「ログインできないとき」。登録している client のアドレスなら、developer に知らせ
     * （ベル＋Web Push）、本人に「知らせました」のメールを送る。developer がパスキー追加リンクを送る。
     *
     * 登録されていないアドレスでも、応答は同じ（中身も速さも）。その場合は何もしない。
     * 同じ人からは 1 時間に 1 回だけ受け付ける（応答は同じ）。
     */
    public function loginHelp(Request $request)
    {
        $data = $this->publicFormInput($request);
        if ($data instanceof JsonResponse) {
            return $data;
        }

        $email = mb_strtolower(trim($data['email']));
        $user = config('demo.enabled') || in_array($email, config('demo.accounts', []), true)
            ? null
            // 利用を止めた担当者（交代・退職）は、登録の無いアドレスと同じ扱い（応答も同じ）。
            : User::whereRaw('LOWER(email) = ?', [$email])->where('role', 'client')->active()->first();

        if ($user && ! AccountRequest::where('user_id', $user->id)
            ->where('kind', AccountRequest::LOGIN_HELP)
            ->where('created_at', '>', now()->subMinutes(AccountRequest::LOGIN_HELP_COOLDOWN_MINUTES))
            ->exists()) {
            AccountRequest::create([
                'user_id' => $user->id,
                'kind' => AccountRequest::LOGIN_HELP,
                'locale' => $data['locale'] ?? 'ja',
            ]);
        }

        return response()->json(['ok' => true]);
    }

    /** ログイン画面の公開フォームの入力。Turnstile（bot 避け）に通らなければ 422 を返す。 */
    private function publicFormInput(Request $request): array|JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'locale' => ['sometimes', 'string', 'in:ja,en'],
            'turnstile' => ['nullable', 'string', 'max:2048'],
        ]);

        if (! $this->turnstile->verify($data['turnstile'] ?? null, $request->ip())) {
            return response()->json(['message' => 'Please complete the check and try again.', 'turnstile_failed' => true], 422);
        }

        return $data;
    }

    /** 再設定のリンクから新しいパスワードを決める。成功したら、すべての端末のログイン状態を終える。 */
    public function resetPassword(Request $request)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:200'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'confirmed', 'max:200', PasswordRule::min(12)->uncompromised()],
            'locale' => ['sometimes', 'string', 'in:ja,en'],
        ]);

        if (! $this->resettableUser($data['email'])) {
            return response()->json(['message' => 'This link is invalid or has expired.', 'invalid_link' => true], 422);
        }

        $status = Password::broker()->reset(
            ['email' => $data['email'], 'password' => $data['password'], 'token' => $data['token']],
            function (User $user, string $password) use ($data) {
                $user->forceFill(['password' => $password])->save();
                $user->tokens()->delete();
                $this->afterPasswordChanged($user, $data['locale'] ?? 'ja');
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            return response()->json(['message' => 'This link is invalid or has expired.', 'invalid_link' => true], 422);
        }

        return response()->json(['ok' => true]);
    }

    // ------------------------------------------------------------

    private function pending(User $user): ?EmailChange
    {
        $change = EmailChange::where('user_id', $user->id)->whereNull('used_at')->latest('id')->first();

        return $change && ! $change->isExpired() && ! $change->isLocked() ? $change : null;
    }

    private function present(EmailChange $change, bool $withCode): array
    {
        return [
            'new_email' => $change->new_email,
            'code' => $withCode ? EmailChange::format($change->code) : null,
            'expires_at' => $change->expires_at,
            'attempts_left' => $change->attemptsLeft(),
        ];
    }

    private function viewingAs(Request $request): bool
    {
        return ViewAs::isViewAsToken($request->user()?->currentAccessToken());
    }

    private function emailTaken(string $email, User $except): bool
    {
        return User::whereRaw('LOWER(email) = ?', [mb_strtolower($email)])->whereKeyNot($except->id)->exists();
    }

    /** パスワードを再設定できる人（developer。デモ用アカウントは除く）。 */
    private function resettableUser(string $email): ?User
    {
        $email = mb_strtolower(trim($email));
        if (config('demo.enabled') || in_array($email, config('demo.accounts', []), true)) {
            return null;
        }

        return User::whereRaw('LOWER(email) = ?', [$email])->where('role', 'developer')->first();
    }

    /** 存在しない・使用済み・期限切れ・コードの打ち間違いが多すぎるリンクへの応答。使えるなら null。 */
    private function unusable(?EmailChange $change)
    {
        if (! $change || ! $change->user) {
            return response()->json(['message' => 'Not found.'], 404);
        }
        if ($change->isUsed()) {
            return response()->json(['message' => 'This link has already been used.'], 409);
        }
        if ($change->isExpired() || $change->isLocked()) {
            return response()->json(['message' => 'This link has expired.', 'locked' => $change->isLocked()], 410);
        }

        return null;
    }

    /** 古いアドレスにお知らせを送り、本人のほかの端末と developer にも知らせる。 */
    private function afterEmailChanged(User $user, string $old, string $locale): void
    {
        $this->mailer->send($old, 'email_changed', [
            'name' => $user->name,
            'email' => $user->email,
            'time' => now()->timezone('America/Toronto')->format('Y-m-d H:i T'),
        ], $locale);

        $data = [
            'actor_name' => $user->name,
            'email' => $user->email,
            'old_email' => $old,
            'client_id' => $user->role === 'client' ? $user->id : null,
        ];
        Notification::create(['user_id' => $user->id, 'type' => 'own_email_changed', 'data' => $data]);
        foreach (User::where('role', 'developer')->whereKeyNot($user->id)->pluck('id') as $developerId) {
            Notification::create(['user_id' => $developerId, 'type' => 'email_changed', 'data' => $data]);
        }
    }

    private function afterPasswordChanged(User $user, string $locale): void
    {
        $this->mailer->send($user->email, 'password_changed', [
            'name' => $user->name,
            'time' => now()->timezone('America/Toronto')->format('Y-m-d H:i T'),
        ], $locale);

        Notification::create(['user_id' => $user->id, 'type' => 'own_password_changed', 'data' => ['actor_name' => $user->name]]);
    }
}
