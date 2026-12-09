<?php

namespace App\Services;

use App\Mail\PlainMail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * アカウントまわりのメール（メールアドレスの確認・変更のお知らせ・パスワードの再設定）。
 * 文面は lang/{ja,en}/mail.php。送れなかったら false（呼び出し側が画面で知らせる）。
 * 送信は同期（Dreamhost にキューのワーカーは無い）。
 */
class AccountMailer
{
    public function send(string $to, string $key, array $replace, string $locale): bool
    {
        $locale = in_array($locale, ['ja', 'en'], true) ? $locale : 'ja';
        $replace += ['app' => 'Takumi Web Services'];

        try {
            Mail::to($to)->send(new PlainMail(
                __("mail.{$key}.subject", $replace, $locale),
                __("mail.{$key}.body", $replace, $locale),
            ));

            return true;
        } catch (Throwable $e) {
            Log::error('account mail failed', ['key' => $key, 'error' => $e->getMessage()]);

            return false;
        }
    }
}
